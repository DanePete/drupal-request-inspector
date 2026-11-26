<?php

declare(strict_types=1);

namespace Drupal\Tests\request_inspector\Kernel;

use Drupal\Component\Utility\Crypt;
use Drupal\Core\Database\IntegrityConstraintViolationException;
use Drupal\KernelTests\KernelTestBase;
use Drupal\request_inspector\Collector\DatabaseCollector;
use Drupal\Tests\request_inspector\Traits\RecordingTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests recording database queries through core's statement events.
 */
#[CoversClass(DatabaseCollector::class)]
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
    $collector->stop($recording);
    $database->query('SELECT 1 AS [after]')?->fetchField();

    $export = $collector->export($recording);
    $this->assertSame(13, $export['count']);
    $this->assertSame(13, $export['recorded']);
    $this->assertSame(0, $export['dropped']);
    $this->assertGreaterThan(0, $export['time']);
    $this->assertSame(['SELECT' => 11, 'INSERT' => 2], $export['by_type']);

    // Three identical queries are two duplicates; inserting the same row
    // twice is a third.
    $this->assertSame(3, $export['duplicate_count']);
    $this->assertSame(3, $export['duplicates'][0]['count']);
    $this->assertStringContainsString('SELECT 1 AS', $export['duplicates'][0]['sql']);

    // Six lookups by ID with different values are one repeated shape.
    $this->assertSame(6, $export['repeated'][0]['count']);
    $this->assertFalse($export['repeated'][0]['infrastructure']);
    $this->assertStringContainsString('users_field_data', $export['repeated'][0]['sql']);

    $this->assertCount(1, $export['failures']);
    $failed = $export['queries'][$export['failures'][0]];
    $this->assertStringContainsString('Integrity constraint violation', $failed['error']);

    $sessions = $export['queries'][9];
    $this->assertSame([':sid' => '[redacted]'], $sessions['args']);
    $hash = $export['queries'][10];
    $this->assertSame([':pass' => '[redacted]'], $hash['args']);
    $this->assertSame(['1'], array_values($export['queries'][3]['args']));

    // The stack starts at the code that ran the query, not in the database
    // layer or the event dispatcher.
    $this->assertSame(self::class . '::testRecordsQueries', $export['queries'][0]['stack'][0]['call']);
    $this->assertStringNotContainsString('Drupal\Core\Database', $export['queries'][0]['stack'][0]['call']);

    // Queries run from the same line share one stack; others have their own.
    $this->assertSame($export['queries'][0]['stack'], $export['queries'][2]['stack']);
    $this->assertSame($export['queries'][3]['stack'], $export['queries'][8]['stack']);
    $this->assertNotSame($export['queries'][0]['stack'], $export['queries'][3]['stack']);
    $this->assertArrayNotHasKey('stack_id', $export['queries'][0]);
  }

  /**
   * Tests that nothing from the sessions table is recorded, under a prefix.
   *
   * Kernel tests run with a table prefix, as many sites do, so the SQL names
   * the table with the prefix in front ("test1234sessions" on MariaDB). The
   * session data can hold a password reset token.
   */
  public function testSessionTable(): void {
    $this->assertNotSame('', $this->container->get('database')->getPrefix());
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
    $sessions = array_values(array_filter($export['queries'], static fn (array $query) => (bool) preg_match('/sessions/i', $query['sql'])));
    $this->assertGreaterThanOrEqual(2, count($sessions), 'The write and the read were recorded.');
    foreach ($sessions as $query) {
      $this->assertNotEmpty($query['args']);
      $this->assertSame(array_fill_keys(array_keys($query['args']), '[redacted]'), $query['args']);
    }
    $everything = serialize($export);
    $this->assertStringNotContainsString('northwind-reset-t0k3n', $everything);
    $this->assertStringNotContainsString(Crypt::hashBase64('acme-session-id'), $everything);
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
