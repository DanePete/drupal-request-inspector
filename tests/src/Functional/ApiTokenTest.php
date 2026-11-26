<?php

declare(strict_types=1);

namespace Drupal\Tests\request_inspector\Functional;

use Drupal\Core\Database\Database;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\request_inspector\Traits\InspectorTestTrait;
use Drupal\request_inspector_test\EventSubscriber\TestSubscriber;
use Drupal\user\UserInterface;
use Drush\TestTraits\DrushTestTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests inspecting API clients that have no browser session.
 */
#[Group('request_inspector')]
#[RunTestsInSeparateProcesses]
final class ApiTokenTest extends BrowserTestBase {

  use DrushTestTrait;
  use InspectorTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'request_inspector',
    'request_inspector_test',
    'basic_auth',
    'dynamic_page_cache',
    'page_cache',
  ];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * Returns a Basic authorization header for an account.
   */
  private static function basic(UserInterface $account): string {
    // drupalCreateUser() keeps the plain password on the object.
    /** @var string $password */
    $password = $account->passRaw;
    return 'Basic ' . base64_encode($account->getAccountName() . ':' . $password);
  }

  /**
   * Tests a token created in the UI, used with the account's credentials.
   */
  public function testToken(): void {
    $developer = $this->drupalCreateUser(['use request inspector']);
    $colleague = $this->drupalCreateUser(['use request inspector']);
    $this->drupalLogin($developer);
    $this->drupalGet('/admin/reports/request-inspector');
    $this->submitForm([], 'Create a token');
    $token = $this->getSession()->getPage()->findField('Your token')?->getValue();
    $this->assertIsString($token);
    $this->assertStringStartsWith('ri1.', $token);
    // A token does not turn the browser session on.
    $this->assertSession()->pageTextContains('The inspector is off.');
    $this->drupalLogout();

    $response = $this->request('/request-inspector-test/api', [
      'X-Request-Inspector' => $token,
      'Authorization' => self::basic($developer),
      'Accept' => 'application/json',
    ], FALSE);
    $this->assertSame(200, $response->getStatusCode());
    $captured = $response->getHeaderLine('X-Request-Inspector-Token');
    $this->assertNotSame('', $captured);
    $this->assertStringContainsString('inspector;desc="' . $captured . '"', $response->getHeaderLine('Server-Timing'));
    $profile = $this->waitForProfile($captured, (int) $developer->id());
    $this->assertSame('api', $profile['request']['kind']);
    $this->assertSame('token', $profile['request']['carrier']);
    $this->assertSame('[redacted]', $profile['request']['headers']['authorization']);
    $this->assertSame('[redacted]', $profile['request']['headers']['x-request-inspector']);

    // The token only works together with its own account's credentials.
    $other = $this->request('/request-inspector-test/api', [
      'X-Request-Inspector' => $token,
      'Authorization' => self::basic($colleague),
    ], FALSE);
    $this->assertSame(200, $other->getStatusCode());
    $this->assertSame('', $other->getHeaderLine('X-Request-Inspector-Token'));

    // Without credentials, or with a forged token, nothing happens.
    $anonymous = $this->request('/request-inspector-test/api', ['X-Request-Inspector' => $token], FALSE);
    $this->assertSame('', $anonymous->getHeaderLine('X-Request-Inspector-Token'));
    $forged = $this->request('/request-inspector-test/api', [
      'X-Request-Inspector' => substr($token, 0, -2) . 'xx',
      'Authorization' => self::basic($developer),
    ], FALSE);
    $this->assertSame('', $forged->getHeaderLine('X-Request-Inspector-Token'));

    $this->assertCount(1, $this->profiles()->list((int) $developer->id()));
    $this->assertSame([], $this->profiles()->list((int) $colleague->id()));
  }

  /**
   * The README's recipe for API clients stores no secret anywhere.
   *
   * That recipe is curl -u name:password -H "X-Request-Inspector: <token>".
   * Symfony decodes a Basic Authorization header into PHP_AUTH_USER and
   * PHP_AUTH_PW, so the request's headers hold the password in plain text.
   */
  public function testBasicAuthStoresNoSecret(): void {
    $this->container->get('state')->set(TestSubscriber::KEEP, TRUE);
    $developer = $this->drupalCreateUser(['use request inspector']);
    /** @var string $password */
    $password = $developer->passRaw;
    $this->drupalLogin($developer);
    $this->drupalGet('/admin/reports/request-inspector');
    $this->submitForm([], 'Create a token');
    $field = $this->getSession()->getPage()->findField('Your token');
    $this->assertNotNull($field);
    $token = $field->getValue();
    $this->assertIsString($token);
    $this->drupalLogout();

    $credentials = base64_encode($developer->getAccountName() . ':' . $password);
    $response = $this->request('/request-inspector-test/api', [
      'X-Request-Inspector' => $token,
      'Authorization' => 'Basic ' . $credentials,
      // Credentials under a header name that does not say so.
      'X-Auth' => 'Bearer acme-bearer-value',
      'Referer' => $this->baseUrl . '/node/1?token=acme-referer-value',
    ], FALSE);
    $captured = $response->getHeaderLine('X-Request-Inspector-Token');
    $this->assertNotSame('', $captured);
    $profile = $this->waitForProfile($captured, (int) $developer->id());
    $secrets = [$password, $credentials, $token, 'acme-bearer-value', 'acme-referer-value'];

    // Not in the capture.
    $headers = $profile['request']['headers'];
    $this->assertArrayNotHasKey('php-auth-pw', $headers);
    $this->assertArrayNotHasKey('php-auth-user', $headers);
    $this->assertSame('[redacted]', $headers['authorization']);
    $this->assertSame('[redacted]', $headers['x-auth']);
    $this->assertStringContainsString('token=%5Bredacted%5D', $headers['referer']);
    $this->assertNoSecret($secrets, serialize($profile), 'the capture');

    // Not in the database, read raw.
    $rows = Database::getConnection()->select('key_value_expire', 'k')->fields('k', ['value'])->execute()?->fetchCol() ?? [];
    $this->assertNotEmpty($rows);
    $this->assertNoSecret($secrets, implode("\n", $rows), 'key_value_expire');

    // Not in what event subscribers are handed.
    $state = $this->container->get('state');
    $state->resetCache();
    $collected = (string) $state->get(TestSubscriber::COLLECTED, '');
    $this->assertStringContainsString($captured, $collected);
    $this->assertNoSecret($secrets, $collected, 'the ProfileCollectedEvent payload');

    // Not on the capture page.
    $this->drupalLogin($developer);
    $this->drupalGet('/admin/reports/request-inspector/' . $captured);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertNoSecret($secrets, $this->getSession()->getPage()->getContent(), 'the capture page');

    // Not in Drush's full output.
    $this->drush('request-inspector:show', [$developer->getAccountName(), $captured], ['full' => NULL]);
    $output = $this->getOutput();
    $this->assertStringContainsString($captured, $output);
    $this->assertNoSecret($secrets, $output, 'drush request-inspector:show --full');
  }

  /**
   * Asserts that none of some secrets appears in some text.
   *
   * @param list<string> $secrets
   *   The secrets.
   * @param string $text
   *   The text.
   * @param string $where
   *   Where the text came from, for the failure message.
   */
  private function assertNoSecret(array $secrets, string $text, string $where): void {
    foreach ($secrets as $secret) {
      $this->assertStringNotContainsString($secret, $text, "A secret was found in $where.");
    }
  }

}
