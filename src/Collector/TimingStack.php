<?php

declare(strict_types=1);

namespace Drupal\request_inspector\Collector;

/**
 * Measures nested calls, separating a call's own time from its children's.
 *
 * Event listeners and hooks nest: the listener that renders the main content
 * runs most of the page's hooks. Total time alone would blame the outermost
 * call for everything, so each call's "self" time leaves out the time spent in
 * calls measured inside it.
 */
final class TimingStack {

  /**
   * Open calls, innermost last.
   *
   * @var list<array{start: int|float, children: int|float}>
   */
  private array $open = [];

  /**
   * Starts measuring a call.
   *
   * @return int
   *   The nesting depth of the call, starting at 0.
   */
  public function enter(): int {
    $this->open[] = ['start' => hrtime(TRUE), 'children' => 0];
    return count($this->open) - 1;
  }

  /**
   * Stops measuring the innermost open call.
   *
   * @return array{total: int|float, self: int|float, start: int|float}
   *   Nanoseconds spent in the call, in the call minus measured children, and
   *   when the call started.
   */
  public function leave(): array {
    $end = hrtime(TRUE);
    $call = array_pop($this->open);
    if ($call === NULL) {
      return ['total' => 0, 'self' => 0, 'start' => $end];
    }
    $total = $end - $call['start'];
    $last = array_key_last($this->open);
    if ($last !== NULL) {
      $this->open[$last]['children'] += $total;
    }
    return ['total' => $total, 'self' => max(0, $total - $call['children']), 'start' => $call['start']];
  }

  /**
   * Forgets all open calls.
   */
  public function reset(): void {
    $this->open = [];
  }

}
