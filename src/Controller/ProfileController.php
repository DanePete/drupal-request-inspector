<?php

declare(strict_types=1);

namespace Drupal\request_inspector\Controller;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Database\DatabaseException;
use Drupal\Core\Flood\FloodInterface;
use Drupal\Core\Url;
use Drupal\request_inspector\Activation\ActivationManager;
use Drupal\request_inspector\Cache\AnonymousProbe;
use Drupal\request_inspector\Display\ProfileView;
use Drupal\request_inspector\Display\RecentList;
use Drupal\request_inspector\Form\ProbeForm;
use Drupal\request_inspector\Form\ToggleForm;
use Drupal\request_inspector\Profile\ProfileBuilder;
use Drupal\request_inspector\Profile\ProfileStorage;
use Drupal\request_inspector\Profile\RequestDescriber;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Shows a developer the requests the inspector captured for them.
 *
 * Every page here shows only the current account's own captures. A token
 * that belongs to someone else gets the same "not found" as one that never
 * existed, so tokens cannot be probed.
 */
final class ProfileController extends ControllerBase {

  /**
   * How often the live view asks for new captures, in milliseconds.
   */
  private const int POLL_INTERVAL = 3000;

  /**
   * Anonymous checks allowed per developer per hour.
   */
  public const int PROBE_LIMIT = 60;

  public function __construct(
    private readonly ProfileStorage $storage,
    private readonly ActivationManager $activationManager,
    private readonly ProfileView $profileView,
    private readonly RecentList $recentList,
    private readonly TimeInterface $time,
    private readonly AnonymousProbe $anonymousProbe,
    private readonly FloodInterface $flood,
    #[Autowire(service: 'logger.channel.request_inspector')]
    private readonly LoggerInterface $inspectorLogger,
  ) {}

  /**
   * Shows the on/off switch and the live list of captured requests.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  public function list(Request $request): array {
    $activation = $request->hasSession() ? $this->activationManager->fromSession($request->getSession()) : NULL;
    $items = $this->recentList->items($this->storage->list((int) $this->currentUser()->id()));
    return [
      '#attached' => [
        'library' => ['request_inspector/inspector'],
        'drupalSettings' => [
          'requestInspector' => [
            'recentUrl' => Url::fromRoute('request_inspector.recent')->toString(),
            'interval' => self::POLL_INTERVAL,
            'active' => $activation !== NULL,
          ],
        ],
      ],
      // Everything here is the current developer's own, and changes with
      // every request they make.
      '#cache' => ['max-age' => 0, 'contexts' => ['user', 'session']],
      'toggle' => $this->formBuilder()->getForm(ToggleForm::class),
      // Live updates only run while the inspector is on.
      'live' => $activation === NULL ? [] : [
        '#type' => 'container',
        '#attributes' => ['class' => ['ri-live', 'js-show']],
        'pause' => [
          '#type' => 'html_tag',
          '#tag' => 'button',
          '#value' => $this->t('Pause live updates'),
          '#attributes' => [
            'type' => 'button',
            'class' => ['button', 'button--small', 'ri-pause'],
            'aria-pressed' => 'false',
            'data-ri-pause' => 'true',
          ],
        ],
        'status' => [
          '#type' => 'html_tag',
          '#tag' => 'p',
          '#attributes' => ['class' => ['ri-live-status'], 'role' => 'status', 'data-ri-status' => 'true'],
          '#value' => '',
        ],
      ],
      'recent' => $this->recentList->table($items),
    ];
  }

  /**
   * Returns the developer's captured requests as JSON, for the live view.
   */
  public function recent(Request $request): JsonResponse {
    $activation = $request->hasSession() ? $this->activationManager->fromSession($request->getSession()) : NULL;
    $response = new JsonResponse([
      'active' => $activation !== NULL,
      'expires' => $activation?->expires,
      'now' => $this->time->getCurrentTime(),
      'header' => array_map('strval', $this->recentList->header()),
      'items' => $this->recentList->items($this->storage->list((int) $this->currentUser()->id())),
    ]);
    $response->headers->set('Cache-Control', 'no-store, private');
    return $response;
  }

  /**
   * Shows one captured request.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  public function view(string $token): array {
    $profile = $this->storage->loadOwn($token, (int) $this->currentUser()->id());
    if ($profile === NULL) {
      throw new NotFoundHttpException();
    }
    // The form runs the anonymous check when submitted, before anything on
    // this page is rendered.
    $form = $this->formBuilder()->getForm(ProbeForm::class, $profile);
    $build = $this->profileView->build($profile, $form);
    $build['#cache'] = ['max-age' => 0, 'contexts' => ['user']];
    return $build;
  }

  /**
   * Checks a path as an anonymous visitor and adds the result to a capture.
   *
   * The probe form sends the developer here, with a CSRF token, rather than
   * running the check while it handles its own submission: by then the form
   * has generated URLs, which creates the renderer, and the render pipeline
   * could only be partly observed. Here, nothing has been rendered yet.
   */
  public function probe(string $capture, Request $request): RedirectResponse {
    $uid = (int) $this->currentUser()->id();
    $profile = $this->storage->loadOwn($capture, $uid);
    if ($profile === NULL) {
      throw new NotFoundHttpException();
    }
    // Generating a URL creates the renderer, so the way back is only built
    // once the check has run.
    $back = static fn (): string => Url::fromRoute('request_inspector.profile', ['token' => $capture], ['fragment' => 'ri-probe'])->toString();
    $path = trim((string) $request->query->get('path', ''));
    if (AnonymousProbe::validatePath($path) !== NULL) {
      $this->messenger()->addError($this->t('Enter a path on this site that starts with a slash, such as /node/1.'));
      return new RedirectResponse($back());
    }
    $identifier = 'uid:' . $uid;
    if (!$this->flood->isAllowed('request_inspector.probe', self::PROBE_LIMIT, 3600, $identifier)) {
      $this->messenger()->addError($this->t('You have run many checks in the last hour. Try again later.'));
      return new RedirectResponse($back());
    }
    $this->flood->register('request_inspector.probe', 3600, $identifier);
    try {
      $result = $this->anonymousProbe->probe($path, $this->currentUser(), $request);
    }
    catch (\Throwable $e) {
      $this->inspectorLogger->warning('The anonymous check failed: @class.', ['@class' => get_class($e)]);
      // A database error's message carries the query and its values; name
      // the error only.
      $this->messenger()->addError($e instanceof DatabaseException
        ? $this->t('The anonymous check could not run: a database error (@class).', ['@class' => get_class($e)])
        : $this->t('The anonymous check could not run: @message', ['@message' => $e->getMessage()]));
      return new RedirectResponse($back());
    }
    // Keep what the comparison needs; the probe's full query list and logs
    // belong to a page view nobody asked to inspect in detail.
    // The path as given can carry a secret in its query string or path;
    // what is stored and shown again is redacted by the same rules as any
    // URL. The probe's own capture was already scrubbed of its secrets.
    $shownPath = RequestDescriber::redactPathAndQuery($path);
    $probe = [
      'probe_path' => $shownPath,
      'created' => $result['created'],
      'response' => ['status' => $result['response']['status'] ?? NULL],
      'timing' => $result['timing'],
      'sections' => [
        'cache' => $result['sections']['cache'] ?? [],
        'database' => [
          'count' => $result['sections']['database']['count'] ?? 0,
          'time' => $result['sections']['database']['time'] ?? 0,
        ],
      ],
      'notes' => $result['notes'],
    ];
    $profile['probe_path'] = $shownPath;
    $profile = ProfileBuilder::addProbe($profile, $probe, 1024 * (int) $this->config('request_inspector.settings')->get('max_profile_kb'));
    $this->storage->replace($profile);
    return new RedirectResponse($back());
  }

  /**
   * Returns the title of a captured request's page.
   */
  public function title(string $token): string {
    $profile = $this->storage->loadOwn($token, (int) $this->currentUser()->id());
    if ($profile === NULL) {
      return (string) $this->t('Captured request');
    }
    return trim(($profile['request']['method'] ?? '') . ' ' . ($profile['request']['uri'] ?? ''));
  }

}
