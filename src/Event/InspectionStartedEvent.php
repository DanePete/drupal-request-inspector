<?php

declare(strict_types=1);

namespace Drupal\request_inspector\Event;

use Drupal\Component\EventDispatcher\Event;
use Symfony\Component\HttpFoundation\Request;

/**
 * Dispatched when an inspection is confirmed for the current request.
 *
 * Subscribe to start collecting data of your own for this request only, and
 * add it to the profile from a ProfileCollectedEvent subscriber. Nothing is
 * dispatched on requests nobody inspects.
 */
final class InspectionStartedEvent extends Event {

  public function __construct(
    public readonly string $token,
    public readonly Request $request,
  ) {}

}
