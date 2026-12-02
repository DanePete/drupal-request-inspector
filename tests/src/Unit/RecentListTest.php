<?php

declare(strict_types=1);

namespace Drupal\Tests\request_inspector\Unit;

use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\GeneratedUrl;
use Drupal\Core\Routing\UrlGeneratorInterface;
use Drupal\request_inspector\Display\Messages;
use Drupal\request_inspector\Display\RecentList;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the rows of the captured requests list.
 */
#[CoversClass(RecentList::class)]
#[Group('request_inspector')]
final class RecentListTest extends UnitTestCase {

  /**
   * Tests that every column is plain text, escaped once where it is shown.
   *
   * The items feed the table, which escapes them, and the live list, which
   * writes them with textContent; text already escaped would show its
   * entities ("&amp;") in both.
   */
  public function testItemsArePlainText(): void {
    $urls = $this->createStub(UrlGeneratorInterface::class);
    $urls->method('generateFromRoute')->willReturn((new GeneratedUrl())->setGeneratedUrl('/admin/reports/request-inspector/acme'));
    $container = new ContainerBuilder();
    $container->set('url_generator', $urls);
    \Drupal::setContainer($container);

    $translation = $this->getStringTranslationStub();
    $list = new RecentList(new Messages($translation), $this->createStub(DateFormatterInterface::class), $translation);
    $items = $list->items([
      [
        'token' => 'acmeToken0000000000000001',
        'created' => 1796000000,
        'method' => 'GET',
        'uri' => '/search?q=a&b="c"',
        'kind' => 'ajax',
        'parent' => '/search?q=fish&chips=<b>yes</b>',
        'status' => 200,
        'total' => 12.5,
        'queries' => 3,
        'dpc' => 'stored',
        'problems' => 0,
        'warnings' => 0,
      ],
    ]);
    $this->assertSame('GET /search?q=a&b="c"', $items[0]['request']);
    $this->assertSame('from ' . Messages::ltr('/search?q=fish&chips=<b>yes</b>'), $items[0]['parent']);
  }

}
