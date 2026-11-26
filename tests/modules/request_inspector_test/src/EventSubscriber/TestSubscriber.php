<?php

declare(strict_types=1);

namespace Drupal\request_inspector_test\EventSubscriber;

use Drupal\Core\Database\Connection;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\State\StateInterface;
use Drupal\request_inspector\Event\ProfileCollectedEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Keeps what subscribers are handed, and does work after the response.
 */
final class TestSubscriber implements EventSubscriberInterface {

  /**
   * State key: when TRUE, the last ProfileCollectedEvent payload is kept.
   */
  public const string KEEP = 'request_inspector_test.keep_collected';

  /**
   * State key holding the serialized payload of the last event.
   */
  public const string COLLECTED = 'request_inspector_test.collected';

  /**
   * State key set once the work after the response has run.
   */
  public const string TERMINATE_RAN = 'request_inspector_test.terminate_ran';

  public function __construct(
    private readonly StateInterface $state,
    private readonly Connection $database,
    private readonly LoggerChannelFactoryInterface $loggerFactory,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [
      ProfileCollectedEvent::class => 'onCollected',
      // Where automated cron and other after-the-response work runs.
      KernelEvents::TERMINATE => ['onTerminate', 100],
      // After core's FinishResponseSubscriber, which would make a response
      // to a logged-in user private.
      KernelEvents::RESPONSE => ['onResponse', -100],
    ];
  }

  /**
   * Marks the public test page publicly cacheable, as some modules do late.
   */
  public function onResponse(ResponseEvent $event): void {
    if ($event->isMainRequest() && $event->getRequest()->attributes->get('_route') === 'request_inspector_test.public') {
      $event->getResponse()->setPublic();
      $event->getResponse()->setMaxAge(300);
    }
  }

  /**
   * Keeps the payload, when a test asked for it.
   */
  public function onCollected(ProfileCollectedEvent $event): void {
    if ($this->state->get(self::KEEP)) {
      $this->state->set(self::COLLECTED, serialize($event->profile));
    }
  }

  /**
   * Does some work after the response, for requests that ask for it.
   */
  public function onTerminate(TerminateEvent $event): void {
    if ($event->getRequest()->query->has('acme_terminate')) {
      $this->database->query('SELECT 1 AS [acme_terminate_work]')?->fetchField();
      $this->loggerFactory->get('request_inspector_test')->info('Acme work after the response.');
      $this->state->set(self::TERMINATE_RAN, TRUE);
    }
  }

}
