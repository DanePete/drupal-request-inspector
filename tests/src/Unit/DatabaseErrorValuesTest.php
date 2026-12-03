<?php

declare(strict_types=1);

namespace Drupal\Tests\request_inspector\Unit;

use Drupal\request_inspector\Collector\DatabaseCollector;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests replacing the values in database errors, as each driver words them.
 *
 * With query values off, a failed query's error keeps what it is about (the
 * SQLSTATE, the constraint, table and column, the statement) and loses every
 * value it quotes.
 */
#[CoversClass(DatabaseCollector::class)]
#[Group('request_inspector')]
final class DatabaseErrorValuesTest extends UnitTestCase {

  /**
   * Tests one error.
   *
   * @param string $error
   *   The error as the driver, or core, words it.
   * @param string $expected
   *   The error with its values replaced.
   */
  #[DataProvider('providerErrors')]
  public function testScrub(string $error, string $expected): void {
    $scrubbed = DatabaseCollector::scrubErrorValues($error);
    $this->assertSame($expected, $scrubbed);
    $values = [
      'jane.doe@north',
      'northwind-private-note',
      'northwind-42',
      'it\'s northwind',
      'TRUE',
      '=NULL',
    ];
    foreach ($values as $value) {
      $this->assertStringNotContainsString($value, $scrubbed);
    }
  }

  /**
   * Tests writing a query's values as Drupal 12's exceptions list them.
   *
   * The list is removed exactly where an exception carries its values.
   */
  public function testValueList(): void {
    $this->assertSame("; [:a='x\\ny', :b=NULL, :c=TRUE, :d=FALSE, :e=42, :f=1.5, 0='z', :g=stdClass]", DatabaseCollector::valueList([
      ':a' => "x\ny",
      ':b' => NULL,
      ':c' => TRUE,
      ':d' => FALSE,
      ':e' => 42,
      ':f' => 1.5,
      0 => 'z',
      ':g' => new \stdClass(),
    ]));
    // Drupal 11's exceptions carry no list of their own.
    $this->assertNull(DatabaseCollector::valueListOf(new \RuntimeException('SQLSTATE[23000]')));
    $this->assertNull(DatabaseCollector::valueListOf(NULL));
  }

  /**
   * Provides errors from each database, and core's exceptions and log lines.
   *
   * @return array<string, array{0: string, 1: string}>
   *   The error, and what is kept of it.
   */
  public static function providerErrors(): array {
    $sql = 'INSERT INTO "acme_customer" ("email", "note") VALUES (:db_insert_placeholder_0, :db_insert_placeholder_1)';
    $values = "; Array\n(\n    [:db_insert_placeholder_0] => jane.doe@northwind.example.test\n    [:db_insert_placeholder_1] => northwind-private-note\n)\n";
    return [
      'MySQL, duplicate entry, as core throws it' => [
        "SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry 'jane.doe@northwind.example.test' for key 'acme_customer.PRIMARY': " . $sql . $values,
        "SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry '[redacted]' for key 'acme_customer.PRIMARY': " . $sql . '; [redacted]',
      ],
      'MariaDB, duplicate entry with a quote in it, from the driver' => [
        "SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry 'it's northwind' for key 'PRIMARY'",
        "SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry '[redacted]' for key 'PRIMARY'",
      ],
      'MySQL, incorrect value' => [
        "SQLSTATE[HY000]: General error: 1366 Incorrect integer value: 'northwind-42' for column 'id' at row 1",
        "SQLSTATE[HY000]: General error: 1366 Incorrect integer value: '[redacted]' for column 'id' at row 1",
      ],
      'MySQL, too long, which quotes no value' => [
        "SQLSTATE[22001]: String data, right truncated: 1406 Data too long for column 'note' at row 1",
        "SQLSTATE[22001]: String data, right truncated: 1406 Data too long for column 'note' at row 1",
      ],
      'PostgreSQL, unique violation, as core throws it (no values listed)' => [
        "SQLSTATE[23505]: Unique violation: 7 ERROR:  duplicate key value violates unique constraint \"acme_customer_pkey\"\nDETAIL:  Key (email)=(jane.doe@northwind.example.test) already exists.: " . $sql . "; Array\n(\n)\n",
        "SQLSTATE[23505]: Unique violation: 7 ERROR:  duplicate key value violates unique constraint \"acme_customer_pkey\"\nDETAIL:  Key (email)=([redacted]) already exists.: " . $sql . '; [redacted]',
      ],
      'PostgreSQL, unique violation on an expression of two columns' => [
        "SQLSTATE[23505]: Unique violation: 7 ERROR:  duplicate key value violates unique constraint \"acme_customer__email\"\nDETAIL:  Key (lower(email::text), note)=(jane.doe@northwind.example.test, northwind-private-note) already exists.",
        "SQLSTATE[23505]: Unique violation: 7 ERROR:  duplicate key value violates unique constraint \"acme_customer__email\"\nDETAIL:  Key (lower(email::text), note)=([redacted]) already exists.",
      ],
      'PostgreSQL, foreign key' => [
        "SQLSTATE[23503]: Foreign key violation: 7 ERROR:  insert or update on table \"acme_order\" violates foreign key constraint \"acme_order_customer_foreign\"\nDETAIL:  Key (customer)=(northwind-42) is not present in table \"acme_customer\".",
        "SQLSTATE[23503]: Foreign key violation: 7 ERROR:  insert or update on table \"acme_order\" violates foreign key constraint \"acme_order_customer_foreign\"\nDETAIL:  Key (customer)=([redacted]) is not present in table \"acme_customer\".",
      ],
      'PostgreSQL, not null, with the failing row' => [
        "SQLSTATE[23502]: Not null violation: 7 ERROR:  null value in column \"note\" of relation \"acme_customer\" violates not-null constraint\nDETAIL:  Failing row contains (jane.doe@northwind.example.test, null).",
        "SQLSTATE[23502]: Not null violation: 7 ERROR:  null value in column \"note\" of relation \"acme_customer\" violates not-null constraint\nDETAIL:  Failing row contains ([redacted]).",
      ],
      'PostgreSQL, bad input' => [
        "SQLSTATE[22P02]: Invalid text representation: 7 ERROR:  invalid input syntax for type integer: \"northwind-42\"",
        "SQLSTATE[22P02]: Invalid text representation: 7 ERROR:  invalid input syntax for type integer: \"[redacted]\"",
      ],
      'SQLite, unique, as core throws it' => [
        'SQLSTATE[23000]: Integrity constraint violation: 19 UNIQUE constraint failed: acme_customer.email: ' . $sql . $values,
        'SQLSTATE[23000]: Integrity constraint violation: 19 UNIQUE constraint failed: acme_customer.email: ' . $sql . '; [redacted]',
      ],
      'A log line of an exception, its list cut short by truncation' => [
        'Drupal\Core\Database\IntegrityConstraintViolationException: SQLSTATE[23000]: Integrity constraint violation: 19 UNIQUE constraint failed: acme_customer.email: ' . $sql . "; Array\n(\n    [:db_insert_placeholder_0] => jane.doe@north",
        'Drupal\Core\Database\IntegrityConstraintViolationException: SQLSTATE[23000]: Integrity constraint violation: 19 UNIQUE constraint failed: acme_customer.email: ' . $sql . '; [redacted]',
      ],
      // Drupal 12 lists the values after the statement as "; [:name=…]",
      // built by SqlExecutionInfo::toCompactString(), and core's logger
      // adds " in Class->method() (line … of …)." to the log line.
      'Drupal 12, one placeholder' => [
        "SQLSTATE[23000]: Integrity constraint violation: 19 UNIQUE constraint failed: acme_customer.email: SELECT 1 FROM \"acme_customer\" WHERE \"email\" = :email; [:email='jane.doe@northwind.example.test']",
        "SQLSTATE[23000]: Integrity constraint violation: 19 UNIQUE constraint failed: acme_customer.email: SELECT 1 FROM \"acme_customer\" WHERE \"email\" = :email; [redacted]",
      ],
      'Drupal 12, several placeholders, MySQL' => [
        "SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry 'jane.doe@northwind.example.test' for key 'PRIMARY': " . $sql . "; [:db_insert_placeholder_0='jane.doe@northwind.example.test', :db_insert_placeholder_1='northwind-private-note']",
        "SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry '[redacted]' for key 'PRIMARY': " . $sql . '; [redacted]',
      ],
      'Drupal 12, a value with a quote, a list start, a bracket and a placeholder in it' => [
        "SQLSTATE[23000]: Integrity constraint violation: 19 UNIQUE constraint failed: acme_customer.email: " . $sql . "; [:db_insert_placeholder_0='it's northwind; [x], :x=northwind-42', :db_insert_placeholder_1='northwind-private-note']",
        "SQLSTATE[23000]: Integrity constraint violation: 19 UNIQUE constraint failed: acme_customer.email: " . $sql . '; [redacted]',
      ],
      'Drupal 12, NULL, TRUE and a number' => [
        "SQLSTATE[23000]: Integrity constraint violation: 19 UNIQUE constraint failed: acme_order.id: INSERT INTO \"acme_order\" (\"id\", \"paid\", \"note\") VALUES (:a, :b, :c); [:a=42, :b=TRUE, :c=NULL]",
        "SQLSTATE[23000]: Integrity constraint violation: 19 UNIQUE constraint failed: acme_order.id: INSERT INTO \"acme_order\" (\"id\", \"paid\", \"note\") VALUES (:a, :b, :c); [redacted]",
      ],
      'Drupal 12, positional placeholders' => [
        "SQLSTATE[23000]: Integrity constraint violation: 19 UNIQUE constraint failed: acme_customer.email: INSERT INTO \"acme_customer\" (\"email\", \"note\") VALUES (?, ?); [0='jane.doe@northwind.example.test', 1='northwind-private-note']",
        "SQLSTATE[23000]: Integrity constraint violation: 19 UNIQUE constraint failed: acme_customer.email: INSERT INTO \"acme_customer\" (\"email\", \"note\") VALUES (?, ?); [redacted]",
      ],
      'Drupal 12, PostgreSQL, as logged' => [
        "Drupal\\Core\\Database\\IntegrityConstraintViolationException: SQLSTATE[23505]: Unique violation: 7 ERROR:  duplicate key value violates unique constraint \"acme_customer_pkey\"\nDETAIL:  Key (email)=(jane.doe@northwind.example.test) already exists.: " . $sql . "; [:db_insert_placeholder_0='jane.doe@northwind.example.test', :db_insert_placeholder_1='northwind-private-note'] in Drupal\\acme\\AcmeRepository->save() (line 40 of modules/custom/acme/src/AcmeRepository.php).",
        "Drupal\\Core\\Database\\IntegrityConstraintViolationException: SQLSTATE[23505]: Unique violation: 7 ERROR:  duplicate key value violates unique constraint \"acme_customer_pkey\"\nDETAIL:  Key (email)=([redacted]) already exists.: " . $sql . '; [redacted] in Drupal\\acme\\AcmeRepository->save() (line 40 of modules/custom/acme/src/AcmeRepository.php).',
      ],
      'Drupal 12, as logged, a value that looks like the end of the line' => [
        "Drupal\\Core\\Database\\DatabaseExceptionWrapper: SQLSTATE[HY000]: General error: 1 no such column: acme: " . $sql . "; [:db_insert_placeholder_0='jane.doe@northwind.example.test] in x() (line 1 of y).', :db_insert_placeholder_1='northwind-private-note'] in Drupal\\acme\\AcmeRepository->save() (line 40 of modules/custom/acme/src/AcmeRepository.php).",
        "Drupal\\Core\\Database\\DatabaseExceptionWrapper: SQLSTATE[HY000]: General error: 1 no such column: acme: " . $sql . '; [redacted] in Drupal\\acme\\AcmeRepository->save() (line 40 of modules/custom/acme/src/AcmeRepository.php).',
      ],
      'Drupal 12, cut short' => [
        "SQLSTATE[23000]: Integrity constraint violation: 19 UNIQUE constraint failed: acme_customer.email: " . $sql . "; [:db_insert_placeholder_0='northwind] x', :db_insert_placeholder_1='jane.doe@north",
        "SQLSTATE[23000]: Integrity constraint violation: 19 UNIQUE constraint failed: acme_customer.email: " . $sql . '; [redacted]',
      ],
      // Core has PDO emulate prepared statements on MySQL and PostgreSQL, so
      // the statement the database quotes has the values written in.
      'MariaDB, syntax error after a value, as core throws it' => [
        "SQLSTATE[42000]: Syntax error or access violation: 1064 You have an error in your SQL syntax; check the manual that corresponds to your MariaDB server version for the right syntax to use near 'WHERE note = 'northwind-private-note' LIMIT 1' at line 1: SELECT 1 FROM \"acme_customer\" WHERE WHERE note = :note LIMIT 1; Array\n(\n    [:note] => northwind-private-note\n)\n",
        "SQLSTATE[42000]: Syntax error or access violation: 1064 You have an error in your SQL syntax; check the manual that corresponds to your MariaDB server version for the right syntax to use near '[redacted]' at line 1: SELECT 1 FROM \"acme_customer\" WHERE WHERE note = :note LIMIT 1; [redacted]",
      ],
      'PostgreSQL, syntax error after a value, as core throws it' => [
        "SQLSTATE[42601]: Syntax error: 7 ERROR:  syntax error at or near \"WHERE\"\nLINE 1: SELECT 1 FROM acme_customer WHERE WHERE note = 'northwind-private-note' LIMIT 1\n                                         ^: SELECT 1 FROM acme_customer WHERE WHERE note = :note LIMIT 1; Array\n(\n    [:note] => northwind-private-note\n)\n",
        "SQLSTATE[42601]: Syntax error: 7 ERROR:  syntax error at or near \"[redacted]\"\nLINE 1: [redacted]\n                                         ^: SELECT 1 FROM acme_customer WHERE WHERE note = :note LIMIT 1; [redacted]",
      ],
      'PostgreSQL, syntax error, the value cut off by the excerpt' => [
        "SQLSTATE[42601]: Syntax error: 7 ERROR:  syntax error at or near \"WHERE\"\nLINE 1: ...ROM acme_customer WHERE WHERE note = 'northwind-private-no...\n                                                             ^",
        "SQLSTATE[42601]: Syntax error: 7 ERROR:  syntax error at or near \"[redacted]\"\nLINE 1: [redacted]\n                                                             ^",
      ],
      'Any other quoted value' => [
        "SQLSTATE[HY000]: General error: 1292 Truncated incorrect DOUBLE value: 'northwind-42'",
        "SQLSTATE[HY000]: General error: 1292 Truncated incorrect DOUBLE value: '[redacted]'",
      ],
    ];
  }

}
