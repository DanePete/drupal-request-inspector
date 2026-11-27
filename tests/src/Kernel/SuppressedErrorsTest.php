<?php

declare(strict_types=1);

namespace Drupal\Tests\request_inspector\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\request_inspector\Collector\ErrorCollector;
use Drupal\request_inspector\Profile\ProfileBuilder;
use Drupal\Tests\request_inspector\Traits\RecordingTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that errors silenced with @ are listed but not raised.
 *
 * Code that writes @stat() or @unlink() expects the warning and handles the
 * outcome; core's asset controller does it on every aggregate it builds. Such
 * warnings belong in the PHP errors section, marked as suppressed, and not in
 * "Worth a look".
 */
#[CoversClass(ErrorCollector::class)]
#[CoversClass(ProfileBuilder::class)]
#[Group('request_inspector')]
#[RunTestsInSeparateProcesses]
final class SuppressedErrorsTest extends KernelTestBase {

  use RecordingTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['request_inspector', 'system'];

  /**
   * The error reporting level the test started with.
   */
  private int $errorReporting;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['request_inspector']);
    // Kernel tests start with a narrower level (fatal errors and compile
    // warnings only); a site reports every level, as
    // DrupalKernel::bootEnvironment() sets it, and that is what is tested.
    $this->errorReporting = error_reporting(E_ALL);
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    error_reporting($this->errorReporting);
    parent::tearDown();
  }

  /**
   * Raises the same warning from the same line, whoever calls it.
   */
  private static function acmeWarning(): void {
    trigger_error('Acme feed file missing', E_USER_WARNING);
  }

  /**
   * Returns the highlights of a profile with only these errors in it.
   *
   * @param array<string, mixed> $errors
   *   The errors section.
   *
   * @return list<string>
   *   The highlight codes, each with its count.
   */
  private static function highlights(array $errors): array {
    $highlights = ProfileBuilder::highlights([
      'sections' => ['errors' => $errors],
      'timing' => ['total' => 12.0],
      'memory' => ['peak' => 1, 'limit' => '-1'],
    ]);
    return array_map(static fn (array $highlight) => $highlight['code'] . ':' . ($highlight['args']['@count'] ?? ''), $highlights);
  }

  /**
   * Tests counting, merging and highlighting suppressed errors.
   */
  public function testSuppressed(): void {
    // Swallow what the collector passes on, so PHPUnit does not see it.
    set_error_handler(static fn (): bool => TRUE);
    $collector = $this->container->get(ErrorCollector::class);
    $recording = $this->startRecording();
    $collector->start($recording);

    @self::acmeWarning();
    @self::acmeWarning();
    @trigger_error('Northwind cache entry absent', E_USER_NOTICE);
    $collector->stop($recording);
    restore_error_handler();

    $export = $collector->export($recording);
    // Everything that happened is counted, and how much of it was silenced.
    $this->assertSame(['deprecation' => 0, 'warning' => 2, 'notice' => 1, 'error' => 0], $export['counts']);
    $this->assertSame(['deprecation' => 0, 'warning' => 2, 'notice' => 1, 'error' => 0], $export['suppressed']);
    // Listed, marked as suppressed.
    $this->assertCount(2, $export['entries']);
    foreach ($export['entries'] as $entry) {
      $this->assertTrue($entry['suppressed']);
    }
    // Nothing for "Worth a look".
    $this->assertSame([], self::highlights($export));

    // The same warning, not silenced, is raised; the silenced occurrences of
    // it stay a separate entry, so they do not make it look silenced too.
    set_error_handler(static fn (): bool => TRUE);
    $recording = $this->startRecording();
    $collector->start($recording);
    @self::acmeWarning();
    self::acmeWarning();
    self::acmeWarning();
    $collector->stop($recording);
    restore_error_handler();

    $export = $collector->export($recording);
    $this->assertSame(3, $export['counts']['warning']);
    $this->assertSame(1, $export['suppressed']['warning']);
    $this->assertCount(2, $export['entries']);
    $byState = array_column($export['entries'], 'count', 'suppressed');
    ksort($byState);
    // Keyed by "suppressed": FALSE is 0, TRUE is 1.
    $this->assertSame([0 => 2, 1 => 1], $byState);
    $this->assertSame(['php.errors:2'], self::highlights($export));
  }

  /**
   * Tests that a capture stored before this distinction still works.
   *
   * Captures live for up to a week, so one recorded by the previous code may
   * be read after an update: without "suppressed", every error counts.
   */
  public function testCaptureWithoutSuppressedCounts(): void {
    $errors = ['counts' => ['deprecation' => 0, 'warning' => 1, 'notice' => 0, 'error' => 0]];
    $this->assertSame(['php.errors:1'], self::highlights($errors));
  }

}
