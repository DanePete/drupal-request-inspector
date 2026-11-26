<?php

declare(strict_types=1);

namespace Drupal\Tests\request_inspector\Benchmark;

use Drupal\Tests\BrowserTestBase;
use GuzzleHttp\Cookie\CookieJar;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Measures the inspector's check inside real requests.
 *
 * The test module times the inspector's middleware from either side (its
 * CheckTimer middlewares at priorities 46 and 44), in the web server's PHP,
 * with Drupal's own session handling: a lazily started session for an
 * anonymous visitor, a session read from the database for a logged-in user.
 * A second pair with nothing in between (48 and 47) measures the
 * measurement; the check's own cost is the difference.
 *
 * Not part of the regular suites: run it on its own with
 * scripts/module-test.sh <path to this file> functional. It writes a table to
 * request-inspector-check-<driver>.txt in the browser output directory.
 */
#[Group('request_inspector_benchmark')]
#[RunTestsInSeparateProcesses]
final class RequestCheckBenchmarkTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['request_inspector', 'request_inspector_test'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * Requests per case.
   */
  private const int ROUNDS = 200;

  /**
   * Requests a page and returns the reported nanoseconds, check and hop.
   *
   * @param string $path
   *   The path.
   * @param array<string, string> $query
   *   Query parameters.
   * @param \GuzzleHttp\Cookie\CookieJar|null $jar
   *   The session's cookies, or NULL for an anonymous visitor.
   *
   * @return array{0: int, 1: int}
   *   Nanoseconds across the inspector's middleware, and across nothing.
   */
  private function checkNs(string $path, array $query, ?CookieJar $jar): array {
    $options = ['http_errors' => FALSE];
    if ($jar !== NULL) {
      $options['cookies'] = $jar;
    }
    $response = $this->getHttpClient()->request('GET', $this->buildUrl($path, ['absolute' => TRUE, 'query' => $query]), $options);
    $this->assertSame(200, $response->getStatusCode());
    $check = $response->getHeaderLine('X-Test-Check-Ns');
    $hop = $response->getHeaderLine('X-Test-Hop-Ns');
    $this->assertNotSame('', $check, 'The page reached the inspector.');
    $this->assertNotSame('', $hop);
    return [(int) $check, (int) $hop];
  }

  /**
   * Returns the 10th, 50th and 90th percentiles.
   *
   * @param list<int> $values
   *   Nanoseconds.
   *
   * @return array{0: int, 1: int, 2: int}
   *   The percentiles.
   */
  private static function percentiles(array $values): array {
    sort($values);
    $at = static fn (float $p) => $values[(int) floor($p * (count($values) - 1))];
    return [$at(0.1), $at(0.5), $at(0.9)];
  }

  /**
   * Measures the check for an anonymous visitor and a logged-in user.
   */
  public function testCheckInRealRequests(): void {
    $developer = $this->drupalCreateUser(['use request inspector']);
    $this->drupalLogin($developer);
    $loggedIn = $this->getSessionCookies();
    $this->getSession()->reset();
    $this->loggedInUser = FALSE;

    $cases = [
      // A unique query string each time, so Page Cache does not answer first.
      'anonymous visitor, no session' => [NULL, TRUE],
      'logged in, inspector off' => [$loggedIn, FALSE],
    ];
    $results = array_fill_keys(array_keys($cases), ['check' => [], 'hop' => [], 'difference' => []]);
    for ($i = -10; $i < self::ROUNDS; $i++) {
      foreach ($cases as $label => [$jar, $unique]) {
        [$check, $hop] = $this->checkNs('/request-inspector-test/cacheable', $unique ? ['acme' => (string) $i] : [], $jar);
        if ($i >= 0) {
          $results[$label]['check'][] = $check;
          $results[$label]['hop'][] = $hop;
          $results[$label]['difference'][] = $check - $hop;
        }
      }
    }
    $lines = [];
    foreach ($results as $label => $series) {
      foreach ($series as $what => $values) {
        [$p10, $p50, $p90] = self::percentiles($values);
        $lines[] = sprintf('%-30s %-10s median %6.2f µs  p10 %6.2f µs  p90 %6.2f µs', $label, $what, $p50 / 1000, $p10 / 1000, $p90 / 1000);
      }
    }
    $database = $this->container->get('database')->driver();
    $report = 'Inspector check inside real requests (check plus one middleware call), ' . self::ROUNDS . ' requests per case, PHP ' . PHP_VERSION . ", $database:\n" . implode("\n", $lines) . "\n";
    file_put_contents($this->htmlOutputDirectory . '/request-inspector-check-' . $database . '.txt', $report);
    $this->addToAssertionCount(1);
  }

}
