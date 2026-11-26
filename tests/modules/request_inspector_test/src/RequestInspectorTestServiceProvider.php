<?php

declare(strict_types=1);

namespace Drupal\request_inspector_test;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\DependencyInjection\ServiceModifierInterface;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Builds Drupal's Guzzle handler stack on a fake handler.
 *
 * Every Guzzle middleware, the inspector's included, still wraps the
 * handler, so outbound calls are recorded exactly as in production, but none
 * ever leaves the test.
 */
final class RequestInspectorTestServiceProvider implements ServiceModifierInterface {

  /**
   * {@inheritdoc}
   */
  public function alter(ContainerBuilder $container): void {
    if ($container->hasDefinition('http_handler_stack')) {
      $container->getDefinition('http_handler_stack')->setArguments([new Reference('request_inspector_test.fake_http_handler')]);
    }
  }

}
