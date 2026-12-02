<?php

declare(strict_types=1);

namespace Drupal\Tests\request_inspector\Functional;

use Drupal\Core\Database\Database;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\request_inspector\Traits\InspectorTestTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that secrets sent in a request body stay out of a capture.
 *
 * Request bodies are never stored, but what a form or an API client sends
 * is often written to the database by the page that receives it: a settings
 * form that keeps a remote service's key writes it in a query value.
 */
#[Group('request_inspector')]
#[RunTestsInSeparateProcesses]
final class SecretsInBodiesTest extends BrowserTestBase {

  use InspectorTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['request_inspector', 'request_inspector_test'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * Submits a key in a form and as JSON, then looks for it everywhere.
   */
  public function testSecretsStayOut(): void {
    $developer = $this->drupalCreateUser(['use request inspector']);
    $uid = (int) $developer->id();
    $this->drupalLogin($developer);
    $this->turnInspectorOn();

    // A settings form, submitted as a developer would.
    $this->drupalGet('/request-inspector-test/acme-service');
    $this->submitForm([
      'account' => 'northwind-trading',
      'api_key' => 'northwind-form-key-0123456789',
    ], 'Save Acme settings');
    $this->assertSession()->pageTextContains('Acme settings saved.');
    // The submission was answered with a redirect, whose headers the browser
    // does not keep: find its capture in the list once it is stored.
    $posted = static fn (array $summaries): array => array_values(array_filter($summaries, static fn (array $summary) => $summary['method'] === 'POST'));
    $deadline = microtime(TRUE) + 60;
    while ($posted($this->profiles()->list($uid)) === [] && microtime(TRUE) < $deadline) {
      usleep(50000);
    }
    $submissions = $posted($this->profiles()->list($uid));
    $this->assertCount(1, $submissions);
    $form = $this->waitForProfile((string) $submissions[0]['token'], $uid);

    // The same, as a decoupled front end sends it.
    $csrf = (string) $this->getHttpClient()->request('GET', $this->buildUrl('/session/token', ['absolute' => TRUE]), [
      'cookies' => $this->getSessionCookies(),
    ])->getBody();
    $response = $this->getHttpClient()->request('POST', $this->buildUrl('/request-inspector-test/acme-service/json', ['absolute' => TRUE]), [
      'cookies' => $this->getSessionCookies(),
      'headers' => ['Content-Type' => 'application/json', 'X-CSRF-Token' => $csrf],
      'body' => (string) json_encode([
        'settings' => [
          'account' => 'northwind-trading',
          'client_secret' => 'northwind-json-secret-0123456789',
        ],
      ]),
      'http_errors' => FALSE,
    ]);
    $this->assertSame(200, $response->getStatusCode());
    $json = $this->waitForProfile($response->getHeaderLine('X-Request-Inspector-Token'), $uid);

    // Each was written to the database by the request that carried it, in
    // the state table, and the write was recorded. Its values are recorded
    // too, the other field's among them, except on PostgreSQL: its driver
    // binds the values of inserts and updates to the statement itself, so
    // core's query events carry none (as the README says).
    $postgres = Database::getConnection()->databaseType() === 'pgsql';
    foreach (['form' => $form, 'JSON' => $json] as $what => $capture) {
      $writes = array_filter($capture['sections']['database']['queries'] ?? [], static fn (array $query) => (bool) preg_match('/^\s*(?:INSERT|UPDATE|MERGE|REPLACE)\b.*key_value\b/s', $query['sql']));
      $this->assertNotEmpty($writes, "The $what capture records the state write.");
      $values = implode("\n", array_map(static fn (array $query) => implode(' ', (array) $query['args']), $writes));
      if ($postgres) {
        $this->assertSame('', trim($values), "The $what capture's state write carries no values on PostgreSQL.");
      }
      else {
        $this->assertStringContainsString('northwind-trading', $values, "The $what capture holds the values of the state write.");
      }
      $everything = serialize($capture);
      foreach (['northwind-form-key-0123456789', 'northwind-json-secret-0123456789'] as $secret) {
        $this->assertStringNotContainsString($secret, $everything, "The $what capture holds $secret.");
      }
    }
  }

}
