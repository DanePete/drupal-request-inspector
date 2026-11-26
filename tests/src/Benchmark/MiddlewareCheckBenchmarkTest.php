<?php

declare(strict_types=1);

namespace Drupal\Tests\request_inspector\Benchmark;

use Drupal\request_inspector\StackMiddleware\InspectorMiddleware;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Measures what the inspector costs a request nobody is inspecting.
 *
 * Not part of the regular suites: run it on its own with
 * scripts/module-test.sh <path to this file> unit. It prints its numbers.
 */
#[Group('request_inspector_benchmark')]
final class MiddlewareCheckBenchmarkTest extends UnitTestCase {

  /**
   * Requests per measurement.
   */
  private const int ROUNDS = 300000;

  /**
   * Measures the middleware's check against calling the next kernel directly.
   */
  public function testCheapCheck(): void {
    $response = new Response();
    $inner = new class($response) implements HttpKernelInterface {

      public function __construct(private readonly Response $response) {}

      /**
       * {@inheritdoc}
       */
      public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = TRUE): Response {
        return $this->response;
      }

    };
    $never = static function (): never {
      throw new \LogicException('A request nobody inspects must not construct the inspector.');
    };
    $middleware = new InspectorMiddleware($inner, $never, $never, $never);

    $cases = [];
    // An anonymous visitor without a session cookie: a lazy, empty session.
    $anonymous = Request::create('/node/1');
    $anonymous->setSession(new Session(new MockArraySessionStorage()));
    $cases['anonymous, empty session'] = $anonymous;
    // A logged-in user with the usual session data, inspector off.
    $user = Request::create('/node/1');
    $session = new Session(new MockArraySessionStorage());
    $session->set('uid', 5);
    $session->set('acme_cart', ['northwind-1' => 2]);
    $user->setSession($session);
    $cases['logged in, inspector off'] = $user;

    $lines = [];
    foreach ($cases as $label => $request) {
      // Warm up, then measure both ways, best of five.
      $best = ['direct' => PHP_INT_MAX, 'middleware' => PHP_INT_MAX];
      for ($run = 0; $run < 5; $run++) {
        $start = hrtime(TRUE);
        for ($i = 0; $i < self::ROUNDS; $i++) {
          $inner->handle($request);
        }
        $best['direct'] = min($best['direct'], hrtime(TRUE) - $start);
        $start = hrtime(TRUE);
        for ($i = 0; $i < self::ROUNDS; $i++) {
          $middleware->handle($request);
        }
        $best['middleware'] = min($best['middleware'], hrtime(TRUE) - $start);
      }
      $overhead = ($best['middleware'] - $best['direct']) / self::ROUNDS;
      $lines[] = sprintf('%-28s %7.1f ns per request (middleware %.1f ns, direct %.1f ns)', $label, $overhead, $best['middleware'] / self::ROUNDS, $best['direct'] / self::ROUNDS);
      // A generous ceiling: a microsecond is a thousandth of a millisecond.
      $this->assertLessThan(1000, $overhead, $label);
    }
    fwrite(STDOUT, "\nInspector check, PHP " . PHP_VERSION . ":\n" . implode("\n", $lines) . "\n");
  }

}
