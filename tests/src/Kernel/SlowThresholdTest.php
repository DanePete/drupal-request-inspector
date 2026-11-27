<?php

declare(strict_types=1);

namespace Drupal\Tests\request_inspector\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\KernelTests\KernelTestBase;
use Drupal\request_inspector\Form\SettingsForm;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that the slow query and slow call thresholds cannot be zero.
 *
 * At 0 ms every query and every outbound call is flagged as slow, which
 * buries the ones worth a look. The lowest threshold is 1 ms.
 */
#[CoversClass(SettingsForm::class)]
#[Group('request_inspector')]
#[RunTestsInSeparateProcesses]
final class SlowThresholdTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['request_inspector', 'system', 'user'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['request_inspector']);
    $this->container->get('router.builder')->rebuild();
  }

  /**
   * Returns the constraint violations of the settings with one value changed.
   *
   * @return list<string>
   *   The property paths that are invalid.
   */
  private function violations(string $key, float $value): array {
    $data = $this->config('request_inspector.settings')->get();
    $data[$key] = $value;
    $typed = $this->container->get('config.typed')->createFromNameAndData('request_inspector.settings', $data);
    $paths = [];
    foreach ($typed->validate() as $violation) {
      $paths[] = $violation->getPropertyPath();
    }
    return $paths;
  }

  /**
   * Tests the schema, which Drush and recipes are held to as well.
   */
  public function testSchema(): void {
    foreach (['slow_query_ms', 'slow_http_ms'] as $key) {
      $this->assertSame([$key], $this->violations($key, 0.0), "$key 0 is refused.");
      $this->assertSame([$key], $this->violations($key, 0.5), "$key 0.5 is refused.");
      $this->assertSame([], $this->violations($key, 1.0), "$key 1 is allowed.");
      $this->assertSame([], $this->violations($key, 60000.0), "$key 60000 is allowed.");
      $this->assertSame([$key], $this->violations($key, 60001.0), "$key 60001 is refused.");
    }
  }

  /**
   * Tests the form: its limits, and a submission of 0.
   */
  public function testForm(): void {
    $form = $this->container->get('form_builder')->getForm(SettingsForm::class);
    foreach (['slow_query_ms', 'slow_http_ms'] as $key) {
      $element = $form['capture'][$key];
      $this->assertSame(1, $element['#min'], "$key starts at 1.");
      $this->assertSame(60000, $element['#max'], "$key ends at 60000.");
      $this->assertStringContainsString('Between 1 and 60000', (string) $element['#description']);
    }

    $state = (new FormState())->setValues([
      'slow_query_ms' => '0',
      'slow_http_ms' => '0',
    ] + $this->config('request_inspector.settings')->get());
    $this->container->get('form_builder')->submitForm(SettingsForm::class, $state);
    $errors = $state->getErrors();
    $this->assertArrayHasKey('slow_query_ms', $errors);
    $this->assertArrayHasKey('slow_http_ms', $errors);
    // Nothing was saved. The form validates on the factory's editable copy,
    // so the stored configuration is read directly.
    $stored = $this->container->get('config.storage')->read('request_inspector.settings');
    $this->assertEquals(50, $stored['slow_query_ms'] ?? NULL);
    $this->assertEquals(1000, $stored['slow_http_ms'] ?? NULL);
  }

}
