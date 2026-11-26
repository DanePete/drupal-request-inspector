<?php

declare(strict_types=1);

namespace Drupal\Tests\request_inspector\Unit;

use Drupal\request_inspector\Cache\AnonymousProbe;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests which paths the anonymous check accepts.
 */
#[CoversClass(AnonymousProbe::class)]
#[Group('request_inspector')]
final class AnonymousProbePathTest extends UnitTestCase {

  /**
   * Tests path validation.
   *
   * @param string $path
   *   The path.
   * @param string|null $error
   *   The expected error code, or NULL.
   */
  #[DataProvider('providerPaths')]
  public function testValidatePath(string $path, ?string $error): void {
    $this->assertSame($error, AnonymousProbe::validatePath($path));
  }

  /**
   * Provides paths.
   *
   * @return array<string, array{string, string|null}>
   *   Test cases.
   */
  public static function providerPaths(): array {
    return [
      'front' => ['/', NULL],
      'node' => ['/node/1', NULL],
      'query' => ['/search?keys=acme', NULL],
      'empty' => ['', 'not_local'],
      'relative' => ['node/1', 'not_local'],
      'protocol relative' => ['//example.test/node/1', 'not_local'],
      'absolute' => ['https://example.test/node/1', 'not_local'],
      'backslash' => ['/\\example.test', 'invalid'],
      'newline' => ["/node/1\r\nX-Injected: 1", 'invalid'],
      'fragment' => ['/node/1#top', 'invalid'],
      'own page' => ['/admin/reports/request-inspector', 'own_page'],
      'own profile' => ['/admin/reports/request-inspector/abcdefghijklmnopqrstuvwx', 'own_page'],
      'too long' => ['/' . str_repeat('a', 2048), 'not_local'],
    ];
  }

}
