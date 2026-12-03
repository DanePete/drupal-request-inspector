<?php

declare(strict_types=1);

namespace Drupal\request_inspector\Form;

use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Site\Settings;
use Drupal\Core\Url;
use Drupal\request_inspector\Collector\HookCollector;

/**
 * Configures the inspector's limits and retention.
 *
 * Values are validated against the configuration schema's constraints, so
 * Drush and recipes are held to the same ranges as this form.
 */
final class SettingsForm extends ConfigFormBase {

  /**
   * {@inheritdoc}
   *
   * The form uses #config_target instead. This replaces core's
   * RedundantEditableConfigNamesTrait, whose method has no native return
   * type, which Drupal 12 reports as a deprecation.
   *
   * @return string[]
   *   No configuration names.
   */
  protected function getEditableConfigNames(): array {
    return [];
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'request_inspector_settings';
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
    $target = 'request_inspector.settings:';
    $form['intro'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $this->t('Developers with the "Use the request inspector" permission turn it on for themselves on the <a href=":url">request inspector page</a>. These settings apply to every capture.', [':url' => Url::fromRoute('request_inspector.list')->toString()]),
    ];
    $form['time'] = ['#type' => 'fieldset', '#title' => $this->t('Time and storage')];
    $form['time']['activation_minutes'] = [
      '#type' => 'number',
      '#title' => $this->t('Minutes the inspector stays on'),
      '#description' => $this->t('After this, it turns itself off. Between 5 and 480.'),
      '#min' => 5,
      '#max' => 480,
      '#config_target' => $target . 'activation_minutes',
    ];
    $form['time']['retention_minutes'] = [
      '#type' => 'number',
      '#title' => $this->t('Minutes captured requests are kept'),
      '#description' => $this->t('Captured requests are deleted after this. Between 5 and 10080 (a week).'),
      '#min' => 5,
      '#max' => 10080,
      '#config_target' => $target . 'retention_minutes',
    ];
    $form['time']['profiles_per_user'] = [
      '#type' => 'number',
      '#title' => $this->t('Captured requests kept per developer'),
      '#description' => $this->t('The oldest are deleted first. Between 5 and 500.'),
      '#min' => 5,
      '#max' => 500,
      '#config_target' => $target . 'profiles_per_user',
    ];
    $form['time']['max_profile_kb'] = [
      '#type' => 'number',
      '#title' => $this->t('Largest captured request, in kilobytes'),
      '#description' => $this->t('A hard cap on what one request may store. Beyond it, detail is left out, least useful first, and the capture says so. Between 64 and 8192.'),
      '#min' => 64,
      '#max' => 8192,
      '#config_target' => $target . 'max_profile_kb',
    ];
    $form['capture'] = ['#type' => 'fieldset', '#title' => $this->t('What is captured')];
    $form['capture']['max_queries'] = [
      '#type' => 'number',
      '#title' => $this->t('Queries recorded in full per request'),
      '#description' => $this->t('Counts and totals always include every query. Between 50 and 10000.'),
      '#min' => 50,
      '#max' => 10000,
      '#config_target' => $target . 'max_queries',
    ];
    // A threshold of 0 would flag every query and every call, so the lowest
    // is 1 ms.
    $form['capture']['slow_query_ms'] = [
      '#type' => 'number',
      '#title' => $this->t('Flag queries slower than (ms)'),
      '#description' => $this->t('Slower queries are flagged on the capture and under "Worth a look". Between 1 and 60000 (a minute).'),
      '#min' => 1,
      '#max' => 60000,
      '#step' => 0.1,
      '#config_target' => $target . 'slow_query_ms',
    ];
    $form['capture']['slow_http_ms'] = [
      '#type' => 'number',
      '#title' => $this->t('Flag outbound HTTP calls slower than (ms)'),
      '#description' => $this->t('Slower calls are flagged on the capture and under "Worth a look". Between 1 and 60000 (a minute).'),
      '#min' => 1,
      '#max' => 60000,
      '#step' => 1,
      '#config_target' => $target . 'slow_http_ms',
    ];
    $form['capture']['record_query_arguments'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Record query values'),
      '#description' => $this->t('The values passed to queries, shortened. Values of queries on the sessions table (whatever the table prefix), the session ID of the request, and anything that looks like a password hash are never recorded.'),
      '#config_target' => $target . 'record_query_arguments',
    ];
    $form['capture']['record_backtraces'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Record call stacks'),
      '#description' => $this->t('Shows which code ran each query and call. Costs a little time per query while a request is inspected.'),
      '#config_target' => $target . 'record_backtraces',
    ];
    $form['capture']['server_timing'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Send a Server-Timing header'),
      '#description' => $this->t("Inspected responses get timings that browsers' developer tools and API clients can read."),
      '#config_target' => $target . 'server_timing',
    ];
    $form['hooks'] = [
      '#type' => 'item',
      '#title' => $this->t('Hook timing'),
      '#markup' => Settings::get(HookCollector::SETTING, FALSE)
        ? $this->t('On. It is controlled by <code>@setting</code> in settings.php.', ['@setting' => "\$settings['" . HookCollector::SETTING . "']"])
        : $this->t('Off. Timing each hook implementation adds a small cost to every hook call on the site, for everyone, so it is opt-in: add <code>@line</code> to settings.php and rebuild the cache.', ['@line' => "\$settings['" . HookCollector::SETTING . "'] = TRUE;"]),
    ];
    return parent::buildForm($form, $form_state);
  }

}
