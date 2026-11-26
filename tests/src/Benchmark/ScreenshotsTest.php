<?php

declare(strict_types=1);

namespace Drupal\Tests\request_inspector\Benchmark;

use Drupal\FunctionalJavascriptTests\WebDriverTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\request_inspector\Profile\ProfileStorage;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Takes screenshots of every screen, for the design review.
 *
 * Every screen in Claro, the main ones in core's Default Admin theme, and the
 * main ones again in Claro with a right-to-left language.
 *
 * Not part of the regular suites. Run it on its own with
 * scripts/module-test.sh <path to this file> js; it writes PNG files to the
 * directory in the REQUEST_INSPECTOR_SCREENSHOTS environment variable, or to
 * the browser output directory.
 */
#[Group('request_inspector_benchmark')]
#[RunTestsInSeparateProcesses]
final class ScreenshotsTest extends WebDriverTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'request_inspector',
    'request_inspector_test',
    'dynamic_page_cache',
    'page_cache',
    'block',
    'language',
  ];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'olivero';

  /**
   * Saves a full-page screenshot.
   */
  private function shoot(string $name, int $width = 1280): void {
    $this->getSession()->executeScript('window.scrollTo(0, 0);');
    $this->getSession()->resizeWindow($width, 900);
    $height = (int) $this->getSession()->evaluateScript('document.documentElement.scrollHeight');
    $this->getSession()->resizeWindow($width, min(max($height, 600), 12000));
    $directory = getenv('REQUEST_INSPECTOR_SCREENSHOTS') ?: $this->htmlOutputDirectory;
    $this->createScreenshot($directory . '/request-inspector-' . $name . '.png');
  }

  /**
   * Takes the screenshots.
   */
  public function testScreens(): void {
    $this->container->get('theme_installer')->install(['claro']);
    $this->config('system.theme')->set('admin', 'claro')->save();
    $developer = $this->drupalCreateUser([
      'use request inspector',
      'view the administration theme',
      'access administration pages',
      'administer request inspector',
    ]);
    $this->drupalLogin($developer);

    $this->drupalGet('/admin/reports/request-inspector');
    $this->shoot('list-off');
    $this->getSession()->getPage()->pressButton('Turn on for 60 minutes');
    foreach ([
      '/request-inspector-test/noisy',
      '/request-inspector-test/uncacheable',
      '/request-inspector-test/lazy',
      '/request-inspector-test/message',
    ] as $path) {
      $this->getSession()->executeScript('fetch(' . json_encode(base_path() . ltrim($path, '/')) . ", {credentials: 'same-origin'});");
    }
    $storage = $this->container->get(ProfileStorage::class);
    $this->getSession()->getPage()->waitFor(60, fn () => count($storage->list((int) $developer->id())) >= 4);
    $this->assertSession()->waitForText('new requests captured', 60000);
    $this->shoot('list-on');
    $this->shoot('list-on-narrow', 400);

    $summaries = $storage->list((int) $developer->id());
    $byUri = array_column($summaries, 'token', 'uri');
    $this->drupalGet('/admin/reports/request-inspector/' . $byUri['/request-inspector-test/uncacheable']);
    $this->getSession()->resizeWindow(1280, 900);
    $this->getSession()->getPage()->fillField('path', '/request-inspector-test/message');
    $this->getSession()->getPage()->pressButton('Check as an anonymous visitor');
    $this->assertSession()->waitForText('For an anonymous visitor', 60000);
    // Reload without the #ri-probe fragment, so the shot starts at the top.
    $this->drupalGet('/admin/reports/request-inspector/' . $byUri['/request-inspector-test/uncacheable']);
    $this->shoot('profile-cache');
    $this->shoot('profile-cache-narrow', 400);
    $this->drupalGet('/admin/reports/request-inspector/' . $byUri['/request-inspector-test/noisy']);
    $this->shoot('profile-noisy');
    $this->drupalGet('/admin/config/development/request-inspector');
    $this->shoot('settings');
    $this->drupalGet('/admin/config/development/request-inspector/reset');
    $this->shoot('reset');

    // Core's newer administration theme (experimental in Drupal 11.4).
    $this->container->get('theme_installer')->install(['default_admin']);
    $this->config('system.theme')->set('admin', 'default_admin')->save();
    $this->drupalGet('/admin/reports/request-inspector');
    $this->shoot('list-default-admin');
    $this->drupalGet('/admin/reports/request-inspector/' . $byUri['/request-inspector-test/uncacheable']);
    $this->shoot('profile-default-admin');
    $this->shoot('profile-default-admin-narrow', 400);
    $this->config('system.theme')->set('admin', 'claro')->save();

    // Right to left: the same pages with an RTL language as the default.
    ConfigurableLanguage::createFromLangcode('ar')->save();
    $this->config('system.site')->set('default_langcode', 'ar')->save();
    $this->rebuildAll();
    $this->drupalGet('/admin/reports/request-inspector');
    $this->shoot('list-rtl');
    $this->drupalGet('/admin/reports/request-inspector/' . $byUri['/request-inspector-test/noisy']);
    $this->shoot('profile-rtl');
    $this->addToAssertionCount(1);
  }

}
