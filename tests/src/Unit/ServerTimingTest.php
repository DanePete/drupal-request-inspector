<?php

declare(strict_types=1);

namespace Drupal\Tests\request_inspector\Unit;

use Drupal\request_inspector\Recording;
use Drupal\request_inspector\ServerTiming;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the Server-Timing header.
 */
#[CoversClass(ServerTiming::class)]
#[Group('request_inspector')]
final class ServerTimingTest extends UnitTestCase {

  /**
   * Tests formatting, quoting and escaping of one metric.
   */
  public function testMetric(): void {
    $this->assertSame('db;dur=12.3;desc="42 queries"', ServerTiming::metric('db', 12.345, '42 queries'));
    $this->assertSame('dpc;desc="say \"MISS\" \\\\ ok"', ServerTiming::metric('dpc', NULL, 'say "MISS" \ ok'));
    // Headers are ASCII; anything else is replaced.
    $this->assertSame('x;desc="caf?"', ServerTiming::metric('x', NULL, 'café'));
    $this->assertSame(200 + strlen('x;desc=""'), strlen(ServerTiming::metric('x', NULL, str_repeat('a', 500))));
  }

  /**
   * Tests the header built from a recording.
   */
  public function testForRecording(): void {
    $recording = new Recording('acmeToken1234567890abcd', 2, Recording::MODE_REQUEST, microtime(TRUE) - 0.05, []);
    $recording->request['started_ms'] = 3.25;
    $recording->data['database'] = ['count' => 4, 'time' => 1.5];
    $recording->data['http'] = ['count' => 0, 'time' => 0.0];
    $recording->data['events']['listeners'] = [
      ['event' => 'kernel.view', 'listener' => 'x', 'total' => 7000000],
      ['event' => 'kernel.request', 'listener' => 'y', 'total' => 1000000],
    ];
    $recording->data['cache']['dpc']['header'] = 'UNCACHEABLE (poor cacheability)';
    $recording->data['errors']['total'] = 2;
    $header = ServerTiming::forRecording($recording);
    $this->assertMatchesRegularExpression('/^total;dur=\d+\.\d;desc="PHP, to response", boot;dur=3\.3;desc="Before inspection", db;dur=1\.5;desc="4 queries", render;dur=7\.0;desc="Main content renderer", dpc;desc="Dynamic Page Cache: UNCACHEABLE \(poor cacheability\)", php;desc="2 PHP errors or deprecations", inspector;desc="acmeToken1234567890abcd"$/', $header);
    // No outbound calls: no http metric.
    $this->assertStringNotContainsString('http;', $header);
  }

}
