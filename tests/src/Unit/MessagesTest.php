<?php

declare(strict_types=1);

namespace Drupal\Tests\request_inspector\Unit;

use Drupal\request_inspector\Display\Messages;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that every code a capture can contain has words.
 *
 * The codes are read from the source of the classes that produce them, so a
 * new code without a sentence fails here rather than showing up raw on a
 * capture's page.
 */
#[CoversClass(Messages::class)]
#[Group('request_inspector')]
final class MessagesTest extends UnitTestCase {

  /**
   * Returns the codes a source file produces.
   *
   * @return list<string>
   *   The codes.
   */
  private static function codes(string $file, string $pattern): array {
    $source = (string) file_get_contents(dirname(__DIR__, 3) . '/src/' . $file);
    preg_match_all($pattern, $source, $matches);
    $codes = array_values(array_unique($matches[1]));
    sort($codes);
    return $codes;
  }

  /**
   * Tests explanations, highlights, notes and labels.
   */
  public function testEveryCodeHasWords(): void {
    $messages = new Messages($this->getStringTranslationStub());

    $explained = self::codes('Cache/CacheabilityExplainer.php', "/'((?:dpc|page_cache|cache|http|render|advice)\\.[a-z_0-9]+)'/");
    $this->assertGreaterThan(40, count($explained));
    foreach ($explained as $code) {
      $this->assertNotSame($code, (string) $messages->explain($code), "The code $code has an explanation.");
    }

    $highlights = self::codes('Profile/ProfileBuilder.php', "/\\\$add\\('([a-z_0-9]+\\.[a-z_0-9]+)'/");
    $this->assertGreaterThan(12, count($highlights));
    foreach ($highlights as $code) {
      $this->assertNotSame($code, (string) $messages->highlight($code, ['@count' => 2]), "The highlight $code has a sentence.");
    }

    $notes = array_merge(
      self::codes('Profiler.php', "/->note\\('([a-z_]+)'/"),
      self::codes('Collector/CacheCollector.php', "/->note\\('([a-z_]+)'/"),
    );
    $this->assertNotEmpty($notes);
    foreach ($notes as $code) {
      $this->assertNotSame($code, (string) $messages->note($code), "The note $code has a sentence.");
    }

    foreach (['problem', 'warning', 'info', 'ok'] as $severity) {
      $this->assertNotSame('', (string) $messages->severity($severity));
    }
    foreach (['hit', 'stored', 'not_stored', 'not_applicable', 'off'] as $status) {
      $this->assertNotSame('Unknown', (string) $messages->status($status), "The status $status has a label.");
    }
    foreach (['page', 'htmx', 'ajax', 'dialog', 'api', 'form'] as $kind) {
      $this->assertNotSame('', (string) $messages->kind($kind));
    }
  }

  /**
   * Tests how parts of a page are named.
   */
  public function testSubjects(): void {
    $messages = new Messages($this->getStringTranslationStub());
    $this->assertSame('Block “Main navigation” (acme_main_menu) in the primary_menu region', (string) $messages->subject([
      'kind' => 'block',
      'id' => 'acme_main_menu',
      'label' => 'Main navigation',
      'region' => 'primary_menu',
    ]));
    $this->assertSame('Block acme_footer', (string) $messages->subject([
      'kind' => 'block',
      'id' => 'acme_footer',
      'label' => '',
    ]));
    $this->assertSame('node 7 “Northwind catalogue”, teaser view mode', (string) $messages->subject([
      'kind' => 'entity',
      'entity_type' => 'node',
      'id' => '7',
      'label' => 'Northwind catalogue',
      'view_mode' => 'teaser',
    ]));
    $this->assertSame('View frontpage, display page_1', (string) $messages->subject([
      'kind' => 'view',
      'id' => 'frontpage',
      'display' => 'page_1',
    ]));
    $this->assertSame('Status messages', (string) $messages->subject([
      'kind' => 'callback',
      'callback' => 'Drupal\Core\Render\Element\StatusMessages::renderMessages',
    ]));
    $this->assertSame('Callback acme.lazy:greeting', (string) $messages->subject([
      'kind' => 'callback',
      'callback' => 'acme.lazy:greeting',
    ]));
    $this->assertSame('Cached element acme:outer', (string) $messages->subject([
      'kind' => 'other',
      'keys' => 'acme:outer',
    ]));
    $this->assertSame('the form acme_order_form', (string) $messages->element([
      'what' => 'form',
      'name' => 'acme_order_form',
    ]));
    $this->assertSame('A block, for acme_footer', (string) $messages->element([
      'what' => 'lazy_builder',
      'name' => 'Drupal\block\BlockViewBuilder::lazyBuilder',
      'arg' => 'acme_footer',
    ]));
    $this->assertSame('varies by user, session', (string) $messages->placeholderReason('context', ['user', 'session']));
  }

  /**
   * Tests that paths are isolated as left-to-right text.
   */
  public function testLeftToRight(): void {
    $this->assertSame("\u{2066}/node/1\u{2069}", Messages::ltr('/node/1'));
  }

}
