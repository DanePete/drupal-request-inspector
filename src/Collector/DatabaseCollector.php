<?php

declare(strict_types=1);

namespace Drupal\request_inspector\Collector;

use Drupal\Core\Database\Database;
use Drupal\Core\Database\Event\StatementExecutionEndEvent;
use Drupal\Core\Database\Event\StatementExecutionFailureEvent;
use Drupal\request_inspector\InspectionContext;
use Drupal\request_inspector\Profile\CallerResolver;
use Drupal\request_inspector\Profile\RequestDescriber;
use Drupal\request_inspector\Recording;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Records database queries through core's statement execution events.
 *
 * Core only dispatches those events on connections that have them enabled,
 * and nothing enables them unless something asks for a query log. Starting a
 * query log (Database::startLog()) enables them on every open connection and
 * on any opened later; ending our logging key straight away keeps the events
 * on without core storing a second, unbounded copy of every query.
 *
 * Events stay enabled until the end of the PHP request once started: another
 * module may be logging too, and core offers no way to tell, so turning them
 * off could break it. The listener is removed, so nothing more is recorded.
 */
final class DatabaseCollector implements CollectorInterface {

  /**
   * The logging key used to switch statement events on.
   */
  private const string LOG_KEY = 'request_inspector';

  /**
   * Distinct query shapes tracked for duplicate detection.
   */
  private const int MAX_SHAPES = 1000;

  /**
   * Distinct query-and-arguments pairs tracked for duplicate detection.
   */
  private const int MAX_IDENTICAL = 5000;

  /**
   * Arguments kept per query.
   */
  private const int MAX_ARGS = 50;

  /**
   * Whether our listeners are attached to the event dispatcher.
   */
  private bool $listening = FALSE;

  /**
   * The stacks recorded in this inspection, by a hash of their frames.
   *
   * Queries run in a loop have identical stacks. PHP copies arrays only when
   * they are written to, so queries that share one of these cost one copy
   * between them instead of one each. Bounded by max_queries.
   *
   * @var array<string, list<array{call: string, at: string}>>
   */
  private array $stacks = [];

  /**
   * The frames recorded in this inspection, by their text.
   *
   * Different stacks still share most of their frames (the kernel, the
   * middleware, the controller), so each distinct frame is held once.
   *
   * @var array<string, array{call: string, at: string}>
   */
  private array $frames = [];

  /**
   * Patterns matching the sessions table, by connection key and target.
   *
   * @var array<string, string>
   */
  private array $sessionPatterns = [];

  /**
   * Driver namespaces by connection key and target, for trimming stacks.
   *
   * @var array<string, string>
   */
  private array $driverNamespaces = [];

  public function __construct(
    private readonly InspectionContext $context,
    #[Autowire(service: 'event_dispatcher')]
    private readonly EventDispatcherInterface $eventDispatcher,
    private readonly CallerResolver $callers,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function start(Recording $recording): void {
    $recording->data['database'] = [
      'count' => 0,
      'time' => 0.0,
      'queries' => [],
      'shapes' => [],
      'identical' => [],
      'failures' => [],
      'dropped' => 0,
      'by_type' => [],
      'targets' => [],
    ];
    $this->stacks = [];
    $this->frames = [];
    foreach (array_keys(Database::getAllConnectionInfo()) as $key) {
      Database::startLog(self::LOG_KEY, $key);
      Database::getLog(self::LOG_KEY, $key);
    }
    if (!$this->listening) {
      $this->eventDispatcher->addListener(StatementExecutionEndEvent::class, [$this, 'onEnd'], -1000);
      $this->eventDispatcher->addListener(StatementExecutionFailureEvent::class, [$this, 'onFailure'], -1000);
      $this->listening = TRUE;
    }
  }

  /**
   * {@inheritdoc}
   */
  public function stop(Recording $recording): void {
    if ($this->listening) {
      $this->eventDispatcher->removeListener(StatementExecutionEndEvent::class, [$this, 'onEnd']);
      $this->eventDispatcher->removeListener(StatementExecutionFailureEvent::class, [$this, 'onFailure']);
      $this->listening = FALSE;
    }
    $this->stacks = [];
    $this->frames = [];
  }

  /**
   * Records a query that finished.
   */
  public function onEnd(StatementExecutionEndEvent $event): void {
    $recording = $this->context->recording;
    if ($recording === NULL || !isset($recording->data['database'])) {
      return;
    }
    $this->record($recording, $event->queryString, $event->args, $event->key, $event->target, $event->caller, $event->startTime, $event->getElapsedTime(), NULL);
  }

  /**
   * Records a query that failed.
   */
  public function onFailure(StatementExecutionFailureEvent $event): void {
    $recording = $this->context->recording;
    if ($recording === NULL || !isset($recording->data['database'])) {
      return;
    }
    // With query values off, no value is kept in any form, errors included.
    $message = match (TRUE) {
      $this->touchesSessions($event->queryString, $event->key, $event->target) => self::withoutValues($event->exceptionMessage),
      !$recording->limit('record_query_arguments') => RequestDescriber::truncate(self::scrubErrorValues($event->exceptionMessage), 1024),
      default => RequestDescriber::truncate($event->exceptionMessage, 1024),
    };
    $this->record($recording, $event->queryString, $event->args, $event->key, $event->target, $event->caller, $event->startTime, $event->time - $event->startTime, $event->exceptionClass . ': ' . $message);
  }

  /**
   * Keeps a database error message up to its SQLSTATE and the state's name.
   *
   * The rest can quote the values of the query: MySQL and MariaDB name the
   * duplicate in "Duplicate entry '…' for key", PostgreSQL repeats it in
   * "DETAIL: Key (sid)=(…) already exists", both can quote a value that does
   * not fit its column, and core's own database exceptions end with every
   * value of the query.
   */
  public static function withoutValues(string $message): string {
    return (preg_match('/^.*?SQLSTATE\[[0-9A-Z]{5}\]: [^:\n]*/s', $message, $matches) ? $matches[0] . ': ' : '') . RequestDescriber::REDACTED;
  }

  /**
   * Returns a database error, as text, without the values it may quote.
   *
   * Every value is removed from an error about the sessions table. When the
   * recording keeps no query values, the values are replaced in any other
   * database error (see ::scrubErrorValues()). Text without an SQLSTATE is
   * never a database error, and is returned as it is.
   */
  public static function errorWithoutValues(Recording $recording, string $text, ?\Throwable $exception = NULL): string {
    if (!str_contains($text, 'SQLSTATE[')) {
      return $text;
    }
    if (self::namesSessionsTable($text)) {
      return self::withoutValues($text);
    }
    if ($recording->limit('record_query_arguments')) {
      return $text;
    }
    // Where the exception says exactly how it listed the values, that list
    // is removed as it is; the text is then scrubbed in any case.
    $list = self::valueListOf($exception);
    if ($list !== NULL && $list !== '') {
      $text = str_replace($list, '; ' . RequestDescriber::REDACTED, $text);
    }
    return self::scrubErrorValues($text);
  }

  /**
   * Returns the list of a query's values a database exception adds, if known.
   *
   * From Drupal 12, core's database exceptions carry the query and its
   * values as an SqlExecutionInfo object, and end their message with
   * "; [:name='value', …]" built from it. Drupal 11 has no such class: there
   * the message ends with print_r() of the values instead, which
   * ::scrubErrorValues() removes from the text alone.
   *
   * @return string|null
   *   The list exactly as the message holds it, or NULL.
   */
  public static function valueListOf(?\Throwable $exception): ?string {
    $class = 'Drupal\Core\Database\SqlExecutionInfo';
    if ($exception === NULL || !class_exists($class)) {
      return NULL;
    }
    foreach (get_object_vars($exception) as $value) {
      if ($value instanceof $class) {
        $placeholders = get_object_vars($value)['placeholders'] ?? NULL;
        return is_array($placeholders) ? self::valueList($placeholders) : NULL;
      }
    }
    return NULL;
  }

  /**
   * Writes a query's values the way core's SqlExecutionInfo lists them.
   *
   * @param array<mixed> $placeholders
   *   The values, keyed by placeholder.
   */
  public static function valueList(array $placeholders): string {
    $items = [];
    foreach ($placeholders as $key => $value) {
      $items[] = $key . '=' . match (TRUE) {
        $value === NULL => 'NULL',
        is_bool($value) => $value ? 'TRUE' : 'FALSE',
        is_string($value) => "'" . strtr($value, ["\n" => '\n', "\r" => '\r']) . "'",
        is_int($value), is_float($value) => (string) $value,
        default => get_debug_type($value),
      };
    }
    return '; [' . implode(', ', $items) . ']';
  }

  /**
   * Replaces the values a database error quotes, keeping what it is about.
   *
   * The SQLSTATE, the error's name, the constraint, table and column names
   * and the statement stay; values become "[redacted]":
   * - core's exception message ends with every value: print_r() of them on
   *   Drupal 11, "; [:name='…', …]" on Drupal 12;
   * - MySQL and MariaDB quote a value ("Duplicate entry '…' for key
   *   'PRIMARY'", "Incorrect integer value: '…' for column 'id'");
   * - PostgreSQL repeats one in its detail ("Key (email)=(…) already
   *   exists.", "Failing row contains (…).") and quotes bad input
   *   ("invalid input syntax for type integer: "…"");
   * - SQLite names the constraint only ("UNIQUE constraint failed:
   *   acme_customer.email").
   * Any other quoted text in the driver's message is taken for a value too,
   * unless a word such as "key", "column", "table" or "constraint" comes
   * just before it.
   */
  public static function scrubErrorValues(string $text): string {
    $redacted = RequestDescriber::REDACTED;
    // Core's list of the query's values: from "; Array (" to its closing
    // parenthesis on a line of its own, or to the end if it was cut short.
    $text = preg_replace('/;\s*Array\s*\((?:\s*\)\n?|\n.*\n\)\n?|.*$)/s', '; ' . $redacted, $text) ?? self::withoutValues($text);
    $start = strpos($text, 'SQLSTATE[');
    if ($start === FALSE) {
      return $text;
    }
    // Drupal 12 lists them as "; [:name='value', 0=12, …]" instead. Quotes
    // in a value are not escaped, so the list cannot be read item by item:
    // it runs from its start to the "]" that ends the message, or that comes
    // just before the " in Class->method() (line … of …)." core's logger
    // adds. Without either, the message was cut short and the rest goes.
    if (preg_match('/; \[(?::\w+|\d+)=/', $text, $matches, PREG_OFFSET_CAPTURE, $start)) {
      $from = $matches[0][1];
      $rest = substr($text, $from);
      if (preg_match('/\](?= in [^\]]*\(line \d+ of [^\]]*\)\.?\s*$)/', $rest, $suffix, PREG_OFFSET_CAPTURE)) {
        $text = substr($text, 0, $from) . '; ' . $redacted . substr($rest, $suffix[0][1] + 1);
      }
      else {
        $text = substr($text, 0, $from) . '; ' . $redacted;
      }
    }
    // MySQL, MariaDB and PostgreSQL quote the statement where its syntax
    // went wrong, and core has PDO write the values into the statement it
    // sends them (emulated prepared statements): MySQL as "near '…' at line
    // 1", PostgreSQL on a "LINE 1: …" line of its own, which may also cut a
    // value short. The excerpt goes whole, before the PostgreSQL one's
    // "LINE 1: SELECT" can be taken for the statement core appends.
    $excerpts = preg_replace([
      "/(near ').*(' at line \\d+)/s",
      '/^(LINE \\d+: ).*$/m',
    ], [
      '$1' . $redacted . '$2',
      '$1' . $redacted,
    ], substr($text, $start));
    if ($excerpts === NULL) {
      return self::withoutValues($text);
    }
    $text = substr($text, 0, $start) . $excerpts;
    // The driver's message runs up to the statement core appends to it.
    $end = preg_match('/: (?:SELECT|INSERT|UPDATE|DELETE|MERGE|REPLACE|UPSERT|WITH|CREATE|ALTER|DROP|TRUNCATE)\b/', $text, $matches, PREG_OFFSET_CAPTURE, $start)
      ? $matches[0][1]
      : strlen($text);
    $driver = substr($text, $start, $end - $start);
    $key = '(Key \((?:[^()]|\([^()]*\))*\)=\()';
    $rules = [
      '/' . $key . '.*?(\)(?= already exists| is not present| is still referenced| conflicts with))/s' => '$1' . $redacted . '$2',
      '/' . $key . '(?!' . preg_quote($redacted, '/') . '\)).*$/m' => '$1' . $redacted . ')',
      '/(Failing row contains \().*$/m' => '$1' . $redacted . ').',
      "/(Duplicate entry ').*(' for key )/s" => '$1' . $redacted . '$2',
      "/(Incorrect [\\w ]+ value: ').*(' for column )/" => '$1' . $redacted . '$2',
      '/(invalid input (?:syntax|value) for [^:\n]*: ").*("\s*$)/m' => '$1' . $redacted . '$2',
    ];
    $driver = preg_replace(array_keys($rules), array_values($rules), $driver) ?? self::withoutValues($driver);
    $names = [
      'key',
      'column',
      'table',
      'constraint',
      'relation',
      'index',
      'type',
      'database',
      'schema',
      'sequence',
      'function',
      'trigger',
      'savepoint',
      'field',
      'view',
    ];
    $driver = preg_replace_callback(
      '/(\w+)?(\s*)(\'(?:[^\'\\\\]|\\\\.|\'\')*\'|"(?:[^"\\\\]|\\\\.|"")*")/',
      static fn (array $match): string => in_array(strtolower($match[1]), $names, TRUE)
        ? $match[0]
        : $match[1] . $match[2] . $match[3][0] . $redacted . $match[3][0],
      $driver,
    ) ?? self::withoutValues($driver);
    return substr($text, 0, $start) . $driver . substr($text, $end);
  }

  /**
   * Returns whether a database error, as text, is about the sessions table.
   *
   * For exceptions and log lines, which carry no connection: the table is
   * looked for under every connection's prefix, and without one (SQLite and
   * schema prefixes put the plain name in the SQL), without opening a
   * connection. Text without an SQLSTATE is never a database error.
   */
  public static function namesSessionsTable(string $text): bool {
    if (!str_contains($text, 'SQLSTATE[') || stripos($text, 'sessions') === FALSE) {
      return FALSE;
    }
    $names = ['sessions' => TRUE];
    $info = Database::getAllConnectionInfo();
    array_walk_recursive($info, static function (mixed $value, int|string $key) use (&$names): void {
      if ($key === 'prefix' && is_string($value) && $value !== '') {
        $names[substr(strrchr('.' . $value . 'sessions', '.') ?: '.sessions', 1)] = TRUE;
      }
    });
    foreach (array_keys($names) as $name) {
      if (preg_match('/(?<![A-Za-z0-9_$])' . preg_quote((string) $name, '/') . '(?![A-Za-z0-9_$])/i', $text)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Adds one query to the recording.
   *
   * @param \Drupal\request_inspector\Recording $recording
   *   The recording.
   * @param string $sql
   *   The query with placeholders.
   * @param array<mixed> $args
   *   The placeholder values.
   * @param string $key
   *   The connection key.
   * @param string $target
   *   The connection target.
   * @param array<string, mixed> $caller
   *   Core's normalized caller.
   * @param float $start
   *   When the query started, as a Unix timestamp.
   * @param float $seconds
   *   How long the query took.
   * @param string|null $error
   *   The failure, if the query failed.
   */
  private function record(Recording $recording, string $sql, array $args, string $key, string $target, array $caller, float $start, float $seconds, ?string $error): void {
    $db = &$recording->data['database'];
    $ms = $seconds * 1000;
    $db['count']++;
    $db['time'] += $ms;
    $type = strtoupper(strtok(ltrim($sql), " \n\t(") ?: 'OTHER');
    $db['by_type'][$type] = ($db['by_type'][$type] ?? 0) + 1;
    $db['targets'][$key . '.' . $target] = TRUE;

    $shape = hash('xxh128', $sql);
    if (isset($db['shapes'][$shape]) || count($db['shapes']) < self::MAX_SHAPES) {
      $db['shapes'][$shape] ??= ['sql' => RequestDescriber::truncate($sql, 2048), 'count' => 0, 'time' => 0.0];
      $db['shapes'][$shape]['count']++;
      $db['shapes'][$shape]['time'] += $ms;
    }
    $identical = NULL;
    if (count($args) <= 200) {
      $identical = hash('xxh128', $sql . "\0" . serialize($args));
      if (isset($db['identical'][$identical]) || count($db['identical']) < self::MAX_IDENTICAL) {
        $db['identical'][$identical] = ($db['identical'][$identical] ?? 0) + 1;
      }
    }

    if (count($db['queries']) >= (int) $recording->limit('max_queries')) {
      $db['dropped']++;
      return;
    }
    [$stackId, $stack] = $this->stack($recording, $key, $target, $caller);
    $db['queries'][] = [
      'sql' => RequestDescriber::truncate($sql, 8192),
      'args' => $recording->limit('record_query_arguments') ? $this->arguments($recording, $sql, $args, $key, $target) : NULL,
      'ms' => round($ms, 3),
      'at' => round(($start - $recording->requestTime) * 1000, 3),
      'connection' => $key . '.' . $target,
      'stack' => $stack,
      'stack_id' => $stackId,
      'shape' => $shape,
      'identical' => $identical,
      'error' => $error,
    ];
    if ($error !== NULL) {
      $db['failures'][] = count($db['queries']) - 1;
    }
  }

  /**
   * Returns the call stack of the query being recorded.
   *
   * @param \Drupal\request_inspector\Recording $recording
   *   The recording.
   * @param string $key
   *   The connection key.
   * @param string $target
   *   The connection target.
   * @param array<string, mixed> $caller
   *   Core's normalized caller, used when stacks are not recorded.
   *
   * @return array{0: string, 1: list<array{call: string, at: string}>}
   *   An identifier shared by identical stacks, and the stack.
   */
  private function stack(Recording $recording, string $key, string $target, array $caller): array {
    if (!$recording->limit('record_backtraces')) {
      if (!isset($caller['file']) || !is_string($caller['file'])) {
        return ['', []];
      }
      $frame = [
        'call' => CallerResolver::functionName($caller),
        'at' => $caller['file'] . ':' . (int) ($caller['line'] ?? 0),
      ];
      return $this->shared([$frame]);
    }
    $id = $key . '.' . $target;
    if (!isset($this->driverNamespaces[$id])) {
      $info = Database::getConnectionInfo($key);
      $this->driverNamespaces[$id] = (string) ($info[$target]['namespace'] ?? $info['default']['namespace'] ?? 'Drupal\Core\Database');
    }
    // About a dozen frames pass the call along (this collector, the event
    // dispatcher, the database layer) before the 14 that are kept; 32 leaves
    // room and costs less than a deeper trace.
    return $this->shared(CallerResolver::frames(
      debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 32),
      [
        'Drupal\request_inspector\\',
        'Symfony\Component\EventDispatcher\\',
        'Drupal\Core\Database\\',
        $this->driverNamespaces[$id] . '\\',
      ],
      14,
    ));
  }

  /**
   * Returns whether a query names the sessions table.
   *
   * @param string $sql
   *   The query, as the statement event carries it.
   * @param string $key
   *   The connection key.
   * @param string $target
   *   The connection target.
   */
  private function touchesSessions(string $sql, string $key, string $target): bool {
    return (bool) preg_match($this->sessionTablePattern($key, $target), $sql);
  }

  /**
   * Returns a pattern matching the sessions table in a connection's SQL.
   *
   * Statement events carry the SQL after table prefixing, so with a prefix
   * the table is "drupal_sessions" or "test1234sessions", not "sessions". The
   * name is matched between characters that cannot be part of a name, so the
   * driver's quotes (backticks on MySQL, double quotes on PostgreSQL and
   * SQLite) and a schema or attached database qualifier ("test1234"."sessions"
   * on SQLite) do not get in the way.
   */
  private function sessionTablePattern(string $key, string $target): string {
    $id = $key . '.' . $target;
    if (!isset($this->sessionPatterns[$id])) {
      $name = 'sessions';
      try {
        $prefix = Database::getConnection($target, $key)->getPrefix();
        // A schema-qualified prefix ("schema.") is written as two quoted
        // names; the table's own name is the part after the last dot.
        $name = substr(strrchr('.' . $prefix . 'sessions', '.') ?: '.sessions', 1);
      }
      catch (\Throwable) {
        // Unknown connection: fall back to the unprefixed name.
      }
      $this->sessionPatterns[$id] = '/(?<![A-Za-z0-9_$])' . preg_quote($name, '/') . '(?![A-Za-z0-9_$])/i';
    }
    return $this->sessionPatterns[$id];
  }

  /**
   * Returns the copy of a stack already recorded, or records this one.
   *
   * A stack recorded for the first time keeps the frames other stacks
   * already hold, and adds only the frames that are new.
   *
   * @param list<array{call: string, at: string}> $frames
   *   A stack.
   *
   * @return array{0: string, 1: list<array{call: string, at: string}>}
   *   The stack's identifier, and the stack.
   */
  private function shared(array $frames): array {
    $signature = '';
    foreach ($frames as $frame) {
      $signature .= $frame['call'] . ' ' . $frame['at'] . "\n";
    }
    $id = hash('xxh128', $signature);
    if (!isset($this->stacks[$id])) {
      foreach ($frames as $index => $frame) {
        $frames[$index] = $this->frames[$frame['call'] . ' ' . $frame['at']] ??= $frame;
      }
      $this->stacks[$id] = $frames;
    }
    return [$id, $this->stacks[$id]];
  }

  /**
   * Returns the arguments of a query for display.
   *
   * Values are shortened. Queries on the sessions table have every value
   * redacted, because they carry session identifiers and session data (a
   * password reset token, among others); the table is recognized by the name
   * the connection really uses, table prefix included. The request's own
   * session ID and its hash are redacted in any query, and anything that
   * looks like a password hash wherever it appears.
   *
   * PostgreSQL's driver binds the values of inserts and updates (upsert
   * queries included) to the statement itself, so core's statement events
   * carry none for those queries there, and nothing is recorded for them.
   *
   * @param \Drupal\request_inspector\Recording $recording
   *   The recording.
   * @param string $sql
   *   The query.
   * @param array<mixed> $args
   *   The placeholder values.
   * @param string $key
   *   The connection key.
   * @param string $target
   *   The connection target.
   *
   * @return array<string, string>
   *   Display values keyed by placeholder.
   */
  private function arguments(Recording $recording, string $sql, array $args, string $key, string $target): array {
    $sensitive = $this->touchesSessions($sql, $key, $target);
    $result = [];
    foreach (array_slice($args, 0, self::MAX_ARGS, TRUE) as $placeholder => $value) {
      $secret = $sensitive || (is_string($value) && isset($recording->secrets[$value]));
      $result[(string) $placeholder] = $secret ? RequestDescriber::REDACTED : self::formatValue($value);
    }
    if (count($args) > self::MAX_ARGS) {
      $result['…'] = '+' . (count($args) - self::MAX_ARGS);
    }
    return $result;
  }

  /**
   * Formats one query argument for display.
   */
  private static function formatValue(mixed $value): string {
    if ($value === NULL) {
      return 'NULL';
    }
    if (is_bool($value)) {
      return $value ? 'TRUE' : 'FALSE';
    }
    if (is_int($value) || is_float($value)) {
      return (string) $value;
    }
    if (is_string($value)) {
      if (preg_match('/^\$(2[abxy]|S|P|H|argon2i|argon2id)\$/', $value)) {
        return RequestDescriber::REDACTED;
      }
      return "'" . RequestDescriber::truncate($value, 200) . "'";
    }
    if (is_array($value)) {
      return RequestDescriber::truncate((string) json_encode($value), 200);
    }
    return is_object($value) ? get_class($value) : gettype($value);
  }

  /**
   * {@inheritdoc}
   */
  public function export(Recording $recording): array {
    $db = $recording->data['database'] ?? NULL;
    if ($db === NULL) {
      return [];
    }
    $slow = (float) $recording->limit('slow_query_ms');
    $components = [];
    // Identical stacks are resolved once.
    $resolved = [];
    foreach ($db['queries'] as $index => &$query) {
      $stackId = $query['stack_id'];
      unset($query['stack_id']);
      if (!isset($resolved[$stackId])) {
        $frames = $this->callers->relativizeFrames($query['stack']);
        $resolved[$stackId] = [$frames, $this->callers->responsible($frames)];
      }
      [$query['stack'], $component] = $resolved[$stackId];
      $query['component'] = $component['name'];
      $query['component_type'] = $component['type'];
      $query['slow'] = $query['ms'] >= $slow;
      $label = $component['name'];
      $components[$label] ??= ['name' => $label, 'type' => $component['type'], 'count' => 0, 'time' => 0.0];
      $components[$label]['count']++;
      $components[$label]['time'] += $query['ms'];
      $query['index'] = $index;
    }
    unset($query);

    // Duplicates: the same query with the same values, run more than once.
    $duplicates = array_filter($db['identical'], static fn (int $count) => $count > 1);
    arsort($duplicates);
    $duplicateGroups = [];
    foreach (array_slice($duplicates, 0, 50, TRUE) as $hash => $count) {
      $examples = array_values(array_filter($db['queries'], static fn (array $query) => $query['identical'] === $hash));
      $duplicateGroups[] = [
        'count' => $count,
        'sql' => $examples[0]['sql'] ?? '',
        'callers' => array_values(array_unique(array_map(static fn (array $query) => $query['stack'][0]['call'] ?? '', array_slice($examples, 0, 20)))),
        'first' => $examples[0]['index'] ?? NULL,
      ];
    }
    // Repeated shapes: the same query run many times with different values,
    // the usual sign of loading things one at a time in a loop.
    $shapes = $db['shapes'];
    uasort($shapes, static fn (array $a, array $b) => $b['count'] <=> $a['count']);
    $repeated = [];
    foreach ($shapes as $hash => $shape) {
      if ($shape['count'] < 5 || count($repeated) >= 30) {
        break;
      }
      $examples = array_values(array_filter($db['queries'], static fn (array $query) => $query['shape'] === $hash));
      $distinct = count(array_unique(array_filter(array_map(static fn (array $query) => $query['identical'], $examples))));
      if ($distinct < 2) {
        continue;
      }
      $callers = array_values(array_unique(array_map(static fn (array $query) => $query['stack'][0]['call'] ?? '', array_slice($examples, 0, 50))));
      $repeated[] = [
        'count' => $shape['count'],
        'time' => round($shape['time'], 3),
        'sql' => $shape['sql'],
        'callers' => $callers,
        'first' => $examples[0]['index'] ?? NULL,
        // Cache, key-value and configuration storage legitimately read one
        // item at a time; they are listed but not highlighted.
        'infrastructure' => $callers !== [] && array_filter($callers, static fn (string $caller) => !preg_match('/^Drupal\\\\Core\\\\(Cache|KeyValueStore|Config|Lock|Flood|Session)\\\\/', $caller)) === [],
      ];
    }
    uasort($components, static fn (array $a, array $b) => $b['time'] <=> $a['time']);
    $slowest = $db['queries'];
    usort($slowest, static fn (array $a, array $b) => $b['ms'] <=> $a['ms']);

    foreach ($components as &$component) {
      $component['time'] = round($component['time'], 3);
    }
    unset($component);

    // The hash of a query with its values only tells the copies of a query
    // apart. Stored, it would let anyone who reads the capture test guesses
    // at the values (an email address from a list, an account ID), query
    // values off or not: each is replaced by a number of its own.
    $ids = [];
    $id = static function (?string $hash) use (&$ids): ?int {
      return $hash === NULL ? NULL : ($ids[$hash] ??= count($ids) + 1);
    };

    return [
      'count' => $db['count'],
      'time' => round($db['time'], 3),
      'recorded' => count($db['queries']),
      'dropped' => $db['dropped'],
      'slow_threshold' => $slow,
      'slow_count' => count(array_filter($db['queries'], static fn (array $query) => $query['slow'])),
      'by_type' => $db['by_type'],
      'connections' => array_keys($db['targets']),
      'duplicate_count' => array_sum(array_map(static fn (int $count) => $count - 1, $duplicates)),
      'duplicate_hashes' => array_map($id, array_map('strval', array_keys($duplicates))),
      'duplicates' => $duplicateGroups,
      'repeated' => $repeated,
      'components' => array_values($components),
      'slowest' => array_map(static fn (array $query) => $query['index'], array_slice($slowest, 0, 10)),
      'failures' => $db['failures'],
      'arguments_recorded' => (bool) $recording->limit('record_query_arguments'),
      'queries' => array_map(static function (array $query) use ($id): array {
        unset($query['shape']);
        $query['identical'] = $id($query['identical']);
        return $query;
      }, $db['queries']),
    ];
  }

}
