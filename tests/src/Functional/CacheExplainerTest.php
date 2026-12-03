<?php

declare(strict_types=1);

namespace Drupal\Tests\request_inspector\Functional;

use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\request_inspector\Traits\InspectorTestTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the "why isn't this page cached?" explanation on real pages.
 *
 * Each test page has a known problem; the explanation must name it, and its
 * Dynamic Page Cache verdict must match the header Drupal itself sent.
 */
#[Group('request_inspector')]
#[RunTestsInSeparateProcesses]
final class CacheExplainerTest extends BrowserTestBase {

  use InspectorTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'request_inspector',
    'request_inspector_test',
    'dynamic_page_cache',
    'page_cache',
  ];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * The developer.
   */
  private int $uid;

  /**
   * The token of the last capture.
   */
  private string $token = '';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $developer = $this->drupalCreateUser(['use request inspector']);
    $this->uid = (int) $developer->id();
    $this->drupalLogin($developer);
    $this->turnInspectorOn();
  }

  /**
   * Captures a page and returns its cache section.
   *
   * @param string $path
   *   The path.
   * @param array<string, string> $query
   *   Query parameters.
   *
   * @return array<string, mixed>
   *   The cache section.
   */
  private function capture(string $path, array $query = []): array {
    $this->drupalGet($path, $query ? ['query' => $query] : []);
    $header = $this->getSession()->getResponseHeader('X-Drupal-Dynamic-Cache');
    $this->token = $this->lastToken();
    $profile = $this->waitForProfile($this->token, $this->uid);
    $cache = $profile['sections']['cache'];
    $this->assertSame($header, $cache['dpc']['header'], 'The recorded verdict is the one Drupal sent.');
    return $cache;
  }

  /**
   * Returns the findings with a code.
   *
   * @param array<string, mixed> $cache
   *   A cache section.
   * @param string $code
   *   The code.
   *
   * @return list<array<string, mixed>>
   *   The findings.
   */
  private static function findings(array $cache, string $code): array {
    return array_values(array_filter($cache['explanation']['findings'], static fn (array $finding) => $finding['code'] === $code));
  }

  /**
   * Tests max-age 0 deep inside a cached part.
   */
  public function testMaxAgeBlamesThePart(): void {
    $cache = $this->capture('/request-inspector-test/uncacheable');
    $this->assertSame('UNCACHEABLE (poor cacheability)', $cache['dpc']['header']);
    $this->assertSame('not_stored', $cache['explanation']['verdicts']['dpc']['status']);
    $finding = self::findings($cache, 'dpc.max_age')[0];
    $this->assertSame('problem', $finding['severity']);
    $this->assertSame(['kind' => 'other', 'keys' => 'request_inspector_test:uncacheable'], $finding['items'][0]['subject']);
    $this->assertSame([['what' => 'type', 'name' => 'html_tag', 'arg' => '']], $finding['items'][0]['because']);

    $this->drupalGet('/admin/reports/request-inspector/' . $this->token);
    $this->assertSession()->pageTextContains('The page has max-age 0, so it cannot be cached. These parts of it made it so:');
    $this->assertSession()->pageTextContains('Cached element request_inspector_test:uncacheable, because of a html_tag element');
  }

  /**
   * Tests a part that varies per user without a placeholder.
   */
  public function testUserContextBlamesThePart(): void {
    $cache = $this->capture('/request-inspector-test/user-context');
    $this->assertSame('UNCACHEABLE (poor cacheability)', $cache['dpc']['header']);
    $finding = self::findings($cache, 'dpc.context')[0];
    $this->assertSame(['@context' => 'user'], $finding['args']);
    $this->assertSame('request_inspector_test:user_context', $finding['items'][0]['subject']['keys']);
    $this->assertSame('item_list', $finding['items'][0]['because'][0]['name']);
  }

  /**
   * Tests a per-user part built lazily: placeholdered, the page is cached.
   */
  public function testLazyPartBecomesPlaceholder(): void {
    $cache = $this->capture('/request-inspector-test/lazy');
    $this->assertSame('MISS', $cache['dpc']['header']);
    $finding = self::findings($cache, 'render.placeholders')[0];
    $this->assertSame('context', $finding['items'][0]['reason']);
    $this->assertSame(['user'], $finding['items'][0]['contexts']);
  }

  /**
   * Tests that a status message's kill switch is traced to its caller.
   */
  public function testKillSwitchTraced(): void {
    $cache = $this->capture('/request-inspector-test/message');
    $this->assertSame('UNCACHEABLE (response policy)', $cache['dpc']['header']);
    $finding = self::findings($cache, 'cache.kill_switch')[0];
    $this->assertSame('Drupal\Core\Messenger\Messenger::addMessage', $finding['items'][0]['stack'][0]['call']);
    $calls = array_column($finding['items'][0]['stack'], 'call');
    $this->assertContains('Drupal\request_inspector_test\Controller\TestController::message', $calls);
    $this->assertSame('request_inspector_test', $finding['items'][0]['component']);
  }

  /**
   * Tests the advice about a query argument nothing varies by.
   */
  public function testQueryArgumentAdvice(): void {
    $this->drupalGet('/request-inspector-test/cacheable');
    $cache = $this->capture('/request-inspector-test/cacheable', ['s' => 'acme']);
    $this->assertSame(['s'], $cache['request']['query_args']);
    // Dynamic Page Cache served the copy stored for the page without "s":
    // the risk the advice is about.
    $this->assertSame('HIT', $cache['dpc']['header']);
    $finding = self::findings($cache, 'advice.query_args')[0];
    $this->assertSame('warning', $finding['severity']);
    $this->assertSame(['@arguments' => 's'], $finding['args']);
  }

  /**
   * Tests a capture cut to the size limit, and the anonymous check on it.
   *
   * The capture can still be read. The check's own capture is cut to the
   * limit, and so is the capture it is added to; together they must still
   * fit.
   */
  public function testAnonymousCheckKeepsSizeLimit(): void {
    $this->config('request_inspector.settings')->set('max_profile_kb', 64)->save();
    $this->drupalGet('/request-inspector-test/parts');
    $token = $this->lastToken();
    $before = $this->waitForProfile($token, $this->uid);
    $this->assertContains('details', $before['truncated'], 'The page is big enough to be cut down to its totals.');

    // A capture cut down to its totals can still be read.
    $this->drupalGet('/admin/reports/request-inspector/' . $token);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('This request was too big to store in full');
    $this->submitForm([], 'Check as an anonymous visitor');
    $this->assertSession()->pageTextContains('For an anonymous visitor');
    $profile = $this->profiles()->loadOwn($token, $this->uid);
    $this->assertIsArray($profile);
    $this->assertArrayHasKey('probe', $profile);
    $this->assertNotEmpty($profile['probe']['sections']['cache']['explanation']['verdicts'] ?? NULL, 'The verdicts for an anonymous visitor are kept.');
    $this->assertLessThanOrEqual(64 * 1024, strlen(serialize($profile)));

    // A capture cut only a little, close to the limit, with the check of a
    // page whose own capture is not cut at all added to it.
    $this->drupalGetPastTestDeprecation('/request-inspector-test/noisy');
    $token = $this->lastToken();
    $before = $this->waitForProfile($token, $this->uid);
    $this->assertNotContains('details', $before['truncated']);
    $this->drupalGet('/admin/reports/request-inspector/' . $token);
    // Small enough for its own capture to be kept whole, big enough to
    // overflow the one it is added to.
    $this->submitForm(['path' => '/request-inspector-test/parts?n=20'], 'Check as an anonymous visitor');
    $this->assertSession()->pageTextContains('For an anonymous visitor');
    $profile = $this->profiles()->loadOwn($token, $this->uid);
    $this->assertIsArray($profile);
    $this->assertNotEmpty($profile['probe']['sections']['cache']['explanation']['verdicts'] ?? NULL);
    $this->assertLessThanOrEqual(64 * 1024, strlen(serialize($profile)));
  }

  /**
   * Tests the anonymous check on a page that adds a message.
   */
  public function testAnonymousCheck(): void {
    // A message of the developer's own, which the check must not swallow.
    $this->drupalGet('/request-inspector-test/message');
    $token = $this->lastToken();
    $this->waitForProfile($token, $this->uid);
    // The message is shown on the next page; capture another page and check
    // from there, carrying no pending message.
    $this->drupalGet('/request-inspector-test/cacheable');
    $token = $this->lastToken();
    $this->waitForProfile($token, $this->uid);

    $this->drupalGet('/admin/reports/request-inspector/' . $token);
    $this->assertSession()->fieldValueEquals('path', '/request-inspector-test/cacheable');
    $this->submitForm(['path' => '/request-inspector-test/message'], 'Check as an anonymous visitor');
    $this->assertStringEndsWith('/admin/reports/request-inspector/' . $token . '#ri-probe', $this->getUrl());
    $this->assertSession()->pageTextContains('For an anonymous visitor');
    // The anonymous page's message did not leak into the developer's page.
    $this->assertSession()->pageTextNotContains('Acme order saved.');

    $profile = $this->profiles()->loadOwn($token, $this->uid);
    $this->assertIsArray($profile);
    $this->assertArrayHasKey('probe', $profile);
    $probe = $profile['probe']['sections']['cache'];
    $this->assertTrue($probe['request']['anonymous']);
    $this->assertSame('/request-inspector-test/message', $profile['probe']['probe_path']);
    $verdicts = $probe['explanation']['verdicts'];
    $this->assertSame('not_stored', $verdicts['page_cache']['status']);
    $this->assertSame('page_cache.response_policy', $verdicts['page_cache']['code']);
    $codes = array_column($probe['explanation']['findings'], 'code');
    $this->assertContains('cache.kill_switch', $codes);
    // The message is shown on the same page, so no session outlives it.
    $this->assertNotContains('page_cache.session_started', $codes);

    // A page that writes to an anonymous visitor's session is reported.
    $this->submitForm(['path' => '/request-inspector-test/session'], 'Check as an anonymous visitor');
    $profile = $this->profiles()->loadOwn($token, $this->uid);
    $this->assertIsArray($profile);
    $probe = $profile['probe']['sections']['cache'];
    $started = array_values(array_filter($probe['explanation']['findings'], static fn (array $finding) => $finding['code'] === 'page_cache.session_started'));
    $this->assertSame(['@keys' => 'acme_recently_viewed'], $started[0]['args']);
    $this->assertSession()->pageTextContains('This page writes to the session of an anonymous visitor (acme_recently_viewed).');
    // The developer's own session was not touched by the check.
    $this->drupalGet('/admin/reports/request-inspector/' . $token);
    $this->assertSession()->statusCodeEquals(200);

    // A cacheable page, checked as anonymous: Page Cache stores it, and the
    // default "no caching" browser setting is flagged.
    $this->submitForm(['path' => '/request-inspector-test/uncacheable'], 'Check as an anonymous visitor');
    $profile = $this->profiles()->loadOwn($token, $this->uid);
    $this->assertIsArray($profile);
    $probe = $profile['probe']['sections']['cache'];
    $this->assertSame('stored', $probe['explanation']['verdicts']['page_cache']['status']);
    $codes = array_column($probe['explanation']['findings'], 'code');
    $this->assertContains('page_cache.ignores_max_age', $codes);
    $this->assertContains('http.max_age_setting_zero', $codes);
    $this->assertContains('dpc.max_age', $codes);
    $this->assertFalse($probe['page_cache']['currently_cached']);
    // The check saw the whole render, so it names the part and the element
    // that made the page uncacheable, as for an inspected request.
    $this->assertSame('full', $probe['observation']);
    $finding = self::findings($probe, 'dpc.max_age')[0];
    $this->assertSame(['kind' => 'other', 'keys' => 'request_inspector_test:uncacheable'], $finding['items'][0]['subject']);
    $this->assertSame([['what' => 'type', 'name' => 'html_tag', 'arg' => '']], $finding['items'][0]['because']);
    $this->assertSession()->pageTextContains('Cached element request_inspector_test:uncacheable, because of a html_tag element');

    // Error pages: refused while routing, so Dynamic Page Cache stores the
    // error page's own sub-request, never this URL.
    foreach (['/acme-does-not-exist' => 404, '/admin/config' => 403] as $path => $status) {
      $this->submitForm(['path' => $path], 'Check as an anonymous visitor');
      $profile = $this->profiles()->loadOwn($token, $this->uid);
      $this->assertIsArray($profile);
      $this->assertSame($status, $profile['probe']['response']['status']);
      $verdict = $profile['probe']['sections']['cache']['explanation']['verdicts']['dpc'];
      $this->assertSame(['not_stored', 'dpc.error_page'], [$verdict['status'], $verdict['code']], $path);
    }

    // A path with a secret in it: stored, and shown again, redacted.
    $this->submitForm(['path' => '/request-inspector-test/cacheable?api_key=ProbePathKey123456'], 'Check as an anonymous visitor');
    $profile = $this->profiles()->loadOwn($token, $this->uid);
    $this->assertIsArray($profile);
    $this->assertSame('/request-inspector-test/cacheable?api_key=%5Bredacted%5D', $profile['probe_path']);
    $this->assertSame($profile['probe_path'], $profile['probe']['probe_path']);
    $this->assertStringNotContainsString('ProbePathKey123456', serialize($profile));
    $this->assertSession()->responseNotContains('ProbePathKey123456');

    // The check rendered the page but stored nothing in Page Cache.
    $this->drupalLogout();
    $anonymous = $this->request('/request-inspector-test/uncacheable', [], FALSE);
    $this->assertSame('MISS', $anonymous->getHeaderLine('X-Drupal-Cache'));
    // What core does for a real anonymous visitor agrees with the check:
    // this URL is never stored. Drupal 11.4 and later say so in the header.
    // Drupal 11.3 sends the error page's own verdict instead, or "poor
    // cacheability" when the exception makes the page uncacheable, as
    // routing's plain 404 does (its 403 carries the access result's
    // cacheability).
    $before114 = version_compare(\Drupal::VERSION, '11.4', '<');
    foreach (['/acme-does-not-exist' => 404, '/admin/config' => 403] as $path => $status) {
      $visitor = $this->request($path, [], FALSE);
      $this->assertSame($status, $visitor->getStatusCode());
      $header = $visitor->getHeaderLine('X-Drupal-Dynamic-Cache');
      $message = sprintf('Drupal %s, %s: X-Drupal-Dynamic-Cache: %s', \Drupal::VERSION, $path, $header);
      if ($before114) {
        $this->assertContains($header, $status === 404 ? ['UNCACHEABLE (poor cacheability)'] : ['MISS', 'HIT'], $message);
      }
      else {
        $this->assertStringStartsWith("UNCACHEABLE ($status, sub-request: ", $header, $message);
      }
    }
  }

  /**
   * Tests that the anonymous check refuses paths it must not render.
   */
  public function testAnonymousCheckValidation(): void {
    $this->drupalGet('/request-inspector-test/cacheable');
    $token = $this->lastToken();
    $this->waitForProfile($token, $this->uid);
    $this->drupalGet('/admin/reports/request-inspector/' . $token);
    $this->submitForm(['path' => 'https://example.test/'], 'Check as an anonymous visitor');
    $this->assertSession()->pageTextContains('Enter a path on this site that starts with a slash');
    $this->submitForm(['path' => '/admin/reports/request-inspector'], 'Check as an anonymous visitor');
    $this->assertSession()->pageTextContains("The inspector's own pages cannot be checked.");
    $profile = $this->profiles()->loadOwn($token, $this->uid);
    $this->assertIsArray($profile);
    $this->assertArrayNotHasKey('probe', $profile);
  }

}
