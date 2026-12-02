<?php

declare(strict_types=1);

namespace Drupal\request_inspector\Collector;

use Drupal\Component\Render\FormattableMarkup;
use Drupal\Component\Utility\Html;
use Drupal\Core\Logger\LogMessageParserInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\RfcLoggerTrait;
use Drupal\Core\Logger\RfcLogLevel;
use Drupal\request_inspector\InspectionContext;
use Drupal\request_inspector\Profile\RequestDescriber;
use Drupal\request_inspector\Recording;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Records log entries written while a request is inspected.
 *
 * The logger is added to the logger factory only when the first inspection
 * starts, through the factory's public addLogger() method, so on every other
 * request no channel ever calls it. The factory has no way to remove a logger,
 * so once added it stays for the rest of the PHP request and returns at once
 * when nothing is being recorded.
 */
final class LogCollector implements CollectorInterface, LoggerInterface {

  use RfcLoggerTrait;

  /**
   * Log entries kept per request.
   */
  private const int MAX_ENTRIES = 200;

  /**
   * Whether this logger has been added to the logger factory.
   */
  private bool $attached = FALSE;

  /**
   * Guards against log entries written while recording a log entry.
   */
  private bool $logging = FALSE;

  public function __construct(
    private readonly InspectionContext $context,
    #[Autowire(service: 'logger.log_message_parser')]
    private readonly LogMessageParserInterface $parser,
    #[Autowire(service: 'logger.factory')]
    private readonly LoggerChannelFactoryInterface $loggerFactory,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function start(Recording $recording): void {
    $recording->data['logs'] = ['entries' => [], 'total' => 0, 'dropped' => 0, 'by_level' => []];
    if (!$this->attached) {
      $this->loggerFactory->addLogger($this);
      $this->attached = TRUE;
    }
  }

  /**
   * {@inheritdoc}
   */
  public function stop(Recording $recording): void {
    // Nothing to detach: see the class documentation.
  }

  /**
   * {@inheritdoc}
   *
   * @param mixed $level
   *   The RFC 5424 level.
   * @param string|\Stringable $message
   *   The message, with placeholders.
   * @param array<string, mixed> $context
   *   The context, including placeholder values.
   */
  public function log($level, string|\Stringable $message, array $context = []): void {
    $recording = $this->context->recording;
    if ($recording === NULL || $this->logging || !isset($recording->data['logs'])) {
      return;
    }
    $this->logging = TRUE;
    try {
      $logs = &$recording->data['logs'];
      $logs['total']++;
      $level = is_int($level) ? $level : RfcLogLevel::INFO;
      $logs['by_level'][$level] = ($logs['by_level'][$level] ?? 0) + 1;
      if (count($logs['entries']) >= self::MAX_ENTRIES) {
        $logs['dropped']++;
        return;
      }
      $text = $this->format((string) $message, $context);
      // A logged database exception ends with its query's values: none of a
      // query on the sessions table is kept, nor of any query when query
      // values are off.
      $exception = $context['exception'] ?? NULL;
      $text = DatabaseCollector::errorWithoutValues($recording, $text, $exception instanceof \Throwable ? $exception : NULL);
      $logs['entries'][] = [
        'channel' => RequestDescriber::truncate((string) ($context['channel'] ?? ''), 64),
        'level' => $level,
        'message' => RequestDescriber::truncate($text, 2048),
        'at' => $recording->sinceRequestStart(),
      ];
    }
    finally {
      $this->logging = FALSE;
    }
  }

  /**
   * Formats a message as plain text, the way the database log displays it.
   *
   * @param string $message
   *   The message with placeholders.
   * @param array<string, mixed> $context
   *   The context.
   */
  private function format(string $message, array $context): string {
    try {
      // A placeholder's value may be NULL (an empty field, say); it reads as
      // nothing, as in the database log. Anything that is not text is left
      // out rather than passed on to fail.
      $arguments = [];
      foreach ($this->parser->parseMessagePlaceholders($message, $context) as $name => $value) {
        if (is_scalar($value) || $value instanceof \Stringable) {
          $arguments[(string) $name] = $value;
        }
        elseif ($value === NULL) {
          $arguments[(string) $name] = '';
        }
      }
      $text = $arguments ? (string) new FormattableMarkup($message, $arguments) : $message;
      return Html::decodeEntities(strip_tags($text));
    }
    catch (\Throwable) {
      return $message;
    }
  }

  /**
   * {@inheritdoc}
   */
  public function export(Recording $recording): array {
    $logs = $recording->data['logs'] ?? NULL;
    if ($logs === NULL) {
      return [];
    }
    $problems = 0;
    foreach ($logs['by_level'] as $level => $count) {
      if ($level <= RfcLogLevel::WARNING) {
        $problems += $count;
      }
    }
    return $logs + ['problems' => $problems];
  }

}
