<?php

declare(strict_types=1);

namespace Drupal\Tests\request_inspector\Kernel;

use Drupal\Component\EventDispatcher\Event;
use Drupal\KernelTests\KernelTestBase;
use Drupal\request_inspector\Collector\EventCollector;
use Drupal\request_inspector\Collector\TimedListener;
use Drupal\request_inspector\Profile\CallerResolver;
use Drupal\Tests\request_inspector\Traits\RecordingTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests timing event listeners without changing their order.
 */
#[CoversClass(EventCollector::class)]
#[CoversClass(TimedListener::class)]
#[Group('request_inspector')]
#[RunTestsInSeparateProcesses]
final class EventCollectorTest extends KernelTestBase {

  use RecordingTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['request_inspector', 'system'];

  /**
   * The order listeners ran in.
   *
   * @var list<string>
   */
  private array $calls = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['request_inspector']);
  }

  /**
   * Records a call.
   */
  public function first(): void {
    $this->calls[] = 'first';
  }

  /**
   * Records a call.
   */
  public function second(): void {
    $this->calls[] = 'second';
  }

  /**
   * Records a call, then dispatches a nested event.
   */
  public function nesting(): void {
    $this->calls[] = 'nesting';
    $this->container->get('event_dispatcher')->dispatch(new Event(), 'acme.inner');
  }

  /**
   * Records a call, then stops the event.
   */
  public function stopping(Event $event): void {
    $this->calls[] = 'stopping';
    $event->stopPropagation();
  }

  /**
   * Tests that order and propagation are kept, and calls are measured.
   */
  public function testTiming(): void {
    $dispatcher = $this->container->get('event_dispatcher');
    $dispatcher->addListener('acme.outer', [$this, 'first'], 10);
    $dispatcher->addListener('acme.outer', [$this, 'nesting'], 0);
    $dispatcher->addListener('acme.outer', [$this, 'second'], 0);
    $dispatcher->addListener('acme.outer', [$this, 'stopping'], -5);
    $dispatcher->addListener('acme.outer', fn () => $this->calls[] = 'never', -10);
    $dispatcher->addListener('acme.inner', fn () => $this->calls[] = 'inner', 0);
    $before = $dispatcher->getListeners('acme.outer');

    $collector = new EventCollector($dispatcher, $this->container->get(CallerResolver::class), [
      'acme.outer',
      'acme.inner',
      'acme.unused',
    ]);
    $recording = $this->startRecording();
    $collector->start($recording);
    $this->assertContainsOnlyInstancesOf(TimedListener::class, $dispatcher->getListeners('acme.outer'));
    $dispatcher->dispatch(new Event(), 'acme.outer');
    $collector->stop($recording);

    $this->assertSame(['first', 'nesting', 'inner', 'second', 'stopping'], $this->calls);
    $this->assertSame($before, $dispatcher->getListeners('acme.outer'), 'The original listeners are back, in order.');
    $this->assertSame(10, $dispatcher->getListenerPriority('acme.outer', [$this, 'first']));

    $export = $collector->export($recording);
    $listeners = [];
    foreach ($export['listeners'] as $listener) {
      $listeners[$listener['event'] . ' ' . $listener['listener']] = $listener;
    }
    $nesting = $listeners['acme.outer ' . self::class . '::nesting'];
    $this->assertSame(1, $nesting['calls']);
    $this->assertSame('request_inspector', $nesting['component']);
    $inner = array_values(array_filter($export['listeners'], static fn (array $listener) => $listener['event'] === 'acme.inner'))[0];
    $this->assertStringStartsWith('Closure in ' . self::class, $inner['listener']);
    // The nested listener's time counts in the outer one's total, not its own.
    $this->assertGreaterThanOrEqual($inner['total'], $nesting['total']);
    // Times are rounded to the millisecond, so the bound is rounded too:
    // 0.015 - 0.002 + 0.001 is 0.013999... in floating point, not 0.014.
    $this->assertLessThanOrEqual(round($nesting['total'] - $inner['total'] + 0.001, 6), $nesting['self']);
    // The listener after the one that stopped the event never ran.
    $this->assertCount(4, array_filter($export['listeners'], static fn (array $listener) => $listener['event'] === 'acme.outer'));
    $this->assertSame(['acme.outer', 'acme.inner', 'acme.unused'], $export['measured']);
  }

  /**
   * Tests that an event whose listeners cannot be told apart is left alone.
   */
  public function testAmbiguousEventLeftAlone(): void {
    $dispatcher = $this->container->get('event_dispatcher');
    $dispatcher->addListener('acme.twice', [$this, 'first'], 5);
    $dispatcher->addListener('acme.twice', [$this, 'first'], -5);
    $collector = new EventCollector($dispatcher, $this->container->get(CallerResolver::class), ['acme.twice']);
    $recording = $this->startRecording();
    $collector->start($recording);
    foreach ($dispatcher->getListeners('acme.twice') as $listener) {
      $this->assertNotInstanceOf(TimedListener::class, $listener);
    }
    $dispatcher->dispatch(new Event(), 'acme.twice');
    $collector->stop($recording);
    $this->assertSame(['first', 'first'], $this->calls);
    $this->assertSame(['acme.twice'], $collector->export($recording)['skipped']);
  }

}
