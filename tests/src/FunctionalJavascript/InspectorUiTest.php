<?php

declare(strict_types=1);

namespace Drupal\Tests\request_inspector\FunctionalJavascript;

use Behat\Mink\Element\NodeElement;
use Drupal\FunctionalJavascriptTests\WebDriverTestBase;
use Drupal\request_inspector\Profile\ProfileStorage;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the live list of captured requests and the query filter.
 */
#[Group('request_inspector')]
#[RunTestsInSeparateProcesses]
final class InspectorUiTest extends WebDriverTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['request_inspector', 'request_inspector_test'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * How long to wait for a capture to show up, in milliseconds.
   *
   * A capture takes the request, storing it, then the list's next poll. The
   * waits return as soon as it shows; the ceiling is for busy test machines.
   */
  private const int WAIT = 60000;

  /**
   * The developer's ID.
   */
  private int $uid;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $developer = $this->drupalCreateUser(['use request inspector']);
    $this->uid = (int) $developer->id();
    $this->drupalLogin($developer);
    $this->drupalGet('/admin/reports/request-inspector');
    $this->getSession()->getPage()->pressButton('Turn on for 60 minutes');
    // Pressing the button loads a new page; wait for it.
    $this->assertTrue($this->assertSession()->waitForText('The inspector is on for your requests', self::WAIT));
    $this->assertNotNull($this->assertSession()->waitForElement('css', '[data-ri-pause]', self::WAIT));
  }

  /**
   * Returns the pause button, found afresh.
   */
  private function pauseButton(): NodeElement {
    $button = $this->getSession()->getPage()->find('css', '[data-ri-pause]');
    $this->assertNotNull($button);
    return $button;
  }

  /**
   * Returns the rows of captured requests, found afresh.
   *
   * @phpstan-impure
   *
   * @return \Behat\Mink\Element\NodeElement[]
   *   The rows.
   */
  private function rows(): array {
    return $this->getSession()->getPage()->findAll('css', 'table.ri-recent tbody tr[data-ri-token]');
  }

  /**
   * Waits until the live region says something.
   */
  private function waitForStatus(string $text): bool {
    return $this->getSession()->getPage()->waitFor(self::WAIT / 1000, fn () => str_contains((string) $this->getSession()->getPage()->find('css', '[data-ri-status]')?->getText(), $text));
  }

  /**
   * Makes a request from the open page, as another tab would.
   */
  private function requestFromPage(string $path): void {
    $this->getSession()->executeScript('fetch(' . json_encode(base_path() . ltrim($path, '/')) . ", {credentials: 'same-origin'});");
  }

  /**
   * Waits until a number of captures are stored.
   */
  private function waitForStored(int $count): void {
    $storage = $this->container->get(ProfileStorage::class);
    $this->assertTrue($this->getSession()->getPage()->waitFor(self::WAIT / 1000, fn () => count($storage->list($this->uid)) >= $count), "$count captures were stored.");
  }

  /**
   * Tests that new captures appear, are announced, and can be paused.
   *
   * Also that a row already shown is never replaced, and that nothing moves
   * while the pointer is over the list.
   */
  public function testLiveList(): void {
    $assert = $this->assertSession();
    $page = $this->getSession()->getPage();
    $assert->pageTextContains('Nothing captured yet.');
    $this->assertSame('false', $this->pauseButton()->getAttribute('aria-pressed'));

    $this->requestFromPage('/request-inspector-test/cacheable');
    $this->assertNotNull($assert->waitForElement('css', 'table.ri-recent tbody tr[data-ri-token]', self::WAIT));
    $this->assertTrue($this->waitForStatus('1 new request captured.'));
    $assert->linkExists('GET /request-inspector-test/cacheable');
    $assert->pageTextNotContains('Nothing captured yet.');
    // Marked, to tell later whether the row is still the same element.
    $this->getSession()->executeScript("document.querySelector('table.ri-recent tbody tr[data-ri-token]').dataset.riTestMark = 'kept';");

    // With the pointer over the list, a new capture is announced, and the
    // rows stay where they are.
    $page->find('css', 'table.ri-recent tbody tr[data-ri-token] td')?->mouseOver();
    $this->requestFromPage('/request-inspector-test/uncacheable');
    $this->waitForStored(2);
    $this->assertTrue($this->waitForStatus('It appears when the pointer or focus leaves the list.'));
    $this->assertCount(1, $this->rows());
    // Moving away shows it, above the first one, which was kept as it was.
    $page->find('css', 'h1')?->mouseOver();
    $this->assertTrue($page->waitFor(self::WAIT / 1000, fn () => count($this->rows()) === 2));
    $this->assertSame('kept', $this->getSession()->evaluateScript("document.querySelectorAll('table.ri-recent tbody tr[data-ri-token]')[1].dataset.riTestMark || ''"));

    // Paused: a new capture is stored, but the list stays as it was.
    $this->pauseButton()->press();
    $this->assertSame('true', $this->pauseButton()->getAttribute('aria-pressed'));
    $this->assertTrue($this->waitForStatus('Live updates paused.'));
    $this->requestFromPage('/request-inspector-test/lazy');
    $this->waitForStored(3);
    $this->assertCount(2, $this->rows());

    // Resumed: it catches up straight away.
    $this->pauseButton()->press();
    $this->assertSame('false', $this->pauseButton()->getAttribute('aria-pressed'));
    $this->assertNotNull($assert->waitForLink('GET /request-inspector-test/lazy', self::WAIT));
    $this->assertTrue($page->waitFor(self::WAIT / 1000, fn () => count($this->rows()) === 3));
    $this->assertTrue($this->waitForStatus('1 new request captured.'));
  }

  /**
   * Tests filtering the query table and drawing the timeline bars.
   */
  public function testQueryFilterAndTimeline(): void {
    $this->requestFromPage('/request-inspector-test/noisy');
    $this->waitForStored(1);
    $token = $this->container->get(ProfileStorage::class)->list($this->uid)[0]['token'];
    $this->drupalGet('/admin/reports/request-inspector/' . $token);
    $assert = $this->assertSession();
    $page = $this->getSession()->getPage();

    // Direct rows only: each query's details hold a small table of values.
    // Rows are always found afresh, never kept across a change.
    $visibleRows = static fn () => count(array_filter($page->findAll('css', '#ri-queries > tbody > tr'), static fn ($row) => $row->isVisible()));
    $total = count($page->findAll('css', '#ri-queries > tbody > tr'));
    $this->assertGreaterThan(6, $total);
    $this->assertSame($total, $visibleRows());
    $assert->fieldExists('Filter queries')->setValue('users_field_data');
    $this->assertTrue($assert->waitForText('rows shown.', self::WAIT));
    // The six lookups, plus loading the developer's own account.
    $this->assertTrue($page->waitFor(self::WAIT / 1000, static fn () => $visibleRows() < $total));
    $this->assertGreaterThanOrEqual(6, $visibleRows());
    foreach ($page->findAll('css', '#ri-queries > tbody > tr') as $row) {
      if ($row->isVisible()) {
        $this->assertStringContainsString('users_field_data', $row->getText());
      }
    }
    $assert->fieldExists('Filter queries')->setValue('');
    $this->assertTrue($page->waitFor(self::WAIT / 1000, static fn () => $visibleRows() === $total));

    // Timeline bars are positioned by the script.
    $page->find('css', '#ri-timeline summary')?->click();
    $width = $this->getSession()->evaluateScript("(() => { const bar = document.querySelector('.ri-bar'); return bar ? bar.style.getPropertyValue('--ri-bar-width') : ''; })()");
    $this->assertMatchesRegularExpression('/^\d+(\.\d+)?%$/', (string) $width);
  }

}
