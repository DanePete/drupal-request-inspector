<?php

declare(strict_types=1);

namespace Drupal\Tests\request_inspector\Functional;

use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\request_inspector\Traits\InspectorTestTrait;
use Drupal\user\Entity\Role;
use Drupal\user\RoleInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the settings form, turning it off for everyone, and the status report.
 */
#[Group('request_inspector')]
#[RunTestsInSeparateProcesses]
final class AdministrationTest extends BrowserTestBase {

  use InspectorTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['request_inspector', 'request_inspector_test', 'help'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * Tests saving settings, and the ranges enforced from the schema.
   */
  public function testSettingsForm(): void {
    $this->drupalLogin($this->drupalCreateUser(['administer request inspector']));
    $this->drupalGet('/admin/config/development/request-inspector');
    $this->assertSession()->pageTextContains('Hook timing');
    $this->assertSession()->pageTextContains("add \$settings['request_inspector_hook_timing'] = TRUE; to settings.php");
    $this->submitForm([
      'activation_minutes' => 15,
      'retention_minutes' => 120,
      'profiles_per_user' => 20,
      'max_profile_kb' => 512,
      'max_queries' => 500,
      'slow_query_ms' => 12.5,
      'slow_http_ms' => 400,
      'record_query_arguments' => FALSE,
      'record_backtraces' => TRUE,
      'server_timing' => FALSE,
    ], 'Save configuration');
    $this->assertSession()->pageTextContains('The configuration options have been saved.');
    $config = $this->config('request_inspector.settings');
    $this->assertSame(15, $config->get('activation_minutes'));
    $this->assertSame(12.5, $config->get('slow_query_ms'));
    $this->assertFalse($config->get('record_query_arguments'));
    $this->assertFalse($config->get('server_timing'));

    $this->submitForm(['activation_minutes' => 4], 'Save configuration');
    $this->assertSession()->pageTextNotContains('The configuration options have been saved.');
    $this->assertSame(15, $this->config('request_inspector.settings')->get('activation_minutes'));
  }

  /**
   * Tests the settings taking effect on a capture.
   */
  public function testSettingsApply(): void {
    $this->config('request_inspector.settings')
      ->set('activation_minutes', 15)
      ->set('server_timing', FALSE)
      ->set('record_query_arguments', FALSE)
      ->save();
    $developer = $this->drupalCreateUser(['use request inspector']);
    $this->drupalLogin($developer);
    $this->drupalGet('/admin/reports/request-inspector');
    $this->submitForm([], 'Turn on for 15 minutes');
    $this->assertSession()->pageTextContains('(15 minutes left)');
    $this->drupalGet('/request-inspector-test/cacheable');
    $this->assertSession()->responseHeaderExists('X-Request-Inspector-Token');
    $this->assertSession()->responseHeaderDoesNotExist('Server-Timing');
    $profile = $this->waitForProfile($this->lastToken(), (int) $developer->id());
    $this->assertNull($profile['sections']['database']['queries'][0]['args']);
  }

  /**
   * Tests turning the inspector off for everyone.
   */
  public function testResetForEveryone(): void {
    $developer = $this->drupalCreateUser(['use request inspector']);
    $this->drupalLogin($developer);
    $this->turnInspectorOn();
    $this->drupalGet('/request-inspector-test/cacheable');
    $this->waitForProfile($this->lastToken(), (int) $developer->id());

    $this->drupalLogin($this->drupalCreateUser(['administer request inspector']));
    $this->drupalGet('/admin/config/development/request-inspector/reset');
    $this->submitForm([], 'Turn off and delete');
    $this->assertSession()->pageTextContains('The request inspector is off for everyone, and every captured request was deleted.');
    $this->assertSame([], $this->profiles()->list((int) $developer->id()));

    $this->drupalLogin($developer);
    $this->drupalGet('/request-inspector-test/cacheable');
    $this->assertSession()->responseHeaderDoesNotExist('X-Request-Inspector-Token');
  }

  /**
   * Tests deleting one's own captures, and the help and status pages.
   */
  public function testHelpStatusAndDelete(): void {
    $developer = $this->drupalCreateUser([
      'use request inspector',
      'access administration pages',
      'administer site configuration',
      'access help pages',
    ]);
    $this->drupalLogin($developer);
    $this->turnInspectorOn();
    $this->drupalGet('/request-inspector-test/cacheable');
    $this->waitForProfile($this->lastToken(), (int) $developer->id());

    $this->drupalGet('/admin/reports/status');
    $this->assertSession()->pageTextContains('Request inspector');
    $this->assertSession()->pageTextContains('1 captured request stored');

    $this->drupalGet('/admin/help/request_inspector');
    $this->assertSession()->pageTextContains('It is safe to use on a live site');

    $this->drupalGet('/admin/reports/request-inspector');
    $this->submitForm([], 'Delete my captured requests');
    $this->assertSession()->pageTextContains('Your captured requests were deleted.');
    $this->assertSame([], $this->profiles()->list((int) $developer->id()));
  }

  /**
   * Anonymous visitors cannot use it, and the status report warns.
   *
   * Every anonymous visitor shares one account, so a permission granted to
   * the anonymous role by mistake must not let them capture anything.
   */
  public function testRefusesAnonymousAndWarns(): void {
    $admin = $this->drupalCreateUser(['administer site configuration', 'access administration pages']);
    $developer = $this->drupalCreateUser(['use request inspector']);
    $state = $this->container->get('state');
    $state->set('system.cron_last', time());

    // Granted to everyone by mistake.
    $anonymous = Role::load(RoleInterface::ANONYMOUS_ID);
    $this->assertInstanceOf(RoleInterface::class, $anonymous);
    $this->grantPermissions($anonymous, ['use request inspector']);
    $this->drupalGet('/admin/reports/request-inspector');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('The request inspector works only for logged-in accounts.');
    $this->assertSession()->buttonNotExists('Turn on for 60 minutes');
    $this->assertSession()->buttonNotExists('Create a token');
    $this->drupalLogin($admin);
    $this->drupalGet('/admin/reports/status');
    $this->assertSession()->pageTextContains('Request inspector: permissions');
    $this->assertSession()->pageTextContains('Granted to: Anonymous user');
    $this->assertSession()->pageTextNotContains('Request inspector: expired captures');
    $anonymous->revokePermission('use request inspector')->save();
    $this->drupalGet('/admin/reports/status');
    $this->assertSession()->pageTextNotContains('Request inspector: permissions');

    // Captures stored, and cron not run for two days.
    $this->drupalLogin($developer);
    $this->turnInspectorOn();
    $this->drupalGet('/request-inspector-test/cacheable');
    $this->waitForProfile($this->lastToken(), (int) $developer->id());
    $state->set('system.cron_last', time() - 2 * 86400);
    $this->drupalLogin($admin);
    $this->drupalGet('/admin/reports/status');
    $this->assertSession()->pageTextContains('Request inspector: expired captures');
  }

}
