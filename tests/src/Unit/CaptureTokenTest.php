<?php

declare(strict_types=1);

namespace Drupal\Tests\request_inspector\Unit;

use Drupal\request_inspector\Profiler;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the random IDs captures are stored and fetched under.
 */
#[CoversClass(Profiler::class)]
#[Group('request_inspector')]
final class CaptureTokenTest extends UnitTestCase {

  /**
   * Tests that an ID never starts with "-", and stays long and random.
   *
   * Drush, like most command lines, reads an argument that starts with "-"
   * as an option, so "drush request-inspector:show dev -abc…" fails. URL-safe
   * base64 starts with "-" once in 64; 4,000 IDs make a miss of that
   * vanishingly unlikely (about 1 in 10^27).
   */
  public function testNeverStartsWithDash(): void {
    $generate = new \ReflectionMethod(Profiler::class, 'newToken');
    $tokens = [];
    for ($i = 0; $i < 4000; $i++) {
      $token = (string) $generate->invoke(NULL);
      $this->assertStringStartsNotWith('-', $token);
      // The route's pattern for a capture's ID.
      $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{16,64}$/', $token);
      $this->assertSame(24, strlen($token), '18 random bytes, without padding.');
      $tokens[$token] = TRUE;
    }
    $this->assertCount(4000, $tokens, 'No ID repeats.');
  }

}
