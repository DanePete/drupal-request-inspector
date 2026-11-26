<?php

declare(strict_types=1);

namespace Drupal\Tests\request_inspector\Kernel;

use Drupal\Core\Extension\ModuleHandler;
use Drupal\KernelTests\KernelTestBase;
use Drupal\request_inspector\Collector\HookCollector;
use Drupal\request_inspector\PageCache\InspectableKillSwitch;
use Drupal\request_inspector\RequestInspectorServiceProvider;
use Drupal\Tests\request_inspector\Traits\RecordingTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tests the core services the module swaps, and the one it leaves alone.
 */
#[CoversClass(RequestInspectorServiceProvider::class)]
#[CoversClass(InspectableKillSwitch::class)]
#[Group('request_inspector')]
#[RunTestsInSeparateProcesses]
final class HookTimingOffTest extends KernelTestBase {

  use RecordingTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['request_inspector', 'system'];

  /**
   * Tests that the module handler stays core's own by default.
   */
  public function testModuleHandlerUntouched(): void {
    $this->assertSame(ModuleHandler::class, get_class($this->container->get('module_handler')));
    $collector = $this->container->get(HookCollector::class);
    $this->assertFalse($collector->isAvailable());
    $recording = $this->startRecording();
    $collector->start($recording);
    $collector->stop($recording);
    $this->assertSame(['enabled' => FALSE, 'invocations' => 0, 'entries' => [], 'by_module' => []], $collector->export($recording));
  }

  /**
   * Tests the kill switch subclass: same answers, plus who pulled it.
   */
  public function testKillSwitch(): void {
    $killSwitch = $this->container->get('page_cache_kill_switch');
    $this->assertInstanceOf(InspectableKillSwitch::class, $killSwitch);
    $counter = new \ArrayObject();
    $killSwitch->setObserver(static function () use ($counter): void {
      $counter->append(TRUE);
    });
    $request = $this->container->get('request_stack')->getCurrentRequest();
    $this->assertNotNull($request);
    $response = new Response();
    $this->assertNull($killSwitch->check($response, $request));
    $killSwitch->trigger();
    $this->assertCount(1, $counter);
    $this->assertSame('deny', $killSwitch->check($response, $request));
    $this->assertTrue($killSwitch->release());
    $this->assertNull($killSwitch->check($response, $request));
    $killSwitch->restore(TRUE);
    $this->assertTrue($killSwitch->isTriggered());
    $killSwitch->setObserver(NULL);
    $killSwitch->trigger();
    $this->assertCount(1, $counter);
  }

}
