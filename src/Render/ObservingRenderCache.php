<?php

declare(strict_types=1);

namespace Drupal\request_inspector\Render;

use Drupal\Core\Render\RenderCacheInterface;
use Drupal\request_inspector\Collector\CacheCollector;

/**
 * Passes every call to the real render cache and tells the collector.
 *
 * The renderer asks the render cache for every element that has cache keys
 * before rendering it, and hands it back afterwards with the cacheability its
 * children added. Those two calls bracket each cacheable subtree, which is how
 * the collector rebuilds the tree of blocks, entities and views on the page
 * and finds the ones that made it uncacheable.
 *
 * This wrapper is put in the container only for an inspected request, and
 * only before the renderer has been created. It changes no result.
 */
final class ObservingRenderCache implements RenderCacheInterface {

  public function __construct(
    private readonly RenderCacheInterface $inner,
    private readonly CacheCollector $collector,
  ) {}

  /**
   * Returns the render cache this wrapper passes calls to.
   */
  public function inner(): RenderCacheInterface {
    return $this->inner;
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string|int, mixed> $elements
   *   A rendered element.
   *
   * @return array<string|int, mixed>
   *   Its cacheable copy.
   */
  public function getCacheableRenderArray(array $elements) {
    $result = $this->inner->getCacheableRenderArray($elements);
    $trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2);
    $this->collector->renderArrayFinished($result, ($trace[1]['class'] ?? '') . '::' . ($trace[1]['function'] ?? ''));
    return $result;
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string|int, mixed> $elements
   *   An element with cache keys.
   *
   * @return array<string|int, mixed>|false
   *   The cached element, or FALSE.
   */
  public function get(array $elements) {
    $result = $this->inner->get($elements);
    $this->collector->renderCacheGet($elements, $result);
    return $result;
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string|int, array<string|int, mixed>> $multiple_elements
   *   Elements with cache keys.
   *
   * @return array<string|int, array<string|int, mixed>>
   *   The cached elements found.
   */
  public function getMultiple(array $multiple_elements): array {
    $results = $this->inner->getMultiple($multiple_elements);
    $this->collector->renderCacheGetMultiple($multiple_elements, $results);
    return $results;
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string|int, mixed> $elements
   *   The rendered element.
   * @param array<string|int, mixed> $pre_bubbling_elements
   *   The element's own cacheability before rendering.
   */
  public function set(array &$elements, array $pre_bubbling_elements): ?bool {
    $result = $this->inner->set($elements, $pre_bubbling_elements);
    $this->collector->renderCacheSet($elements, $pre_bubbling_elements);
    return $result;
  }

}
