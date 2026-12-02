<?php

declare(strict_types=1);

namespace Drupal\request_inspector_test\Form;

use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\State\StateInterface;

/**
 * A settings form that keeps a remote service's key, as many modules have.
 *
 * The key reaches the database in the value written for it, so a capture of
 * the form's submission sees it in a query value.
 */
final class AcmeServiceForm extends FormBase {

  // FormBase uses this trait from Drupal 11.4 on; 11.3 needs it here.
  use AutowireTrait;

  /**
   * The state key the settings are kept under.
   */
  public const string STATE_KEY = 'request_inspector_test.acme_service';

  public function __construct(
    protected StateInterface $state,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'request_inspector_test_acme_service';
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
    $form['account'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Acme account'),
    ];
    $form['api_key'] = [
      '#type' => 'password',
      '#title' => $this->t('Acme API key'),
    ];
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = ['#type' => 'submit', '#value' => $this->t('Save Acme settings')];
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
    $this->state->set(self::STATE_KEY, [
      'account' => (string) $form_state->getValue('account'),
      'api_key' => (string) $form_state->getValue('api_key'),
    ]);
    $this->messenger()->addStatus($this->t('Acme settings saved.'));
  }

}
