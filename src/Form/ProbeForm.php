<?php

declare(strict_types=1);

namespace Drupal\request_inspector\Form;

use Drupal\Core\Access\CsrfTokenGenerator;
use Drupal\Core\Access\RoutePathGenerationTrait;
use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\Flood\FloodInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Routing\RouteProviderInterface;
use Drupal\request_inspector\Cache\AnonymousProbe;
use Drupal\request_inspector\Controller\ProfileController;
use Drupal\request_inspector\Profile\RequestDescriber;

/**
 * Asks for a path to check as an anonymous visitor.
 *
 * The check itself runs on its own route (ProfileController::probe()), so
 * that nothing has been rendered before it starts. Each check renders a page,
 * so a developer can run a limited number per hour.
 */
final class ProbeForm extends FormBase {

  // FormBase uses this trait from Drupal 11.4 on; 11.3 needs it here.
  use AutowireTrait;

  use RoutePathGenerationTrait;

  public function __construct(
    protected FloodInterface $flood,
    protected CsrfTokenGenerator $csrfToken,
    protected RouteProviderInterface $routeProvider,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'request_inspector_probe';
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param array<string, mixed>|null $profile
   *   The profile the check belongs to.
   *
   * @return array<string, mixed>
   *   The form.
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?array $profile = NULL): array {
    if ($profile === NULL) {
      return $form;
    }
    $form_state->set('token', $profile['token']);
    $method = (string) ($profile['request']['method'] ?? 'GET');
    $default = $method === 'GET' && in_array($profile['request']['kind'] ?? 'page', ['page', 'htmx', 'ajax', 'dialog'], TRUE)
      ? (string) ($profile['probe_path'] ?? $profile['request']['uri'] ?? '/')
      : '/';
    $form['#attributes']['class'][] = 'ri-probe-form';
    $form['path'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Path to check as an anonymous visitor'),
      '#description' => $this->t('A path on this site, such as /node/1. The page is rendered once, as a logged-out visitor would get it, and the result is added here. Anything the page does when viewed, such as counting a view, happens as it would for a visitor.'),
      '#default_value' => str_contains($default, RequestDescriber::REDACTED) ? '/' : $default,
      '#required' => TRUE,
      '#maxlength' => 2048,
      '#size' => 60,
      // A path reads left to right, whatever the page's direction.
      '#attributes' => ['dir' => 'ltr'],
    ];
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Check as an anonymous visitor'),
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
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    $path = trim((string) $form_state->getValue('path'));
    $error = AnonymousProbe::validatePath($path);
    if ($error === 'own_page') {
      $form_state->setErrorByName('path', $this->t("The inspector's own pages cannot be checked."));
    }
    elseif ($error !== NULL) {
      $form_state->setErrorByName('path', $this->t('Enter a path on this site that starts with a slash, such as /node/1.'));
    }
    elseif (!$this->flood->isAllowed('request_inspector.probe', ProfileController::PROBE_LIMIT, 3600, 'uid:' . $this->currentUser()->id())) {
      $form_state->setErrorByName('path', $this->t('You have run many checks in the last hour. Try again later.'));
    }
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
    $capture = (string) $form_state->get('token');
    // The route is CSRF-protected. On an HTML request the URL generator puts
    // a placeholder where the token goes, which only rendered markup
    // replaces; a redirect is never rendered, so the placeholder would arrive
    // as the token and be refused. The real token is set here instead, for
    // the same path core's access check validates (an explicit query value
    // takes precedence over the placeholder).
    $route = $this->routeProvider->getRouteByName('request_inspector.probe');
    $form_state->setRedirect('request_inspector.probe', ['capture' => $capture], [
      'query' => [
        'path' => trim((string) $form_state->getValue('path')),
        'token' => $this->csrfToken->get($this->generateRoutePath($route, ['capture' => $capture])),
      ],
    ]);
  }

}
