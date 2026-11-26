<?php

declare(strict_types=1);

namespace Drupal\request_inspector\Activation;

/**
 * A developer's request to have this request inspected.
 *
 * An activation is only a claim until the profiler confirms it, after
 * authentication, against the account that is actually logged in.
 */
final class Activation {

  /**
   * The flag stored in the developer's own session by the toggle form.
   */
  public const string CARRIER_SESSION = 'session';

  /**
   * A signed token sent in the X-Request-Inspector header by an API client.
   */
  public const string CARRIER_TOKEN = 'token';

  /**
   * Constructs an Activation.
   *
   * @param int $uid
   *   The account that turned the inspector on.
   * @param int $expires
   *   When the activation stops working, as a Unix timestamp.
   * @param string $carrier
   *   One of the CARRIER_* constants.
   */
  public function __construct(
    public readonly int $uid,
    public readonly int $expires,
    public readonly string $carrier,
  ) {}

}
