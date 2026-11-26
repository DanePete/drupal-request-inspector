<?php

declare(strict_types=1);

namespace Drupal\request_inspector\Collector;

use Drupal\request_inspector\Recording;

/**
 * Collects one kind of data while a request is inspected.
 *
 * Collectors attach themselves when a recording starts and detach when it
 * stops, so they cost nothing on requests nobody is inspecting.
 */
interface CollectorInterface {

  /**
   * Starts collecting into a recording.
   */
  public function start(Recording $recording): void;

  /**
   * Stops collecting and detaches from everything start() attached to.
   */
  public function stop(Recording $recording): void;

  /**
   * Turns what was collected into this collector's section of the profile.
   *
   * This runs after the response has been sent, so it may do work that would
   * be too slow during collection, such as resolving file paths to modules.
   *
   * @return array<string, mixed>
   *   The section, made only of arrays and scalars.
   */
  public function export(Recording $recording): array;

}
