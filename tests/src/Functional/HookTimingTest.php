<?php

declare(strict_types=1);

namespace Drupal\Tests\request_inspector\Functional;

use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\request_inspector\Traits\InspectorTestTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests hook timing, turned on from settings.php as a site would.
 */
#[Group('request_inspector')]
#[RunTestsInSeparateProcesses]
final class HookTimingTest extends BrowserTestBase {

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
   * Tests a capture with hook timing on, and the status report.
   */
  public function testHookTiming(): void {
    $this->writeSettings([
      'settings' => [
        'request_inspector_hook_timing' => (object) ['value' => TRUE, 'required' => TRUE],
      ],
    ]);
    $this->rebuildAll();

    $developer = $this->drupalCreateUser(['use request inspector', 'administer site configuration']);
    $this->drupalLogin($developer);
    $this->turnInspectorOn();
    $this->drupalGet('/request-inspector-test/cacheable');
    $profile = $this->waitForProfile($this->lastToken(), (int) $developer->id());
    $hooks = $profile['sections']['hooks'];
    $this->assertTrue($hooks['enabled']);
    $this->assertGreaterThan(0, $hooks['invocations']);
    $names = array_column($hooks['entries'], 'hook');
    // System module adds attachments to every HTML page.
    $this->assertContains('page_attachments', $names);
    $modules = array_column(array_filter($hooks['entries'], static fn (array $entry) => $entry['hook'] === 'page_attachments'), 'module');
    $this->assertContains('system', $modules);

    $this->drupalGet('/admin/reports/request-inspector/' . $profile['token']);
    $this->assertSession()->pageTextContains('Hook implementations by their own time');
    $this->assertSession()->pageTextNotContains('Hook timing is off.');

    $this->drupalGet('/admin/reports/status');
    $this->assertSession()->pageTextContains('Request inspector: hook timing');
  }

}
