<?php

declare(strict_types=1);

namespace Drupal\Tests\request_inspector\Unit;

use Drupal\request_inspector\Event\ProfileCollectedEvent;
use Drupal\request_inspector\Profile\ProfileBuilder;
use Drupal\request_inspector\Recording;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * Tests assembling, highlighting and capping profiles.
 */
#[CoversClass(ProfileBuilder::class)]
#[CoversClass(ProfileCollectedEvent::class)]
#[Group('request_inspector')]
final class ProfileBuilderTest extends UnitTestCase {

  /**
   * Returns a recording with limits.
   */
  private static function recording(int $maxSize = 1048576): Recording {
    $recording = new Recording('acme0123456789northwind', 3, Recording::MODE_REQUEST, microtime(TRUE), [
      'max_profile_size' => $maxSize,
      'profile_lifetime' => 3600,
    ]);
    $recording->request = ['method' => 'GET', 'uri' => '/acme', 'kind' => 'page'];
    $recording->response = ['status' => 200];
    return $recording;
  }

  /**
   * Returns sections that trigger many highlights.
   *
   * @return array<string, array<string, mixed>>
   *   Sections.
   */
  private static function noisySections(): array {
    return [
      'errors' => [
        'fatal' => ['message' => 'Allowed memory size exhausted'],
        'exceptions' => [['class' => 'LogicException', 'status' => NULL]],
        'counts' => ['error' => 1, 'warning' => 2, 'notice' => 0, 'deprecation' => 5],
        'drupal_12' => 3,
      ],
      'cache' => [
        'explanation' => ['verdicts' => ['dpc' => ['status' => 'not_stored', 'code' => 'dpc.poor_cacheability']]],
      ],
      'database' => [
        'count' => 250,
        'failures' => [4],
        'repeated' => [['count' => 40]],
        'duplicate_count' => 12,
        'slow_count' => 2,
        'slow_threshold' => 50.0,
      ],
      'http' => [
        'failed_count' => 1,
        'slow_count' => 1,
        'slow_threshold' => 1000.0,
        'calls' => [['long_timeout' => TRUE], ['long_timeout' => FALSE]],
      ],
      'logs' => ['problems' => 2],
    ];
  }

  /**
   * Tests building a profile, its highlights and its summary.
   */
  public function testBuild(): void {
    $dispatcher = new EventDispatcher();
    $dispatcher->addListener(ProfileCollectedEvent::class, static function (ProfileCollectedEvent $event): void {
      $event->addSection('acme', 'Acme stock calls', ['SKU', 'Cached'], [['acme-1', TRUE], ['acme-2', FALSE]]);
    });
    $profile = (new ProfileBuilder($dispatcher))->build(self::recording(), self::noisySections());
    $codes = array_column($profile['highlights'], 'code');
    foreach ([
      'php.fatal',
      'php.exception',
      'php.errors',
      'php.drupal_12',
      'cache.dpc_not_stored',
      'db.failed',
      'db.many',
      'db.repeated',
      'db.duplicates',
      'db.slow',
      'http.failed',
      'http.slow',
      'http.long_timeout',
      'logs.problems',
    ] as $code) {
      $this->assertContains($code, $codes);
    }
    $this->assertNotContains('php.deprecations', $codes, 'Drupal 12 removals replace the plain deprecation count.');
    $severities = array_column($profile['highlights'], 'severity');
    $this->assertSame($severities, array_merge(array_filter($severities, fn ($s) => $s === 'problem'), array_filter($severities, fn ($s) => $s === 'warning'), array_filter($severities, fn ($s) => $s === 'info')), 'Problems come first.');

    $this->assertSame([
      'acme' => [
        'label' => 'Acme stock calls',
        'header' => ['SKU', 'Cached'],
        'rows' => [['acme-1', 'TRUE'], ['acme-2', 'FALSE']],
      ],
    ], $profile['custom']);
    $this->assertSame(ProfileBuilder::VERSION, $profile['version']);
    $this->assertSame($profile['created'] + 3600, $profile['expires']);
    $summary = $profile['summary'];
    $this->assertSame('acme0123456789northwind', $summary['token']);
    $this->assertSame(250, $summary['queries']);
    $this->assertSame('not_stored', $summary['dpc']);
    $this->assertGreaterThan(0, $summary['problems']);
  }

  /**
   * Tests that the cache layer's one-by-one reads are not called N+1.
   */
  public function testInfrastructureRepeatsNotHighlighted(): void {
    $builder = new ProfileBuilder(new EventDispatcher());
    $cacheOnly = ['database' => ['count' => 20, 'repeated' => [['count' => 9, 'infrastructure' => TRUE]]]];
    $this->assertNotContains('db.repeated', array_column($builder->build(self::recording(), $cacheOnly)['highlights'], 'code'));
    $both = [
      'database' => [
        'count' => 20,
        'repeated' => [
          ['count' => 9, 'infrastructure' => TRUE],
          ['count' => 7, 'infrastructure' => FALSE],
        ],
      ],
    ];
    $highlights = $builder->build(self::recording(), $both)['highlights'];
    $this->assertSame(['@count' => 7], $highlights[array_search('db.repeated', array_column($highlights, 'code'), TRUE)]['args']);
  }

  /**
   * Tests a quiet request: no highlights at all.
   */
  public function testQuiet(): void {
    $profile = (new ProfileBuilder(new EventDispatcher()))->build(self::recording(), ['database' => ['count' => 3]]);
    $this->assertSame([], $profile['highlights']);
    $this->assertSame(0, $profile['summary']['problems']);
  }

  /**
   * Tests that a profile over the cap gives up detail in order.
   */
  public function testSizeCap(): void {
    $queries = [];
    for ($i = 0; $i < 600; $i++) {
      $queries[] = [
        'index' => $i,
        'sql' => 'SELECT * FROM {acme_order} WHERE id = :id',
        'args' => [':id' => str_repeat('x', 150)],
        'ms' => $i % 7,
        'stack' => array_fill(0, 10, [
          'call' => 'Drupal\acme_orders\OrderRepository::load',
          'at' => 'modules/custom/acme_orders/src/OrderRepository.php:40',
        ]),
      ];
    }
    $sections = [
      'database' => ['count' => 600, 'queries' => $queries],
      'cache' => ['explanation' => ['verdicts' => []]],
    ];

    $roomy = (new ProfileBuilder(new EventDispatcher()))->build(self::recording(8388608), $sections);
    $this->assertSame([], $roomy['truncated']);

    $tight = (new ProfileBuilder(new EventDispatcher()))->build(self::recording(150000), $sections);
    $this->assertSame(['query_arguments', 'stacks', 'queries'], $tight['truncated']);
    $this->assertLessThanOrEqual(150000, strlen(serialize($tight)), 'The stored capture, summary included, fits.');
    $this->assertCount(200, $tight['sections']['database']['queries']);
    $this->assertNull($tight['sections']['database']['queries'][0]['args']);
    $this->assertCount(1, $tight['sections']['database']['queries'][0]['stack']);
    $this->assertSame(600, $tight['sections']['database']['count'], 'Totals survive.');

    // However small the limit, it holds.
    foreach ([4000, 2000, 1500] as $cap) {
      $small = (new ProfileBuilder(new EventDispatcher()))->build(self::recording($cap), $sections);
      $this->assertLessThanOrEqual($cap, strlen(serialize($small)), "A $cap-byte limit holds.");
      $this->assertSame(600, $small['summary']['queries'], 'The summary is taken before anything is left out.');
    }

    // When no step that keeps sections is enough, the last resort keeps only
    // what the request was.
    $stubborn = ['logs' => ['count' => 1, 'text' => str_repeat('acme ', 2000)]];
    $last = (new ProfileBuilder(new EventDispatcher()))->build(self::recording(2000), $stubborn);
    $this->assertSame('everything', end($last['truncated']));
    $this->assertSame([], $last['sections']);
    $this->assertLessThanOrEqual(2000, strlen(serialize($last)));
  }

  /**
   * Tests adding the anonymous check to a capture already cut to the limit.
   *
   * Each was cut to the limit on its own; together they must still fit.
   */
  public function testSizeCapWithAnonymousCheck(): void {
    $queries = array_map(static fn (int $i) => [
      'index' => $i,
      'sql' => 'SELECT * FROM {acme_order} WHERE id = :id',
      'args' => [':id' => str_repeat('x', 150)],
      'ms' => 1,
      'stack' => [],
    ], range(0, 299));
    $profile = (new ProfileBuilder(new EventDispatcher()))->build(self::recording(65536), [
      'database' => ['count' => 300, 'queries' => $queries],
      'cache' => ['explanation' => ['verdicts' => []]],
    ]);
    $this->assertLessThanOrEqual(65536, strlen(serialize($profile)));
    $nodes = array_fill(0, 200, ['keys' => ['acme', 'part'], 'own' => ['tags' => array_fill(0, 20, 'acme_catalogue')]]);
    $probe = [
      'probe_path' => '/acme',
      'sections' => [
        'cache' => [
          'nodes' => $nodes,
          'explanation' => ['verdicts' => ['dpc' => ['status' => 'stored', 'code' => 'dpc.stored']], 'findings' => []],
        ],
      ],
    ];

    // Room for all of it: kept whole.
    $roomy = ProfileBuilder::addProbe($profile, $probe, 8388608);
    $this->assertSame($probe, $roomy['probe']);
    // Not enough room: the check keeps its verdicts, the limit holds, and
    // the capture and its summary are as they were where they fit.
    foreach ([65536, 40000, 4000] as $cap) {
      $tight = ProfileBuilder::addProbe($profile, $probe, $cap);
      $this->assertLessThanOrEqual($cap, strlen(serialize($tight)), "A $cap-byte limit holds.");
      $this->assertSame('stored', $tight['probe']['sections']['cache']['explanation']['verdicts']['dpc']['status']);
      $this->assertSame($profile['summary'], $tight['summary']);
      $this->assertSame(array_values(array_unique($tight['truncated'])), $tight['truncated']);
    }
  }

  /**
   * Tests a capture whose cacheability explanation alone is over the cap.
   *
   * A finding can name up to 1,500 parts of the page.
   */
  public function testSizeCapExplanation(): void {
    $items = array_map(static fn (int $i) => [
      'subject' => ['kind' => 'other', 'keys' => 'acme:part:' . $i],
      'because' => [['what' => 'type', 'name' => 'html_tag', 'arg' => str_repeat('n', 40)]],
    ], range(1, 1500));
    $findings = [];
    foreach (['dpc.max_age', 'dpc.context', 'page_cache.ignores_max_age'] as $code) {
      $findings[] = ['code' => $code, 'severity' => 'problem', 'layer' => 'dpc', 'args' => [], 'items' => $items];
    }
    $sections = ['cache' => ['explanation' => ['verdicts' => [], 'findings' => $findings]]];
    $this->assertGreaterThan(65536, strlen(serialize($sections)));

    $profile = (new ProfileBuilder(new EventDispatcher()))->build(self::recording(65536), $sections);
    $this->assertContains('explanation_items', $profile['truncated']);
    $this->assertLessThanOrEqual(65536, strlen(serialize($profile)));
    $kept = $profile['sections']['cache']['explanation']['findings'][0];
    $this->assertCount(10, $kept['items']);
    $this->assertSame(1500, $kept['items_total']);
  }

  /**
   * Tests that custom sections are capped.
   */
  public function testCustomSectionCap(): void {
    $event = new ProfileCollectedEvent([]);
    $event->addSection('acme', 'Acme', ['N'], array_map(static fn ($n) => [$n, NULL, 1.5], range(1, 600)));
    $sections = $event->getSections();
    $this->assertCount(500, $sections['acme']['rows']);
    $this->assertSame(['1', '', '1.5'], $sections['acme']['rows'][0]);
  }

  /**
   * Tests that a registered secret is removed wherever it ended up.
   *
   * In a query's values (core's route cache ID holds the query string), a
   * log line, the payload subscribers are handed, and what they add.
   */
  public function testSecretsScrubbedEverywhere(): void {
    $recording = self::recording();
    $recording->addSecret('northwind-key-value');
    $recording->addSecret('abc');
    $this->assertSame(['northwind-key-value'], $recording->secretList(), 'Values too short to look for are not kept.');
    $sections = [
      'database' => [
        'count' => 1,
        'queries' => [['args' => [':cid' => 'route:[query_parameters]=api_key=northwind-key-value&page=2:/acme']]],
      ],
      'logs' => ['entries' => [['message' => 'Key northwind-key-value was used.']]],
    ];
    $seen = NULL;
    $dispatcher = new EventDispatcher();
    $dispatcher->addListener(ProfileCollectedEvent::class, static function (ProfileCollectedEvent $event) use (&$seen): void {
      $seen = serialize($event->profile);
      $event->addSection('acme', 'Acme', ['Key'], [['northwind-key-value']]);
    });
    $profile = (new ProfileBuilder($dispatcher))->build($recording, $sections);
    $this->assertStringNotContainsString('northwind-key-value', (string) $seen);
    $this->assertStringNotContainsString('northwind-key-value', serialize($profile));
    $this->assertSame('route:[query_parameters]=api_key=[redacted]&page=2:/acme', $profile['sections']['database']['queries'][0]['args'][':cid']);
    $this->assertSame('Key [redacted] was used.', $profile['sections']['logs']['entries'][0]['message']);
    $this->assertSame([['[redacted]']], $profile['custom']['acme']['rows']);
  }

  /**
   * Tests both directions: secrets leave values, SQL keeps its columns.
   *
   * A secret that is also a word, such as a column name, is removed from
   * query values and cache IDs, but never from a statement's identifiers.
   */
  public function testSqlStaysReadable(): void {
    $recording = self::recording();
    $recording->addSecret('created');
    $sql = 'SELECT "cid", "data", "created" FROM "cache_data" WHERE "cid" IN ( :cids__0 )';
    $sections = [
      'database' => [
        'count' => 1,
        'queries' => [['sql' => $sql, 'args' => [':cids__0' => 'route:[query_parameters]=sort=created']]],
        'repeated' => [['sql' => $sql, 'count' => 6, 'infrastructure' => TRUE]],
      ],
    ];
    $profile = (new ProfileBuilder(new EventDispatcher()))->build($recording, $sections);
    $this->assertSame($sql, $profile['sections']['database']['queries'][0]['sql']);
    $this->assertSame($sql, $profile['sections']['database']['repeated'][0]['sql']);
    $this->assertSame('route:[query_parameters]=sort=[redacted]', $profile['sections']['database']['queries'][0]['args'][':cids__0']);
  }

}
