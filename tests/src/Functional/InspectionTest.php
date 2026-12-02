<?php

declare(strict_types=1);

namespace Drupal\Tests\request_inspector\Functional;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Database\Database;
use Drupal\Core\Render\AttachmentsInterface;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\request_inspector\Traits\InspectorTestTrait;
use Drupal\user\Entity\Role;
use Drupal\user\RoleInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tests turning the inspector on, capturing requests and who is affected.
 */
#[Group('request_inspector')]
#[RunTestsInSeparateProcesses]
final class InspectionTest extends BrowserTestBase {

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
   * Off by default: a developer's requests carry nothing until turned on.
   */
  public function testOffByDefault(): void {
    $developer = $this->drupalCreateUser(['use request inspector']);
    $this->drupalLogin($developer);
    $this->drupalGet('/request-inspector-test/cacheable');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->responseHeaderDoesNotExist('X-Request-Inspector-Token');
    $this->assertSession()->responseHeaderDoesNotExist('Server-Timing');
    $this->assertSame([], $this->profiles()->list((int) $developer->id()));
  }

  /**
   * A developer turns it on, makes a request and reads the capture.
   */
  public function testCaptureAndView(): void {
    $developer = $this->drupalCreateUser(['use request inspector']);
    $this->drupalLogin($developer);
    $this->turnInspectorOn();

    $this->drupalGet('/request-inspector-test/cacheable');
    $token = $this->lastToken();
    $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{24}$/', $token);
    $timing = (string) $this->getSession()->getResponseHeader('Server-Timing');
    $this->assertStringContainsString('total;dur=', $timing);
    $this->assertStringContainsString('db;dur=', $timing);
    $this->assertStringContainsString('inspector;desc="' . $token . '"', $timing);
    $this->assertSession()->responseHeaderEquals('X-Request-Inspector-Url', base_path() . 'admin/reports/request-inspector/' . $token);

    $profile = $this->waitForProfile($token, (int) $developer->id());
    $this->assertSame('GET', $profile['request']['method']);
    $this->assertSame('/request-inspector-test/cacheable', $profile['request']['uri']);
    $this->assertSame('request_inspector_test.cacheable', $profile['request']['route']);
    $this->assertSame(200, $profile['response']['status']);
    $this->assertGreaterThan(0, $profile['sections']['database']['count']);
    $this->assertSame('MISS', $profile['sections']['cache']['dpc']['header']);
    $this->assertSame('stored', $profile['sections']['cache']['explanation']['verdicts']['dpc']['status']);
    $this->assertSame('not_applicable', $profile['sections']['cache']['explanation']['verdicts']['page_cache']['status']);

    // The second request is served by Dynamic Page Cache.
    $this->drupalGet('/request-inspector-test/cacheable');
    $second = $this->waitForProfile($this->lastToken(), (int) $developer->id());
    $this->assertSame('hit', $second['sections']['cache']['explanation']['verdicts']['dpc']['status']);
    // Both reached Dynamic Page Cache's request listener, the hit included,
    // which ends the request event there.
    $this->assertTrue($profile['sections']['cache']['dpc']['request_reached']);
    $this->assertTrue($second['sections']['cache']['dpc']['request_reached']);

    $this->drupalGet('/admin/reports/request-inspector');
    $this->assertSession()->linkExists('GET /request-inspector-test/cacheable');
    $this->drupalGet('/admin/reports/request-inspector/' . $token);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Cacheability: why is this page cached, or not?');
    $this->assertSession()->pageTextContains('Stored in Dynamic Page Cache');
    $this->assertSession()->pageTextContains('Does not apply: Page Cache serves anonymous visitors only');
    $this->assertSession()->elementExists('css', '#ri-database table');

    $response = $this->request('/admin/reports/request-inspector/recent');
    $this->assertSame(200, $response->getStatusCode());
    $this->assertStringContainsString('no-store', $response->getHeaderLine('Cache-Control'));
    $data = json_decode((string) $response->getBody(), TRUE);
    $this->assertTrue($data['active']);
    $this->assertSame([$second['token'], $token], array_column($data['items'], 'token'));
  }

  /**
   * Times are shown in the developer's own time zone, everywhere.
   */
  public function testTimesInUserTimeZone(): void {
    $developer = $this->drupalCreateUser(['use request inspector']);
    // A 45-minute offset, so it matches neither UTC nor the test site's zone.
    $developer->set('timezone', 'Asia/Kathmandu')->save();
    $this->drupalLogin($developer);
    $this->turnInspectorOn();
    $this->drupalGet('/request-inspector-test/cacheable');
    $token = $this->lastToken();
    $profile = $this->waitForProfile($token, (int) $developer->id());
    $created = (new \DateTimeImmutable('@' . $profile['created']))->setTimezone(new \DateTimeZone('Asia/Kathmandu'));

    $this->drupalGet('/admin/reports/request-inspector/' . $token);
    $this->assertSession()->pageTextContains($created->format('Y-m-d H:i:s'));
    $this->drupalGet('/admin/reports/request-inspector');
    $this->assertSession()->pageTextContains($created->format('H:i:s'));
    // The live list's updates carry the same local time.
    $data = json_decode((string) $this->request('/admin/reports/request-inspector/recent')->getBody(), TRUE);
    $this->assertSame($created->format('H:i:s'), $data['items'][0]['time']);
  }

  /**
   * A page rendered under inspection is exactly what it is without.
   *
   * Both renders are misses, from empty render and Dynamic Page Cache bins,
   * so everything is rendered under observation; the bodies and the cache
   * entries the two renders write are compared.
   */
  public function testMarkupUnchanged(): void {
    $developer = $this->drupalCreateUser(['use request inspector']);
    $this->drupalLogin($developer);
    // Cached parts (written to the render cache), and a per-user placeholder
    // (nothing with cache keys, so no render cache entry).
    foreach (['/request-inspector-test/cacheable' => TRUE, '/request-inspector-test/lazy' => FALSE] as $path => $renderCached) {
      $this->emptyRenderCaches();
      $without = $this->renderMiss($path, NULL);
      $this->turnInspectorOn();
      $this->emptyRenderCaches();
      $with = $this->renderMiss($path, (int) $developer->id());
      $this->drupalGet('/admin/reports/request-inspector');
      $this->submitForm([], 'Turn off');

      $this->assertSame($without['body'], $with['body'], "$path: the markup is the same.");
      $this->assertSame($renderCached, $without['render'] !== [], "$path: the render cache was written, or not, as expected.");
      $this->assertEquals($without['render'], $with['render'], "$path: the render cache entries are the same.");
      $this->assertNotEmpty($without['dynamic_page_cache'], "$path: Dynamic Page Cache was written.");
      $this->assertEquals($without['dynamic_page_cache'], $with['dynamic_page_cache'], "$path: the Dynamic Page Cache entries are the same.");
    }
  }

  /**
   * Empties the render cache and Dynamic Page Cache bins.
   */
  private function emptyRenderCaches(): void {
    $this->container->get('cache.render')->deleteAll();
    $this->container->get('cache.dynamic_page_cache')->deleteAll();
  }

  /**
   * Renders a page from empty caches and returns what it wrote.
   *
   * @param string $path
   *   The path.
   * @param int|null $inspectedBy
   *   The developer the request is inspected for, or NULL if it is not.
   *
   * @return array{body: string, render: array<string, mixed>, dynamic_page_cache: array<string, mixed>}
   *   The body, and the entries written to each bin.
   */
  private function renderMiss(string $path, ?int $inspectedBy): array {
    $this->drupalGet($path);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->responseHeaderEquals('X-Drupal-Dynamic-Cache', 'MISS');
    if ($inspectedBy !== NULL) {
      $this->waitForProfile($this->lastToken(), $inspectedBy);
    }
    else {
      $this->assertSession()->responseHeaderDoesNotExist('X-Request-Inspector-Token');
    }
    return [
      'body' => $this->getSession()->getPage()->getContent(),
      'render' => $this->cacheEntries('render'),
      'dynamic_page_cache' => $this->cacheEntries('dynamic_page_cache'),
    ];
  }

  /**
   * Returns a cache bin's entries, without the times they were written.
   *
   * @return array<string, mixed>
   *   Entries keyed by cache ID.
   */
  private function cacheEntries(string $bin): array {
    $cids = Database::getConnection()->select('cache_' . $bin, 'c')->fields('c', ['cid'])->execute()?->fetchCol() ?? [];
    $entries = [];
    $cache = $this->container->get('cache.' . $bin);
    $this->assertInstanceOf(CacheBackendInterface::class, $cache);
    foreach ($cache->getMultiple($cids, TRUE) as $cid => $item) {
      $data = $item->data;
      if ($data instanceof Response) {
        // Set when the response object was created, not by rendering.
        // (Removing it would set it again to the current time.)
        $data->setDate(new \DateTimeImmutable('@0'));
        // HtmlRenderer marks where the page's assets go with a token that is
        // random on every render, inspected or not.
        $random = static fn (string $html): string => preg_replace('/(-placeholder token=")[^"]+"/', '$1…"', $html) ?? $html;
        $data->setContent($random((string) $data->getContent()));
        if ($data instanceof AttachmentsInterface) {
          $attachments = $data->getAttachments();
          foreach ($attachments['html_response_attachment_placeholders'] ?? [] as $type => $placeholder) {
            $attachments['html_response_attachment_placeholders'][$type] = $random((string) $placeholder);
          }
          $data->setAttachments($attachments);
        }
      }
      $entries[$cid] = ['data' => $data, 'tags' => $item->tags, 'expire' => $item->expire];
    }
    ksort($entries);
    return $entries;
  }

  /**
   * Other users and anonymous visitors are never inspected.
   */
  public function testOthersUnaffected(): void {
    $developer = $this->drupalCreateUser(['use request inspector']);
    $colleague = $this->drupalCreateUser(['use request inspector']);
    $this->drupalLogin($developer);
    $this->turnInspectorOn();
    $this->drupalLogout();

    $this->drupalLogin($colleague);
    $this->drupalGet('/request-inspector-test/cacheable');
    $this->assertSession()->responseHeaderDoesNotExist('X-Request-Inspector-Token');
    $this->drupalLogout();

    // Anonymous visitors get no headers and no session, and Page Cache works.
    $first = $this->request('/request-inspector-test/cacheable', [], FALSE);
    $this->assertSame('', $first->getHeaderLine('X-Request-Inspector-Token'));
    $this->assertSame('', $first->getHeaderLine('Set-Cookie'));
    $second = $this->request('/request-inspector-test/cacheable', [], FALSE);
    $this->assertSame('HIT', $second->getHeaderLine('X-Drupal-Cache'));
    $this->assertSame('', $second->getHeaderLine('Server-Timing'));
    $this->assertSame([], $this->profiles()->list((int) $colleague->id()));
  }

  /**
   * The inspector's own pages are not captured.
   */
  public function testOwnPagesNotCaptured(): void {
    $developer = $this->drupalCreateUser(['use request inspector']);
    $this->drupalLogin($developer);
    $this->turnInspectorOn();
    $this->drupalGet('/admin/reports/request-inspector');
    $this->assertSession()->responseHeaderDoesNotExist('X-Request-Inspector-Token');
    $this->request('/admin/reports/request-inspector/recent');
    $this->drupalGet('/request-inspector-test/cacheable');
    $token = $this->lastToken();
    $this->waitForProfile($token, (int) $developer->id());
    $this->assertCount(1, $this->profiles()->list((int) $developer->id()));
  }

  /**
   * Losing the permission stops the inspection, even with the flag set.
   */
  public function testPermissionRevoked(): void {
    $developer = $this->drupalCreateUser(['use request inspector']);
    $this->drupalLogin($developer);
    $this->turnInspectorOn();
    $roles = array_diff($developer->getRoles(), ['authenticated']);
    $role = Role::load(reset($roles));
    $this->assertInstanceOf(RoleInterface::class, $role);
    $role->revokePermission('use request inspector')->save();
    $this->drupalGet('/request-inspector-test/cacheable');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->responseHeaderDoesNotExist('X-Request-Inspector-Token');
  }

  /**
   * Turning it off stops capturing.
   */
  public function testTurnOff(): void {
    $developer = $this->drupalCreateUser(['use request inspector']);
    $this->drupalLogin($developer);
    $this->turnInspectorOn();
    $this->submitForm([], 'Turn off');
    $this->assertSession()->pageTextContains('The inspector is off.');
    $this->drupalGet('/request-inspector-test/cacheable');
    $this->assertSession()->responseHeaderDoesNotExist('X-Request-Inspector-Token');
  }

  /**
   * AJAX and HTMX requests are captured, and recognized as such.
   */
  public function testAjaxAndHtmx(): void {
    $developer = $this->drupalCreateUser(['use request inspector']);
    $this->drupalLogin($developer);
    $this->turnInspectorOn();

    $htmx = $this->request('/request-inspector-test/cacheable', [
      'HX-Request' => 'true',
      'HX-Current-URL' => $this->buildUrl('/node/1', ['absolute' => TRUE]),
    ]);
    $profile = $this->waitForProfile($htmx->getHeaderLine('X-Request-Inspector-Token'), (int) $developer->id());
    $this->assertSame('htmx', $profile['request']['kind']);
    $this->assertSame('/node/1', $profile['request']['parent']);

    $ajax = $this->request('/request-inspector-test/cacheable', ['X-Requested-With' => 'XMLHttpRequest'], TRUE, ['_wrapper_format' => 'drupal_ajax']);
    $this->assertStringContainsString('application/json', $ajax->getHeaderLine('Content-Type'));
    $profile = $this->waitForProfile($ajax->getHeaderLine('X-Request-Inspector-Token'), (int) $developer->id());
    $this->assertSame('ajax', $profile['request']['kind']);
  }

}
