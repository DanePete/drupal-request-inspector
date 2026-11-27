<?php

declare(strict_types=1);

namespace Drupal\request_inspector\Cache;

use Drupal\Core\Cache\CacheFactoryInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\PageCache\ChainRequestPolicyInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AccountSwitcherInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\request_inspector\PageCache\InspectableKillSwitch;
use Drupal\request_inspector\Profile\RequestDescriber;
use Drupal\request_inspector\Profiler;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Renders a page of this site as an anonymous visitor would get it.
 *
 * Page Cache only serves anonymous visitors, so a logged-in developer cannot
 * see what it does with a page. The probe answers that without logging out:
 * it handles the page as a sub-request, with the current account switched to
 * anonymous, no cookies, and a session of its own that is thrown away, and
 * records it as an inspection.
 *
 * It renders the page for real, exactly as a visitor's request would,
 * including anything the page does when viewed (a view counter, say). It
 * never makes an HTTP request: the path is handled inside this PHP process,
 * so it cannot reach another host.
 *
 * Isolation from the developer's own request:
 * - Page Cache only acts on main requests, so it neither serves nor stores
 *   the probe.
 * - Dynamic Page Cache is told, through a request policy rule added for the
 *   probe alone, to render the page afresh rather than serve a stored copy, so
 *   the whole render can be seen. It does not store the probe's page either.
 * - The page cache kill switch is released for the probe and restored after.
 * - Messages the probe's page adds are removed, and the developer's own
 *   pending messages are put back.
 */
final class AnonymousProbe {

  /**
   * The request attribute that marks the probe's sub-request.
   */
  public const string ATTRIBUTE = '_request_inspector_probe';

  /**
   * Whether the Dynamic Page Cache bypass rule has been added.
   */
  private bool $bypassAdded = FALSE;

  public function __construct(
    #[Autowire(service: 'http_kernel')]
    private readonly HttpKernelInterface $httpKernel,
    private readonly RequestStack $requestStack,
    private readonly AccountSwitcherInterface $accountSwitcher,
    private readonly MessengerInterface $messenger,
    #[Autowire(service: 'session')]
    private readonly SessionInterface $session,
    #[Autowire(service: 'service_container')]
    private readonly ContainerInterface $container,
    private readonly ModuleHandlerInterface $moduleHandler,
    #[Autowire(service: 'cache_factory')]
    private readonly CacheFactoryInterface $cacheFactory,
    private readonly Profiler $profiler,
  ) {}

  /**
   * Checks that a path can be probed.
   *
   * @return string|null
   *   NULL if it can, or the reason it cannot, as a machine-readable code.
   */
  public static function validatePath(string $path): ?string {
    if ($path === '' || $path[0] !== '/' || str_starts_with($path, '//') || strlen($path) > 2048) {
      return 'not_local';
    }
    if (preg_match('/[\x00-\x1F\x7F\\\\]/', $path) || str_contains($path, '#')) {
      return 'invalid';
    }
    $parts = parse_url($path);
    if (!is_array($parts) || isset($parts['scheme']) || isset($parts['host'])) {
      return 'not_local';
    }
    if (str_starts_with($parts['path'] ?? '', '/admin/reports/request-inspector')) {
      return 'own_page';
    }
    return NULL;
  }

  /**
   * Probes a path and returns the probe's profile.
   *
   * @param string $path
   *   A path on this site, with an optional query string, validated by
   *   ::validatePath().
   * @param \Drupal\Core\Session\AccountInterface $owner
   *   The developer the result belongs to.
   * @param \Symfony\Component\HttpFoundation\Request $current
   *   The developer's request, whose host and base path are reused.
   *
   * @return array<string, mixed>
   *   The probe's profile.
   *
   * @throws \InvalidArgumentException
   *   If the path is not valid.
   * @throws \RuntimeException
   *   If another inspection is running in this request.
   */
  public function probe(string $path, AccountInterface $owner, Request $current): array {
    if (self::validatePath($path) !== NULL) {
      throw new \InvalidArgumentException('The path cannot be probed.');
    }
    $request = $this->buildRequest($path, $current);
    $recording = $this->profiler->startProbe($request, (int) $owner->id());
    if ($recording === NULL) {
      throw new \RuntimeException('Another inspection is running in this request.');
    }
    $this->addBypass();
    $service = $this->service('page_cache_kill_switch');
    $killSwitch = $service instanceof InspectableKillSwitch ? $service : NULL;
    $killed = $killSwitch?->release();
    $messages = $this->messenger->all();
    $this->messenger->deleteAll();
    $sessionBefore = $this->session->all();
    $recording->data['cache']['page_cache']['currently_cached'] = $this->isCurrentlyCached($request);

    $this->accountSwitcher->switchTo(new AnonymousUserSession());
    try {
      $response = $this->httpKernel->handle($request, HttpKernelInterface::SUB_REQUEST, TRUE);
      // The kernel has taken the probe's request off the stack again. Judge
      // the response with it back on top and the account still anonymous,
      // the way Page Cache would see it at the end of a visitor's request.
      $this->requestStack->push($request);
      try {
        $this->profiler->probeResponse($recording, $request, $response);
      }
      finally {
        $this->requestStack->pop();
      }
    }
    catch (\Throwable $e) {
      $this->profiler->abortProbe($recording);
      throw $e;
    }
    finally {
      $this->accountSwitcher->switchBack();
      $added = $this->messenger->all();
      $this->messenger->deleteAll();
      foreach ($messages as $type => $list) {
        foreach ($list as $message) {
          $this->messenger->addMessage($message, $type, TRUE);
        }
      }
      if ($killSwitch !== NULL && $killed !== NULL) {
        $killSwitch->restore($killed);
      }
    }

    // A page that writes to the session for an anonymous visitor gives them
    // a session cookie, and from then on neither Page Cache nor a CDN serves
    // them a cached page. The probe's own session catches writes made
    // through the request; adding a message or writing through the session
    // service would land in the developer's session instead, so both are
    // checked too, and the developer's session is then put back as it was.
    $probeSession = $request->getSession();
    $keys = array_keys($probeSession->all());
    if ($probeSession instanceof Session && $probeSession->getFlashBag()->peekAll()) {
      $keys[] = 'messages';
    }
    if ($added) {
      $keys[] = 'messages';
    }
    $sessionAfter = $this->session->all();
    foreach ($sessionAfter as $key => $value) {
      if (!array_key_exists($key, $sessionBefore) || $sessionBefore[$key] !== $value) {
        $keys[] = (string) $key;
      }
    }
    if ($sessionAfter !== $sessionBefore) {
      $this->session->replace($sessionBefore);
    }
    $keys = array_values(array_unique(array_map('strval', $keys)));
    $recording->data['cache']['session'] = ['started' => $keys !== [], 'keys' => $keys];

    $profile = $this->profiler->finishProbe($recording);
    $profile['probe_path'] = RequestDescriber::redactPathAndQuery($path);
    return $profile;
  }

  /**
   * Returns a service without assuming its class.
   *
   * Another module may have replaced it, so its class is checked at run time.
   */
  private function service(string $id): ?object {
    return $this->container->get($id, ContainerInterface::NULL_ON_INVALID_REFERENCE);
  }

  /**
   * Builds the anonymous sub-request.
   */
  private function buildRequest(string $path, Request $current): Request {
    $server = array_intersect_key($current->server->all(), array_flip([
      'SERVER_NAME',
      'SERVER_PORT',
      'SERVER_ADDR',
      'SERVER_PROTOCOL',
      'HTTPS',
      'REQUEST_SCHEME',
      'SCRIPT_NAME',
      'SCRIPT_FILENAME',
      'PHP_SELF',
      'DOCUMENT_ROOT',
      'REMOTE_ADDR',
      'HTTP_HOST',
    ]));
    $server['HTTP_ACCEPT'] = 'text/html,application/xhtml+xml';
    $server['HTTP_USER_AGENT'] = 'Drupal Request Inspector anonymous probe';
    $request = Request::create($current->getSchemeAndHttpHost() . $current->getBasePath() . $path, 'GET', [], [], [], $server);
    $request->attributes->set(self::ATTRIBUTE, TRUE);
    $request->setSession(new Session(new MockArraySessionStorage()));
    return $request;
  }

  /**
   * Adds the rule that makes Dynamic Page Cache skip the probe's request.
   */
  private function addBypass(): void {
    if ($this->bypassAdded || !$this->container->has('dynamic_page_cache_request_policy')) {
      return;
    }
    $policy = $this->service('dynamic_page_cache_request_policy');
    if ($policy instanceof ChainRequestPolicyInterface) {
      $policy->addPolicy(new ProbeBypassPolicy());
      $this->bypassAdded = TRUE;
    }
  }

  /**
   * Returns whether Page Cache holds the page right now.
   *
   * Uses the same cache ID Page Cache uses for a lookup.
   *
   * @see \Drupal\page_cache\StackMiddleware\PageCache::getCacheId()
   */
  private function isCurrentlyCached(Request $request): ?bool {
    if (!$this->moduleHandler->moduleExists('page_cache')) {
      return NULL;
    }
    $cid = implode(':', [$request->getSchemeAndHttpHost() . $request->getRequestUri(), $request->getRequestFormat(NULL)]);
    return $this->cacheFactory->get('page')->get($cid) !== FALSE;
  }

}
