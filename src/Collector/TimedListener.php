<?php

declare(strict_types=1);

namespace Drupal\request_inspector\Collector;

use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Wraps an event listener to measure how long it takes.
 *
 * Listeners always receive the event, its name and the dispatcher, so the
 * wrapper passes exactly those on and changes nothing else.
 */
final class TimedListener {

  /**
   * The listener being measured.
   *
   * @var callable
   */
  private $listener;

  public function __construct(
    callable $listener,
    public readonly string $eventName,
    public readonly string $label,
    private readonly EventCollector $collector,
  ) {
    $this->listener = $listener;
  }

  /**
   * Returns the wrapped listener.
   */
  public function listener(): callable {
    return $this->listener;
  }

  /**
   * Calls the listener and records how long it took.
   */
  public function __invoke(object $event, string $eventName, EventDispatcherInterface $dispatcher): void {
    $depth = $this->collector->enter();
    try {
      ($this->listener)($event, $eventName, $dispatcher);
    }
    finally {
      $this->collector->leave($this->eventName, $this->label, $depth);
    }
  }

}
