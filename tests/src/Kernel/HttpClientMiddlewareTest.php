<?php

declare(strict_types=1);

namespace Drupal\Tests\request_inspector\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\request_inspector\Collector\HttpClientMiddleware;
use Drupal\Tests\request_inspector\Traits\RecordingTrait;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Exception\ServerException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests timing outbound HTTP calls, against a mocked handler only.
 */
#[CoversClass(HttpClientMiddleware::class)]
#[Group('request_inspector')]
#[RunTestsInSeparateProcesses]
final class HttpClientMiddlewareTest extends KernelTestBase {

  use RecordingTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['request_inspector', 'system'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['request_inspector']);
  }

  /**
   * Builds a client whose handler answers from a queue.
   *
   * @param list<mixed> $queue
   *   Responses and exceptions.
   */
  private function client(array $queue): Client {
    $stack = HandlerStack::create(new MockHandler($queue));
    $stack->push(($this->container->get(HttpClientMiddleware::class))(), 'request_inspector');
    return new Client(['handler' => $stack, 'timeout' => 30]);
  }

  /**
   * Tests successful, failed and erroring calls.
   */
  public function testCalls(): void {
    $middleware = $this->container->get(HttpClientMiddleware::class);
    $client = $this->client([
      new Response(200, ['Content-Length' => '5'], 'stock'),
      new Response(503, [], 'busy'),
      new ConnectException('Could not resolve host', new Request('GET', 'https://example.test/c')),
    ]);
    $recording = $this->startRecording(['slow_http_ms' => 0.0]);
    $middleware->start($recording);
    $client->request('GET', 'https://user:pass@example.test/stock?sku=acme-1&api_key=s3cret', ['timeout' => 5]);
    try {
      $client->request('POST', 'https://example.test/orders', ['body' => 'northwind']);
      $this->fail('A 503 throws.');
    }
    catch (ServerException) {
      // Expected.
    }
    try {
      $client->request('GET', 'https://example.test/c');
      $this->fail('A connection failure throws.');
    }
    catch (ConnectException) {
      // Expected.
    }
    $middleware->stop($recording);
    $export = $middleware->export($recording);

    $this->assertSame(3, $export['count']);
    [$ok, $busy, $down] = $export['calls'];
    $this->assertSame('https://[redacted]@example.test/stock?sku=acme-1&api_key=%5Bredacted%5D', $ok['url']);
    $this->assertSame(200, $ok['status']);
    $this->assertSame(5, $ok['response_size']);
    $this->assertSame(5.0, $ok['timeout']);
    $this->assertFalse($ok['long_timeout']);
    $this->assertNotNull($ok['ms']);
    // Every call is "slow" against a 0 ms threshold.
    $this->assertTrue($ok['slow']);
    $this->assertSame(self::class . '::testCalls', $ok['stack'][0]['call']);

    // Drupal adds its Guzzle middleware inside Guzzle's own http_errors
    // middleware, so a 5xx arrives here as a response, not an exception.
    $this->assertSame('POST', $busy['method']);
    $this->assertSame(503, $busy['status']);
    $this->assertSame(9, $busy['request_size']);
    $this->assertNull($busy['error']);
    // The client's default timeout of 30 seconds is too long to be safe.
    $this->assertTrue($busy['long_timeout']);

    $this->assertNull($down['status']);
    $this->assertStringContainsString('Could not resolve host', $down['error']);
    $this->assertSame(2, $export['failed_count']);
  }

  /**
   * Tests rejections that carry a response and rejections that do not.
   *
   * Guzzle 7 (Drupal 11) offers a response, or NULL, on every
   * RequestException. Guzzle 8 (Drupal 12) keeps one only on
   * ResponseException, a RequestException subclass, so a plain
   * RequestException there has no response to ask for.
   */
  public function testRejectionResponses(): void {
    $middleware = $this->container->get(HttpClientMiddleware::class);
    $client = $this->client([
      new RequestException('TLS feature unavailable', new Request('GET', 'https://example.test/tls')),
      RequestException::create(new Request('GET', 'https://example.test/moved'), new Response(302, ['Content-Length' => '7'])),
    ]);
    $recording = $this->startRecording();
    $middleware->start($recording);
    foreach (['https://example.test/tls', 'https://example.test/moved'] as $url) {
      try {
        $client->request('GET', $url, ['allow_redirects' => FALSE]);
        $this->fail("A rejected call to $url throws.");
      }
      catch (RequestException) {
        // Expected.
      }
    }
    $middleware->stop($recording);
    $export = $middleware->export($recording);

    $this->assertSame(2, $export['count']);
    [$tls, $moved] = $export['calls'];
    $this->assertNull($tls['status']);
    $this->assertStringContainsString('TLS feature unavailable', $tls['error']);
    $this->assertSame(302, $moved['status']);
    $this->assertSame(7, $moved['response_size']);
    $this->assertStringContainsString('302 Found', $moved['error']);
    $this->assertSame(2, $export['failed_count']);
  }

  /**
   * Tests that calls pass straight through when nothing is inspected.
   */
  public function testPassThrough(): void {
    $middleware = $this->container->get(HttpClientMiddleware::class);
    $client = $this->client([new Response(200, [], 'ok')]);
    $this->assertSame('ok', (string) $client->request('GET', 'https://example.test/')->getBody());
    $recording = $this->startRecording();
    $middleware->start($recording);
    $this->endRecording();
    $middleware->stop($recording);
    $this->assertSame(0, $middleware->export($recording)['count']);
  }

}
