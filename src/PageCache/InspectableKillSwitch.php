<?php

declare(strict_types=1);

namespace Drupal\request_inspector\PageCache;

use Drupal\Core\PageCache\ResponsePolicy\KillSwitch;

/**
 * Core's page cache kill switch, able to say who pulled it.
 *
 * "Something triggered the kill switch" is the most common answer to "why is
 * this anonymous page not cached?", and the switch itself keeps no record of
 * the caller. This subclass adds an observer that is set only while a request
 * is inspected; otherwise trigger() does one NULL check and behaves exactly
 * like core's. check() is inherited unchanged.
 *
 * The module swaps this class in only when the service's class is still
 * core's, so a site that already replaced the kill switch keeps its own.
 */
class InspectableKillSwitch extends KillSwitch {

  /**
   * Called on trigger() while a request is inspected.
   */
  protected ?\Closure $observer = NULL;

  /**
   * Sets or clears the observer.
   */
  public function setObserver(?\Closure $observer): void {
    $this->observer = $observer;
  }

  /**
   * {@inheritdoc}
   */
  public function trigger(): void {
    if ($this->observer !== NULL) {
      ($this->observer)();
    }
    parent::trigger();
  }

  /**
   * Returns whether the switch has been pulled during this request.
   */
  public function isTriggered(): bool {
    return $this->kill;
  }

  /**
   * Releases the switch and returns whether it had been pulled.
   *
   * The anonymous probe renders a page inside another request. Releasing the
   * switch first means the probe sees only what its own page does, and
   * restore() puts the outer request's state back afterwards.
   */
  public function release(): bool {
    $was = $this->kill;
    $this->kill = FALSE;
    return $was;
  }

  /**
   * Restores the state saved by release().
   */
  public function restore(bool $triggered): void {
    $this->kill = $triggered;
  }

}
