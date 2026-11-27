<?php

declare(strict_types=1);

namespace Drupal\Tests\request_inspector\Unit;

use Drupal\request_inspector\Activation\ActivationManager;
use Drupal\request_inspector\StackMiddleware\InspectorMiddleware;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Tests which requests the middleware starts work for.
 */
#[CoversClass(InspectorMiddleware::class)]
#[Group('request_inspector')]
final class InspectorMiddlewareTest extends UnitTestCase {

  /**
   * Tests that an API client's header starts work, without a session.
   */
  public function testHeader(): void {
    $this->assertSame(['activation manager'], self::servicesAskedFor('/node/1', [], TRUE));
    $this->assertSame([], self::servicesAskedFor('/admin/reports/request-inspector/recent', [], TRUE));
  }

  /**
   * Handles a request and returns which services the middleware asked for.
   *
   * Each service closure records its name and throws, so nothing past that
   * point runs; the test only cares what was asked for.
   *
   * @param string $path
   *   The path, with any query string.
   * @param array<string, mixed> $session
   *   What the session holds; an empty session is never started.
   * @param bool $header
   *   Whether the request carries the inspector's header.
   *
   * @return list<string>
   *   The services asked for, in order.
   */
  private static function servicesAskedFor(string $path, array $session, bool $header = FALSE): array {
    $asked = [];
    $closure = static function (string $name) use (&$asked): \Closure {
      return static function () use ($name, &$asked) {
        $asked[] = $name;
        if ($name === 'cache collector') {
          return new class() {

            /**
             * Stands in for CacheCollector::prepareObservers().
             */
            public function prepareObservers(): void {}

          };
        }
        throw new \RuntimeException($name);
      };
    };
    $inner = new class() implements HttpKernelInterface {

      /**
       * {@inheritdoc}
       */
      public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = TRUE): Response {
        return new Response();
      }

    };
    $middleware = new InspectorMiddleware($inner, $closure('activation manager'), $closure('profiler'), $closure('cache collector'));
    $request = Request::create($path, 'GET', [], [], [], $header ? ['HTTP_X_REQUEST_INSPECTOR' => 'ri1.acme.token'] : []);
    $bag = new Session(new MockArraySessionStorage());
    foreach ($session as $key => $value) {
      $bag->set($key, $value);
    }
    $request->setSession($bag);
    try {
      $middleware->handle($request);
    }
    catch (\RuntimeException) {
      // Expected once a service is asked for that the test does not provide.
    }
    return $asked;
  }

  /**
   * Provides paths, whether the developer has it on, and what should happen.
   *
   * @return array<string, array{0: string, 1: array<string, mixed>, 2: list<string>}>
   *   Cases.
   */
  public static function paths(): array {
    $check = '/admin/reports/request-inspector/abcdefghijklmnop1234/check';
    $loggedIn = ['uid' => 2];
    $flagged = ['uid' => 2, ActivationManager::SESSION_KEY => ['uid' => 2]];
    return [
      'a page, anonymous' => ['/node/1', [], []],
      'a page, logged in, inspector off' => ['/node/1', $loggedIn, []],
      'a page, inspector on' => ['/node/1', $flagged, ['activation manager']],
      'own list' => ['/admin/reports/request-inspector', $flagged, []],
      'own live list' => ['/admin/reports/request-inspector/recent', $flagged, []],
      'own list, language prefix' => ['/fr/admin/reports/request-inspector/recent', $flagged, []],
      'a page whose path starts the same' => ['/admin/reports/request-inspectors', $flagged, ['activation manager']],
      'the anonymous check, logged in, with its token' => [$check . '?token=acme', $loggedIn, ['cache collector']],
      'the anonymous check, inspector on' => [$check . '?token=acme', $flagged, ['cache collector']],
      'the anonymous check, language prefix' => ['/fr' . $check . '?token=acme', $loggedIn, ['cache collector']],
      // Anonymous, or without a token: nothing is built before routing
      // refuses the request.
      'the check route, anonymous' => [$check . '?token=acme', [], []],
      'the check route, no token' => [$check, $loggedIn, []],
      'a page called check' => ['/node/1/check', $loggedIn, []],
    ];
  }

  /**
   * Tests which services a request makes the middleware ask for.
   *
   * @param string $path
   *   The path.
   * @param array<string, mixed> $session
   *   What the session holds; an empty session is never started, like an
   *   anonymous visitor's.
   * @param list<string> $expected
   *   The services expected to be asked for.
   */
  #[DataProvider('paths')]
  public function testServicesAskedFor(string $path, array $session, array $expected): void {
    $this->assertSame($expected, self::servicesAskedFor($path, $session));
  }

}
