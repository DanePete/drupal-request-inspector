<?php

declare(strict_types=1);

namespace Drupal\Tests\request_inspector\Functional;

use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\request_inspector\Traits\InspectorTestTrait;
use Drupal\request_inspector\Activation\ActivationManager;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the README's recipe for API clients on a site set up as usual.
 *
 * Core accepts HTTP Basic only on routes that allow it (JSON:API, REST), and
 * answers 403 on an HTML page, so the recipe uses JSON:API, and a script
 * that wants an HTML page sends its session cookie with the token.
 */
#[Group('request_inspector')]
#[RunTestsInSeparateProcesses]
final class ApiClientRecipeTest extends BrowserTestBase {

  use InspectorTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['request_inspector', 'basic_auth', 'jsonapi', 'node', 'dynamic_page_cache'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * Returns a Basic authorization header for an account.
   */
  private static function basic(UserInterface $account): string {
    /** @var string $password */
    $password = $account->passRaw;
    return 'Basic ' . base64_encode($account->getAccountName() . ':' . $password);
  }

  /**
   * Tests HTTP Basic on JSON:API and on an HTML page, and the session cookie.
   */
  public function testRecipe(): void {
    $this->drupalCreateContentType(['type' => 'article', 'name' => 'Article']);
    // JSON:API builds a route per bundle; the new bundle's routes exist once
    // the router is rebuilt, as JSON:API's own tests do.
    $this->container->get('router.builder')->rebuild();
    $node = $this->drupalCreateNode(['type' => 'article', 'title' => 'Acme anvils']);
    $developer = $this->drupalCreateUser(['use request inspector', 'access content']);
    $token = $this->container->get(ActivationManager::class)->issueToken($developer);

    // The README's curl command: JSON:API with HTTP Basic and the token.
    $response = $this->request('/jsonapi/node/article', [
      'X-Request-Inspector' => $token,
      'Authorization' => self::basic($developer),
    ], FALSE);
    $this->assertSame(200, $response->getStatusCode());
    $captured = $response->getHeaderLine('X-Request-Inspector-Token');
    $this->assertNotSame('', $captured, 'The JSON:API request is inspected.');
    $profile = $this->waitForProfile($captured, (int) $developer->id());
    $this->assertSame(200, $profile['response']['status']);
    $this->assertStringContainsString('Acme anvils', (string) $response->getBody());

    // The same credentials on an HTML page: core refuses HTTP Basic there,
    // after authentication, so the capture is of the 403.
    $response = $this->request('/node/' . $node->id(), [
      'X-Request-Inspector' => $token,
      'Authorization' => self::basic($developer),
    ], FALSE);
    $this->assertSame(403, $response->getStatusCode());
    $captured = $response->getHeaderLine('X-Request-Inspector-Token');
    $this->assertNotSame('', $captured);
    $this->assertSame(403, $this->waitForProfile($captured, (int) $developer->id())['response']['status']);

    // An HTML page with the session cookie and the token, the inspector
    // being off in that session, is inspected.
    $this->drupalLogin($developer);
    $response = $this->request('/node/' . $node->id(), ['X-Request-Inspector' => $token]);
    $this->assertSame(200, $response->getStatusCode());
    $captured = $response->getHeaderLine('X-Request-Inspector-Token');
    $this->assertNotSame('', $captured, 'The HTML page is inspected with the session cookie and the token.');
    $this->assertSame(200, $this->waitForProfile($captured, (int) $developer->id())['response']['status']);

    // The page that hands out tokens says the same.
    $this->drupalGet('/admin/reports/request-inspector');
    $this->submitForm([], 'Create a token');
    $this->assertSession()->pageTextContains('HTTP Basic works only on routes that accept it');
  }

}
