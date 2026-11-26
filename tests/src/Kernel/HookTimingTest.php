<?php

declare(strict_types=1);

namespace Drupal\Tests\request_inspector\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\request_inspector\Collector\HookCollector;
use Drupal\request_inspector\Extension\InspectableModuleHandler;
use Drupal\request_inspector\RequestInspectorServiceProvider;
use Drupal\Tests\request_inspector\Traits\RecordingTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests hook timing, which a site opts in to from settings.php.
 */
#[CoversClass(InspectableModuleHandler::class)]
#[CoversClass(HookCollector::class)]
#[Group('request_inspector')]
#[RunTestsInSeparateProcesses]
final class HookTimingTest extends KernelTestBase {

  use RecordingTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['request_inspector', 'request_inspector_test', 'system', 'user'];

  /**
   * {@inheritdoc}
   */
  protected function bootKernel(): void {
    // The setting must be in place before the container is built.
    $this->setSetting(HookCollector::SETTING, TRUE);
    parent::bootKernel();
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['request_inspector']);
  }

  /**
   * Tests that hooks behave exactly as before, and are measured.
   */
  public function testHooks(): void {
    // This core has everything the subclass relies on; on one that changed
    // it, the swap is skipped instead of failing (see the service provider).
    $this->assertTrue(RequestInspectorServiceProvider::hookTimingCompatible());
    $handler = $this->container->get('module_handler');
    $this->assertInstanceOf(InspectableModuleHandler::class, $handler);
    $collector = $this->container->get(HookCollector::class);
    $this->assertTrue($collector->isAvailable());

    // Before recording: core's behavior.
    $this->assertSame(['acme' => TRUE], $handler->invokeAll('request_inspector_test_info'));

    $recording = $this->startRecording();
    $collector->start($recording);
    $this->assertSame(['acme' => TRUE], $handler->invokeAll('request_inspector_test_info'));
    $this->assertSame(['acme' => TRUE], $handler->invoke('request_inspector_test', 'request_inspector_test_info'));
    $data = ['order' => 7];
    $context = NULL;
    $handler->alter('request_inspector_test_data', $data, $context);
    // Changes made by reference reach the caller through the timing wrapper.
    $this->assertSame(['order' => 7, 'altered' => TRUE], $data);
    $this->assertSame('northwind', $context);
    $collected = [];
    $handler->invokeAllWith('request_inspector_test_info', function (callable $hook, string $module) use (&$collected): void {
      $collected[$module] = $hook();
    });
    $this->assertSame(['request_inspector_test' => ['acme' => TRUE]], $collected);
    $collector->stop($recording);

    $export = $collector->export($recording);
    $this->assertTrue($export['enabled']);
    $byKey = [];
    foreach ($export['entries'] as $entry) {
      $byKey[$entry['hook'] . ' ' . $entry['module']] = $entry['calls'];
    }
    $this->assertSame(3, $byKey['request_inspector_test_info request_inspector_test']);
    $this->assertSame(1, $byKey['request_inspector_test_data_alter request_inspector_test']);
    $this->assertArrayHasKey('request_inspector_test', $export['by_module']);

    // After recording, alter hooks are no longer wrapped, and still work.
    $data = [];
    $handler->alter('request_inspector_test_data', $data);
    $this->assertSame(['altered' => TRUE], $data);
    $this->assertSame($export['invocations'], $collector->export($recording)['invocations']);
  }

}
