<?php

declare(strict_types=1);

namespace Drupal\Tests\request_inspector\Functional;

use Drupal\Core\Database\Database;
use Drupal\Core\Routing\RouteProvider;
use Drupal\Core\Test\AssertMailTrait;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\request_inspector\Traits\InspectorTestTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that secrets in URLs stay out of a capture, wherever they turn up.
 *
 * Redacting the stored URL is not enough: core's route cache ID holds the
 * path (and, until Drupal 12, the whole query string), and path alias
 * lookups hold the raw path, escaped for LIKE, so a CSRF token, a
 * query-string key or a one-time login hash reaches the recorded query
 * values of the request that carries one.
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

    // Nowhere in any capture. Captures are keyed by token: a GET and a POST
    // of the same form share a URI.
    $captures = [];
    $labels = [];
    foreach ($storage->list($uid) as $summary) {
      $token = (string) $summary['token'];
      $captures[$token] = $storage->loadOwn($token, $uid);
      $labels[$token] = ($captures[$token]['request']['method'] ?? '?') . ' ' . $summary['uri'];
    }
    // Each as it was sent, and as a LIKE pattern holds it: core escapes the
    // raw path for its alias lookup, and base64url hashes can have "_".
    // And in lower case: core's route lookup lowercases the path and asks the
    // router table for every outline of it with literal parts, so a path's
    // secret reaches a recorded query value lowercased.
    foreach ($secrets as $what => $secret) {
      $secrets["$what, escaped for LIKE"] = addcslashes($secret, '\\%_');
      $secrets["$what, in lower case"] = mb_strtolower($secret);
    }
    $secrets = array_unique($secrets);
    $everything = serialize($captures);
    foreach ($secrets as $what => $secret) {
      $this->assertStringNotContainsString($secret, $everything, "The $what ($secret) is in a capture, at:\n" . implode("\n", self::locate($captures, $secret, $labels)));
    }
    // Where they would have been. Core's path alias lookup and route cache
    // ID hold the raw path of the one-time login link; both are recorded
    // query values, and hold it redacted.
    $reset = array_values(array_filter($captures, static fn (?array $capture) => ($capture['request']['uri'] ?? '') === '/user/reset/[redacted]'));
    $this->assertCount(1, $reset, implode("\n", $labels));
    $values = implode("\n", array_map(static fn (array $query) => implode(' ', (array) $query['args']), $reset[0]['sections']['database']['queries'] ?? []));
    $this->assertStringContainsString('/user/reset/[redacted]', $values, $values);
    // Core's route cache ID holds the whole query string too, where core
    // caches lookups of a request with one. Core stopped doing that in
    // Drupal 12.0 (RouteProvider::useRouteCache(), issue #3123401).
    // Needed on 11.3 and 11.4, which lack the method; on 12 it always exists.
    // @phpstan-ignore function.alreadyNarrowedType
    if (!method_exists(RouteProvider::class, 'useRouteCache')) {
      $this->assertStringContainsString('api_key=[redacted]', $everything);
    }

    // Nowhere in the stored rows either, read raw.
    $rows = Database::getConnection()->select('key_value_expire', 'k')
      ->fields('k', ['collection', 'name', 'value'])
      ->condition('collection', 'request_inspector.%', 'LIKE')
      ->execute()?->fetchAll() ?? [];
    $this->assertNotEmpty($rows);
    foreach ($secrets as $what => $secret) {
      foreach ($rows as $row) {
        $value = (string) $row->value;
        if (str_contains($value, $secret)) {
          $data = unserialize($value, ['allowed_classes' => FALSE]);
          $this->fail(sprintf("The %s (%s) is in the stored row %s %s (%s), at:\n%s", $what, $secret, $row->collection, $row->name, $labels[$row->name] ?? 'not a listed capture', implode("\n", self::locate(['row' => $data], $secret))));
        }
      }
    }
  }

  /**
   * Returns where a string occurs in nested data, with the text around it.
   *
   * @param array<mixed> $data
   *   The data.
   * @param string $needle
   *   The string.
   * @param array<string, string> $labels
   *   Labels for the top-level keys.
   *
   * @return list<string>
   *   One line per occurrence: the path of keys, and the value shortened.
   */
  private static function locate(array $data, string $needle, array $labels = []): array {
    $found = [];
    $walk = static function (mixed $value, string $path) use (&$walk, &$found, $needle): void {
      if (is_array($value)) {
        foreach ($value as $key => $item) {
          if (is_string($key) && str_contains($key, $needle)) {
            $found[] = "$path [key] $key";
          }
          $walk($item, "$path.$key");
        }
      }
      elseif (is_string($value) && str_contains($value, $needle)) {
        $at = (int) strpos($value, $needle);
        $found[] = $path . ': …' . substr($value, max(0, $at - 120), 240 + strlen($needle)) . '…';
      }
    };
    foreach ($data as $key => $item) {
      $walk($item, (string) ($labels[$key] ?? $key));
    }
    return $found ?: ['(not found in the unserialized data)'];
  }

}
