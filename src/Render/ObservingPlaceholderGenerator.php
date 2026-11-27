<?php

declare(strict_types=1);

namespace Drupal\request_inspector\Render;

use Drupal\Core\Render\PlaceholderGenerator;
use Drupal\Core\Render\PlaceholderGeneratorInterface;
use Drupal\request_inspector\Collector\CacheCollector;

/**
 * Passes every call to core's placeholder generator and tells the collector.
 *
 * An element that varies per user or cannot be cached at all is turned into
 * a placeholder and rendered after the rest of the page, so it does not stop
 * the page from being cached. Recording which elements became placeholders,
 * and why, is half of explaining a page's cacheability.
 *
 * Only used when the generator is core's own class, because the interface's
 * static method is forwarded to that class.
 */
final class ObservingPlaceholderGenerator implements PlaceholderGeneratorInterface {

  /**
   * Whether the last shouldAutomaticallyPlaceholder() call returned TRUE.
   */
  private bool $lastAutomatic = FALSE;

  public function __construct(
    private readonly PlaceholderGeneratorInterface $inner,
    private readonly CacheCollector $collector,
  ) {}

  /**
   * Returns the generator this wrapper passes calls to.
   */
  public function inner(): PlaceholderGeneratorInterface {
    return $this->inner;
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string|int, mixed> $element
   *   The element.
   */
  public function canCreatePlaceholder(array $element): bool {
    // The renderer asks this for every element it renders, before rendering
    // it: the one place every element's own cacheability can be seen. It is
    // also where the previous element's placeholder answer is forgotten.
    $this->lastAutomatic = FALSE;
    $this->collector->elementSeen($element);
    return (bool) $this->inner->canCreatePlaceholder($element);
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string|int, mixed> $element
   *   The element.
   */
  public function shouldAutomaticallyPlaceholder(array $element): bool {
    $result = (bool) $this->inner->shouldAutomaticallyPlaceholder($element);
    $this->lastAutomatic = $result;
    return $result;
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string|int, mixed> $element
   *   The element.
   *
   * @return array<string|int, mixed>
   *   The placeholder element.
   */
  public function createPlaceholder(array $element) {
    // The renderer calls shouldAutomaticallyPlaceholder() and, when it says
    // yes, createPlaceholder() on the same element straight afterwards. An
    // element that asked for a placeholder itself never passes the first.
    $automatic = $this->lastAutomatic;
    $this->lastAutomatic = FALSE;
    $result = $this->inner->createPlaceholder($element);
    // While placeholders are rendered, PlaceholderingRenderCache calls this
    // for elements marked #create_placeholder FALSE only to work out their
    // placeholder's markup, to look up a result it already has. Every real
    // placeholder passes canCreatePlaceholder(), which refuses FALSE.
    if (($element['#create_placeholder'] ?? NULL) !== FALSE) {
      $this->collector->placeholderCreated($element, $automatic);
    }
    return $result;
  }

  /**
   * {@inheritdoc}
   *
   * @param string $tag
   *   The tag name.
   * @param array<string, string> $attributes
   *   The attributes.
   */
  public static function createPlaceholderTag(string $tag, array $attributes): string {
    return PlaceholderGenerator::createPlaceholderTag($tag, $attributes);
  }

}
