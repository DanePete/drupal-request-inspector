<?php

/**
 * @file
 * Hooks and events provided by the Request Inspector module.
 *
 * The module provides no hooks. It dispatches two events, only on requests a
 * developer is inspecting, so subscribing to them costs nothing elsewhere.
 */

declare(strict_types=1);

/**
 * @addtogroup events
 * @{
 */

/**
 * Starts collecting data of your own for an inspected request.
 *
 * \Drupal\request_inspector\Event\InspectionStartedEvent is dispatched once
 * the inspection is confirmed against the logged-in account, just after
 * authentication. It carries the capture's token and the request.
 *
 * @code
 * final class AcmeInspectorSubscriber implements EventSubscriberInterface {
 *
 *   private bool $active = FALSE;
 *
 *   public static function getSubscribedEvents(): array {
 *     return [
 *       InspectionStartedEvent::class => 'onStarted',
 *       ProfileCollectedEvent::class => 'onCollected',
 *     ];
 *   }
 *
 *   public function onStarted(InspectionStartedEvent $event): void {
 *     $this->active = TRUE;
 *   }
 *
 *   public function onCollected(ProfileCollectedEvent $event): void {
 *     $event->addSection('acme_stock', 'Stock lookups', ['SKU', 'Cached'], [
 *       ['acme-1', TRUE],
 *     ]);
 *   }
 *
 * }
 * @endcode
 *
 * @see \Drupal\request_inspector\Event\InspectionStartedEvent
 */

/**
 * Adds a section to, or reads, a captured request before it is stored.
 *
 * \Drupal\request_inspector\Event\ProfileCollectedEvent is dispatched after
 * the response has been sent, with the finished profile. Call addSection() to
 * add a table: it appears on the capture's page under its own heading. Values
 * are stored and shown as plain text, so they are always escaped, and at most
 * 500 rows are kept.
 *
 * @see \Drupal\request_inspector\Event\ProfileCollectedEvent
 */

/**
 * @} End of "addtogroup events".
 */
