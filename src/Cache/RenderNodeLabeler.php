<?php

declare(strict_types=1);

namespace Drupal\request_inspector\Cache;

use Drupal\Core\Entity\EntityTypeManagerInterface;

/**
 * Names the cacheable parts of a page in terms a site builder recognizes.
 *
 * Render cache keys such as "entity_view:block:olivero_main_menu" identify a
 * subtree exactly but say little to a person. This turns them into structured
 * subjects (a block with its label and region, an entity with its label, a
 * view display), loading the entities they name. It runs after the response
 * has been sent, and loads at most a fixed number of entities.
 */
final class RenderNodeLabeler {

  /**
   * Entities loaded per entity type.
   */
  private const int MAX_PER_TYPE = 100;

  /**
   * The lazy builder that renders blocks.
   */
  private const string BLOCK_LAZY_BUILDER = 'Drupal\block\BlockViewBuilder::lazyBuilder';

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * Adds a "subject" to every node and placeholder of a cache section.
   *
   * @param array<string, mixed> $cache
   *   The cache section of a profile.
   */
  public function label(array &$cache): void {
    $wanted = [];
    foreach ($cache['nodes'] as $node) {
      if (($node['keys'][0] ?? NULL) === 'entity_view' && isset($node['keys'][1], $node['keys'][2])) {
        $wanted[$node['keys'][1]][$node['keys'][2]] = TRUE;
      }
    }
    foreach ($cache['placeholders'] as $placeholder) {
      if ($placeholder['callback'] === self::BLOCK_LAZY_BUILDER && isset($placeholder['args'][0])) {
        $wanted['block'][$placeholder['args'][0]] = TRUE;
      }
    }
    $entities = $this->load($wanted);
    foreach ($cache['nodes'] as &$node) {
      $node['subject'] = $this->subject($node['keys'], $entities);
    }
    unset($node);
    foreach ($cache['placeholders'] as &$placeholder) {
      if ($placeholder['callback'] === self::BLOCK_LAZY_BUILDER && isset($placeholder['args'][0])) {
        $placeholder['subject'] = $this->subject(['entity_view', 'block', $placeholder['args'][0]], $entities);
      }
      elseif ($placeholder['keys']) {
        $placeholder['subject'] = $this->subject($placeholder['keys'], $entities);
      }
      else {
        $placeholder['subject'] = ['kind' => 'callback', 'callback' => $placeholder['callback']];
      }
    }
    unset($placeholder);
  }

  /**
   * Loads the entities named in render cache keys.
   *
   * @param array<string, array<string, bool>> $wanted
   *   Entity IDs keyed by entity type.
   *
   * @return array<string, array<string, array{label: string, region?: string, plugin?: string}>>
   *   What is needed to name each entity, keyed by entity type and ID.
   */
  private function load(array $wanted): array {
    $result = [];
    foreach ($wanted as $entityTypeId => $ids) {
      if (!$this->entityTypeManager->hasDefinition($entityTypeId)) {
        continue;
      }
      try {
        $entities = $this->entityTypeManager->getStorage($entityTypeId)->loadMultiple(array_slice(array_keys($ids), 0, self::MAX_PER_TYPE));
      }
      catch (\Throwable) {
        continue;
      }
      foreach ($entities as $id => $entity) {
        $info = ['label' => (string) $entity->label()];
        if ($entityTypeId === 'block' && method_exists($entity, 'getRegion') && method_exists($entity, 'getPluginId')) {
          $info['region'] = (string) $entity->getRegion();
          $info['plugin'] = (string) $entity->getPluginId();
        }
        $result[$entityTypeId][(string) $id] = $info;
      }
    }
    return $result;
  }

  /**
   * Describes what a set of render cache keys refers to.
   *
   * @param list<string> $keys
   *   The cache keys.
   * @param array<string, array<string, array{label: string, region?: string, plugin?: string}>> $entities
   *   Loaded entity names.
   *
   * @return array<string, string>
   *   A subject: "kind" plus the fields for that kind.
   */
  private function subject(array $keys, array $entities): array {
    if (($keys[0] ?? NULL) === 'entity_view' && isset($keys[1], $keys[2])) {
      $info = $entities[$keys[1]][$keys[2]] ?? NULL;
      if ($keys[1] === 'block') {
        return [
          'kind' => 'block',
          'id' => $keys[2],
          'label' => $info['label'] ?? '',
          'region' => $info['region'] ?? '',
          'plugin' => $info['plugin'] ?? '',
        ];
      }
      return [
        'kind' => 'entity',
        'entity_type' => $keys[1],
        'id' => $keys[2],
        'view_mode' => $keys[3] ?? '',
        'label' => $info['label'] ?? '',
      ];
    }
    if (($keys[0] ?? NULL) === 'view' && isset($keys[1])) {
      return ['kind' => 'view', 'id' => $keys[1], 'display' => $keys[3] ?? ''];
    }
    return ['kind' => 'other', 'keys' => implode(':', $keys)];
  }

}
