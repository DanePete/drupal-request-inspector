<?php

declare(strict_types=1);

namespace Drupal\Tests\request_inspector\Benchmark;

use Drupal\request_inspector\Profile\ProfileStorage;
use Drupal\Tests\BrowserTestBase;
use GuzzleHttp\Cookie\CookieJar;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Measures the inspector's overhead over HTTP: absent, off, and on.
 *
 * Not part of the regular suites: run it on its own with
 * scripts/module-test.sh <path to this file> functional, with SIMPLETEST_DB
 * set to the database to measure on. It writes a table to
 * request-inspector-overhead.txt in the browser output directory.
 *
 * Inspected and uninspected requests alternate, so drift on a busy machine
 * affects both alike. An inspected request stores its capture after its
 * response has been sent; the next request starts only once that is done, so
 * the storage cost is measured on the request that caused it ("stored after")
 * and never lands on the next one.
 */
#[Group('request_inspector_benchmark')]
#[RunTestsInSeparateProcesses]
final class OverheadBenchmarkTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['request_inspector', 'request_inspector_test', 'dynamic_page_cache', 'page_cache'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * Measured requests per case.
   */
  private const int ROUNDS = 60;

  /**
   * Requests a page with a cookie jar, and returns what was measured.
   *
   * @param string $path
   *   The path.
   * @param array<string, string> $query
   *   Query parameters.
   * @param \GuzzleHttp\Cookie\CookieJar $jar
   *   The session's cookies.
   * @param int|null $uid
   *   For an inspected request, the developer, to wait for the capture.
   *
   * @return array{ms: float, stored: float|null, memory: int, server: float|null, token: string, dpc: string}
   *   Wall time to the response and to the stored capture, peak memory,
   *   Server-Timing total, token and the Dynamic Page Cache header.
   */
  private function measure(string $path, array $query, CookieJar $jar, ?int $uid = NULL): array {
    $url = $this->buildUrl($path, ['absolute' => TRUE] + ($query ? ['query' => $query] : []));
    $start = hrtime(TRUE);
    $response = $this->getHttpClient()->request('GET', $url, ['cookies' => $jar, 'http_errors' => FALSE]);
    $ms = (hrtime(TRUE) - $start) / 1e6;
    $this->assertSame(200, $response->getStatusCode());
    $token = $response->getHeaderLine('X-Request-Inspector-Token');
    $stored = NULL;
    if ($uid !== NULL) {
      $this->assertNotSame('', $token);
      $storage = $this->container->get(ProfileStorage::class);
      while ($storage->loadOwn($token, $uid) === NULL) {
        usleep(2000);
        $this->assertLessThan(30000, (hrtime(TRUE) - $start) / 1e6, 'The capture was stored.');
      }
      $stored = (hrtime(TRUE) - $start) / 1e6;
    }
    $server = NULL;
    if (preg_match('/total;dur=([\d.]+)/', $response->getHeaderLine('Server-Timing'), $matches)) {
      $server = (float) $matches[1];
    }
    return [
      'ms' => $ms,
      'stored' => $stored,
      'memory' => (int) $response->getHeaderLine('X-Test-Peak-Memory'),
      'server' => $server,
      'token' => $token,
      'dpc' => $response->getHeaderLine('X-Drupal-Dynamic-Cache'),
    ];
  }

  /**
   * Returns the median and 90th percentile of some numbers.
   *
   * @param list<float|int> $values
   *   The numbers.
   *
   * @return array{0: float, 1: float}
   *   The median and the 90th percentile.
   */
  private static function stats(array $values): array {
    sort($values);
    $count = count($values);
    return [(float) $values[intdiv($count, 2)], (float) $values[(int) floor(0.9 * ($count - 1))]];
  }

  /**
   * Returns one measurement of every request that has it.
   *
   * @param list<array<string, mixed>> $results
   *   Results from ::measure().
   * @param string $key
   *   The measurement.
   *
   * @return list<float>
   *   The values that are not NULL.
   */
  private static function measured(array $results, string $key): array {
    $values = [];
    foreach ($results as $result) {
      if (is_float($result[$key] ?? NULL)) {
        $values[] = $result[$key];
      }
    }
    return $values ?: [0.0];
  }

  /**
   * Logs a user in and returns the session's cookies, leaving it logged in.
   *
   * @param bool $inspect
   *   Whether to turn the inspector on for the user.
   *
   * @return array{0: \GuzzleHttp\Cookie\CookieJar, 1: int}
   *   The cookies and the user's ID.
   */
  private function session(bool $inspect): array {
    $account = $this->drupalCreateUser(['use request inspector']);
    $this->drupalLogin($account);
    if ($inspect) {
      $this->drupalGet('/admin/reports/request-inspector');
      $this->submitForm([], 'Turn on for 60 minutes');
    }
    $jar = $this->getSessionCookies();
    // Forget the browser's cookies without logging out, so the session stays.
    $this->getSession()->reset();
    $this->loggedInUser = FALSE;
    return [$jar, (int) $account->id()];
  }

  /**
   * Measures pages with the inspector absent, off and on.
   */
  public function testOverhead(): void {
    $this->config('request_inspector.settings')->set('profiles_per_user', 500)->save();
    [$on, $onUid] = $this->session(TRUE);
    [$off, $offUid] = $this->session(FALSE);
    $storage = $this->container->get(ProfileStorage::class);
    $rows = [];
    $cases = [
      'Dynamic Page Cache hit' => ['/request-inspector-test/cacheable', []],
      'Uncacheable, 70 queries, 2 calls' => ['/request-inspector-test/noisy', []],
      'Uncacheable, 1,000 queries' => ['/request-inspector-test/heavy', ['n' => '1000']],
    ];
    foreach ($cases as $label => [$path, $query]) {
      for ($i = 0; $i < 5; $i++) {
        $this->measure($path, $query, $off);
        $this->measure($path, $query, $on, $onUid);
      }
      $results = ['off' => [], 'on' => []];
      for ($i = 0; $i < self::ROUNDS; $i++) {
        $results['off'][] = $this->measure($path, $query, $off);
        $results['on'][] = $this->measure($path, $query, $on, $onUid);
      }
      foreach (['off', 'on'] as $mode) {
        [$median, $p90] = self::stats(array_column($results[$mode], 'ms'));
        [$memory] = self::stats(array_column($results[$mode], 'memory'));
        $hits = count(array_filter(array_column($results[$mode], 'dpc'), static fn (string $header) => $header === 'HIT'));
        $line = sprintf('%-34s %-3s response median %7.1f ms  p90 %7.1f ms  peak memory %5.2f MiB  DPC HIT %2d of %d', $label, $mode, $median, $p90, $memory / 1048576, $hits, self::ROUNDS);
        if ($mode === 'on') {
          [$stored] = self::stats(self::measured($results[$mode], 'stored'));
          [$server] = self::stats(self::measured($results[$mode], 'server'));
          $profile = $storage->loadOwn($results[$mode][self::ROUNDS - 1]['token'], $onUid);
          $line .= sprintf('  stored after %7.1f ms  Server-Timing %6.1f ms  capture %6.1f KiB', $stored, $server, $profile === NULL ? 0 : strlen(serialize($profile)) / 1024);
        }
        $rows[] = $line;
      }
    }

    // Absent against off, on a core page: off, absent, then off again, so a
    // drift in the machine's load shows up as a difference between the two
    // "off" runs.
    $core = '/user/' . $offUid;
    $runs = ['off (before)' => [], 'absent' => [], 'off (after)' => []];
    $phases = [
      'off (before)' => NULL,
      'absent' => static fn ($installer) => $installer->uninstall(['request_inspector_test', 'request_inspector']),
      'off (after)' => static fn ($installer) => $installer->install(['request_inspector']),
    ];
    foreach ($phases as $mode => $change) {
      if ($change !== NULL) {
        $change($this->container->get('module_installer'));
      }
      // Warm the caches the module change cleared.
      for ($i = 0; $i < 3; $i++) {
        $this->measure($core, [], $off);
      }
      for ($i = 0; $i < self::ROUNDS; $i++) {
        $runs[$mode][] = $this->measure($core, [], $off);
      }
    }
    foreach ($runs as $mode => $results) {
      [$median, $p90] = self::stats(array_column($results, 'ms'));
      // Every Dynamic Page Cache verdict seen, so a difference between the
      // phases that is not the module's cost shows up.
      $verdicts = array_count_values(array_map(static fn (string $header) => $header === '' ? '(none)' : $header, array_column($results, 'dpc')));
      $seen = implode(', ', array_map(static fn (string $header, int $count) => "$header × $count", array_keys($verdicts), $verdicts));
      $rows[] = sprintf('%-34s %-12s response median %7.1f ms  p90 %7.1f ms  Dynamic Page Cache: %s', 'Core user page', $mode, $median, $p90, $seen);
    }
    $database = $this->container->get('database')->driver();
    $report = 'Request inspector overhead, ' . self::ROUNDS . " requests per case, PHP " . PHP_VERSION . ", $database:\n" . implode("\n", $rows) . "\n";
    file_put_contents($this->htmlOutputDirectory . '/request-inspector-overhead-' . $database . '.txt', $report);
    $this->addToAssertionCount(1);
  }

}
