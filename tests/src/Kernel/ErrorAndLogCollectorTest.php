<?php

declare(strict_types=1);

namespace Drupal\Tests\request_inspector\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\request_inspector\Collector\ErrorCollector;
use Drupal\request_inspector\Collector\LogCollector;
use Drupal\Tests\request_inspector\Traits\RecordingTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Tests recording PHP errors, deprecations, exceptions and log entries.
 */
#[CoversClass(ErrorCollector::class)]
#[CoversClass(LogCollector::class)]
#[Group('request_inspector')]
#[RunTestsInSeparateProcesses]
final class ErrorAndLogCollectorTest extends KernelTestBase {

  use RecordingTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['request_inspector', 'system'];

  /**
   * Errors passed to the handler that was active before the collector's.
   *
   * @var list<string>
   */
  private array $passedOn = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['request_inspector']);
  }

  /**
   * Stands in for a deprecated API.
   */
  private static function deprecatedApi(): void {
    @trigger_error('deprecatedApi() is deprecated in drupal:11.3.0 and is removed from drupal:12.0.0. Use acmeApi() instead. See https://www.drupal.org/node/1', E_USER_DEPRECATED);
  }

  /**
   * Tests errors, deprecations, exceptions and passing errors on.
   */
  public function testErrors(): void {
    $handler = function (int $level, string $message): bool {
      $this->passedOn[] = $message;
      return TRUE;
    };
    set_error_handler($handler);
    $collector = $this->container->get(ErrorCollector::class);
    $recording = $this->startRecording();
    $collector->start($recording);

    self::deprecatedApi();
    self::deprecatedApi();
    $line = __LINE__ + 1;
    @trigger_error('Northwind warehouse code missing', E_USER_WARNING);
    @trigger_error('The acme_legacy plugin is deprecated in acme:2.1.0 and is removed from acme:3.0.0. Use acme_modern instead. See https://www.drupal.org/project/acme/issues/1', E_USER_DEPRECATED);
    $collector->recordException($recording, new NotFoundHttpException('No acme order 7'), 'main');
    $collector->stop($recording);

    // Ours is gone, and the handler that was there before is back on top.
    $current = set_error_handler(static fn () => FALSE);
    restore_error_handler();
    $this->assertSame($handler, $current);
    restore_error_handler();

    // Every error reached the previous handler too.
    $this->assertCount(4, $this->passedOn);

    $export = $collector->export($recording);
    $this->assertSame(4, $export['total']);
    $this->assertSame(3, $export['distinct']);
    $this->assertSame(['deprecation' => 3, 'warning' => 1, 'notice' => 0, 'error' => 0], $export['counts']);
    $this->assertSame(1, $export['drupal_12']);

    $deprecations = array_values(array_filter($export['entries'], static fn (array $entry) => $entry['kind'] === 'deprecation'));
    $drupal = $deprecations[0]['removed_from']['project'] === 'drupal' ? $deprecations[0] : $deprecations[1];
    $this->assertSame(2, $drupal['count']);
    $this->assertTrue($drupal['suppressed']);
    $this->assertSame(['project' => 'drupal', 'major' => 12, 'version' => '12.0'], $drupal['removed_from']);
    // The culprit is the code calling the deprecated API: this test.
    $this->assertSame(self::class . '::testErrors', $drupal['stack'][1]['call']);
    $this->assertSame($drupal['stack'][1]['at'], $drupal['culprit']);

    $warning = array_values(array_filter($export['entries'], static fn (array $entry) => $entry['kind'] === 'warning'))[0];
    $this->assertSame('User warning', $warning['type']);
    $this->assertStringEndsWith('ErrorAndLogCollectorTest.php:' . $line, $warning['at']);

    $this->assertSame(404, $export['exceptions'][0]['status']);
    $this->assertSame(NotFoundHttpException::class, $export['exceptions'][0]['class']);
    $this->assertNull($export['fatal']);
  }

  /**
   * Tests a fatal error found at shutdown.
   */
  public function testFatal(): void {
    $collector = $this->container->get(ErrorCollector::class);
    $recording = $this->startRecording();
    $collector->start($recording);
    $collector->recordFatal($recording, [
      'type' => E_ERROR,
      'message' => 'Allowed memory size exhausted',
      'file' => __FILE__,
      'line' => 7,
    ]);
    $collector->stop($recording);
    $fatal = $collector->export($recording)['fatal'];
    $this->assertSame('Fatal error', $fatal['type']);
    $this->assertStringEndsWith('ErrorAndLogCollectorTest.php:7', $fatal['at']);
  }

  /**
   * Tests recording log entries.
   */
  public function testLogs(): void {
    $collector = $this->container->get(LogCollector::class);
    $logger = $this->container->get('logger.factory')->get('acme');
    $recording = $this->startRecording();
    $collector->start($recording);
    $logger->warning('Northwind order @id could not be synced: %reason.', ['@id' => 42, '%reason' => '<b>timeout</b>']);
    $logger->info('Plain message');
    // A channel created after recording started gets the logger too.
    $this->container->get('logger.factory')->get('northwind')->error('Late channel');
    // An empty value reads as nothing, as in the database log.
    $logger->info('Acme coupon @code applied.', ['@code' => NULL]);
    $this->endRecording();
    $logger->info('Not recorded');
    $collector->stop($recording);

    $export = $collector->export($recording);
    $this->assertSame(4, $export['total']);
    $this->assertSame(2, $export['problems']);
    $this->assertSame('acme', $export['entries'][0]['channel']);
    $this->assertSame(4, $export['entries'][0]['level']);
    // Placeholders are filled in and the result is plain text.
    $this->assertSame('Northwind order 42 could not be synced: <b>timeout</b>.', $export['entries'][0]['message']);
    $this->assertSame('northwind', $export['entries'][2]['channel']);
    $this->assertSame('Acme coupon  applied.', $export['entries'][3]['message']);
  }

}
