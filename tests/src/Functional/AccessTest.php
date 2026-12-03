<?php

declare(strict_types=1);

namespace Drupal\Tests\request_inspector\Functional;

use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\request_inspector\Traits\InspectorTestTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests who can reach each of the inspector's pages.
 */
#[Group('request_inspector')]
#[RunTestsInSeparateProcesses]
final class AccessTest extends BrowserTestBase {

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
   * Tests every route as anonymous, as a plain user, a developer and an admin.
   */
  public function testRouteAccess(): void {
    // The testing profile installs both page cache modules; this site runs
    // without them.
    $this->container->get('module_installer')->uninstall(['dynamic_page_cache', 'page_cache']);
    $developer = $this->drupalCreateUser(['use request inspector']);
    $this->drupalLogin($developer);
    $this->turnInspectorOn();
    $this->drupalGet('/request-inspector-test/cacheable');
    $token = $this->lastToken();
    $profile = $this->waitForProfile($token, (int) $developer->id());
    // Neither page cache module is installed; the capture says so instead of
    // failing.
    $verdicts = $profile['sections']['cache']['explanation']['verdicts'];
    $this->assertSame('off', $verdicts['dpc']['status']);
    $this->assertSame('off', $verdicts['page_cache']['status']);
    // Placeholders, messages and everything else are captured without them.
    foreach (['lazy', 'message', 'noisy', 'uncacheable'] as $page) {
      $this->drupalGetPastTestDeprecation('/request-inspector-test/' . $page);
      $this->assertSession()->statusCodeEquals(200);
      $captured = $this->waitForProfile($this->lastToken(), (int) $developer->id());
      $this->assertSame('off', $captured['sections']['cache']['explanation']['verdicts']['dpc']['status'], $page);
      $this->drupalGet('/admin/reports/request-inspector/' . $captured['token']);
      $this->assertSession()->statusCodeEquals(200);
    }
    $this->drupalLogout();

    $developerPages = [
      '/admin/reports/request-inspector',
      '/admin/reports/request-inspector/recent',
      '/admin/reports/request-inspector/' . $token,
    ];
    // The anonymous check changes a capture, so it also needs a CSRF token,
    // which only the form on the capture's page provides.
    $check = '/admin/reports/request-inspector/' . $token . '/check';
    $this->drupalGet($check, ['query' => ['path' => '/']]);
    $this->assertSession()->statusCodeEquals(403);
    $adminPages = [
      '/admin/config/development/request-inspector',
      '/admin/config/development/request-inspector/reset',
    ];

    foreach (array_merge($developerPages, $adminPages) as $path) {
      $this->drupalGet($path);
      $this->assertSession()->statusCodeEquals(403);
    }

    $this->drupalLogin($this->drupalCreateUser(['access content']));
    foreach (array_merge($developerPages, $adminPages) as $path) {
      $this->drupalGet($path);
      $this->assertSession()->statusCodeEquals(403);
    }

    // Another developer cannot see this developer's capture: it is "not
    // found", exactly like a token that never existed.
    $this->drupalLogin($this->drupalCreateUser(['use request inspector']));
    $this->drupalGet('/admin/reports/request-inspector/' . $token);
    $this->assertSession()->statusCodeEquals(404);
    $this->drupalGet('/admin/reports/request-inspector/doesNotExist0123456789ab');
    $this->assertSession()->statusCodeEquals(404);
    $this->drupalGet('/admin/reports/request-inspector');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->linkNotExists('GET /request-inspector-test/cacheable');
    foreach ($adminPages as $path) {
      $this->drupalGet($path);
      $this->assertSession()->statusCodeEquals(403);
    }

    $this->drupalLogin($developer);
    foreach ($developerPages as $path) {
      $this->drupalGet($path);
      $this->assertSession()->statusCodeEquals(200);
    }
    $this->drupalGet($check, ['query' => ['path' => '/']]);
    $this->assertSession()->statusCodeEquals(403);
    $this->assertArrayNotHasKey('probe', $this->profiles()->loadOwn($token, (int) $developer->id()) ?? []);
    foreach ($adminPages as $path) {
      $this->drupalGet($path);
      $this->assertSession()->statusCodeEquals(403);
    }

    $this->drupalLogin($this->drupalCreateUser(['administer request inspector']));
    foreach ($adminPages as $path) {
      $this->drupalGet($path);
      $this->assertSession()->statusCodeEquals(200);
    }
    $this->drupalGet('/admin/reports/request-inspector');
    $this->assertSession()->statusCodeEquals(403);
  }

  /**
   * Tests that both permissions are marked as restricted.
   */
  public function testPermissionsRestricted(): void {
    $permissions = $this->container->get('user.permissions')->getPermissions();
    $this->assertTrue($permissions['use request inspector']['restrict access']);
    $this->assertTrue($permissions['administer request inspector']['restrict access']);
  }

}
