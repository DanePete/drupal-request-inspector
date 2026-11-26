<?php

declare(strict_types=1);

namespace Drupal\request_inspector;

/**
 * Builds the Server-Timing header for an inspected response.
 *
 * Browsers show these metrics in their developer tools' network panel, and
 * API clients can read them from the response headers. Only the inspected
 * developer's own responses get the header.
 *
 * @see https://www.w3.org/TR/server-timing/
 */
final class ServerTiming {

  /**
   * Returns the header value for a recording, as far as it has got.
   */
  public static function forRecording(Recording $recording): string {
    $metrics = [];
    $total = $recording->sinceRequestStart();
    $metrics[] = self::metric('total', $total, 'PHP, to response');
    if (isset($recording->request['started_ms'])) {
      $metrics[] = self::metric('boot', (float) $recording->request['started_ms'], 'Before inspection');
    }
    if (isset($recording->data['database'])) {
      $db = $recording->data['database'];
      $metrics[] = self::metric('db', round((float) $db['time'], 3), $db['count'] . ' queries');
    }
    if (isset($recording->data['http']) && $recording->data['http']['count'] > 0) {
      $http = $recording->data['http'];
      $metrics[] = self::metric('http', round((float) $http['time'], 3), $http['count'] . ' outbound calls');
    }
    $view = 0.0;
    foreach ($recording->data['events']['listeners'] ?? [] as $listener) {
      if ($listener['event'] === 'kernel.view') {
        $view += $listener['total'] / 1e6;
      }
    }
    if ($view > 0) {
      $metrics[] = self::metric('render', round($view, 3), 'Main content renderer');
    }
    $dpc = $recording->data['cache']['dpc']['header'] ?? NULL;
    if (is_string($dpc)) {
      $metrics[] = self::metric('dpc', NULL, 'Dynamic Page Cache: ' . $dpc);
    }
    $errors = $recording->data['errors']['total'] ?? 0;
    if ($errors > 0) {
      $metrics[] = self::metric('php', NULL, $errors . ' PHP errors or deprecations');
    }
    $metrics[] = self::metric('inspector', NULL, $recording->token);
    return implode(', ', $metrics);
  }

  /**
   * Formats one metric.
   *
   * @param string $name
   *   The metric name, a token.
   * @param float|null $duration
   *   The duration in milliseconds, if any.
   * @param string $description
   *   A description, sent as a quoted string.
   */
  public static function metric(string $name, ?float $duration, string $description): string {
    $metric = $name;
    if ($duration !== NULL) {
      $metric .= ';dur=' . number_format($duration, 1, '.', '');
    }
    // A quoted-string may hold printable ASCII other than " and \, which are
    // escaped; anything else is replaced, since headers are ASCII.
    $description = preg_replace('/[^\x20-\x7E]/u', '?', $description) ?? preg_replace('/[^\x20-\x7E]/', '?', $description) ?? '';
    $metric .= ';desc="' . addcslashes(substr($description, 0, 200), '"\\') . '"';
    return $metric;
  }

}
