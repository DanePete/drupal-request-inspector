<?php

declare(strict_types=1);

namespace Drupal\Tests\request_inspector\Kernel;

use Drupal\Core\Security\TrustedCallbackInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\request_inspector\Collector\CacheCollector;
use Drupal\request_inspector\Render\ObservingPlaceholderGenerator;
use Drupal\request_inspector\Render\ObservingRenderCache;
use Drupal\Tests\request_inspector\Traits\RecordingTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests observing the render pipeline and the kill switch.
 */
#[CoversClass(CacheCollector::class)]
#[CoversClass(ObservingRenderCache::class)]
#[CoversClass(ObservingPlaceholderGenerator::class)]
#[Group('request_inspector')]
#[RunTestsInSeparateProcesses]
final class CacheCollectorTest extends KernelTestBase implements TrustedCallbackInterface {

  use RecordingTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['request_inspector', 'system', 'user'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['request_inspector']);
  }

  /**
   * {@inheritdoc}
   */
  public static function trustedCallbacks(): array {
    return ['greeting'];
  }

  /**
   * A lazy builder that varies per user.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  public static function greeting(): array {
    return ['#markup' => 'Hello', '#cache' => ['contexts' => ['user']]];
  }

  /**
   * Returns the class of the service the container holds now.
   */
  private function serviceClass(string $id): string {
    return get_class($this->container->get($id));
  }

  /**
   * Tests the render tree, sources, placeholders and kill switch callers.
   */
  public function testObservesRendering(): void {
    // The kernel test has created the renderer already; forget it, so that
    // it is created again with the observers, as on a real request.
    $this->container->set('renderer', NULL);
    $collector = $this->container->get(CacheCollector::class);
    $recording = $this->startRecording();
    $collector->start($recording);
    // The container definitions name core's classes; the observers replaced
    // them at run time.
    $this->assertSame(ObservingRenderCache::class, $this->serviceClass('render_cache'));
    $this->assertSame(ObservingPlaceholderGenerator::class, $this->serviceClass('render_placeholder_generator'));

    $build = [
      'outer' => [
        '#cache' => ['keys' => ['acme', 'outer']],
        'inner' => [
          '#cache' => ['keys' => ['acme', 'inner']],
          'stock' => ['#type' => 'html_tag', '#tag' => 'p', '#value' => 'Northwind stock', '#cache' => ['max-age' => 0]],
        ],
        'greeting' => [
          '#lazy_builder' => [self::class . '::greeting', []],
          '#cache' => ['contexts' => ['user']],
        ],
      ],
    ];
    $this->container->get('renderer')->renderInIsolation($build);
    // Rendering placeholders, core asks for the placeholder of an element
    // marked #create_placeholder FALSE only to look up a result it already
    // has; that is not a new placeholder.
    $this->container->get('render_placeholder_generator')->createPlaceholder([
      '#lazy_builder' => [self::class . '::greeting', []],
      '#create_placeholder' => FALSE,
    ]);
    $this->container->get('page_cache_kill_switch')->trigger();
    $collector->stop($recording);

    $export = $collector->export($recording);
    $this->assertSame('full', $export['observation']);
    $keys = array_map(static fn (array $node) => implode(':', $node['keys']), $export['nodes']);
    $this->assertSame(['acme:outer', 'acme:inner'], $keys);
    $this->assertSame(0, $export['nodes'][1]['parent']);
    $this->assertSame(0, $export['nodes'][1]['bubbled']['max-age']);
    $this->assertTrue($export['nodes'][1]['bubbled']['max_age_zero']);
    $this->assertFalse($export['nodes'][1]['stored'], 'A part with max-age 0 is not stored.');
    $this->assertSame(['kind' => 'other', 'keys' => 'acme:inner'], $export['nodes'][1]['subject']);

    // The element without keys that set max-age 0, inside the inner part.
    $maxAge = array_values(array_filter($export['sources'], static fn (array $source) => $source['max_age_zero']));
    $this->assertCount(1, $maxAge);
    $this->assertSame(1, $maxAge[0]['parent']);
    $this->assertSame(['what' => 'type', 'name' => 'html_tag', 'arg' => ''], $maxAge[0]['element']);
    // The per-user lazy builder is seen where it was placed, and marked as
    // having become a placeholder. renderInIsolation() then renders the
    // placeholder straight away; on a page that happens after the page has
    // been judged, in the "placeholder" phase.
    $user = array_values(array_filter($export['sources'], static fn (array $source) => $source['high_contexts'] === ['user']));
    $this->assertSame(0, $user[0]['parent']);
    $this->assertTrue($user[0]['placeholder']);

    // The per-user lazy builder became a placeholder on its own.
    $this->assertCount(1, $export['placeholders']);
    $placeholder = $export['placeholders'][0];
    $this->assertTrue($placeholder['automatic']);
    $this->assertSame(self::class . '::greeting', $placeholder['callback']);
    $this->assertSame(['user'], $placeholder['own']['high_contexts']);

    $this->assertCount(1, $export['kill_switch']);
    $this->assertSame(self::class . '::testObservesRendering', $export['kill_switch'][0]['stack'][0]['call']);

    $culprits = $export['explanation']['findings'];
    $this->assertContains('render.placeholders', array_column($culprits, 'code'));
  }

  /**
   * Tests that observers swapped in too late never claim to see everything.
   *
   * If the renderer already existed when the observers were put in place,
   * every later recording in the same request says so, too.
   */
  public function testObservationNotOverstated(): void {
    $this->container->get('renderer');
    $collector = $this->container->get(CacheCollector::class);
    $collector->prepareObservers();
    $recording = $this->startRecording();
    $collector->start($recording);
    $this->assertSame('partial', $recording->data['cache']['observation']);
    $collector->stop($recording);
  }

  /**
   * Tests that nothing is recorded once the recording has ended.
   */
  public function testQuietAfterRecording(): void {
    $this->container->set('renderer', NULL);
    $collector = $this->container->get(CacheCollector::class);
    $recording = $this->startRecording();
    $collector->start($recording);
    $collector->stop($recording);
    $this->endRecording();
    $build = ['#cache' => ['keys' => ['acme', 'later'], 'max-age' => 0], '#markup' => 'Later'];
    $this->container->get('renderer')->renderInIsolation($build);
    $this->assertSame([], $collector->export($recording)['nodes']);
  }

}
