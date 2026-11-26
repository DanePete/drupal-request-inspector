<?php

declare(strict_types=1);

namespace Drupal\request_inspector_test;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Utils;
use Psr\Http\Message\RequestInterface;

/**
 * Answers calls to example.test without a network: /fail fails.
 *
 * Calls to any other host go to Guzzle's real handler. The test runner's own
 * HTTP client is built from the same container, and it must still reach the
 * site under test.
 */
final class FakeHttpHandler {

  /**
   * The real handler, for every other host.
   *
   * @var callable|null
   */
  private $real = NULL;

  /**
   * Handles a request.
   *
   * @param \Psr\Http\Message\RequestInterface $request
   *   The request.
   * @param array<string, mixed> $options
   *   The request options.
   */
  public function __invoke(RequestInterface $request, array $options): PromiseInterface {
    if ($request->getUri()->getHost() !== 'example.test') {
      $this->real ??= Utils::chooseHandler();
      return ($this->real)($request, $options);
    }
    if ($request->getUri()->getPath() === '/fail') {
      // Worded like Guzzle's own transport errors, which end with the URL.
      return Create::rejectionFor(new ConnectException('Could not resolve host: example.test for ' . $request->getUri(), $request));
    }
    return Create::promiseFor(new Response(200, ['Content-Length' => '17'], '{"stock": "many"}'));
  }

}
