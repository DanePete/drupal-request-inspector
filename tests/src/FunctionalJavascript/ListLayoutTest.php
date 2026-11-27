<?php

declare(strict_types=1);

namespace Drupal\Tests\request_inspector\FunctionalJavascript;

use Drupal\FunctionalJavascriptTests\WebDriverTestBase;
use Drupal\request_inspector\Profile\ProfileStorage;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that the list of captured requests fits a desktop screen.
 *
 * A long request URL (an asset aggregate's, or a page with tracking
 * arguments) used to set the width of its column, so "Dynamic Page Cache"
 * and "Worth a look" sat behind a sideways scroll even at 1440 pixels with
 * the navigation open. The URL now wraps; only narrow screens scroll the
 * table, inside its own region, never the page.
 */
#[Group('request_inspector')]
#[RunTestsInSeparateProcesses]
final class ListLayoutTest extends WebDriverTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['request_inspector', 'navigation'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * A request URL of the length the list keeps (300 characters).
   */
  private const string LONG_URI = '/sites/default/files/css/css_ffY1zbOK7cf5Ba8r4xEaBMNmUVFRmR1jhW9YR3gNpiU.css?delta=1&language=en&theme=default_admin&include=eJxljlEOwyAMQy8E40goTTMUKSQMwqTt9Gt_1on9Wc-2bLROCa02U1IfN4UnF3A2jdHNZIMet-luGvCMqvUKwm8KO91himfYK2sCxKO_wCK2gcThL2Eti3ktLcY569z-aMvHmXDVEqtTV5Cf06H';

  /**
   * Stores captured requests for a developer, as the profiler would.
   */
  private function storeCaptures(int $uid): void {
    $storage = $this->container->get(ProfileStorage::class);
    $now = $this->container->get('datetime.time')->getRequestTime();
    $uris = [
      self::LONG_URI,
      '/node/2?utm_source=newsletter&utm_medium=email&utm_campaign=acme-autumn-clearance',
      '/user/' . $uid,
    ];
    foreach ($uris as $i => $uri) {
      $token = 'acmeListLayout00000000000' . $i;
      $summary = [
        'token' => $token,
        'created' => $now - $i,
        'started' => (float) ($now - $i),
        'expires' => $now + 3600,
        'method' => 'GET',
        'uri' => $uri,
        'kind' => 'page',
        'parent' => $i === 0 ? '/user/' . $uid : NULL,
        'route' => NULL,
        'status' => 200,
        'total' => 64.2,
        'queries' => 15,
        'query_time' => 3.1,
        'http' => 0,
        'dpc' => 'not_applicable',
        'problems' => 1,
        'warnings' => 2,
      ];
      $storage->save([
        'token' => $token,
        'uid' => $uid,
        'created' => $now - $i,
        'expires' => $now + 3600,
        'summary' => $summary,
      ], ['profile_lifetime' => 3600, 'profiles_per_user' => 50]);
    }
  }

  /**
   * Returns the core administration themes present on this site.
   *
   * Drupal 11 ships Claro and Default Admin; Drupal 12 only Default Admin.
   *
   * @return list<string>
   *   Theme machine names.
   */
  private function coreAdminThemes(): array {
    $available = $this->container->get('extension.list.theme')->reset()->getList();
    $themes = array_values(array_filter(['claro', 'default_admin'], static fn (string $theme): bool => isset($available[$theme])));
    $this->assertNotSame([], $themes, 'Core ships at least one administration theme.');
    return $themes;
  }

  /**
   * Opens or closes the navigation sidebar, as a person would.
   */
  private function setNavigation(bool $open): void {
    $session = $this->getSession();
    $button = $session->getPage()->find('css', '.admin-toolbar__expand-button');
    $this->assertNotNull($button, 'The navigation has its expand button.');
    if (($button->getAttribute('aria-expanded') === 'true') !== $open) {
      $button->click();
    }
    $expected = $open ? 'true' : 'false';
    $this->assertTrue($session->wait(10000, "document.querySelector('.admin-toolbar__expand-button').getAttribute('aria-expanded') === '$expected'"));
  }

  /**
   * Turns off transitions, so the layout is final as soon as a state changes.
   */
  private function stopTransitions(): void {
    $this->getSession()->executeScript("const style = document.createElement('style'); style.textContent = '*, *::before, *::after { transition: none !important; animation: none !important; }'; document.head.append(style);");
  }

  /**
   * Returns how the table sits in its region, and whether the page scrolls.
   *
   * @return array{table: int, region: int, page: int, window: int}
   *   Widths in CSS pixels.
   */
  private function measure(): array {
    $measured = $this->getSession()->evaluateScript(<<<'JS'
      (() => {
        const region = document.querySelector('.ri-scroll');
        const table = region.querySelector('table.ri-recent');
        return {
          table: Math.ceil(table.getBoundingClientRect().width),
          region: region.clientWidth,
          page: document.documentElement.scrollWidth,
          window: document.documentElement.clientWidth,
        };
      })()
      JS);
    $this->assertIsArray($measured);
    return [
      'table' => (int) $measured['table'],
      'region' => (int) $measured['region'],
      'page' => (int) $measured['page'],
      'window' => (int) $measured['window'],
    ];
  }

  /**
   * Tests 1440 and 1280 pixels with the navigation open and closed, and 375.
   */
  public function testListFits(): void {
    $developer = $this->drupalCreateUser([
      'use request inspector',
      'access navigation',
      'view the administration theme',
    ]);
    $this->storeCaptures((int) $developer->id());
    $this->drupalLogin($developer);

    foreach ($this->coreAdminThemes() as $theme) {
      $this->container->get('theme_installer')->install([$theme]);
      $this->config('system.theme')->set('admin', $theme)->save();
      foreach ([1440, 1280] as $width) {
        $this->getSession()->resizeWindow($width, 900);
        $this->drupalGet('/admin/reports/request-inspector');
        $this->assertNotNull($this->assertSession()->waitForElement('css', 'table.ri-recent tbody tr[data-ri-token]'));
        $this->stopTransitions();
        foreach ([TRUE, FALSE] as $open) {
          $this->setNavigation($open);
          $size = $this->measure();
          $state = sprintf('%s at %d px, navigation %s: %s', $theme, $width, $open ? 'open' : 'closed', json_encode($size));
          $this->assertLessThanOrEqual($size['region'] + 1, $size['table'], "Every column is in view, with no sideways scroll ($state).");
          $this->assertLessThanOrEqual($size['window'], $size['page'], "The page does not scroll sideways ($state).");
        }
      }

      // On a phone the table may scroll inside its region; the page may not.
      $this->getSession()->resizeWindow(375, 800);
      $this->drupalGet('/admin/reports/request-inspector');
      $this->assertNotNull($this->assertSession()->waitForElement('css', 'table.ri-recent tbody tr[data-ri-token]'));
      $size = $this->measure();
      $this->assertLessThanOrEqual($size['window'], $size['page'], "$theme at 375 px: the page does not scroll sideways: " . json_encode($size));
    }
  }

}
