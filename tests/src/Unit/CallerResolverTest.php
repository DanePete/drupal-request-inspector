<?php

declare(strict_types=1);

namespace Drupal\Tests\request_inspector\Unit;

use Drupal\Core\Extension\Extension;
use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\Extension\ThemeExtensionList;
use Drupal\request_inspector\Profile\CallerResolver;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests turning backtraces into short stacks, and files into components.
 */
#[CoversClass(CallerResolver::class)]
#[Group('request_inspector')]
final class CallerResolverTest extends UnitTestCase {

  /**
   * Builds a resolver for a fake site in /srv/acme/web.
   */
  private function resolver(): CallerResolver {
    $modules = $this->createStub(ModuleExtensionList::class);
    $modules->method('getAllInstalledInfo')->willReturn(['node' => [], 'acme_orders' => [], 'acme' => []]);
    $modules->method('getPath')->willReturnMap([
      ['node', 'core/modules/node'],
      ['acme_orders', 'modules/custom/acme_orders'],
      ['acme', 'profiles/acme'],
    ]);
    $module = $this->createStub(Extension::class);
    $module->method('getType')->willReturn('module');
    $profile = $this->createStub(Extension::class);
    $profile->method('getType')->willReturn('profile');
    $modules->method('get')->willReturnMap([
      ['node', $module],
      ['acme_orders', $module],
      ['acme', $profile],
    ]);
    $themes = $this->createStub(ThemeExtensionList::class);
    $themes->method('getAllInstalledInfo')->willReturn(['northwind' => []]);
    $themes->method('getPath')->willReturnMap([['northwind', 'themes/custom/northwind']]);
    return new CallerResolver('/srv/acme/web', $modules, $themes);
  }

  /**
   * Tests that only the unbroken run of pass-through frames on top is cut.
   */
  public function testFramesTrimOnlyTheTopRun(): void {
    $trace = [
      [
        'function' => 'stack',
        'class' => 'Drupal\request_inspector\Collector\DatabaseCollector',
        'file' => '/a.php',
        'line' => 1,
      ],
      [
        'function' => 'callListeners',
        'class' => 'Symfony\Component\EventDispatcher\EventDispatcher',
        'file' => '/b.php',
        'line' => 2,
      ],
      [
        'function' => 'execute',
        'class' => 'Drupal\Core\Database\StatementWrapperIterator',
        'file' => '/c.php',
        'line' => 3,
      ],
      [
        'function' => 'execute',
        'class' => 'Drupal\Core\Database\Query\Select',
        'file' => '/srv/acme/web/modules/custom/acme_orders/src/OrderRepository.php',
        'line' => 40,
      ],
      [
        'function' => 'load',
        'class' => 'Drupal\acme_orders\OrderRepository',
        'file' => '/srv/acme/web/modules/custom/acme_orders/src/Controller/Orders.php',
        'line' => 12,
      ],
      [
        'function' => 'list',
        'class' => 'Drupal\acme_orders\Controller\Orders',
        'file' => '/srv/acme/vendor/symfony/http-kernel/HttpKernel.php',
        'line' => 181,
      ],
      // The whole request runs inside a listener: this frame is far down and
      // must not cut the stack.
      [
        'function' => 'dispatch',
        'class' => 'Symfony\Component\EventDispatcher\EventDispatcher',
        'file' => '/srv/acme/web/core/x.php',
        'line' => 5,
      ],
      ['function' => 'handle', 'class' => 'Drupal\Core\DrupalKernel'],
    ];
    $frames = CallerResolver::frames($trace, [
      'Drupal\request_inspector\\',
      'Symfony\Component\EventDispatcher\\',
      'Drupal\Core\Database\\',
    ], 10);
    $this->assertSame('Drupal\acme_orders\OrderRepository::load', $frames[0]['call']);
    $this->assertSame('/srv/acme/web/modules/custom/acme_orders/src/OrderRepository.php:40', $frames[0]['at']);
    $this->assertSame('Drupal\acme_orders\Controller\Orders::list', $frames[1]['call']);
    $this->assertCount(4, $frames);
    $this->assertSame('Drupal\Core\DrupalKernel::handle', $frames[3]['call']);

    $this->assertCount(2, CallerResolver::frames($trace, [], 2));
  }

  /**
   * Tests relative paths and components.
   */
  public function testComponents(): void {
    $resolver = $this->resolver();
    $this->assertSame('modules/custom/acme_orders/src/X.php:3', $resolver->relativize('/srv/acme/web/modules/custom/acme_orders/src/X.php:3'));
    $this->assertSame('../vendor/guzzlehttp/guzzle/src/Client.php', $resolver->relativize('/srv/acme/vendor/guzzlehttp/guzzle/src/Client.php'));
    $this->assertSame('/elsewhere/file.php', $resolver->relativize('/elsewhere/file.php'));

    $this->assertSame(['type' => 'module', 'name' => 'acme_orders'], $resolver->component('modules/custom/acme_orders/src/X.php:3'));
    $this->assertSame(['type' => 'module', 'name' => 'node'], $resolver->component('core/modules/node/src/NodeStorage.php'));
    $this->assertSame(['type' => 'core', 'name' => 'core'], $resolver->component('core/lib/Drupal/Core/Entity/EntityStorageBase.php'));
    $this->assertSame(['type' => 'theme', 'name' => 'northwind'], $resolver->component('themes/custom/northwind/northwind.theme'));
    $this->assertSame(['type' => 'profile', 'name' => 'acme'], $resolver->component('profiles/acme/acme.profile'));
    $this->assertSame(['type' => 'vendor', 'name' => 'guzzlehttp/guzzle'], $resolver->component('../vendor/guzzlehttp/guzzle/src/Client.php'));
    $this->assertSame(['type' => 'other', 'name' => ''], $resolver->component('/elsewhere/file.php'));
  }

  /**
   * Tests a module symlinked into the site, as Composer path repositories do.
   */
  public function testSymlinkedModule(): void {
    $root = sys_get_temp_dir() . '/request_inspector_' . bin2hex(random_bytes(4));
    mkdir($root . '/web/modules/contrib', 0777, TRUE);
    mkdir($root . '/checkout/acme_orders/src', 0777, TRUE);
    symlink($root . '/checkout/acme_orders', $root . '/web/modules/contrib/acme_orders');
    try {
      $modules = $this->createStub(ModuleExtensionList::class);
      $modules->method('getAllInstalledInfo')->willReturn(['acme_orders' => []]);
      $modules->method('getPath')->willReturn('modules/contrib/acme_orders');
      $module = $this->createStub(Extension::class);
      $module->method('getType')->willReturn('module');
      $modules->method('get')->willReturn($module);
      $themes = $this->createStub(ThemeExtensionList::class);
      $themes->method('getAllInstalledInfo')->willReturn([]);
      $resolver = new CallerResolver($root . '/web', $modules, $themes);
      $real = realpath($root . '/checkout/acme_orders') . '/src/Orders.php:9';
      $relative = $resolver->relativize($real);
      $this->assertSame('modules/contrib/acme_orders/src/Orders.php:9', $relative);
      $this->assertSame(['type' => 'module', 'name' => 'acme_orders'], $resolver->component($relative));
    }
    finally {
      unlink($root . '/web/modules/contrib/acme_orders');
      rmdir($root . '/checkout/acme_orders/src');
      rmdir($root . '/checkout/acme_orders');
      rmdir($root . '/checkout');
      rmdir($root . '/web/modules/contrib');
      rmdir($root . '/web/modules');
      rmdir($root . '/web');
      rmdir($root);
    }
  }

  /**
   * Tests naming the component responsible for a stack.
   */
  public function testResponsible(): void {
    $resolver = $this->resolver();
    $stack = [
      ['call' => 'a', 'at' => 'core/lib/Drupal/Core/Cache/DatabaseBackend.php:1'],
      ['call' => 'b', 'at' => 'core/modules/node/src/NodeStorage.php:2'],
      ['call' => 'c', 'at' => 'modules/custom/acme_orders/src/X.php:3'],
    ];
    $this->assertSame('acme_orders', $resolver->responsible($stack)['name']);
    $this->assertSame('node', $resolver->responsible(array_slice($stack, 0, 2))['name']);
    $this->assertSame('core', $resolver->responsible(array_slice($stack, 0, 1))['name']);
    $this->assertSame('core', $resolver->responsible([])['name']);
  }

}
