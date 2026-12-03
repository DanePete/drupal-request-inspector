<?php

declare(strict_types=1);

namespace Drupal\Tests\request_inspector\Kernel;

use Drupal\Core\Logger\RfcLogLevel;
use Drupal\KernelTests\KernelTestBase;
use Drupal\request_inspector\Collector\DatabaseCollector;
use Drupal\request_inspector\Collector\ErrorCollector;
use Drupal\request_inspector\Collector\LogCollector;
use Drupal\request_inspector\Profile\ProfileBuilder;
use Drupal\request_inspector\Profile\RequestDescriber;
use Drupal\Tests\request_inspector\Traits\RecordingTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that secrets stay out of error and log messages, whole or in part.
 */
#[CoversClass(ErrorCollector::class)]
#[CoversClass(LogCollector::class)]
#[CoversClass(DatabaseCollector::class)]
#[CoversClass(RequestDescriber::class)]
#[Group('request_inspector')]
#[RunTestsInSeparateProcesses]
final class SecretsInMessagesTest extends KernelTestBase {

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
   * Stands in for code that opens a connection with a password.
   */
  private static function connectToAcme(string $host, string $password): \RuntimeException {
    return new \RuntimeException('Connection refused');
  }

  /**
   * Tests URLs in exceptions, log lines and PHP errors.
   *
   * A module's own key to a remote service is never in the request, so only
   * the rule by name can keep it out: Guzzle names the whole URL in its
   * messages, and so does PHP when a stream cannot be opened.
   */
  public function testUrlsInMessages(): void {
    $key = 'acme-live-key-0123456789';
    $url = 'https://user:northwind-pass-0123@api.example.test/v1/stock?sku=acme-1&api_key=' . $key;
    set_error_handler(static fn (): bool => TRUE);
    $errors = $this->container->get(ErrorCollector::class);
    $logs = $this->container->get(LogCollector::class);
    $recording = $this->startRecording();
    $errors->start($recording);
    $logs->start($recording);

    $message = 'Client error: `GET ' . $url . '` resulted in a `401 Unauthorized` response';
    $this->container->get('logger.factory')->get('acme')->error('Stock update failed: @message', ['@message' => $message]);
    $errors->recordException($recording, new \RuntimeException($message, 0, new \RuntimeException($message)), 'main');
    trigger_error('file_get_contents(' . $url . '): Failed to open stream: HTTP request failed!', E_USER_WARNING);
    $errors->recordFatal($recording, [
      'type' => E_ERROR,
      'message' => 'Uncaught ' . $message,
      'file' => __FILE__,
      'line' => 1,
    ]);
    $errors->stop($recording);
    restore_error_handler();

    $export = ProfileBuilder::scrub([
      'errors' => $errors->export($recording),
      'logs' => $logs->export($recording),
    ], $recording->secretList());
    $everything = serialize($export);
    $this->assertStringNotContainsString($key, $everything);
    $this->assertStringNotContainsString('northwind-pass-0123', $everything);
    // What the message is about is kept.
    $this->assertStringContainsString('api.example.test/v1/stock?sku=acme-1&api_key=', $export['logs']['entries'][0]['message']);
    $this->assertStringContainsString('401 Unauthorized', $export['errors']['exceptions'][0]['message']);
    $this->assertStringContainsString('Failed to open stream', $export['errors']['entries'][0]['message']);
  }

  /**
   * Tests the backtrace core adds to the log line of every PHP error.
   *
   * With zend.exception_ignore_args off, as it is by default and in
   * php.ini-development, the backtrace names each call's arguments, so a
   * password passed to a function reaches the log line (cut to 15
   * characters, which redaction of the whole value cannot find). The calls
   * themselves are kept.
   */
  public function testBacktraceArguments(): void {
    ini_set('zend.exception_ignore_args', '0');
    ini_set('zend.exception_string_param_max_len', '15');
    $password = 'acme-db-password-0123456789';
    $logs = $this->container->get(LogCollector::class);
    $recording = $this->startRecording();
    $recording->addSecret($password);
    $logs->start($recording);

    $exception = self::connectToAcme('db.example.test', $password);
    $trace = $exception->getTraceAsString();
    $this->assertStringContainsString(substr($password, 0, 15), $trace, 'PHP lists the arguments.');
    // As _drupal_log_error() logs a PHP error or an uncaught exception.
    $this->container->get('logger.factory')->get('php')->log(RfcLogLevel::ERROR, '%type: @message in %function (line %line of %file) @backtrace_string.', [
      '%type' => 'RuntimeException',
      '@message' => $exception->getMessage(),
      '%function' => __FUNCTION__,
      '%line' => __LINE__,
      '%file' => __FILE__,
      '@backtrace_string' => $trace,
    ]);
    $this->endRecording();

    $export = ProfileBuilder::scrub(['logs' => $logs->export($recording)], $recording->secretList());
    $text = $export['logs']['entries'][0]['message'];
    $this->assertStringNotContainsString(substr($password, 0, 15), $text);
    $this->assertStringNotContainsString('db.example.test', $text);
    $this->assertStringContainsString('connectToAcme()', $text);
    $this->assertStringContainsString('{main}', $text);
  }

  /**
   * Tests a syntax error after a value, with query values off.
   *
   * MySQL, MariaDB and PostgreSQL get each query with its values written in
   * (core has PDO emulate prepared statements), and quote the part of it
   * where the syntax went wrong: MySQL "near '…' at line 1", PostgreSQL
   * "LINE 1: …". SQLite names only the word it stopped at.
   */
  public function testSyntaxErrorValues(): void {
    $value = 'northwind-private-note';
    $database = $this->container->get(DatabaseCollector::class);
    $errors = $this->container->get(ErrorCollector::class);
    $recording = $this->startRecording(['record_query_arguments' => FALSE]);
    $database->start($recording);
    $errors->start($recording);
    try {
      $this->container->get('database')->query('SELECT [name] FROM {config} WHERE WHERE [name] = :name', [':name' => $value]);
      $this->fail('The query has a syntax error.');
    }
    catch (\Exception $e) {
      $errors->recordException($recording, $e, 'main');
    }
    $errors->stop($recording);
    $database->stop($recording);

    $export = [
      'database' => $database->export($recording),
      'errors' => $errors->export($recording),
    ];
    $this->assertNotNull(end($export['database']['queries'])['error']);
    $this->assertStringNotContainsString($value, serialize($export), end($export['database']['queries'])['error']);
  }

  /**
   * Tests that, with query values off, no hash of them is kept either.
   *
   * Duplicate queries are found by a hash of each statement with its
   * values. Stored as it is, anyone who can read the capture could test
   * guesses against it: an email address from a list, an account ID.
   */
  public function testValuesOffLeaveNoHashOfValues(): void {
    $value = 'jane.doe@northwind.example.test';
    $collector = $this->container->get(DatabaseCollector::class);
    $recording = $this->startRecording(['record_query_arguments' => FALSE]);
    $collector->start($recording);
    for ($run = 0; $run < 2; $run++) {
      $this->container->get('database')->query('SELECT [name] FROM {config} WHERE [name] = :name', [':name' => $value]);
    }
    $collector->stop($recording);

    $export = $collector->export($recording);
    // The repeat is still found.
    $this->assertSame(1, $export['duplicate_count']);
    $this->assertCount(1, $export['duplicates']);
    $query = end($export['queries']);
    $this->assertNull($query['args']);
    $this->assertSame($export['duplicate_hashes'][0], $query['identical']);
    $guess = hash('xxh128', $query['sql'] . "\0" . serialize([':name' => $value]));
    $this->assertStringNotContainsString($guess, serialize($export));
  }

  /**
   * Tests a secret that a size limit cuts in two.
   *
   * A long value is shortened when it is recorded and scrubbed when the
   * capture is built: a secret that straddles the cut is no longer whole
   * there, and its first part must go too.
   */
  public function testSecretCutByTruncation(): void {
    $secret = 'northwind-form-key-0123456789';
    $recording = $this->startRecording();
    $recording->addSecret($secret);
    $collector = $this->container->get(DatabaseCollector::class);
    $collector->start($recording);
    // Kept to 197 bytes: the secret's first seven characters fit.
    $value = str_repeat('a', 190) . $secret;
    $this->container->get('database')->select('config', 'c')
      ->fields('c', ['name'])
      ->condition('collection', '')
      ->condition('name', $value)
      ->execute();
    $collector->stop($recording);

    $export = ProfileBuilder::scrub(['database' => $collector->export($recording)], $recording->secretList());
    $query = end($export['database']['queries']);
    $args = implode(' ', (array) $query['args']);
    $this->assertStringContainsString(str_repeat('a', 190), $args);
    $this->assertStringNotContainsString(substr($secret, 0, 7), serialize($export), $args);

    // Text that merely ends like the start of a secret keeps its end when it
    // was not cut.
    $this->assertSame('Read the northwind', RequestDescriber::scrub('Read the northwind', [$secret]));
    $this->assertSame('Read the [redacted]…', RequestDescriber::scrub('Read the northwind…', [$secret]));
    $this->assertSame('Read the nor…', RequestDescriber::scrub('Read the nor…', [$secret]));
  }

}
