<?php

declare(strict_types=1);

namespace Drupal\Tests\request_inspector\Unit;

use Drupal\request_inspector\Collector\TimingStack;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests separating a call's own time from its children's.
 */
#[CoversClass(TimingStack::class)]
#[Group('request_inspector')]
final class TimingStackTest extends UnitTestCase {

  /**
   * Tests nested calls.
   */
  public function testNesting(): void {
    $stack = new TimingStack();
    $this->assertSame(0, $stack->enter());
    $this->assertSame(1, $stack->enter());
    $inner = $stack->leave();
    $outer = $stack->leave();
    $this->assertSame($inner['total'], $inner['self']);
    $this->assertGreaterThanOrEqual($inner['total'], $outer['total']);
    $this->assertEqualsWithDelta($outer['total'] - $inner['total'], $outer['self'], 0.0);
    $this->assertLessThanOrEqual($inner['start'], $outer['start']);
  }

  /**
   * Tests leaving more often than entering, and resetting.
   */
  public function testUnbalanced(): void {
    $stack = new TimingStack();
    $result = $stack->leave();
    $this->assertSame(0, $result['total']);
    $stack->enter();
    $stack->enter();
    $stack->reset();
    $this->assertSame(0, $stack->enter());
  }

}
