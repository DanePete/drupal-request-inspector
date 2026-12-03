<?php

declare(strict_types=1);

namespace Drupal\request_inspector\Collector;

use Drupal\request_inspector\InspectionContext;
use Drupal\request_inspector\Profile\CallerResolver;
use Drupal\request_inspector\Profile\RequestDescriber;
use Drupal\request_inspector\Recording;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Records PHP errors, deprecations and exceptions.
 *
 * The handler is installed in front of whatever handler was active (normally
 * Drupal's own) and always passes the error on, so error display and logging
 * behave exactly as they would without the inspector. Deprecations are
 * usually raised with @trigger_error() and so are silenced for Drupal's
 * handler; they are recorded anyway, because they are what a Drupal 12
 * upgrade needs to see.
 */
final class ErrorCollector implements CollectorInterface {

  /**
   * Distinct errors kept per request.
   */
  private const int MAX_DISTINCT = 500;

  /**
   * Exceptions kept per request.
   */
  private const int MAX_EXCEPTIONS = 20;

  /**
   * The handler that was active before ours, if any.
   *
   * @var callable|null
   */
  private $previous = NULL;

  /**
   * Our handler, kept so stop() can tell whether it is still the active one.
   */
  private ?\Closure $handler = NULL;

  /**
   * Guards against errors raised while recording an error.
   */
  private bool $handling = FALSE;

  public function __construct(
    private readonly InspectionContext $context,
    private readonly CallerResolver $callers,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function start(Recording $recording): void {
    $recording->data['errors'] = [
      'entries' => [],
      'total' => 0,
      'dropped' => 0,
      'exceptions' => [],
    ];
    if ($this->handler === NULL) {
      $this->handler = $this->handle(...);
      $this->previous = set_error_handler($this->handler);
    }
  }

  /**
   * {@inheritdoc}
   */
  public function stop(Recording $recording): void {
    if ($this->handler === NULL) {
      return;
    }
    // Only restore if ours is still on top; if something installed a handler
    // after us, restoring would remove theirs instead.
    $current = set_error_handler(static fn () => FALSE);
    restore_error_handler();
    if ($current === $this->handler) {
      restore_error_handler();
      $this->handler = NULL;
      $this->previous = NULL;
    }
  }

  /**
   * Records an error, then hands it to the previous handler.
   */
  public function handle(int $level, string $message, string $file = '', int $line = 0): bool {
    $recording = $this->context->recording;
    if ($recording !== NULL && !$this->handling && isset($recording->data['errors'])) {
      $this->handling = TRUE;
      try {
        $this->record($recording, $level, $message, $file, $line, !(error_reporting() & $level));
      }
      finally {
        $this->handling = FALSE;
      }
    }
    if ($this->previous !== NULL) {
      return ($this->previous)($level, $message, $file, $line) !== FALSE;
    }
    return FALSE;
  }

  /**
   * Records an exception that reached the kernel.
   */
  public function recordException(Recording $recording, \Throwable $exception, string $phase): void {
    if (!isset($recording->data['errors']) || count($recording->data['errors']['exceptions']) >= self::MAX_EXCEPTIONS) {
      return;
    }
    $previous = $exception->getPrevious();
    $message = $exception->getMessage();
    $previousMessage = $previous?->getMessage() ?? '';
    // Core's database exceptions end with the query's values, and the
    // driver's own message can quote one: none of a query on the sessions
    // table is kept, nor of any query when query values are off.
    if (DatabaseCollector::namesSessionsTable($message)) {
      $message = DatabaseCollector::withoutValues($message);
      $previousMessage = DatabaseCollector::withoutValues($previousMessage);
    }
    else {
      $message = DatabaseCollector::errorWithoutValues($recording, $message, $exception);
      $previousMessage = DatabaseCollector::errorWithoutValues($recording, $previousMessage, $previous);
    }
    // Guzzle names the whole URL of a failed call, which can carry the
    // site's own key to the remote service.
    $message = RequestDescriber::redactUrlsIn($message);
    $previousMessage = RequestDescriber::redactUrlsIn($previousMessage);
    $recording->data['errors']['exceptions'][] = [
      'class' => get_class($exception),
      'message' => RequestDescriber::truncate($message, 2048),
      'at' => $exception->getFile() . ':' . $exception->getLine(),
      'status' => $exception instanceof HttpExceptionInterface ? $exception->getStatusCode() : NULL,
      'phase' => $phase,
      'previous' => $previous ? get_class($previous) . ': ' . RequestDescriber::truncate($previousMessage, 512) : NULL,
      'stack' => CallerResolver::frames($exception->getTrace(), [], 12),
    ];
  }

  /**
   * Records a fatal error found at shutdown.
   *
   * @param \Drupal\request_inspector\Recording $recording
   *   The recording.
   * @param array{type: int, message: string, file: string, line: int} $error
   *   The result of error_get_last().
   */
  public function recordFatal(Recording $recording, array $error): void {
    if (!isset($recording->data['errors'])) {
      return;
    }
    // An uncaught database exception's message is in the fatal error's.
    $message = RequestDescriber::redactUrlsIn(DatabaseCollector::errorWithoutValues($recording, $error['message']));
    $recording->data['errors']['fatal'] = [
      'type' => self::typeLabel($error['type']),
      'message' => RequestDescriber::truncate($message, 4096),
      'at' => $error['file'] . ':' . $error['line'],
    ];
  }

  /**
   * Adds an error to the recording, merging repeats.
   */
  private function record(Recording $recording, int $level, string $message, string $file, int $line, bool $suppressed): void {
    $errors = &$recording->data['errors'];
    $errors['total']++;
    // Silenced and unsilenced occurrences of one error stay apart: only the
    // unsilenced ones are worth a developer's attention.
    $key = hash('xxh128', $level . "\0" . $file . "\0" . $line . "\0" . $message . "\0" . (int) $suppressed);
    if (isset($errors['entries'][$key])) {
      $errors['entries'][$key]['count']++;
      return;
    }
    if (count($errors['entries']) >= self::MAX_DISTINCT) {
      $errors['dropped']++;
      return;
    }
    $stack = [];
    if ($recording->limit('record_backtraces')) {
      $trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 30);
      // Drop this class and the trigger_error() call itself, so the stack
      // starts at the code that raised the error.
      $stack = CallerResolver::frames($trace, ['Drupal\request_inspector\\'], 10);
      if (isset($stack[0]) && in_array($stack[0]['call'], ['trigger_error', 'user_error'], TRUE)) {
        array_shift($stack);
      }
    }
    $removedFrom = NULL;
    if (preg_match('/is removed from ([a-z0-9_]+):(\d+)\.(\d+)/i', $message, $matches)) {
      $removedFrom = [
        'project' => strtolower($matches[1]),
        'major' => (int) $matches[2],
        'version' => $matches[2] . '.' . $matches[3],
      ];
    }
    $errors['entries'][$key] = [
      'type' => self::typeLabel($level),
      'kind' => self::kind($level),
      'level' => $level,
      // PHP names the URL a stream could not open, key and all.
      'message' => RequestDescriber::truncate(RequestDescriber::redactUrlsIn($message), 2048),
      'at' => $file . ':' . $line,
      'count' => 1,
      'suppressed' => $suppressed,
      'removed_from' => $removedFrom,
      'stack' => $stack,
      'first_ms' => $recording->sinceRequestStart(),
    ];
  }

  /**
   * Returns the broad kind of a PHP error level.
   */
  public static function kind(int $level): string {
    return match ($level) {
      E_DEPRECATED, E_USER_DEPRECATED => 'deprecation',
      E_WARNING, E_USER_WARNING, E_CORE_WARNING, E_COMPILE_WARNING => 'warning',
      E_NOTICE, E_USER_NOTICE => 'notice',
      default => 'error',
    };
  }

  /**
   * Returns the name PHP uses for an error level.
   */
  public static function typeLabel(int $level): string {
    return match ($level) {
      E_ERROR => 'Fatal error',
      E_WARNING => 'Warning',
      E_PARSE => 'Parse error',
      E_NOTICE => 'Notice',
      E_CORE_ERROR => 'Core error',
      E_CORE_WARNING => 'Core warning',
      E_COMPILE_ERROR => 'Compile error',
      E_COMPILE_WARNING => 'Compile warning',
      E_USER_ERROR => 'User error',
      E_USER_WARNING => 'User warning',
      E_USER_NOTICE => 'User notice',
      E_RECOVERABLE_ERROR => 'Recoverable fatal error',
      E_DEPRECATED => 'Deprecated',
      E_USER_DEPRECATED => 'User deprecated',
      default => 'Error ' . $level,
    };
  }

  /**
   * {@inheritdoc}
   */
  public function export(Recording $recording): array {
    $errors = $recording->data['errors'] ?? NULL;
    if ($errors === NULL) {
      return [];
    }
    $entries = [];
    foreach ($errors['entries'] as $entry) {
      $entry['at'] = $this->callers->relativize($entry['at']);
      $entry['stack'] = $this->callers->relativizeFrames($entry['stack']);
      // For a deprecation, the code to change is the caller of the deprecated
      // API, which is the second frame; for anything else it is where the
      // error happened.
      $culprit = $entry['kind'] === 'deprecation' && isset($entry['stack'][1]) ? $entry['stack'][1]['at'] : $entry['at'];
      $component = $this->callers->component($culprit);
      $entry['component'] = $component['name'];
      $entry['component_type'] = $component['type'];
      $entry['culprit'] = $culprit;
      $entries[] = $entry;
    }
    usort($entries, static fn (array $a, array $b) => [$a['kind'] === 'deprecation', $b['count']] <=> [
      $b['kind'] === 'deprecation',
      $a['count'],
    ]);
    $exceptions = $errors['exceptions'];
    foreach ($exceptions as &$exception) {
      $exception['at'] = $this->callers->relativize($exception['at']);
      $exception['stack'] = $this->callers->relativizeFrames($exception['stack']);
    }
    unset($exception);
    $fatal = $errors['fatal'] ?? NULL;
    if ($fatal !== NULL) {
      $fatal['at'] = $this->callers->relativize($fatal['at']);
    }
    $counts = ['deprecation' => 0, 'warning' => 0, 'notice' => 0, 'error' => 0];
    $suppressed = $counts;
    $nextMajor = 0;
    foreach ($entries as $entry) {
      $counts[$entry['kind']] += $entry['count'];
      if ($entry['suppressed']) {
        $suppressed[$entry['kind']] += $entry['count'];
      }
      if ($entry['removed_from'] !== NULL && $entry['removed_from']['project'] === 'drupal' && $entry['removed_from']['major'] <= 12) {
        $nextMajor++;
      }
    }
    return [
      'total' => $errors['total'],
      'distinct' => count($entries),
      'dropped' => $errors['dropped'],
      'counts' => $counts,
      // How many of those were silenced with @ (or by error_reporting()):
      // listed, but not raised as worth a look.
      'suppressed' => $suppressed,
      'drupal_12' => $nextMajor,
      'entries' => $entries,
      'exceptions' => $exceptions,
      'fatal' => $fatal,
    ];
  }

}
