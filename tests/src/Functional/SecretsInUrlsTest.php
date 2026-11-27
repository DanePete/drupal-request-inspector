<?php

declare(strict_types=1);

namespace Drupal\Tests\request_inspector\Functional;

use Drupal\Core\Database\Database;
use Drupal\Core\Test\AssertMailTrait;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\request_inspector\Traits\InspectorTestTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that secrets in URLs stay out of a capture, wherever they turn up.
 *
 * Redacting the stored URL is not enough: core's route cache ID holds the
 * whole query string, and path alias lookups hold the raw path, so a CSRF
 * token, a query-string key or a one-time login hash reaches the recorded
 * query values of every request that carries one.
 */
#[Group('request_inspector')]
#[RunTestsInSeparateProcesses]
final class SecretsInUrlsTest extends BrowserTestBase {

  use AssertMailTrait;
  use InspectorTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['request_inspector', 'request_inspector_test', 'path_alias'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * Follows links that carry secrets, then looks for them everywhere.
   */
  public function testSecretsStayOut(): void {
    $developer = $this->drupalCreateUser(['use request inspector']);
    $uid = (int) $developer->id();
    $this->drupalLogin($developer);
    $this->turnInspectorOn();
    $secrets = [];

    // A CSRF-protected link, followed as a developer would.
    $this->drupalGet('/request-inspector-test/links');
    $href = (string) $this->getSession()->getPage()->findLink('Acme protected action')?->getAttribute('href');
    parse_str((string) parse_url($href, PHP_URL_QUERY), $query);
    $this->assertIsString($query['token'] ?? NULL);
    $secrets['CSRF token'] = $query['token'];
    $this->clickLink('Acme protected action');
    $this->assertSession()->pageTextContains('Acme protected action done');
    $this->waitForProfile($this->lastToken(), $uid);

    // A key in the query string, as API key modules accept one.
    $query = ['api_key' => 'northwind-api-key-value', 'page' => '2'];
    $this->drupalGet('/request-inspector-test/cacheable', ['query' => $query]);
    $secrets['query-string key'] = 'northwind-api-key-value';
    $this->waitForProfile($this->lastToken(), $uid);

    // The developer's own one-time login link, from the email core sends.
    // Core logs the developer out before handling it, so it is the last
    // request inspected.
    $this->drupalGet('/user/password');
    $this->submitForm([], 'Submit');
    $mails = $this->getMails(['id' => 'user_password_reset']);
    $this->assertNotEmpty($mails);
    $this->assertSame(1, preg_match('#\S+/user/reset/\S+#', (string) end($mails)['body'], $link));
    $reset = $link[0];
    // /user/reset/{uid}/{timestamp}/{hash}, perhaps followed by /login.
    $this->assertSame(1, preg_match('#/user/reset/\d+/\d+/([^/]+)#', (string) parse_url($reset, PHP_URL_PATH), $parts));
    $secrets['one-time login hash'] = $parts[1];
    $this->drupalGet($reset);
    $storage = $this->profiles();
    $deadline = microtime(TRUE) + 60;
    $reached = static fn () => in_array('/user/reset/[redacted]', array_column($storage->list($uid), 'uri'), TRUE);
    while (!$reached() && microtime(TRUE) < $deadline) {
      usleep(50000);
    }
    $this->assertContains('/user/reset/[redacted]', array_column($storage->list($uid), 'uri'));

    // Nowhere in any capture.
    $captures = [];
    foreach ($storage->list($uid) as $summary) {
      $captures[$summary['uri']] = $storage->loadOwn($summary['token'], $uid);
    }
    $everything = serialize($captures);
    foreach ($secrets as $what => $secret) {
      $this->assertStringNotContainsString($secret, $everything, "The $what is not in any capture.");
    }
    // Where they would have been: core's route cache ID, read and written
    // with the query string in it, is recorded with the key redacted.
    $this->assertStringContainsString('api_key=[redacted]', $everything);

    // Nowhere in the stored rows either, read raw.
    $rows = Database::getConnection()->select('key_value_expire', 'k')
      ->fields('k', ['value'])
      ->condition('collection', 'request_inspector.%', 'LIKE')
      ->execute()?->fetchCol() ?? [];
    $this->assertNotEmpty($rows);
    $raw = implode("\n", $rows);
    foreach ($secrets as $what => $secret) {
      $this->assertStringNotContainsString($secret, $raw, "The $what is not in the stored rows.");
    }
  }

}
