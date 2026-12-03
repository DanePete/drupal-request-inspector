<?php

declare(strict_types=1);

namespace Drupal\request_inspector\Cache;

use Drupal\Core\PageCache\RequestPolicyInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tells Dynamic Page Cache to render the anonymous probe's page afresh.
 *
 * Added to Dynamic Page Cache's request policy only when a probe runs, and
 * it has no opinion on any request but the probe's own.
 */
final class ProbeBypassPolicy implements RequestPolicyInterface {

  /**
   * {@inheritdoc}
   */
  public function check(Request $request): ?string {
    return $request->attributes->get(AnonymousProbe::ATTRIBUTE) === TRUE ? static::DENY : NULL;
  }

}
