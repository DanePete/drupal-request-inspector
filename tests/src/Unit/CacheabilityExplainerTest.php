<?php

declare(strict_types=1);

namespace Drupal\Tests\request_inspector\Unit;

use Drupal\request_inspector\Cache\CacheabilityExplainer;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the rules that explain what each cache layer did.
 */
#[CoversClass(CacheabilityExplainer::class)]
#[Group('request_inspector')]
final class CacheabilityExplainerTest extends UnitTestCase {

  /**
   * Returns a cache section for a logged-in GET request, with overrides.
   *
   * @param array<string, mixed> $overrides
   *   Values to replace, deeply.
   *
   * @return array<string, mixed>
   *   The cache section.
   */
  private static function cache(array $overrides = []): array {
    $base = [
      'observation' => 'full',
      'nodes' => [],
      'sources' => [],
      'placeholders' => [],
      'kill_switch' => [],
      'kill_switch_available' => TRUE,
      'main_content' => NULL,
      'page' => NULL,
      'final' => self::metadata(-1, ['languages:language_interface', 'theme', 'user.permissions']),
      'dpc' => [
        'enabled' => TRUE,
        'header' => 'MISS',
        'cacheable_response' => TRUE,
        'decision' => [
          'max-age' => -1,
          'max_age_zero' => FALSE,
          'contexts' => ['languages:language_interface', 'theme', 'user.permissions'],
          'high_contexts' => [],
          'high_tags' => [],
          'tag_count' => 3,
        ],
        'request_policy' => ['result' => NULL, 'rules' => []],
        'response_policy' => ['result' => NULL, 'rules' => []],
      ],
      'page_cache' => [
        'enabled' => TRUE,
        'request_policy' => [
          'result' => 'deny',
          'rules' => [['class' => 'Drupal\Core\PageCache\RequestPolicy\NoSessionOpen', 'result' => 'deny']],
        ],
        'response_policy' => ['result' => NULL, 'rules' => []],
        'cacheable_response' => TRUE,
        'binary_or_streamed' => FALSE,
        'status' => 200,
        'expires' => 280000000,
        'request_time' => 1764000000,
      ],
      'request' => [
        'method' => 'GET',
        'cacheable_method' => TRUE,
        'query_args' => [],
        'route' => 'acme.catalogue',
        'anonymous' => FALSE,
      ],
      'headers' => ['cache-control' => 'must-revalidate, no-cache, private'],
      'settings' => [
        'browser_max_age' => 0,
        'ttl_4xx' => 3600,
        'conditions' => ['max-age' => 0, 'contexts' => ['session', 'user'], 'tags' => []],
        'big_pipe' => FALSE,
      ],
    ];
    return array_replace_recursive($base, $overrides);
  }

  /**
   * Returns flagged cacheability metadata.
   *
   * @param int $maxAge
   *   The max-age.
   * @param list<string> $contexts
   *   The contexts.
   * @param list<string> $high
   *   The high-cardinality contexts among them.
   *
   * @return array<string, mixed>
   *   The metadata.
   */
  private static function metadata(int $maxAge, array $contexts = [], array $high = []): array {
    return [
      'max-age' => $maxAge,
      'contexts' => $contexts,
      'tags' => [],
      'tag_count' => 7,
      'high_tags' => [],
      'max_age_zero' => $maxAge === 0,
      'high_contexts' => $high,
    ];
  }

  /**
   * Returns a node.
   *
   * @param string $id
   *   The block ID.
   * @param int|null $parent
   *   The parent node.
   * @param array<string, mixed> $bubbled
   *   Bubbled metadata.
   * @param array<string, mixed>|null $own
   *   Own metadata.
   * @param string $phase
   *   The phase.
   *
   * @return array<string, mixed>
   *   The node.
   */
  private static function node(string $id, ?int $parent, array $bubbled, ?array $own = NULL, string $phase = 'page'): array {
    return [
      'keys' => ['entity_view', 'block', $id],
      'parent' => $parent,
      'state' => 'miss',
      'phase' => $phase,
      'own' => $own ?? self::metadata(-1),
      'bubbled' => $bubbled,
      'subject' => ['kind' => 'block', 'id' => $id, 'label' => ucfirst($id), 'region' => 'content'],
    ];
  }

  /**
   * Returns the codes of the findings, in order.
   *
   * @param array<string, mixed> $explanation
   *   An explanation.
   *
   * @return list<string>
   *   The codes.
   */
  private static function codes(array $explanation): array {
    return array_column($explanation['findings'], 'code');
  }

  /**
   * Returns the first finding with a code.
   *
   * @param array<string, mixed> $explanation
   *   An explanation.
   * @param string $code
   *   The code.
   *
   * @return array<string, mixed>
   *   The finding.
   */
  private function finding(array $explanation, string $code): array {
    foreach ($explanation['findings'] as $finding) {
      if ($finding['code'] === $code) {
        return $finding;
      }
    }
    $this->fail("No finding $code among " . implode(', ', self::codes($explanation)));
  }

  /**
   * Tests that Dynamic Page Cache's own header is the verdict.
   *
   * @param string|null $header
   *   The X-Drupal-Dynamic-Cache header.
   * @param string $status
   *   The expected status.
   * @param string $code
   *   The expected code.
   */
  #[DataProvider('providerDynamicPageCacheHeaders')]
  public function testDynamicPageCacheHeaders(?string $header, string $status, string $code): void {
    $explanation = CacheabilityExplainer::explain(self::cache(['dpc' => ['header' => $header]]));
    $this->assertSame($status, $explanation['verdicts']['dpc']['status']);
    $this->assertSame($code, $explanation['verdicts']['dpc']['code']);
  }

  /**
   * Provides Dynamic Page Cache headers and the verdicts they mean.
   *
   * @return array<string, array{string|null, string, string}>
   *   Test cases.
   */
  public static function providerDynamicPageCacheHeaders(): array {
    return [
      'hit' => ['HIT', 'hit', 'dpc.hit'],
      'miss' => ['MISS', 'stored', 'dpc.stored'],
      'poor' => ['UNCACHEABLE (poor cacheability)', 'not_stored', 'dpc.poor_cacheability'],
      'request policy' => ['UNCACHEABLE (request policy)', 'not_stored', 'dpc.request_policy'],
      'response policy' => ['UNCACHEABLE (response policy)', 'not_stored', 'dpc.response_policy'],
      'no cacheability' => ['UNCACHEABLE (no cacheability)', 'not_stored', 'dpc.plain_response'],
      'not found' => ['UNCACHEABLE (404, sub-request: MISS)', 'not_stored', 'dpc.subrequest'],
      'forbidden, no sub-request header' => ['UNCACHEABLE (403)', 'not_stored', 'dpc.subrequest'],
      'missing' => [NULL, 'unknown', 'dpc.no_header'],
      'unexpected' => ['SOMETHING ELSE', 'unknown', 'dpc.other'],
    ];
  }

  /**
   * Tests a request answered before Dynamic Page Cache saw it, on Drupal 11.3.
   *
   * From Drupal 11.4 the header says so: "UNCACHEABLE (404, sub-request:
   * MISS)". Drupal 11.3 checks the response first and the request after, so
   * the same 404 carries "UNCACHEABLE (poor cacheability)" (core's 404 from
   * routing has max-age 0), and a 403 carries the error page's own verdict.
   * Neither is about this URL, which is never stored.
   *
   * @param string|null $header
   *   The header Drupal 11.3 sent.
   * @param string|null $before
   *   The header the response carried when it reached Dynamic Page Cache's
   *   response listener: the error page's own verdict, if there was one.
   * @param int $status
   *   The response status.
   * @param array<string, string> $finding
   *   The expected arguments of the dpc.subrequest finding.
   */
  #[DataProvider('providerAnsweredBeforeDynamicPageCache')]
  public function testAnsweredBeforeDynamicPageCache(?string $header, ?string $before, int $status, array $finding): void {
    $explanation = CacheabilityExplainer::explain(self::cache([
      'dpc' => [
        'header' => $header,
        'request_reached' => FALSE,
        'header_before' => $before,
        // Core's 404 from routing is not cacheable, and makes the error page
        // max-age 0 once it is added to it.
        'decision' => ['max-age' => $status === 404 ? 0 : -1, 'max_age_zero' => $status === 404],
      ],
      'page_cache' => ['status' => $status],
    ]));
    $verdict = $explanation['verdicts']['dpc'];
    $this->assertSame(
      ['not_stored', 'dpc.subrequest', ['@status' => (string) $status]],
      [$verdict['status'], $verdict['code'], $verdict['args']],
      (string) $header,
    );
    $findings = array_values(array_filter($explanation['findings'], static fn (array $item) => $item['code'] === 'dpc.subrequest'));
    $this->assertSame([$finding], array_column($findings, 'args'));
    // The header core sent is still shown, and said to be about the response.
    $legacy = array_values(array_filter($explanation['findings'], static fn (array $item) => $item['code'] === 'dpc.legacy_header'));
    $this->assertSame($header === NULL ? [] : [['@header' => $header]], array_column($legacy, 'args'));
    // Nothing about this URL's own cacheability is blamed.
    $this->assertNotContains('dpc.max_age', self::codes($explanation));
  }

  /**
   * Provides what Drupal 11.3 sends for requests answered before routing ends.
   *
   * @return array<string, array{string|null, string|null, int, array<string, string>}>
   *   Test cases.
   */
  public static function providerAnsweredBeforeDynamicPageCache(): array {
    return [
      '404 from routing' => ['UNCACHEABLE (poor cacheability)', 'MISS', 404, ['@status' => '404', '@sub' => 'MISS']],
      '403, error page stored' => ['MISS', 'MISS', 403, ['@status' => '403', '@sub' => 'MISS']],
      '403, error page served from the cache' => ['HIT', 'HIT', 403, ['@status' => '403', '@sub' => 'HIT']],
      'redirect, no sub-request' => ['UNCACHEABLE (no cacheability)', NULL, 302, ['@status' => '302', '@sub' => '']],
    ];
  }

  /**
   * Tests that Drupal 11.4's own header wins over what was recorded.
   */
  public function testAnsweredBeforeDynamicPageCacheOnNewerCore(): void {
    $explanation = CacheabilityExplainer::explain(self::cache([
      'dpc' => [
        'header' => 'UNCACHEABLE (404, sub-request: MISS)',
        'request_reached' => FALSE,
        'header_before' => 'MISS',
      ],
      'page_cache' => ['status' => 404],
    ]));
    $this->assertSame('dpc.subrequest', $explanation['verdicts']['dpc']['code']);
    $this->assertNotContains('dpc.legacy_header', self::codes($explanation));
    // A capture stored before the request was tracked is read as before.
    $older = CacheabilityExplainer::explain(self::cache(['dpc' => ['header' => 'UNCACHEABLE (poor cacheability)']]));
    $this->assertSame('dpc.poor_cacheability', $older['verdicts']['dpc']['code']);
  }

  /**
   * Tests the verdicts when Dynamic Page Cache is off or does not apply.
   */
  public function testDynamicPageCacheOffAndPost(): void {
    $off = CacheabilityExplainer::explain(self::cache(['dpc' => ['enabled' => FALSE]]));
    $this->assertSame('off', $off['verdicts']['dpc']['status']);
    $this->assertContains('dpc.off', self::codes($off));

    $post = CacheabilityExplainer::explain(self::cache(['request' => ['method' => 'POST', 'cacheable_method' => FALSE]]));
    $this->assertSame('not_applicable', $post['verdicts']['dpc']['status']);
    $this->assertSame(['@method' => 'POST'], $post['verdicts']['dpc']['args']);
  }

  /**
   * Tests that max-age 0 is blamed on the deepest part that has it.
   */
  public function testMaxAgeCulpritIsDeepest(): void {
    $zero = self::metadata(0);
    $cache = self::cache([
      'dpc' => [
        'header' => 'UNCACHEABLE (poor cacheability)',
        'decision' => ['max-age' => 0, 'max_age_zero' => TRUE],
      ],
    ]);
    $cache['nodes'] = [
      self::node('sidebar', NULL, $zero),
      self::node('stock', 0, $zero),
      self::node('footer', NULL, self::metadata(-1)),
    ];
    $cache['sources'] = [[
      'parent' => 1,
      'phase' => 'page',
      'element' => ['what' => 'type', 'name' => 'html_tag', 'arg' => ''],
      'max_age_zero' => TRUE,
      'high_contexts' => [],
      'placeholder' => FALSE,
    ],
    ];
    $explanation = CacheabilityExplainer::explain($cache);
    $finding = $this->finding($explanation, 'dpc.max_age');
    $this->assertSame('problem', $finding['severity']);
    $this->assertCount(1, $finding['items']);
    $this->assertSame('stock', $finding['items'][0]['subject']['id']);
    $this->assertFalse($finding['items'][0]['own']);
    $this->assertSame([['what' => 'type', 'name' => 'html_tag', 'arg' => '']], $finding['items'][0]['because']);
    // Problems come first.
    $this->assertSame('dpc.max_age', $explanation['findings'][0]['code']);
  }

  /**
   * Tests that a part that sets max-age 0 itself is reported as such.
   */
  public function testMaxAgeSetByThePartItself(): void {
    $cache = self::cache([
      'dpc' => [
        'header' => 'UNCACHEABLE (poor cacheability)',
        'decision' => ['max-age' => 0, 'max_age_zero' => TRUE],
      ],
    ]);
    $cache['nodes'] = [self::node('clock', NULL, self::metadata(0), self::metadata(0))];
    $explanation = CacheabilityExplainer::explain($cache);
    $finding = $this->finding($explanation, 'dpc.max_age');
    $this->assertTrue($finding['items'][0]['own']);
  }

  /**
   * Tests the fallbacks when no part with cache keys has the property.
   */
  public function testCulpritFallbacks(): void {
    $cache = self::cache([
      'dpc' => ['header' => 'UNCACHEABLE (poor cacheability)', 'decision' => ['max-age' => 0, 'max_age_zero' => TRUE]],
    ]);
    $cache['main_content'] = self::metadata(0);
    $finding = $this->finding(CacheabilityExplainer::explain($cache), 'dpc.max_age');
    $this->assertSame(['kind' => 'main_content', 'route' => 'acme.catalogue'], $finding['items'][0]['subject']);

    // A source outside any part with keys is named as page level.
    $cache['main_content'] = NULL;
    $cache['sources'] = [[
      'parent' => NULL,
      'phase' => 'main',
      'element' => ['what' => 'form', 'name' => 'acme_order_form', 'arg' => ''],
      'max_age_zero' => TRUE,
      'high_contexts' => [],
      'placeholder' => FALSE,
    ],
    ];
    $finding = $this->finding(CacheabilityExplainer::explain($cache), 'dpc.max_age');
    $this->assertSame('page_level', $finding['items'][0]['subject']['kind']);
    $this->assertSame('acme_order_form', $finding['items'][0]['because'][0]['name']);

    // Nothing at all: the response itself.
    $cache['sources'] = [];
    $cache['final'] = self::metadata(0);
    $finding = $this->finding(CacheabilityExplainer::explain($cache), 'dpc.max_age');
    $this->assertSame('response', $finding['items'][0]['subject']['kind']);
  }

  /**
   * Tests that placeholders do not count against Dynamic Page Cache.
   */
  public function testPlaceholdersExcludedFromDynamicPageCacheCulprits(): void {
    $cache = self::cache([
      'dpc' => [
        'header' => 'UNCACHEABLE (poor cacheability)',
        'decision' => ['high_contexts' => ['user'], 'contexts' => ['user']],
      ],
    ]);
    $userMetadata = self::metadata(-1, ['user'], ['user']);
    $cache['nodes'] = [
      self::node('account', NULL, $userMetadata),
      self::node('greeting', NULL, $userMetadata, NULL, 'placeholder'),
    ];
    $cache['sources'] = [[
      'parent' => NULL,
      'phase' => 'page',
      'element' => ['what' => 'lazy_builder', 'name' => 'acme.lazy:greeting', 'arg' => ''],
      'max_age_zero' => FALSE,
      'high_contexts' => ['user'],
      'placeholder' => TRUE,
    ],
    ];
    $finding = $this->finding(CacheabilityExplainer::explain($cache), 'dpc.context');
    $this->assertSame(['@context' => 'user'], $finding['args']);
    $this->assertSame(['account'], array_map(static fn (array $item) => $item['subject']['id'], $finding['items']));
  }

  /**
   * Tests the kill switch explanation, with its callers.
   */
  public function testKillSwitch(): void {
    $cache = self::cache([
      'dpc' => [
        'header' => 'UNCACHEABLE (response policy)',
        'response_policy' => [
          'result' => 'deny',
          'rules' => [['class' => 'Drupal\request_inspector\PageCache\InspectableKillSwitch', 'result' => 'deny']],
        ],
      ],
    ]);
    $cache['kill_switch'] = [[
      'stack' => [
        [
          'call' => 'Drupal\Core\Messenger\Messenger::addMessage',
          'at' => 'core/lib/Drupal/Core/Messenger/Messenger.php:64',
        ],
      ],
      'component' => 'acme_orders',
      'phase' => 'main',
    ],
    ];
    $finding = $this->finding(CacheabilityExplainer::explain($cache), 'cache.kill_switch');
    $this->assertSame('acme_orders', $finding['items'][0]['component']);

    $cache['kill_switch'] = [];
    $cache['kill_switch_available'] = FALSE;
    $this->assertContains('cache.kill_switch_unknown', self::codes(CacheabilityExplainer::explain($cache)));
  }

  /**
   * Tests that each core rule gets its own explanation.
   *
   * @param string $class
   *   The rule's class.
   * @param string $code
   *   The expected finding code.
   * @param string $severity
   *   The expected severity.
   */
  #[DataProvider('providerRules')]
  public function testRules(string $class, string $code, string $severity): void {
    $cache = self::cache([
      'dpc' => [
        'header' => 'UNCACHEABLE (response policy)',
        'response_policy' => [
          'result' => 'deny',
          'rules' => [['class' => $class, 'result' => 'deny'], ['class' => 'Acme\Rule\Allows', 'result' => NULL]],
        ],
      ],
    ]);
    $finding = $this->finding(CacheabilityExplainer::explain($cache), $code);
    $this->assertSame($severity, $finding['severity']);
  }

  /**
   * Provides policy rules and their explanations.
   *
   * @return array<string, array{string, string, string}>
   *   Test cases.
   */
  public static function providerRules(): array {
    return [
      'admin' => ['Drupal\dynamic_page_cache\PageCache\ResponsePolicy\DenyAdminRoutes', 'dpc.admin_route', 'info'],
      'no cache route' => ['Drupal\Core\PageCache\ResponsePolicy\DenyNoCacheRoutes', 'cache.no_cache_route', 'info'],
      'server error' => ['Drupal\Core\PageCache\ResponsePolicy\NoServerError', 'cache.server_error', 'problem'],
      'preview' => ['Drupal\node\PageCache\DenyNodePreview', 'cache.node_preview', 'info'],
      'contributed' => ['Northwind\PageCache\DenyEverything', 'cache.policy_rule', 'problem'],
    ];
  }

  /**
   * Tests a denial no visible rule explains.
   */
  public function testUnexplainedDenial(): void {
    $cache = self::cache([
      'dpc' => [
        'header' => 'UNCACHEABLE (request policy)',
        'request_policy' => ['result' => 'deny', 'rules' => [['class' => 'Acme\Rule', 'result' => NULL]]],
      ],
    ]);
    $this->assertContains('cache.rule_unknown', self::codes(CacheabilityExplainer::explain($cache)));
  }

  /**
   * Tests Page Cache for a logged-in developer: it does not apply.
   */
  public function testPageCacheAuthenticated(): void {
    $explanation = CacheabilityExplainer::explain(self::cache());
    $this->assertSame('not_applicable', $explanation['verdicts']['page_cache']['status']);
    $this->assertSame('not_applicable', $explanation['verdicts']['http']['status']);
    $off = CacheabilityExplainer::explain(self::cache(['page_cache' => ['enabled' => FALSE]]));
    $this->assertSame('off', $off['verdicts']['page_cache']['status']);
  }

  /**
   * Returns a cache section for the anonymous probe.
   *
   * @param array<string, mixed> $overrides
   *   Values to replace, deeply.
   *
   * @return array<string, mixed>
   *   The cache section.
   */
  private static function probe(array $overrides = []): array {
    return self::cache(array_replace_recursive([
      'probe' => TRUE,
      'request' => ['anonymous' => TRUE],
      'dpc' => ['header' => 'UNCACHEABLE (request policy)'],
      'page_cache' => [
        'request_policy' => [
          'result' => 'allow',
          'rules' => [['class' => 'Drupal\Core\PageCache\RequestPolicy\NoSessionOpen', 'result' => NULL]],
        ],
        'response_policy' => ['result' => NULL, 'rules' => []],
        'currently_cached' => FALSE,
      ],
    ], $overrides));
  }

  /**
   * Tests Page Cache's verdicts for an anonymous visitor.
   */
  public function testPageCacheForAnonymous(): void {
    $stored = CacheabilityExplainer::explain(self::probe());
    $this->assertSame('stored', $stored['verdicts']['page_cache']['status']);
    $this->assertSame(['@tags' => 7], $stored['verdicts']['page_cache']['args']);
    $this->assertContains('page_cache.not_currently_cached', self::codes($stored));
    // The probe makes Dynamic Page Cache render afresh; its verdict is what
    // it would have done.
    $this->assertSame('stored', $stored['verdicts']['dpc']['status']);
    $this->assertSame('not_stored', $stored['verdicts']['http']['status']);
    $this->assertContains('http.max_age_setting_zero', self::codes($stored));

    $public = CacheabilityExplainer::explain(self::probe(['settings' => ['browser_max_age' => 900]]));
    $this->assertSame(['@max_age' => 900], $public['verdicts']['http']['args']);

    $killed = CacheabilityExplainer::explain(self::probe([
      'page_cache' => [
        'response_policy' => [
          'result' => 'deny',
          'rules' => [['class' => 'Drupal\Core\PageCache\ResponsePolicy\KillSwitch', 'result' => 'deny']],
        ],
      ],
    ]));
    $this->assertSame('page_cache.response_policy', $killed['verdicts']['page_cache']['code']);
    $this->assertContains('cache.kill_switch', self::codes($killed));
    $this->assertSame('not_stored', $killed['verdicts']['http']['status']);

    $plain = CacheabilityExplainer::explain(self::probe([
      'page_cache' => ['cacheable_response' => FALSE],
      'dpc' => ['cacheable_response' => FALSE],
    ]));
    $this->assertSame('page_cache.plain_response', $plain['verdicts']['page_cache']['code']);
    $this->assertSame('dpc.plain_response', $plain['verdicts']['dpc']['code']);

    $file = CacheabilityExplainer::explain(self::probe(['page_cache' => ['binary_or_streamed' => TRUE]]));
    $this->assertSame('page_cache.streamed', $file['verdicts']['page_cache']['code']);

    $denied = CacheabilityExplainer::explain(self::probe([
      'page_cache' => [
        'request_policy' => [
          'result' => 'deny',
          'rules' => [['class' => 'Drupal\basic_auth\PageCache\DisallowBasicAuthRequests', 'result' => 'deny']],
        ],
      ],
    ]));
    $this->assertSame('page_cache.request_policy', $denied['verdicts']['page_cache']['code']);
    $this->assertContains('page_cache.basic_auth', self::codes($denied));
  }

  /**
   * Tests 4xx responses and the Expires header.
   */
  public function testPageCacheClientErrorsAndExpiry(): void {
    $notFound = CacheabilityExplainer::explain(self::probe(['page_cache' => ['status' => 404]]));
    $this->assertSame('page_cache.client_error', $notFound['verdicts']['page_cache']['code']);
    $this->assertSame(['@status' => 404, '@ttl' => 3600], $notFound['verdicts']['page_cache']['args']);

    $off = CacheabilityExplainer::explain(self::probe([
      'page_cache' => ['status' => 403],
      'settings' => ['ttl_4xx' => 0],
    ]));
    $this->assertSame('not_stored', $off['verdicts']['page_cache']['status']);

    // An Expires header in the future sets how long the copy is kept. One in
    // the past, like the one Drupal sends by default, means "permanent".
    $future = CacheabilityExplainer::explain(self::probe(['page_cache' => ['expires' => 1764000600]]));
    $this->assertSame(['@seconds' => 600], $future['verdicts']['page_cache']['args']);
    $past = CacheabilityExplainer::explain(self::probe(['page_cache' => ['expires' => 280000000]]));
    $this->assertSame('page_cache.stored', $past['verdicts']['page_cache']['code']);
  }

  /**
   * Tests the warning that Page Cache ignores max-age.
   */
  public function testPageCacheIgnoresMaxAge(): void {
    $cache = self::probe(['final' => ['max-age' => 0, 'max_age_zero' => TRUE]]);
    $cache['nodes'] = [self::node('countdown', NULL, self::metadata(0), NULL, 'placeholder')];
    $explanation = CacheabilityExplainer::explain($cache);
    $finding = $this->finding($explanation, 'page_cache.ignores_max_age');
    $this->assertSame('warning', $finding['severity']);
    // Placeholders end up in Page Cache's copy too, so they are named.
    $this->assertSame('countdown', $finding['items'][0]['subject']['id']);
    $this->assertSame('stored', $explanation['verdicts']['page_cache']['status']);

    $finite = CacheabilityExplainer::explain(self::probe(['final' => ['max-age' => 300]]));
    $this->assertSame('info', $this->finding($finite, 'page_cache.ignores_max_age')['severity']);
    $permanent = CacheabilityExplainer::explain(self::probe());
    $this->assertNotContains('page_cache.ignores_max_age', self::codes($permanent));
  }

  /**
   * Tests that a session started for an anonymous visitor is a problem.
   */
  public function testSessionStartedForAnonymous(): void {
    $explanation = CacheabilityExplainer::explain(self::probe(['session' => ['started' => TRUE, 'keys' => ['messages']]]));
    $finding = $this->finding($explanation, 'page_cache.session_started');
    $this->assertSame('problem', $finding['severity']);
    $this->assertSame(['@keys' => 'messages'], $finding['args']);
  }

  /**
   * Tests the probe's Dynamic Page Cache verdicts.
   */
  public function testProbeDynamicPageCache(): void {
    $poor = CacheabilityExplainer::explain(self::probe([
      'dpc' => ['decision' => ['max_age_zero' => TRUE, 'max-age' => 0]],
    ]));
    $this->assertSame('dpc.poor_cacheability', $poor['verdicts']['dpc']['code']);
    $denied = CacheabilityExplainer::explain(self::probe([
      'dpc' => [
        'response_policy' => [
          'result' => 'deny',
          'rules' => [['class' => 'Drupal\Core\PageCache\ResponsePolicy\NoServerError', 'result' => 'deny']],
        ],
      ],
    ]));
    $this->assertSame('dpc.response_policy', $denied['verdicts']['dpc']['code']);
  }

  /**
   * Tests the placeholder list and its reasons.
   */
  public function testPlaceholders(): void {
    $cache = self::cache(['settings' => ['big_pipe' => TRUE]]);
    $cache['placeholders'] = [
      [
        'callback' => 'acme.lazy:greeting',
        'automatic' => TRUE,
        'own' => self::metadata(-1, ['user'], ['user']),
        'subject' => ['kind' => 'callback', 'callback' => 'acme.lazy:greeting'],
      ],
      [
        'callback' => 'acme.lazy:clock',
        'automatic' => TRUE,
        'own' => self::metadata(0),
        'subject' => ['kind' => 'callback', 'callback' => 'acme.lazy:clock'],
      ],
      [
        'callback' => 'acme.lazy:menu',
        'automatic' => FALSE,
        'own' => self::metadata(-1),
        'subject' => ['kind' => 'callback', 'callback' => 'acme.lazy:menu'],
      ],
    ];
    $explanation = CacheabilityExplainer::explain($cache);
    $finding = $this->finding($explanation, 'render.placeholders');
    $this->assertSame(['context', 'max_age', 'requested'], array_column($finding['items'], 'reason'));
    $this->assertSame(['user'], $finding['items'][0]['contexts']);
    $this->assertContains('render.big_pipe', self::codes($explanation));
  }

  /**
   * Tests the advice about query arguments no cache context varies by.
   */
  public function testQueryArguments(): void {
    $cache = self::cache(['request' => ['query_args' => ['s', 'page', '_wrapper_format']]]);
    $finding = $this->finding(CacheabilityExplainer::explain($cache), 'advice.query_args');
    $this->assertSame(['@arguments' => 's, page'], $finding['args']);
    // The page was stored, so serving the wrong value is a real risk.
    $this->assertSame('warning', $finding['severity']);

    $cache['dpc']['decision']['contexts'] = ['url.query_args:s', 'url.query_args.pagers:0'];
    $this->assertNotContains('advice.query_args', self::codes(CacheabilityExplainer::explain($cache)));
    $cache['dpc']['decision']['contexts'] = ['url'];
    $this->assertNotContains('advice.query_args', self::codes(CacheabilityExplainer::explain($cache)));

    $uncached = self::cache([
      'request' => ['query_args' => ['s']],
      'dpc' => ['header' => 'UNCACHEABLE (response policy)'],
    ]);
    $this->assertSame('info', $this->finding(CacheabilityExplainer::explain($uncached), 'advice.query_args')['severity']);
  }

  /**
   * Tests the notes about incomplete observation.
   */
  public function testObservation(): void {
    $this->assertContains('render.partial_observation', self::codes(CacheabilityExplainer::explain(self::cache(['observation' => 'partial']))));
    $this->assertContains('render.no_observation', self::codes(CacheabilityExplainer::explain(self::cache(['observation' => 'none']))));
    $this->assertContains('render.dpc_hit', self::codes(CacheabilityExplainer::explain(self::cache(['dpc' => ['header' => 'HIT']]))));
  }

  /**
   * Tests an empty section: every layer still gets a verdict.
   */
  public function testEmptySection(): void {
    $explanation = CacheabilityExplainer::explain([]);
    $this->assertSame('off', $explanation['verdicts']['dpc']['status']);
    $this->assertSame('off', $explanation['verdicts']['page_cache']['status']);
    $this->assertSame('not_applicable', $explanation['verdicts']['http']['status']);
  }

}
