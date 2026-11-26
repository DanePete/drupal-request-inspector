<?php

declare(strict_types=1);

namespace Drupal\Tests\request_inspector\Benchmark;

use Drupal\KernelTests\KernelTestBase;
use Drupal\request_inspector\Collector\DatabaseCollector;
use Drupal\request_inspector\Profiler;
use Drupal\Tests\request_inspector\Traits\RecordingTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Measures what recording a query costs an inspected request.
 *
 * Not part of the regular suites: run it on its own with
 * scripts/module-test.sh <path to this file> kernel, with SIMPLETEST_DB set
 * to the database to measure on. It writes a table to
 * sites/simpletest/browser_output/request-inspector-query-cost-<driver>.txt.
 *
 * The queries run 40 calls deep, about as deep as a query made while a page
 * renders, so stack recording does a realistic amount of work.
 */
#[Group('request_inspector_benchmark')]
#[RunTestsInSeparateProcesses]
final class QueryCostBenchmarkTest extends KernelTestBase {

  use RecordingTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['request_inspector', 'system', 'user'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // The default limits, as on a site.
    $this->installConfig(['request_inspector']);
  }

  /**
   * Queries per batch.
   */
  private const int QUERIES = 200;

  /**
   * Batches per case.
   *
   * Each case keeps its fastest batch: on a busy machine the fastest is the
   * one least disturbed, so it is the closest estimate of the work itself.
   */
  private const int ROUNDS = 60;

  /**
   * Runs the queries at a given call depth.
   *
   * @return float
   *   Nanoseconds taken.
   */
  private function runQueries(int $depth): float {
    if ($depth > 0) {
      return $this->runQueries($depth - 1);
    }
    $database = $this->container->get('database');
    $start = hrtime(TRUE);
    for ($i = 0; $i < self::QUERIES; $i++) {
      $database->query('SELECT :id AS [id]', [':id' => $i])?->fetchField();
    }
    return (float) (hrtime(TRUE) - $start);
  }

  /**
   * Measures queries uninspected and inspected with each recording option.
   */
  public function testQueryCost(): void {
    $collector = $this->container->get(DatabaseCollector::class);
    $cases = [
      'not inspected' => NULL,
      // Core's statement events on, the inspector recording nothing: what
      // core itself spends per query once events are on (a full backtrace
      // for the caller, two event objects and two dispatches).
      'core statement events only' => 'events',
      'inspected, values and stacks' => [],
      'inspected, no stacks' => ['record_backtraces' => FALSE],
      'inspected, no values, no stacks' => ['record_backtraces' => FALSE, 'record_query_arguments' => FALSE],
      // Every collector started, as on an inspected request, not only the
      // database collector.
      'inspected, every collector' => 'profiler',
    ];
    $profiler = $this->container->get(Profiler::class);
    $best = array_fill_keys(array_keys($cases), PHP_FLOAT_MAX);
    $memory = array_fill_keys(array_keys($cases), 0);
    // Round robin, so a busy machine affects every case alike.
    for ($round = 0; $round < self::ROUNDS; $round++) {
      foreach ($cases as $label => $limits) {
        $recording = NULL;
        if ($limits === 'profiler') {
          $recording = $profiler->startProbe(Request::create('/'), 1);
          $this->assertNotNull($recording);
        }
        elseif ($limits !== NULL) {
          $recording = $this->startRecording(is_array($limits) ? $limits + ['max_queries' => self::QUERIES] : []);
          $collector->start($recording);
          if ($limits === 'events') {
            $this->endRecording();
          }
        }
        $before = memory_get_usage();
        $best[$label] = min($best[$label], $this->runQueries(40));
        if ($recording !== NULL && $limits === 'profiler') {
          $memory[$label] = memory_get_usage() - $before;
          $profiler->abortProbe($recording);
          // Starting the collectors may run a query of its own.
          $this->assertGreaterThanOrEqual(self::QUERIES, $recording->data['database']['count']);
        }
        elseif ($recording !== NULL) {
          $memory[$label] = memory_get_usage() - $before;
          $collector->stop($recording);
          $this->assertSame($limits === 'events' ? 0 : self::QUERIES, $recording->data['database']['count']);
          $this->endRecording();
        }
      }
    }
    $base = $best['not inspected'] / self::QUERIES;
    $lines = [sprintf('%-32s %6.1f µs per query', 'not inspected', $base / 1000)];
    foreach (array_slice($best, 1, NULL, TRUE) as $label => $ns) {
      $lines[] = sprintf('%-32s %6.1f µs per query (%+.1f µs), %5.2f KiB held per query', $label, $ns / self::QUERIES / 1000, ($ns / self::QUERIES - $base) / 1000, $memory[$label] / self::QUERIES / 1024);
    }
    $driver = $this->container->get('database')->driver();
    $report = 'Query recording, best of ' . self::ROUNDS . ' batches of ' . self::QUERIES . ' queries, PHP ' . PHP_VERSION . ", $driver:\n" . implode("\n", $lines) . "\n";
    // Tests in separate processes do not print, so the table goes to a file
    // beside the browser tests' output.
    $directory = $this->root . '/sites/simpletest/browser_output';
    if (is_dir($directory) || mkdir($directory, 0775, TRUE)) {
      file_put_contents($directory . '/request-inspector-query-cost-' . $driver . '.txt', $report);
    }
    $this->addToAssertionCount(1);
  }

}
