<?php

declare(strict_types=1);

namespace Drupal\Tests\request_inspector\Kernel;

use Drupal\Component\Utility\Crypt;
use Drupal\Core\Database\Event\StatementExecutionEndEvent;
use Drupal\Core\Database\Event\StatementExecutionFailureEvent;
use Drupal\Core\Database\IntegrityConstraintViolationException;
use Drupal\Core\Utility\Error;
use Drupal\KernelTests\KernelTestBase;
use Drupal\request_inspector\Collector\DatabaseCollector;
use Drupal\request_inspector\Collector\ErrorCollector;
use Drupal\request_inspector\Collector\LogCollector;
use Drupal\Tests\request_inspector\Traits\RecordingTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests recording database queries through core's statement events.
 */
#[CoversClass(DatabaseCollector::class)]
#[CoversClass(ErrorCollector::class)]
#[CoversClass(LogCollector::class)]
#[Group('request_inspector')]
#[RunTestsInSeparateProcesses]
final class DatabaseCollectorTest extends KernelTestBase {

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
    $this->installConfig(['request_inspector']);
    $this->installEntitySchema('user');
  }

  /**
   * Tests counts, duplicates, repeated shapes, failures and redaction.
   *
   * Drivers run queries of their own on the way (PostgreSQL looks up a
   * table's columns before its first insert), so the counts are checked
   * against core's statement events observed independently over the same
   * window, and the test's own queries are found by what they are.
   */
  public function testRecordsQueries(): void {
    $collector = $this->container->get(DatabaseCollector::class);
    $database = $this->container->get('database');
    $database->query('SELECT 1 AS [before]')?->fetchField();
    $database->schema()->createTable('acme_order', [
      'fields' => ['id' => ['type' => 'int', 'not null' => TRUE]],
      'primary key' => ['id'],
    ]);

    $recording = $this->startRecording();
    // The request's session ID, which the profiler registers as a secret.
    $recording->addSecret('acme-session-id');
    $collector->start($recording);
    $observed = [];
    $observer = static function (StatementExecutionEndEvent|StatementExecutionFailureEvent $event) use (&$observed): void {
      $observed[] = $event->queryString;
    };
    $dispatcher = $this->container->get('event_dispatcher');
    $dispatcher->addListener(StatementExecutionEndEvent::class, $observer);
    $dispatcher->addListener(StatementExecutionFailureEvent::class, $observer);
    for ($i = 0; $i < 3; $i++) {
      $database->query('SELECT 1 AS [one]')?->fetchField();
    }
    for ($uid = 1; $uid <= 6; $uid++) {
      $database->select('users_field_data', 'u')->fields('u', ['uid'])->condition('uid', $uid)->execute()?->fetchField();
    }
    $database->query('SELECT :sid AS [sid]', [':sid' => 'acme-session-id'])?->fetchField();
    $database->query('SELECT :pass AS [hash]', [':pass' => '$2y$10$acmeAcmeAcmeAcmeAcmeAcmeAcmeAcmeAcmeAcmeAcmeAcmeAcme'])?->fetchField();
    $database->insert('acme_order')->fields(['id' => 7])->execute();
    try {
      $database->insert('acme_order')->fields(['id' => 7])->execute();
      $this->fail('The duplicate insert should fail.');
    }
    catch (IntegrityConstraintViolationException) {
      // Expected.
    }
    $dispatcher->removeListener(StatementExecutionEndEvent::class, $observer);
    $dispatcher->removeListener(StatementExecutionFailureEvent::class, $observer);
    $collector->stop($recording);
    $database->query('SELECT 1 AS [after]')?->fetchField();

    $export = $collector->export($recording);
    $driver = $database->driver();
    $recorded = array_column($export['queries'], 'sql');
    $context = "Driver $driver, recorded:\n" . implode("\n", $recorded);
    // Every query core reported in the window, and nothing outside it.
    $this->assertSame(count($observed), $export['count'], $context);
    $this->assertSame(count($observed), $export['recorded'], $context);
    $this->assertSame($observed, $recorded, $context);
    $this->assertSame(0, $export['dropped']);
    $this->assertGreaterThan(0, $export['time']);
    $this->assertStringNotContainsString('before', implode("\n", $recorded));
    $this->assertStringNotContainsString('after', implode("\n", $recorded));

    // The test's own queries, in the order they ran.
    $ours = [
      'one' => static fn (string $sql) => (bool) preg_match('/^SELECT 1 AS \W?one\W?$/', $sql),
      'user' => static fn (string $sql) => str_contains($sql, 'users_field_data'),
      'sid' => static fn (string $sql) => str_contains($sql, ':sid'),
      'pass' => static fn (string $sql) => str_contains($sql, ':pass'),
      'insert' => static fn (string $sql) => str_starts_with($sql, 'INSERT') && str_contains($sql, 'acme_order'),
    ];
    $mine = [];
    foreach ($export['queries'] as $index => $query) {
      foreach ($ours as $name => $matches) {
        if ($matches($query['sql'])) {
          $mine[] = [$name, $index];
          continue 2;
        }
      }
    }
    $expected = array_merge(array_fill(0, 3, 'one'), array_fill(0, 6, 'user'), ['sid', 'pass', 'insert', 'insert']);
    $this->assertSame($expected, array_column($mine, 0), $context);
    $at = array_column($mine, 1);
    // Anything else is the driver's own, and only ever reads.
    $others = array_diff_key($export['queries'], array_flip($at));
    foreach ($others as $query) {
      $this->assertStringStartsWith('SELECT', ltrim($query['sql']), $context);
    }
    $this->assertSame(['SELECT' => 11 + count($others), 'INSERT' => 2], $export['by_type'], $context);

    // Three identical queries are two duplicates; inserting the same row
    // twice is a third.
    $this->assertSame(3, $export['duplicate_count'], $context);
    $this->assertSame(3, $export['duplicates'][0]['count']);
    $this->assertStringContainsString('SELECT 1 AS', $export['duplicates'][0]['sql']);

    // Six lookups by ID with different values are one repeated shape.
    $this->assertSame(6, $export['repeated'][0]['count']);
    $this->assertFalse($export['repeated'][0]['infrastructure']);
    $this->assertStringContainsString('users_field_data', $export['repeated'][0]['sql']);

    // The second insert failed, with the SQLSTATE of an integrity constraint
    // violation (class 23 on every driver; the wording differs).
    $this->assertSame([$at[12]], $export['failures'], $context);
    $failed = $export['queries'][$at[12]];
    $this->assertMatchesRegularExpression('/^\S+: SQLSTATE\[23[0-9A-Z]{3}\]/', (string) $failed['error']);

    $this->assertSame([':sid' => '[redacted]'], $export['queries'][$at[9]]['args']);
    $this->assertSame([':pass' => '[redacted]'], $export['queries'][$at[10]]['args']);
    // The value 1, not redacted. PostgreSQL's statement events carry it as
    // the string "1", the others as the integer.
    $this->assertContains(array_values((array) $export['queries'][$at[3]]['args']), [['1'], ["'1'"]], $context);

    // The stack starts at the code that ran the query, not in the database
    // layer or the event dispatcher.
    $first = $export['queries'][$at[0]];
    $this->assertSame(self::class . '::testRecordsQueries', $first['stack'][0]['call']);
    $this->assertStringNotContainsString('Drupal\Core\Database', $first['stack'][0]['call']);

    // Queries run from the same line share one stack; others have their own.
    $this->assertSame($first['stack'], $export['queries'][$at[2]]['stack']);
    $this->assertSame($export['queries'][$at[3]]['stack'], $export['queries'][$at[8]]['stack']);
    $this->assertNotSame($first['stack'], $export['queries'][$at[3]]['stack']);
    $this->assertArrayNotHasKey('stack_id', $first);
  }

  /**
   * Tests that nothing from the sessions table is recorded, under a prefix.
   *
   * Kernel tests run with a table prefix, as many sites do, so the SQL names
   * the table with the prefix in front ("test1234sessions" on MariaDB). The
   * session data can hold a password reset token.
   *
   * PostgreSQL's driver binds an upsert's values to the statement itself, so
   * core's statement event for the write carries no values there: nothing is
   * recorded for it, and there is nothing to redact. The read carries its
   * session ID hash on every driver.
   */
  public function testSessionTable(): void {
    $database = $this->container->get('database');
    $this->assertNotSame('', $database->getPrefix());
    $collector = $this->container->get(DatabaseCollector::class);
    $handler = $this->container->get('session_handler.storage');
    // Core creates the sessions table on first use; do that first.
    $handler->doWrite('acme-setup-session', 'setup');

    $recording = $this->startRecording();
    $collector->start($recording);
    $data = '_sf2_attributes|a:1:{s:12:"pass_reset_2";s:21:"northwind-reset-t0k3n";}';
    $handler->doWrite('acme-session-id', $data);
    $this->assertSame($data, $handler->doRead('acme-session-id'));
    $collector->stop($recording);

    $export = $collector->export($recording);
    $driver = $database->driver();
    $sessions = array_values(array_filter($export['queries'], static fn (array $query) => (bool) preg_match('/sessions/i', $query['sql'])));
    $context = "Driver $driver, queries on the sessions table:\n" . print_r($sessions, TRUE);
    $this->assertGreaterThanOrEqual(2, count($sessions), 'The write and the read were recorded. ' . $context);
    $withValues = 0;
    foreach ($sessions as $query) {
      $this->assertIsArray($query['args'], $context);
      $this->assertSame(array_fill_keys(array_keys($query['args']), '[redacted]'), $query['args'], $context);
      if ($query['args'] !== []) {
        $withValues++;
      }
      elseif ($driver === 'pgsql') {
        $this->assertMatchesRegularExpression('/^(INSERT|UPDATE)\b/', ltrim($query['sql']), 'Only writes go without values on PostgreSQL. ' . $context);
      }
      else {
        $this->fail("A query on the sessions table was recorded without its values on $driver, which passes them to the statement. $context");
      }
    }
    // Not vacuous: values were recorded, and every one of them is redacted.
    $this->assertGreaterThanOrEqual(1, $withValues, $context);
    $everything = serialize($export);
    $this->assertStringNotContainsString('northwind-reset-t0k3n', $everything, $context);
    $this->assertStringNotContainsString(Crypt::hashBase64('acme-session-id'), $everything, $context);
  }

  /**
   * Tests that a failed query on the sessions table keeps its values out.
   *
   * MySQL and MariaDB quote the duplicate value in the error ("Duplicate
   * entry '…'"), PostgreSQL in its detail ("Key (sid)=(…) already exists"),
   * and core's exception adds every value of the query to its message, which
   * reaches the capture as an exception and as a log line.
   */
  public function testSessionTableFailure(): void {
    $database = $this->container->get('database');
    $collector = $this->container->get(DatabaseCollector::class);
    $errors = $this->container->get(ErrorCollector::class);
    $logs = $this->container->get(LogCollector::class);
    $this->container->get('session_handler.storage')->doWrite('acme-setup-session', 'setup');
    $row = [
      'sid' => 'northwind-duplicate-sid-hash',
      'uid' => 0,
      'hostname' => '192.0.2.7',
      'session' => 'northwind-session-data',
      'timestamp' => 0,
    ];
    $database->insert('sessions')->fields($row)->execute();

    $recording = $this->startRecording();
    $collector->start($recording);
    $errors->start($recording);
    $logs->start($recording);
    try {
      $database->insert('sessions')->fields($row)->execute();
      $this->fail('The duplicate insert should fail.');
    }
    catch (IntegrityConstraintViolationException $e) {
      // As core does with an exception that reaches the kernel or is logged.
      $errors->recordException($recording, $e, 'request');
      Error::logException($this->container->get('logger.factory')->get('php'), $e);
    }
    $errors->stop($recording);
    $collector->stop($recording);

    $export = [
      'database' => $collector->export($recording),
      'errors' => $errors->export($recording),
      'logs' => $logs->export($recording),
    ];
    $driver = $database->driver();
    // Not vacuous: core's message quotes the session ID, on every driver
    // (MySQL and PostgreSQL in their own message, SQLite in core's list of
    // the query's values, which MySQL's also has).
    $this->assertStringContainsString('northwind-duplicate-sid-hash', $e->getMessage());
    $this->assertCount(1, $export['database']['failures']);
    $error = (string) $export['database']['queries'][$export['database']['failures'][0]]['error'];
    $this->assertMatchesRegularExpression('/^\S+: SQLSTATE\[23[0-9A-Z]{3}\]/', $error);
    $this->assertCount(1, $export['errors']['exceptions']);
    $this->assertStringStartsWith('SQLSTATE[23', $export['errors']['exceptions'][0]['message']);
    $logged = array_column($export['logs']['entries'], 'message');
    $this->assertCount(1, $logged);
    $this->assertStringContainsString('IntegrityConstraintViolationException: SQLSTATE[23', $logged[0]);
    $everything = serialize($export);
    foreach ($row as $value) {
      if (is_string($value)) {
        $this->assertStringNotContainsString($value, $everything, "Driver $driver: " . print_r($export, TRUE));
      }
    }
  }

  /**
   * Tests that with query values off, a failed query keeps its values out.
   *
   * "Record query values" off promises that no value of any query is kept.
   * A failed query's values reach a capture by three other ways: the
   * driver's own message (MySQL and MariaDB quote the duplicate, PostgreSQL
   * repeats it in its detail), core's exception, whose message ends with
   * every value of the query on every driver, and the log line core writes
   * for that exception.
   */
  public function testFailureWithValuesOff(): void {
    $database = $this->container->get('database');
    $collector = $this->container->get(DatabaseCollector::class);
    $errors = $this->container->get(ErrorCollector::class);
    $logs = $this->container->get(LogCollector::class);
    $database->schema()->createTable('acme_customer', [
      'fields' => [
        'email' => ['type' => 'varchar', 'length' => 128, 'not null' => TRUE],
        'note' => ['type' => 'varchar', 'length' => 128, 'not null' => TRUE],
      ],
      'primary key' => ['email'],
    ]);
    $row = ['email' => 'jane.doe@northwind.example.test', 'note' => 'northwind-private-note'];
    $database->insert('acme_customer')->fields($row)->execute();

    $recording = $this->startRecording(['record_query_arguments' => FALSE]);
    $collector->start($recording);
    $errors->start($recording);
    $logs->start($recording);
    try {
      $database->insert('acme_customer')->fields($row)->execute();
      $this->fail('The duplicate insert should fail.');
    }
    catch (IntegrityConstraintViolationException $e) {
      $errors->recordException($recording, $e, 'request');
      Error::logException($this->container->get('logger.factory')->get('php'), $e);
    }
    $errors->stop($recording);
    $collector->stop($recording);

    $export = [
      'database' => $collector->export($recording),
      'errors' => $errors->export($recording),
      'logs' => $logs->export($recording),
    ];
    // Not vacuous: the duplicate key is in core's message on every driver.
    // MySQL and MariaDB quote it ("Duplicate entry"), PostgreSQL repeats it
    // in its detail ("Key (email)=(…)"), and on MySQL, MariaDB and SQLite
    // core lists every value after the statement. PostgreSQL's driver binds
    // the values to the statement itself, so core lists none there.
    $this->assertStringContainsString('jane.doe@northwind.example.test', $e->getMessage());
    $this->assertCount(1, $export['database']['failures']);
    $error = (string) $export['database']['queries'][$export['database']['failures'][0]]['error'];
    $this->assertMatchesRegularExpression('/^\S+: SQLSTATE\[23[0-9A-Z]{3}\]/', $error);
    $this->assertCount(1, $export['errors']['exceptions']);
    $exception = $export['errors']['exceptions'][0]['message'];
    $this->assertStringStartsWith('SQLSTATE[23', $exception);
    // What the error is about is kept: the statement names the table.
    $this->assertStringContainsString('acme_customer', $exception);
    $this->assertStringContainsString('[redacted]', $exception);
    $this->assertCount(1, $export['logs']['entries']);
    $this->assertStringContainsString('acme_customer', $export['logs']['entries'][0]['message']);
    $everything = serialize($export);
    foreach ($row as $value) {
      $this->assertStringNotContainsString($value, $everything, 'Driver ' . $database->driver() . ': ' . print_r($export, TRUE));
    }
  }

  /**
   * Tests the cap on recorded queries and switching off values and stacks.
   */
  public function testLimits(): void {
    $collector = $this->container->get(DatabaseCollector::class);
    $database = $this->container->get('database');
    $recording = $this->startRecording([
      'max_queries' => 2,
      'record_query_arguments' => FALSE,
      'record_backtraces' => FALSE,
    ]);
    $collector->start($recording);
    for ($i = 0; $i < 5; $i++) {
      $database->query('SELECT :n AS [n]', [':n' => $i])?->fetchField();
    }
    $collector->stop($recording);
    $export = $collector->export($recording);
    $this->assertSame(5, $export['count']);
    $this->assertSame(2, $export['recorded']);
    $this->assertSame(3, $export['dropped']);
    $this->assertNull($export['queries'][0]['args']);
    $this->assertFalse($export['arguments_recorded']);
    // Without backtraces, core's own caller is kept.
    $this->assertCount(1, $export['queries'][0]['stack']);
    $this->assertSame(self::class . '::testLimits', $export['queries'][0]['stack'][0]['call']);
  }

  /**
   * Tests that nothing is recorded without a recording in progress.
   */
  public function testNoRecording(): void {
    $collector = $this->container->get(DatabaseCollector::class);
    $recording = $this->startRecording();
    $collector->start($recording);
    $this->endRecording();
    $this->container->get('database')->query('SELECT 1 AS [one]')?->fetchField();
    $collector->stop($recording);
    $this->assertSame(0, $collector->export($recording)['count']);
  }

}
