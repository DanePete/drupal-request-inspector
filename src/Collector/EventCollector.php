<?php

declare(strict_types=1);

namespace Drupal\request_inspector\Collector;

use Drupal\request_inspector\Profile\CallerResolver;
use Drupal\request_inspector\Recording;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Measures the listeners of the kernel events, one by one.
 *
 * Instead of replacing the event dispatcher (which every request would then
 * pay for), the listeners of the events to measure are swapped for timed
 * wrappers through the dispatcher's public API when an inspection starts, and
 * swapped back when it stops. Removing and re-adding every listener of an
 * event, in sorted order and at its own priority, keeps the order intact.
 *
 * Only the events named in the request_inspector.timed_events container
 * parameter are measured: by default the kernel events, inside which all of a
 * request's work happens. Sites can add their own events in services.yml.
 */
final class EventCollector implements CollectorInterface {

  /**
   * Timeline entries kept per request.
   */
  private const int MAX_TIMELINE = 400;

  /**
   * Listeners currently wrapped, by event name, in dispatch order.
   *
   * @var array<string, list<array{wrapper: \Drupal\request_inspector\Collector\TimedListener, priority: int}>>
   */
  private array $wrapped = [];

  /**
   * The recording being written to.
   */
  private ?Recording $recording = NULL;

  /**
   * Open listener calls.
   */
  private TimingStack $timing;

  /**
   * Constructs an EventCollector.
   *
   * @param \Symfony\Component\EventDispatcher\EventDispatcherInterface $eventDispatcher
   *   The event dispatcher.
   * @param \Drupal\request_inspector\Profile\CallerResolver $callers
   *   The caller resolver.
   * @param list<string> $eventNames
   *   The events whose listeners are measured.
   */
  public function __construct(
    #[Autowire(service: 'event_dispatcher')]
    private readonly EventDispatcherInterface $eventDispatcher,
    private readonly CallerResolver $callers,
    #[Autowire(param: 'request_inspector.timed_events')]
    private readonly array $eventNames,
  ) {
    $this->timing = new TimingStack();
  }

  /**
   * {@inheritdoc}
   */
  public function start(Recording $recording): void {
    $recording->data['events'] = ['listeners' => [], 'timeline' => [], 'dropped' => 0, 'skipped' => []];
    $this->recording = $recording;
    $this->timing->reset();
    foreach ($this->eventNames as $eventName) {
      if (!isset($this->wrapped[$eventName])) {
        $this->wrap($recording, $eventName);
      }
    }
  }

  /**
   * {@inheritdoc}
   */
  public function stop(Recording $recording): void {
    foreach ($this->wrapped as $eventName => $listeners) {
      foreach ($listeners as $listener) {
        $this->eventDispatcher->removeListener($eventName, $listener['wrapper']);
      }
      foreach ($listeners as $listener) {
        $this->eventDispatcher->addListener($eventName, $listener['wrapper']->listener(), $listener['priority']);
      }
    }
    $this->wrapped = [];
    $this->recording = NULL;
    $this->timing->reset();
  }

  /**
   * Swaps every listener of one event for a timed wrapper.
   */
  private function wrap(Recording $recording, string $eventName): void {
    $listeners = $this->eventDispatcher->getListeners($eventName);
    if (!$listeners) {
      return;
    }
    $priorities = [];
    $seen = [];
    foreach ($listeners as $index => $listener) {
      if (!is_callable($listener)) {
        // getListeners() resolves lazy listeners, so this does not happen;
        // never wrap what cannot be called.
        $recording->data['events']['skipped'][] = $eventName;
        return;
      }
      $identity = self::identity($listener);
      $priority = $this->eventDispatcher->getListenerPriority($eventName, $listener);
      // The same callable registered twice for one event, at two priorities,
      // cannot be told apart through the public API; leave such an event
      // alone rather than risk changing its order.
      if (isset($seen[$identity]) || $priority === NULL || $listener instanceof TimedListener) {
        $recording->data['events']['skipped'][] = $eventName;
        return;
      }
      $seen[$identity] = TRUE;
      $priorities[$index] = $priority;
    }
    /** @var list<callable> $listeners */
    foreach ($listeners as $listener) {
      $this->eventDispatcher->removeListener($eventName, $listener);
    }
    foreach ($listeners as $index => $listener) {
      $wrapper = new TimedListener($listener, $eventName, self::describe($listener), $this);
      $this->eventDispatcher->addListener($eventName, $wrapper, $priorities[$index]);
      $this->wrapped[$eventName][] = ['wrapper' => $wrapper, 'priority' => $priorities[$index]];
    }
  }

  /**
   * Starts measuring a listener call.
   */
  public function enter(): int {
    return $this->timing->enter();
  }

  /**
   * Records a listener call that finished.
   */
  public function leave(string $eventName, string $label, int $depth): void {
    $call = $this->timing->leave();
    $recording = $this->recording;
    if ($recording === NULL) {
      return;
    }
    $events = &$recording->data['events'];
    $key = $eventName . ' ' . $label;
    $events['listeners'][$key] ??= [
      'event' => $eventName,
      'listener' => $label,
      'calls' => 0,
      'total' => 0,
      'self' => 0,
      'max' => 0,
    ];
    $entry = &$events['listeners'][$key];
    $entry['calls']++;
    $entry['total'] += $call['total'];
    $entry['self'] += $call['self'];
    $entry['max'] = max($entry['max'], $call['total']);
    // Only calls that took measurable time go on the timeline; the rest are
    // still counted above.
    if ($call['total'] >= 100000) {
      if (count($events['timeline']) < self::MAX_TIMELINE) {
        $events['timeline'][] = [
          'event' => $eventName,
          'listener' => $label,
          'start' => round(($call['start'] - $recording->startedHr) / 1e6 + ($recording->startedAt - $recording->requestTime) * 1000, 3),
          'ms' => round($call['total'] / 1e6, 3),
          'depth' => $depth,
        ];
      }
      else {
        $events['dropped']++;
      }
    }
  }

  /**
   * Returns a key that identifies a listener.
   */
  private static function identity(mixed $listener): string {
    if (is_array($listener) && isset($listener[0], $listener[1])) {
      return (is_object($listener[0]) ? (string) spl_object_id($listener[0]) : (string) $listener[0]) . '::' . $listener[1];
    }
    if (is_object($listener)) {
      return (string) spl_object_id($listener);
    }
    return is_string($listener) ? $listener : gettype($listener);
  }

  /**
   * Returns a readable name for a listener.
   */
  public static function describe(mixed $listener): string {
    if (is_array($listener) && isset($listener[0], $listener[1]) && is_string($listener[1])) {
      return (is_object($listener[0]) ? get_class($listener[0]) : (string) $listener[0]) . '::' . $listener[1];
    }
    if ($listener instanceof \Closure) {
      $reflection = new \ReflectionFunction($listener);
      $scope = $reflection->getClosureScopeClass();
      return 'Closure in ' . ($scope ? $scope->getName() : basename((string) $reflection->getFileName()) . ':' . $reflection->getStartLine());
    }
    if (is_object($listener)) {
      return get_class($listener) . '::__invoke';
    }
    return is_string($listener) ? $listener : gettype($listener);
  }

  /**
   * {@inheritdoc}
   */
  public function export(Recording $recording): array {
    $events = $recording->data['events'] ?? NULL;
    if ($events === NULL) {
      return [];
    }
    $listeners = [];
    foreach ($events['listeners'] as $entry) {
      $class = strtok($entry['listener'], ':');
      $listeners[] = [
        'event' => $entry['event'],
        'listener' => $entry['listener'],
        'component' => $this->componentForClass((string) $class),
        'calls' => $entry['calls'],
        'total' => round($entry['total'] / 1e6, 3),
        'self' => round($entry['self'] / 1e6, 3),
        'max' => round($entry['max'] / 1e6, 3),
      ];
    }
    usort($listeners, static fn (array $a, array $b) => $b['self'] <=> $a['self']);
    $byEvent = [];
    foreach ($listeners as $listener) {
      $byEvent[$listener['event']] = round(($byEvent[$listener['event']] ?? 0) + $listener['self'], 3);
    }
    arsort($byEvent);
    return [
      'listeners' => $listeners,
      'by_event' => $byEvent,
      'timeline' => $events['timeline'],
      'dropped' => $events['dropped'],
      'skipped' => array_values(array_unique($events['skipped'])),
      'measured' => $this->eventNames,
    ];
  }

  /**
   * Returns the extension that defines a class, from its namespace.
   */
  private function componentForClass(string $class): string {
    // Drupal\{module}\..., or a module's tests in Drupal\Tests\{module}\...
    if (preg_match('/^Drupal\\\\(?:Tests\\\\)?([a-z0-9_]+)\\\\/', $class, $matches)) {
      return $matches[1];
    }
    if (str_starts_with($class, 'Drupal\\')) {
      return 'core';
    }
    // A class outside Drupal's namespace: name its Composer package if the
    // file is under vendor.
    if (class_exists($class, FALSE)) {
      $file = (new \ReflectionClass($class))->getFileName();
      if (is_string($file)) {
        $component = $this->callers->component($this->callers->relativize($file));
        return $component['name'] !== '' ? $component['name'] : $class;
      }
    }
    return $class;
  }

}
