<?php

declare(strict_types=1);

namespace Drupal\request_inspector\Form;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\request_inspector\Activation\ActivationManager;
use Drupal\request_inspector\Profile\ProfileStorage;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Turns the inspector on or off for the current developer.
 *
 * Services are protected and not readonly: a form object can be serialized
 * with the form cache, and DependencySerializationTrait can only restore
 * properties it can see and write.
 */
final class ToggleForm extends FormBase {

  // FormBase uses this trait from Drupal 11.4 on; 11.3 needs it here.
  use AutowireTrait;

  public function __construct(
    protected ActivationManager $activationManager,
    protected ProfileStorage $storage,
    protected TimeInterface $time,
    protected DateFormatterInterface $dateFormatter,
    #[Autowire(service: 'logger.channel.request_inspector')]
    protected LoggerInterface $inspectorLogger,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'request_inspector_toggle';
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return array<string, mixed>
   *   The form.
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    if ($this->currentUser()->isAnonymous()) {
      // Every anonymous visitor shares one account, so captures made as
      // anonymous would be everyone's. The status report warns about the
      // permission being granted to the anonymous role.
      $form['anonymous'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t('The request inspector works only for logged-in accounts. Log in with an account that may use it.'),
      ];
      return $form;
    }
    $session = $this->getRequest()->getSession();
    $activation = $this->activationManager->fromSession($session);
    $minutes = intdiv($this->activationManager->lifetime(), 60);
    $form['#attributes']['class'][] = 'ri-toggle';
    if ($activation !== NULL) {
      $left = max(1, (int) ceil(($activation->expires - $this->time->getCurrentTime()) / 60));
      $form['state'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#attributes' => ['class' => ['ri-state', 'ri-state--on']],
        '#value' => $this->formatPlural($left, 'The inspector is <strong>on</strong> for your requests until @time (1 minute left). Nobody else is affected.', 'The inspector is <strong>on</strong> for your requests until @time (@count minutes left). Nobody else is affected.', [
          '@time' => $this->dateFormatter->format($activation->expires, 'custom', 'H:i'),
        ]),
      ];
      $form['actions'] = ['#type' => 'actions', '#weight' => 5];
      $form['actions']['disable'] = [
        '#type' => 'submit',
        '#value' => $this->t('Turn off'),
        '#name' => 'disable',
        '#button_type' => 'primary',
      ];
      $form['actions']['extend'] = [
        '#type' => 'submit',
        '#value' => $this->formatPlural($minutes, 'Keep it on for 1 more minute', 'Keep it on for @count more minutes'),
        '#name' => 'extend',
      ];
    }
    else {
      $form['state'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#attributes' => ['class' => ['ri-state', 'ri-state--off']],
        '#value' => $this->t('The inspector is <strong>off</strong>. Turned on, it captures your own requests only, for a limited time; nobody else is affected.'),
      ];
      $form['actions'] = ['#type' => 'actions', '#weight' => 5];
      $form['actions']['enable'] = [
        '#type' => 'submit',
        '#value' => $this->formatPlural($minutes, 'Turn on for 1 minute', 'Turn on for @count minutes'),
        '#name' => 'enable',
        '#button_type' => 'primary',
      ];
    }
    if ($this->storage->list((int) $this->currentUser()->id()) !== []) {
      $form['actions']['clear'] = [
        '#type' => 'submit',
        '#value' => $this->t('Delete my captured requests'),
        '#name' => 'clear',
        '#button_type' => 'danger',
        '#attributes' => ['class' => ['button--small']],
        '#weight' => 10,
      ];
    }

    $form['api'] = [
      '#weight' => 20,
      '#type' => 'details',
      '#title' => $this->t('API clients and scripts'),
      '#description' => $this->t('A client without a browser session, such as curl, a decoupled front end or a test script, can send a token in the X-Request-Inspector header. It must also log in as you, with its usual credentials: the token only works together with your account. Its responses carry a Server-Timing header and the captured request appears below.'),
      '#open' => $form_state->has('issued_token'),
    ];
    if ($form_state->has('issued_token')) {
      $form['api']['token'] = [
        '#type' => 'textarea',
        '#title' => $this->t('Your token'),
        // Core accepts HTTP Basic only on routes that allow it, and answers
        // 403 on an HTML page, so the example is a JSON:API request.
        '#description' => $this->formatPlural($minutes, 'It works for 1 minute and is shown only once. Example, with JSON:API and Basic Auth enabled: curl -s -o /dev/null -D - -u USER -H "X-Request-Inspector: TOKEN" https://example.test/jsonapi/node/article. HTTP Basic works only on routes that accept it, such as JSON:API and REST resources; for an HTML page, send your session cookie with the token.', 'It works for @count minutes and is shown only once. Example, with JSON:API and Basic Auth enabled: curl -s -o /dev/null -D - -u USER -H "X-Request-Inspector: TOKEN" https://example.test/jsonapi/node/article. HTTP Basic works only on routes that accept it, such as JSON:API and REST resources; for an HTML page, send your session cookie with the token.'),
        '#value' => $form_state->get('issued_token'),
        '#rows' => 3,
        '#attributes' => ['readonly' => 'readonly', 'class' => ['ri-token']],
      ];
    }
    $form['api']['issue'] = [
      '#type' => 'submit',
      '#value' => $this->t('Create a token'),
      '#name' => 'issue',
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $session = $this->getRequest()->getSession();
    $account = $this->currentUser();
    switch ($form_state->getTriggeringElement()['#name'] ?? '') {
      case 'enable':
      case 'extend':
        $this->activationManager->enable($session, $account);
        $this->inspectorLogger->info('Request inspector turned on for @minutes minutes.', ['@minutes' => intdiv($this->activationManager->lifetime(), 60)]);
        break;

      case 'disable':
        $this->activationManager->disable($session);
        $this->inspectorLogger->info('Request inspector turned off.');
        break;

      case 'clear':
        $this->storage->deleteForUser((int) $account->id());
        $this->messenger()->addStatus($this->t('Your captured requests were deleted.'));
        break;

      case 'issue':
        $form_state->set('issued_token', $this->activationManager->issueToken($account));
        $form_state->setRebuild();
        // Shown once, in this response. A rebuilt form is otherwise kept in
        // the form cache (key_value_expire) for hours, token and all.
        $form_state->disableCache();
        $this->inspectorLogger->info('Request inspector token created for API clients.');
        break;
    }
  }

}
