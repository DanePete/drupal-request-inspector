<?php

declare(strict_types=1);

namespace Drupal\request_inspector_test\EventSubscriber;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Reports peak memory on every response, for the overhead benchmark.
 *
 * Inspected or not, the number is taken at the same point, so the two can be
 * compared.
 */
final class PeakMemorySubscriber implements EventSubscriberInterface {

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [KernelEvents::RESPONSE => ['onResponse', -10000]];
  }

  /**
   * Adds the header.
   */
  public function onResponse(ResponseEvent $event): void {
    if ($event->isMainRequest()) {
      $event->getResponse()->headers->set('X-Test-Peak-Memory', (string) memory_get_peak_usage());
    }
  }

}
