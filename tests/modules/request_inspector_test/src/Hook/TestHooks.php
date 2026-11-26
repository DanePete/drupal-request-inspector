<?php

declare(strict_types=1);

namespace Drupal\request_inspector_test\Hook;

use Drupal\Core\Hook\Attribute\Hook;

/**
 * Hook implementations the hook timing tests invoke.
 */
final class TestHooks {

  /**
   * Implements hook_request_inspector_test_info().
   *
   * @return array<string, bool>
   *   Information to merge.
   */
  #[Hook('request_inspector_test_info')]
  public function info(): array {
    return ['acme' => TRUE];
  }

  /**
   * Implements hook_request_inspector_test_data_alter().
   *
   * @param array<string, mixed> $data
   *   The data, altered by reference.
   * @param mixed $context
   *   A context value, altered by reference.
   */
  #[Hook('request_inspector_test_data_alter')]
  public function dataAlter(array &$data, mixed &$context = NULL): void {
    $data['altered'] = TRUE;
    $context = 'northwind';
  }

}
