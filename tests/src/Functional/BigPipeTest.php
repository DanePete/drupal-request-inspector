<?php

declare(strict_types=1);

namespace Drupal\Tests\request_inspector\Functional;

use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\request_inspector\Traits\InspectorTestTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests an inspected page whose placeholders BigPipe streams.
 *
 * BigPipe is installed on most sites, and renders placeholders while the
 * response is being sent, after the kernel has returned it.
 */
#[Group('request_inspector')]
#[RunTestsInSeparateProcesses]
final class BigPipeTest extends BrowserTestBase {

  use InspectorTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['request_inspector', 'request_inspector_test', 'dynamic_page_cache', 'big_pipe'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // As core's BigPipe tests do: following big_pipe's <noscript> refresh
    // would set its no-JavaScript cookie, and BigPipe would then render
    // placeholders in place instead of streaming them.
    $this->maximumMetaRefreshCount = 0;
  }

  /**
   * Streamed placeholders are rendered, captured and explained.
   */
  public function testStreamedPlaceholders(): void {
    $developer = $this->drupalCreateUser(['use request inspector']);
    $this->drupalLogin($developer);
    $this->turnInspectorOn();
    $this->drupalGet('/request-inspector-test/lazy');
    $this->assertSession()->statusCodeEquals(200);
    // BigPipe streamed the per-user greeting as a replacement after the page.
    $this->assertSession()->responseHeaderContains('Surrogate-Control', 'BigPipe/1.0');
    $this->assertSession()->responseContains('data-big-pipe-replacement-for-placeholder-with-id');
    $this->assertSession()->responseContains('Hello');
    $this->assertSession()->responseHeaderContains('Server-Timing', 'total;dur=');

    $profile = $this->waitForProfile($this->lastToken(), (int) $developer->id());
    // The greeting was rendered while streaming, and that was captured.
    $this->assertContains('Acme greeting rendered.', array_column($profile['sections']['logs']['entries'], 'message'));
    $cache = $profile['sections']['cache'];
    $this->assertContains('Drupal\request_inspector_test\Controller\TestController::lazyGreeting', array_column($cache['placeholders'], 'callback'));
    $codes = array_column($cache['explanation']['findings'], 'code');
    $this->assertContains('render.placeholders', $codes);
    $this->assertContains('render.big_pipe', $codes);
    // Nothing went wrong along the way (core's own deprecations aside).
    $problems = array_filter($profile['sections']['errors']['entries'], static fn (array $entry) => stripos((string) $entry['type'], 'deprecated') === FALSE);
    $this->assertSame([], array_values($problems));

    $this->drupalGet('/admin/reports/request-inspector/' . $profile['token']);
    $this->assertSession()->pageTextContains('BigPipe is on, so for logged-in users these placeholders are streamed after the rest of the page.');
  }

}
