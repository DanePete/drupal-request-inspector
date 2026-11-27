<?php

declare(strict_types=1);

namespace Drupal\request_inspector\Collector;

use Drupal\request_inspector\InspectionContext;
use Drupal\request_inspector\Profile\CallerResolver;
use Drupal\request_inspector\Profile\RequestDescriber;
use Drupal\request_inspector\Recording;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Times outbound HTTP calls made through Drupal's http_client service.
 *
 * Guzzle middleware has to be in the handler stack before a client is built,
 * so this one is registered like any other. When nothing is being inspected it
 * adds one property read to each outbound call, which is far below the cost of
 * the call itself. Clients created with "new Client()" instead of the
 * http_client service or factory are invisible to it.
 *
 * Drupal adds tagged middleware inside Guzzle's own (redirects, HTTP errors),
 * so this sees each request as it goes to the transport: every redirect hop
 * is its own call, and a 4xx or 5xx arrives as a response, not an exception.
 */
final class HttpClientMiddleware implements CollectorInterface {

  /**
   * Calls kept per request.
   */
  private const int MAX_CALLS = 200;

  public function __construct(
    private readonly InspectionContext $context,
    private readonly CallerResolver $callers,
  ) {}

  /**
   * Returns the Guzzle middleware.
   */
  public function __invoke(): \Closure {
    return function (callable $handler): \Closure {
      return function (RequestInterface $request, array $options) use ($handler): PromiseInterface {
        $recording = $this->context->recording;
        if ($recording === NULL || !isset($recording->data['http'])) {
          return $handler($request, $options);
        }
        $index = $this->begin($recording, $request, $options);
        $start = hrtime(TRUE);
        try {
          $promise = $handler($request, $options);
        }
        catch (\Throwable $e) {
          $this->end($recording, $index, $start, NULL, $e);
          throw $e;
        }
        return $promise->then(
          function (ResponseInterface $response) use ($recording, $index, $start): ResponseInterface {
            $this->end($recording, $index, $start, $response, NULL);
            return $response;
          },
          function (mixed $reason) use ($recording, $index, $start): PromiseInterface {
            $this->end($recording, $index, $start, self::responseOf($reason), $reason);
            return Create::rejectionFor($reason);
          },
        );
      };
    };
  }

  /**
   * {@inheritdoc}
   */
  public function start(Recording $recording): void {
    $recording->data['http'] = ['calls' => [], 'count' => 0, 'time' => 0.0, 'dropped' => 0];
  }

  /**
   * {@inheritdoc}
   */
  public function stop(Recording $recording): void {
    // Nothing to detach; the middleware checks the context on every call.
  }

  /**
   * Records the start of a call.
   *
   * @param \Drupal\request_inspector\Recording $recording
   *   The recording.
   * @param \Psr\Http\Message\RequestInterface $request
   *   The outbound request.
   * @param array<string, mixed> $options
   *   The Guzzle request options.
   *
   * @return int|null
   *   The index of the call in the recording, or NULL if the cap was reached.
   */
  private function begin(Recording $recording, RequestInterface $request, array $options): ?int {
    $http = &$recording->data['http'];
    $http['count']++;
    if (count($http['calls']) >= self::MAX_CALLS) {
      $http['dropped']++;
      return NULL;
    }
    $stack = [];
    if ($recording->limit('record_backtraces')) {
      $stack = CallerResolver::frames(
        debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 50),
        ['Drupal\request_inspector\\', 'GuzzleHttp\\', 'Drupal\Core\Http\\'],
        10,
      );
    }
    $http['calls'][] = [
      'method' => $request->getMethod(),
      'url' => RequestDescriber::redactUrl((string) $request->getUri()),
      'host' => $request->getUri()->getHost(),
      'status' => NULL,
      'ms' => NULL,
      'at' => $recording->sinceRequestStart(),
      'timeout' => isset($options['timeout']) && is_numeric($options['timeout']) ? (float) $options['timeout'] : NULL,
      'connect_timeout' => isset($options['connect_timeout']) && is_numeric($options['connect_timeout']) ? (float) $options['connect_timeout'] : NULL,
      'request_size' => $request->getBody()->getSize(),
      'response_size' => NULL,
      'error' => NULL,
      'stack' => $stack,
    ];
    return array_key_last($http['calls']);
  }

  /**
   * Returns the response a rejected call carries, if it carries one.
   *
   * Guzzle 7 (Drupal 11) offers getResponse() on every RequestException,
   * returning NULL when there was none. Guzzle 8 (Drupal 12) offers it only on
   * ResponseException, a RequestException subclass, so the exception is asked
   * whether it has the method rather than checked against a class.
   */
  private static function responseOf(mixed $reason): ?ResponseInterface {
    if (!$reason instanceof GuzzleException || !method_exists($reason, 'getResponse')) {
      return NULL;
    }
    $response = $reason->getResponse();
    return $response instanceof ResponseInterface ? $response : NULL;
  }

  /**
   * Records the end of a call.
   */
  private function end(Recording $recording, ?int $index, int|float $start, ?ResponseInterface $response, mixed $reason): void {
    $ms = (hrtime(TRUE) - $start) / 1e6;
    $http = &$recording->data['http'];
    $http['time'] += $ms;
    if ($index === NULL || !isset($http['calls'][$index])) {
      return;
    }
    $call = &$http['calls'][$index];
    $call['ms'] = round($ms, 3);
    if ($response !== NULL) {
      $call['status'] = $response->getStatusCode();
      $length = $response->getHeaderLine('Content-Length');
      $call['response_size'] = $length !== '' ? (int) $length : $response->getBody()->getSize();
    }
    if ($reason !== NULL) {
      // Transport errors end with " for <url>": the URL is redacted like the
      // call's own.
      $call['error'] = $reason instanceof \Throwable
        ? get_class($reason) . ': ' . RequestDescriber::truncate(RequestDescriber::redactUrlsIn($reason->getMessage()), 512)
        : RequestDescriber::truncate(RequestDescriber::redactUrlsIn(is_scalar($reason) ? (string) $reason : get_debug_type($reason)), 512);
    }
  }

  /**
   * {@inheritdoc}
   */
  public function export(Recording $recording): array {
    $http = $recording->data['http'] ?? NULL;
    if ($http === NULL) {
      return [];
    }
    $slow = (float) $recording->limit('slow_http_ms');
    $calls = [];
    foreach ($http['calls'] as $call) {
      $call['stack'] = $this->callers->relativizeFrames($call['stack']);
      $component = $this->callers->responsible($call['stack']);
      $call['component'] = $component['name'];
      $call['slow'] = $call['ms'] !== NULL && $call['ms'] >= $slow;
      // Without a timeout a slow remote holds a PHP worker for as long as it
      // likes; Drupal's own default is 30 seconds.
      $call['long_timeout'] = $call['timeout'] === NULL || $call['timeout'] <= 0 || $call['timeout'] > 10;
      $calls[] = $call;
    }
    return [
      'count' => $http['count'],
      'time' => round($http['time'], 3),
      'dropped' => $http['dropped'],
      'slow_threshold' => $slow,
      'slow_count' => count(array_filter($calls, static fn (array $call) => $call['slow'])),
      'failed_count' => count(array_filter($calls, static fn (array $call) => $call['error'] !== NULL || ($call['status'] ?? 0) >= 500)),
      'calls' => $calls,
    ];
  }

}
