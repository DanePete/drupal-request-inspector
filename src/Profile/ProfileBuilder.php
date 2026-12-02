<?php

declare(strict_types=1);

namespace Drupal\request_inspector\Profile;

use Drupal\Component\Utility\Bytes;
use Drupal\request_inspector\Event\ProfileCollectedEvent;
use Drupal\request_inspector\Recording;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Assembles a finished recording into the profile that is stored.
 *
 * It adds the highlights (the few things most worth a developer's attention),
 * lets other modules add sections, and enforces the hard cap on stored size:
 * when a profile is too big, detail is given up in a fixed order, least
 * useful first, and the profile says what was left out.
 */
final class ProfileBuilder {

  /**
   * The profile format version.
   */
  public const int VERSION = 1;

  /**
   * A request slower than this, in milliseconds, is highlighted.
   */
  private const float SLOW_REQUEST_MS = 1000.0;

  /**
   * A request with more queries than this is highlighted.
   */
  private const int MANY_QUERIES = 200;

  /**
   * A request with more duplicate queries than this is highlighted.
   */
  private const int MANY_DUPLICATES = 10;

  public function __construct(
    #[Autowire(service: 'event_dispatcher')]
    private readonly EventDispatcherInterface $eventDispatcher,
  ) {}

  /**
   * Builds the profile of a recording.
   *
   * @param \Drupal\request_inspector\Recording $recording
   *   The finished recording.
   * @param array<string, array<string, mixed>> $sections
   *   The collectors' exported sections.
   *
   * @return array<string, mixed>
   *   The profile.
   */
  public function build(Recording $recording, array $sections): array {
    $timing = $recording->data['timing'] ?? [];
    $created = (int) $recording->startedAt;
    $profile = [
      'version' => self::VERSION,
      'token' => $recording->token,
      'uid' => $recording->uid,
      'mode' => $recording->mode,
      'created' => $created,
      // When the request arrived, to the microsecond: a page and its AJAX,
      // BigPipe or asset requests often share a second, and the list and the
      // pruning must put them in the order they happened.
      'started' => round($recording->requestTime, 6),
      'expires' => $created + (int) $recording->limit('profile_lifetime'),
      'request' => $recording->request,
      'response' => $recording->response,
      'timing' => [
        'total' => (float) ($timing['handled'] ?? $timing['finished'] ?? $recording->sinceRequestStart()),
        'finished' => (float) ($timing['finished'] ?? $recording->sinceRequestStart()),
        'boot' => (float) ($recording->request['started_ms'] ?? 0),
      ],
      'memory' => [
        'start' => $recording->memoryStart,
        'peak' => (int) ($timing['memory_peak'] ?? memory_get_peak_usage()),
        'limit' => (string) ini_get('memory_limit'),
      ],
      'sections' => $sections,
      'notes' => $recording->notes,
      'custom' => [],
      'truncated' => [],
    ];
    // Every secret the request carried, wherever it ended up: a query's
    // values, a cache ID, a log line, an error, an outbound URL. Before
    // subscribers see the capture, and again in what they add to it.
    $secrets = $recording->secretList();
    $profile = self::scrub($profile, $secrets);
    if ($recording->mode === Recording::MODE_REQUEST) {
      $event = new ProfileCollectedEvent($profile);
      $this->eventDispatcher->dispatch($event);
      $profile['custom'] = self::scrub($event->getSections(), $secrets);
    }
    $profile['highlights'] = self::highlights($profile);
    // The summary is taken from the whole capture, before anything is left
    // out to fit the size limit, and is small enough to always be kept.
    $summary = self::summary($profile);
    $profile = self::enforceSize($profile, (int) $recording->limit('max_profile_size') - strlen(serialize($summary)));
    $profile['summary'] = $summary;
    return $profile;
  }

  /**
   * Replaces every occurrence of some secrets, anywhere in a capture.
   *
   * Values, cache IDs, log lines, errors and URLs are scrubbed throughout;
   * an SQL statement (any value under the key "sql") only in its string
   * literals, so that it stays readable.
   *
   * @param array<mixed> $data
   *   The capture, or part of it.
   * @param list<string> $secrets
   *   The secrets, longest first.
   *
   * @return array<mixed>
   *   The data without them.
   */
  public static function scrub(array $data, array $secrets): array {
    if ($secrets === []) {
      return $data;
    }
    array_walk_recursive($data, static function (mixed &$value, int|string $key) use ($secrets): void {
      if (is_string($value) && $value !== '') {
        // An SQL statement keeps its identifiers and keywords: only its
        // string literals can hold a value.
        $value = $key === 'sql' ? RequestDescriber::scrubSql($value, $secrets) : RequestDescriber::scrub($value, $secrets);
      }
    });
    return $data;
  }

  /**
   * Picks out what is most worth a developer's attention.
   *
   * @param array<string, mixed> $profile
   *   The profile.
   *
   * @return list<array{code: string, severity: string, args: array<string, string|int|float>}>
   *   Highlights, most serious first.
   */
  public static function highlights(array $profile): array {
    $highlights = [];
    $add = static function (string $code, string $severity, array $args = []) use (&$highlights): void {
      $highlights[] = ['code' => $code, 'severity' => $severity, 'args' => $args];
    };
    $sections = $profile['sections'];

    $errors = $sections['errors'] ?? [];
    if (!empty($errors['fatal'])) {
      $add('php.fatal', 'problem', ['@message' => (string) $errors['fatal']['message']]);
    }
    foreach ($errors['exceptions'] ?? [] as $exception) {
      if (($exception['status'] ?? 500) >= 500) {
        $add('php.exception', 'problem', ['@class' => (string) $exception['class']]);
        break;
      }
    }
    // Errors silenced with @ were expected by the code that raised them, as
    // core's asset controller expects its @stat() warnings.
    $problems = 0;
    foreach (['error', 'warning', 'notice'] as $kind) {
      $problems += (int) ($errors['counts'][$kind] ?? 0) - (int) ($errors['suppressed'][$kind] ?? 0);
    }
    if ($problems > 0) {
      $add('php.errors', 'warning', ['@count' => $problems]);
    }
    if (($errors['drupal_12'] ?? 0) > 0) {
      $add('php.drupal_12', 'warning', ['@count' => (int) $errors['drupal_12']]);
    }
    elseif (($errors['counts']['deprecation'] ?? 0) > 0) {
      $add('php.deprecations', 'info', ['@count' => (int) $errors['counts']['deprecation']]);
    }

    $verdicts = $sections['cache']['explanation']['verdicts'] ?? [];
    if (($verdicts['dpc']['status'] ?? '') === 'not_stored' && !in_array($verdicts['dpc']['code'] ?? '', [
      'dpc.response_policy',
      'dpc.plain_response',
      'dpc.subrequest',
    ], TRUE)) {
      $add('cache.dpc_not_stored', 'problem');
    }
    elseif (($verdicts['dpc']['code'] ?? '') === 'dpc.response_policy') {
      foreach ($sections['cache']['explanation']['findings'] ?? [] as $finding) {
        if ($finding['code'] === 'cache.kill_switch') {
          $add('cache.kill_switch', 'warning');
          break;
        }
      }
    }

    $db = $sections['database'] ?? [];
    if (($db['failures'] ?? []) !== []) {
      $add('db.failed', 'problem', ['@count' => count($db['failures'])]);
    }
    if (($db['count'] ?? 0) > self::MANY_QUERIES) {
      $add('db.many', 'warning', ['@count' => (int) $db['count']]);
    }
    $repeated = array_values(array_filter($db['repeated'] ?? [], static fn (array $shape) => empty($shape['infrastructure'])));
    if ($repeated !== []) {
      $add('db.repeated', 'warning', ['@count' => (int) $repeated[0]['count']]);
    }
    if (($db['duplicate_count'] ?? 0) >= self::MANY_DUPLICATES) {
      $add('db.duplicates', 'warning', ['@count' => (int) $db['duplicate_count']]);
    }
    if (($db['slow_count'] ?? 0) > 0) {
      $add('db.slow', 'warning', ['@count' => (int) $db['slow_count'], '@ms' => (float) $db['slow_threshold']]);
    }

    $http = $sections['http'] ?? [];
    if (($http['failed_count'] ?? 0) > 0) {
      $add('http.failed', 'problem', ['@count' => (int) $http['failed_count']]);
    }
    if (($http['slow_count'] ?? 0) > 0) {
      $add('http.slow', 'warning', ['@count' => (int) $http['slow_count'], '@ms' => (float) $http['slow_threshold']]);
    }
    $longTimeout = count(array_filter($http['calls'] ?? [], static fn (array $call) => !empty($call['long_timeout'])));
    if ($longTimeout > 0) {
      $add('http.long_timeout', 'warning', ['@count' => $longTimeout]);
    }

    if (($sections['logs']['problems'] ?? 0) > 0) {
      $add('logs.problems', 'warning', ['@count' => (int) $sections['logs']['problems']]);
    }
    if ($profile['timing']['total'] > self::SLOW_REQUEST_MS) {
      $add('time.slow', 'warning', ['@ms' => round($profile['timing']['total'])]);
    }
    // "-1" means no limit; Bytes::toNumber() would drop the sign and read it
    // as one byte.
    $limit = trim($profile['memory']['limit']) === '-1' ? 0 : Bytes::toNumber($profile['memory']['limit']);
    if ($limit > 0 && $profile['memory']['peak'] > 0.75 * $limit) {
      $add('memory.high', 'warning', ['@percent' => (int) round(100 * $profile['memory']['peak'] / $limit)]);
    }
    $order = ['problem' => 0, 'warning' => 1, 'info' => 2];
    usort($highlights, static fn (array $a, array $b) => $order[$a['severity']] <=> $order[$b['severity']]);
    return $highlights;
  }

  /**
   * Gives up detail, least useful first, until the profile fits.
   *
   * @param array<string, mixed> $profile
   *   The profile.
   * @param int $maxSize
   *   The most bytes the serialized profile may take.
   *
   * @return array<string, mixed>
   *   The profile, with "truncated" listing what was left out.
   */
  public static function enforceSize(array $profile, int $maxSize): array {
    $steps = [
      'query_arguments' => static function (array &$p): void {
        foreach ($p['sections']['database']['queries'] ?? [] as $i => $query) {
          $p['sections']['database']['queries'][$i]['args'] = NULL;
        }
      },
      'stacks' => static function (array &$p): void {
        foreach (['database' => 'queries', 'http' => 'calls', 'errors' => 'entries'] as $section => $list) {
          foreach ($p['sections'][$section][$list] ?? [] as $i => $item) {
            $p['sections'][$section][$list][$i]['stack'] = array_slice($item['stack'] ?? [], 0, 1);
          }
        }
        $p['sections']['events']['timeline'] = [];
      },
      'queries' => static function (array &$p): void {
        $queries = $p['sections']['database']['queries'] ?? [];
        if (count($queries) > 200) {
          // Keep the slowest, in their original order.
          $keep = array_column($queries, 'ms', 'index');
          arsort($keep);
          $keep = array_flip(array_slice(array_keys($keep), 0, 200));
          $p['sections']['database']['queries'] = array_values(array_filter($queries, static fn (array $query) => isset($keep[$query['index']])));
        }
      },
      'lists' => static function (array &$p): void {
        foreach ([
          'database' => 'queries',
          'logs' => 'entries',
          'errors' => 'entries',
          'cache' => 'nodes',
          'events' => 'listeners',
        ] as $section => $list) {
          if (isset($p['sections'][$section][$list]) && count($p['sections'][$section][$list]) > 50) {
            $p['sections'][$section][$list] = array_slice($p['sections'][$section][$list], 0, 50, TRUE);
          }
        }
        $p['custom'] = [];
      },
      'details' => static function (array &$p): void {
        foreach (array_keys($p['sections']) as $section) {
          if ($section !== 'cache') {
            $p['sections'][$section] = array_filter($p['sections'][$section], static fn ($value) => !is_array($value));
          }
        }
        $p['sections']['cache'] = ['explanation' => $p['sections']['cache']['explanation'] ?? []];
        $p['request']['headers'] = [];
        $p['response']['headers'] = [];
      },
      'explanation_items' => static function (array &$p): void {
        // A finding can name up to 1,500 parts of the page; keep the first
        // few of each, with how many there were.
        foreach ($p['sections']['cache']['explanation']['findings'] ?? [] as $i => $finding) {
          $items = $finding['items'] ?? [];
          if (count($items) > 10) {
            $p['sections']['cache']['explanation']['findings'][$i]['items'] = array_slice($items, 0, 10);
            $p['sections']['cache']['explanation']['findings'][$i]['items_total'] = count($items);
          }
        }
      },
      'everything' => static function (array &$p): void {
        // The last resort: what the request was, and nothing else. The
        // limit is a promise.
        $p['sections'] = [];
        $p['custom'] = [];
        $p['notes'] = array_slice($p['notes'] ?? [], 0, 10);
        $p['highlights'] = array_slice($p['highlights'] ?? [], 0, 20);
        $request = ['method', 'uri', 'kind', 'carrier', 'route', 'controller'];
        $response = ['status', 'content_type', 'size', 'class'];
        $p['request'] = array_intersect_key($p['request'] ?? [], array_flip($request));
        $p['response'] = array_intersect_key($p['response'] ?? [], array_flip($response));
      },
    ];
    foreach ($steps as $name => $step) {
      if (strlen(serialize($profile)) <= $maxSize) {
        break;
      }
      $step($profile);
      $profile['truncated'][] = $name;
    }
    return $profile;
  }

  /**
   * Adds the anonymous check's result to a profile, within the size limit.
   *
   * The check's own capture was cut to the limit, and so was the profile it
   * is added to; together they could take up to twice the limit. The check
   * gives up detail first (the details of its cache section, then all but
   * the first few parts each finding names, then the findings), keeping its
   * verdicts; if that is not enough, the profile gives up detail as when it
   * was built.
   *
   * @param array<string, mixed> $profile
   *   The profile, with its summary.
   * @param array<string, mixed> $probe
   *   What is kept of the check.
   * @param int $maxSize
   *   The most bytes the serialized profile may take.
   *
   * @return array<string, mixed>
   *   The profile, with the check under "probe".
   */
  public static function addProbe(array $profile, array $probe, int $maxSize): array {
    $steps = [
      static fn (array $probe): array => $probe,
      static function (array $probe): array {
        $probe['sections']['cache'] = ['explanation' => $probe['sections']['cache']['explanation'] ?? []];
        $probe['truncated'] = ['details'];
        return $probe;
      },
      static function (array $probe): array {
        foreach ($probe['sections']['cache']['explanation']['findings'] ?? [] as $i => $finding) {
          $items = $finding['items'] ?? [];
          if (count($items) > 10) {
            $probe['sections']['cache']['explanation']['findings'][$i]['items'] = array_slice($items, 0, 10);
            $probe['sections']['cache']['explanation']['findings'][$i]['items_total'] = count($items);
          }
        }
        return $probe;
      },
      static function (array $probe): array {
        $probe['sections']['cache']['explanation']['findings'] = [];
        return $probe;
      },
    ];
    foreach ($steps as $step) {
      $probe = $step($probe);
      $profile['probe'] = $probe;
      if (strlen(serialize($profile)) <= $maxSize) {
        return $profile;
      }
    }
    $summary = $profile['summary'] ?? [];
    unset($profile['summary'], $profile['probe']);
    $profile = self::enforceSize($profile, $maxSize - strlen(serialize(['summary' => $summary, 'probe' => $probe])));
    $profile['truncated'] = array_values(array_unique($profile['truncated'] ?? []));
    $profile['summary'] = $summary;
    $profile['probe'] = $probe;
    return $profile;
  }

  /**
   * Returns the small summary listed on the captured requests page.
   *
   * @param array<string, mixed> $profile
   *   The profile.
   *
   * @return array<string, mixed>
   *   The summary.
   */
  public static function summary(array $profile): array {
    $severities = array_count_values(array_column($profile['highlights'], 'severity'));
    return [
      'token' => $profile['token'],
      'created' => $profile['created'],
      'started' => (float) ($profile['started'] ?? $profile['created']),
      'expires' => $profile['expires'],
      'method' => (string) ($profile['request']['method'] ?? ''),
      'uri' => RequestDescriber::truncate((string) ($profile['request']['uri'] ?? ''), 300),
      'kind' => (string) ($profile['request']['kind'] ?? ''),
      'parent' => $profile['request']['parent'] ?? NULL,
      'route' => $profile['request']['route'] ?? NULL,
      'status' => $profile['response']['status'] ?? NULL,
      'total' => round((float) $profile['timing']['total'], 1),
      'queries' => (int) ($profile['sections']['database']['count'] ?? 0),
      'query_time' => round((float) ($profile['sections']['database']['time'] ?? 0), 1),
      'http' => (int) ($profile['sections']['http']['count'] ?? 0),
      'dpc' => (string) ($profile['sections']['cache']['explanation']['verdicts']['dpc']['status'] ?? ''),
      'problems' => (int) ($severities['problem'] ?? 0),
      'warnings' => (int) ($severities['warning'] ?? 0),
    ];
  }

}
