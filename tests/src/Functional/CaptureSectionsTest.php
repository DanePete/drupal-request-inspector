<?php

declare(strict_types=1);

namespace Drupal\Tests\request_inspector\Functional;

use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\request_inspector\Traits\InspectorTestTrait;
use Drupal\request_inspector_test\EventSubscriber\TestSubscriber;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the database, HTTP, error, log and event sections of a real capture.
 */
#[Group('request_inspector')]
#[RunTestsInSeparateProcesses]
final class CaptureSectionsTest extends BrowserTestBase {

  use InspectorTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['request_inspector', 'request_inspector_test', 'dynamic_page_cache'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * Tests a page that does a bit of everything.
   */
  public function testNoisyPage(): void {
    $developer = $this->drupalCreateUser(['use request inspector']);
    $this->drupalLogin($developer);
    $this->turnInspectorOn();
    $this->drupalGetPastTestDeprecation('/request-inspector-test/noisy');
    $this->assertSession()->statusCodeEquals(200);
    $token = $this->lastToken();
    $timing = (string) $this->getSession()->getResponseHeader('Server-Timing');
    $this->assertMatchesRegularExpression('/http;dur=[\d.]+;desc="2 outbound calls"/', $timing);
    $profile = $this->waitForProfile($token, (int) $developer->id());
    $sections = $profile['sections'];

    // Database: duplicates and a query repeated with different values.
    $this->assertGreaterThanOrEqual(2, $sections['database']['duplicate_count']);
    $repeated = array_values(array_filter($sections['database']['repeated'], static fn (array $shape) => str_contains($shape['sql'], 'users_field_data')));
    $this->assertSame(6, $repeated[0]['count']);
    $this->assertContains('Drupal\request_inspector_test\Controller\TestController::noisy', $repeated[0]['callers']);
    $components = array_column($sections['database']['components'], 'name');
    $this->assertContains('request_inspector_test', $components);

    // Outbound HTTP: credentials and the token redacted; the failure kept.
    $calls = $sections['http']['calls'];
    $this->assertSame('https://[redacted]@example.test/stock?sku=acme-1&token=%5Bredacted%5D', $calls[0]['url']);
    $this->assertSame(200, $calls[0]['status']);
    $this->assertFalse($calls[0]['long_timeout']);
    $this->assertSame('request_inspector_test', $calls[0]['component']);
    $this->assertStringContainsString('Could not resolve host', $calls[1]['error']);
    // The URL at the end of the transport error is redacted too.
    $this->assertStringContainsString('api_key=%5Bredacted%5D', $calls[1]['error']);
    $this->assertStringNotContainsString('acme-k3y', serialize($profile));
    // Drupal's default client timeout of 30 seconds is flagged.
    $this->assertTrue($calls[1]['long_timeout']);

    // PHP errors: the silenced warning and the Drupal 12 deprecation.
    $this->assertSame(1, $sections['errors']['drupal_12']);
    $types = array_column($sections['errors']['entries'], 'type');
    $this->assertContains('User warning', $types);
    $this->assertContains('User deprecated', $types);

    // The log entry, with its placeholder filled in.
    $messages = array_column($sections['logs']['entries'], 'message');
    $this->assertContains('Northwind order 42 could not be synced.', $messages);

    // Kernel event listeners were timed, the controller among them.
    $events = array_column($sections['events']['listeners'], 'event');
    $this->assertContains('kernel.request', $events);
    $this->assertContains('kernel.view', $events);
    $this->assertContains('kernel.response', $events);
    $this->assertSame('Drupal\request_inspector_test\Controller\TestController::noisy', $profile['request']['controller']);
    $this->assertFalse($sections['hooks']['enabled']);

    $codes = array_column($profile['highlights'], 'code');
    // The page's only warning is suppressed with @: listed, not raised.
    $this->assertSame(1, $sections['errors']['suppressed']['warning']);
    $this->assertNotContains('php.errors', $codes);
    $this->assertContains('php.drupal_12', $codes);
    $this->assertContains('http.failed', $codes);
    $this->assertContains('http.long_timeout', $codes);
    $this->assertContains('logs.problems', $codes);
    $this->assertContains('db.repeated', $codes);

    $this->drupalGet('/admin/reports/request-inspector/' . $token);
    $page = $this->assertSession();
    $page->pageTextContains('1 deprecated API that is removed in Drupal 12 was used.');
    $page->pageTextContains('request_inspector_test_old() is deprecated in drupal:11.3.0');
    $page->pageTextContains('Northwind order 42 could not be synced.');
    $page->pageTextContains('https://[redacted]@example.test/stock?sku=acme-1&token=%5Bredacted%5D');
    $page->pageTextContains('Hook timing is off.');
    $page->pageTextContains('User warning (suppressed)');
    $page->pageTextContains('One of the errors, warnings and notices was suppressed');
    $page->elementExists('css', '#ri-queries');
    $page->elementTextContains('css', '#ri-queries', 'users_field_data');
  }

  /**
   * Tests that captured values are escaped on the profile page.
   */
  public function testCapturedTextIsEscaped(): void {
    $developer = $this->drupalCreateUser(['use request inspector']);
    $this->drupalLogin($developer);
    $this->turnInspectorOn();
    $response = $this->request('/request-inspector-test/cacheable', ['X-Acme-Note' => '<script>alert("northwind")</script>']);
    $token = $response->getHeaderLine('X-Request-Inspector-Token');
    $profile = $this->waitForProfile($token, (int) $developer->id());
    $this->assertSame('<script>alert("northwind")</script>', $profile['request']['headers']['x-acme-note']);
    $this->drupalGet('/admin/reports/request-inspector/' . $token);
    $this->assertSession()->responseNotContains('<script>alert("northwind")</script>');
    $this->assertSession()->responseContains('&lt;script&gt;alert(&quot;northwind&quot;)&lt;/script&gt;');
  }

  /**
   * Tests an exception: the error page is captured with the exception.
   */
  public function testErrorPage(): void {
    $developer = $this->drupalCreateUser(['use request inspector']);
    $this->drupalLogin($developer);
    $this->turnInspectorOn();
    $this->drupalGet('/request-inspector-test/does-not-exist');
    $this->assertSession()->statusCodeEquals(404);
    $profile = $this->waitForProfile($this->lastToken(), (int) $developer->id());
    $this->assertSame(404, $profile['response']['status']);
    $this->assertSame(404, $profile['sections']['errors']['exceptions'][0]['status']);
    // Routing raised the 404 before Dynamic Page Cache saw the request, so
    // this URL is never stored; the error page is a sub-request of its own.
    // Drupal 11.4 and later say so in the header; 11.3 sends "UNCACHEABLE
    // (poor cacheability)", and the explanation is the same on both.
    $cache = $profile['sections']['cache'];
    $message = sprintf('Drupal %s, X-Drupal-Dynamic-Cache: %s, recorded: %s', \Drupal::VERSION, $cache['dpc']['header'] ?? '(none)', json_encode([
      'request_reached' => $cache['dpc']['request_reached'] ?? NULL,
      'header_before' => $cache['dpc']['header_before'] ?? NULL,
      'findings' => array_column($cache['explanation']['findings'], 'code'),
    ]));
    $verdict = $cache['explanation']['verdicts']['dpc'];
    $this->assertSame(['dpc.subrequest', ['@status' => '404']], [$verdict['code'], $verdict['args']], $message);
    $this->assertFalse($cache['dpc']['request_reached'], $message);
    $this->assertNotContains('cache.dpc_not_stored', array_column($profile['highlights'], 'code'), $message);
  }

  /**
   * Work done after the response is not part of the capture.
   *
   * Automated cron, search indexing and queues run at kernel.terminate, on
   * whichever request happens to come along; the test module's stand-in runs
   * a query and logs a line there.
   */
  public function testWorkAfterResponseLeftOut(): void {
    $developer = $this->drupalCreateUser(['use request inspector']);
    $this->drupalLogin($developer);
    $this->turnInspectorOn();
    $this->drupalGet('/request-inspector-test/cacheable', ['query' => ['acme_terminate' => '1']]);
    $profile = $this->waitForProfile($this->lastToken(), (int) $developer->id());
    // The work did run, after the capture was stored.
    $state = $this->container->get('state');
    $deadline = microtime(TRUE) + 60;
    while (TRUE) {
      $state->resetCache();
      $ran = (bool) $state->get(TestSubscriber::TERMINATE_RAN);
      if ($ran || microtime(TRUE) > $deadline) {
        break;
      }
      usleep(50000);
    }
    $this->assertTrue($ran, 'The work after the response ran.');
    $this->assertNotContains('Acme work after the response.', array_column($profile['sections']['logs']['entries'], 'message'));
    $this->assertStringNotContainsString('acme_terminate_work', serialize($profile['sections']['database']));
  }

  /**
   * No inspector headers on a response marked publicly cacheable.
   *
   * A CDN or proxy may keep such a response and serve it to others.
   */
  public function testPublicResponseGetsNoHeaders(): void {
    $developer = $this->drupalCreateUser(['use request inspector']);
    $this->drupalLogin($developer);
    $this->turnInspectorOn();
    $this->drupalGet('/request-inspector-test/public');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertStringContainsString('public', (string) $this->getSession()->getResponseHeader('Cache-Control'));
    $this->assertSession()->responseHeaderDoesNotExist('X-Request-Inspector-Token');
    $this->assertSession()->responseHeaderDoesNotExist('Server-Timing');
    // The request was still captured, and says why it has no headers.
    $storage = $this->profiles();
    $deadline = microtime(TRUE) + 60;
    while (($list = $storage->list((int) $developer->id())) === [] && microtime(TRUE) < $deadline) {
      usleep(50000);
    }
    $this->assertNotSame([], $list);
    $profile = $storage->loadOwn($list[0]['token'], (int) $developer->id());
    $this->assertIsArray($profile);
    $this->assertSame('/request-inspector-test/public', $profile['request']['uri']);
    $this->assertContains('headers_withheld', array_column($profile['notes'], 'code'));
  }

}
