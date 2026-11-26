<?php

declare(strict_types=1);

namespace Drupal\Tests\request_inspector\Traits;

use Drupal\request_inspector\InspectionContext;
use Drupal\request_inspector\Profiler;
use Drupal\request_inspector\Recording;

/**
 * Starts a recording directly, for kernel tests of single collectors.
 */
trait RecordingTrait {

  /**
   * Makes a recording the one in progress.
   *
   * @param array<string, int|float|bool> $limits
   *   Limits to override.
   */
  protected function startRecording(array $limits = []): Recording {
    $recording = new Recording('kernelTestToken0123456789', 1, Recording::MODE_REQUEST, microtime(TRUE), $limits + $this->container->get(Profiler::class)->limits());
    $this->container->get(InspectionContext::class)->recording = $recording;
    return $recording;
  }

  /**
   * Ends the recording in progress.
   */
  protected function endRecording(): void {
    $this->container->get(InspectionContext::class)->recording = NULL;
  }

}
