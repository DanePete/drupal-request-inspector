<?php

declare(strict_types=1);

namespace Drupal\request_inspector;

/**
 * Holds the recording in progress, if this request is being inspected.
 *
 * This service has no dependencies on purpose: the outbound HTTP middleware
 * and the observers swapped into the render pipeline ask it on every call
 * whether anything is listening, so creating it must cost nothing.
 */
final class InspectionContext {

  /**
   * The recording in progress, or NULL when nothing is being inspected.
   */
  public ?Recording $recording = NULL;

  /**
   * Returns the recording in progress, if any.
   */
  public function recording(): ?Recording {
    return $this->recording;
  }

}
