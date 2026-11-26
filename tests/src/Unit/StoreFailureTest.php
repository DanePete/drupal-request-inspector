<?php

declare(strict_types=1);

namespace Drupal\Tests\request_inspector\Unit;

use Drupal\Core\Database\DatabaseExceptionWrapper;
use Drupal\request_inspector\Profiler;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests what is logged when a capture cannot be stored.
 */
#[CoversClass(Profiler::class)]
#[Group('request_inspector')]
final class StoreFailureTest extends UnitTestCase {

  /**
   * The log entry names the error, never its message.
   *
   * Core builds a database error's message from the query and print_r() of
   * its arguments: here, the whole capture.
   */
  public function testLogsNoCapture(): void {
    $exception = new DatabaseExceptionWrapper('SQLSTATE[08S01]: Communication link failure: INSERT INTO key_value_expire ...; '
      . 'Array ( [:db_insert_placeholder_2] => a:9:{s:5:"query";s:30:"northwind-secret-value";} )');
    $profile = ['token' => 'acmeToken0123456789abcd', 'request' => ['uri' => '/acme']];
    [$message, $context] = Profiler::storeFailure($exception, 'acmeToken0123456789abcd', $profile);
    $logged = $message . ' ' . implode(' ', $context);
    $this->assertStringNotContainsString('northwind-secret-value', $logged);
    $this->assertStringNotContainsString('SQLSTATE', $logged);
    $this->assertSame(DatabaseExceptionWrapper::class, $context['@class']);
    $this->assertSame('acmeToken0123456789abcd', $context['@token']);
    $this->assertGreaterThan(0, $context['@size']);
  }

}
