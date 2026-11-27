<?php

declare(strict_types=1);

namespace Drupal\request_inspector\Form;

use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\request_inspector\Activation\ActivationManager;
use Drupal\request_inspector\Profile\ProfileStorage;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Turns the inspector off for every developer and deletes every capture.
 */
final class ResetForm extends ConfirmFormBase {

  // FormBase uses this trait from Drupal 11.4 on; 11.3 needs it here.
  use AutowireTrait;

  public function __construct(
    protected ActivationManager $activationManager,
    protected ProfileStorage $storage,
    #[Autowire(service: 'logger.channel.request_inspector')]
    protected LoggerInterface $inspectorLogger,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'request_inspector_reset';
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion(): TranslatableMarkup {
    return $this->t('Turn the request inspector off for everyone?');
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription(): TranslatableMarkup {
    return $this->t('Every developer who has it on, in a browser or with an API token, stops being inspected at once, and every captured request on the site is deleted. Developers can turn it on again.');
  }

  /**
   * {@inheritdoc}
   */
  public function getConfirmText(): TranslatableMarkup {
    return $this->t('Turn off and delete');
  }

  /**
   * {@inheritdoc}
   */
  public function getCancelUrl(): Url {
    return Url::fromRoute('request_inspector.settings');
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
    $form = parent::buildForm($form, $form_state);
    // Deleting every capture cannot be undone.
    $form['actions']['submit']['#button_type'] = 'danger';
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
    $this->activationManager->revokeAll();
    $this->storage->deleteAll();
    $this->inspectorLogger->notice('Request inspector turned off for everyone; captured requests deleted.');
    $this->messenger()->addStatus($this->t('The request inspector is off for everyone, and every captured request was deleted.'));
    $form_state->setRedirectUrl($this->getCancelUrl());
  }

}
