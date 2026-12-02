<?php

declare(strict_types=1);

namespace Drupal\request_inspector;

use Drupal\request_inspector\Profile\RequestDescriber;

/**
 * The data collected while one request is inspected.
 *
 * Collectors write into their own bucket of $data. Everything here is plain
 * arrays and scalars, so the finished profile can be stored in key-value
 * storage and read back by a later version of the module without depending on
 * class definitions.
 */
final class Recording {

  /**
   * Recording an inspected request of the current user.
   */
  public const string MODE_REQUEST = 'request';

  /**
   * Recording the anonymous probe sub-request.
   */
  public const string MODE_PROBE = 'probe';

  /**
   * Whether the activation was confirmed against the authenticated account.
   */
  public bool $confirmed = FALSE;

  /**
   * Whether the recording ended and its profile was built.
   */
  public bool $finished = FALSE;

  /**
   * Collector buckets, keyed by collector name.
   *
   * @var array<string, array<string, mixed>>
   */
  public array $data = [];

  /**
   * Limitations of this recording, as machine-readable codes with arguments.
   *
   * @var list<array{code: string, args?: array<string, string|int|float>}>
   */
  public array $notes = [];

  /**
   * Request facts gathered as the request is handled.
   *
   * @var array<string, mixed>
   */
  public array $request = [];

  /**
   * Response facts gathered when the response is known.
   *
   * @var array<string, mixed>
   */
  public array $response = [];

  /**
   * Memory in use when the recording started, in bytes.
   */
  public readonly int $memoryStart;

  /**
   * High-resolution time when the recording started, in nanoseconds.
   */
  public readonly int|float $startedHr;

  /**
   * Wall-clock time when the recording started, as a Unix timestamp.
   */
  public readonly float $startedAt;

  /**
   * Values never stored wherever they turn up, such as the session ID.
   *
   * @var array<string, true>
   */
  public array $secrets = [];

  /**
   * Adds a value that must never be stored, in any form it is found.
   *
   * Also in the form a LIKE pattern takes it: core escapes the raw path of
   * every request for its path alias lookup (Connection::escapeLike()), so a
   * one-time login hash with an underscore reaches the recorded query value
   * as "abc\_def". Core's hashes are base64url, so about half have one.
   *
   * And in lower case: core's route lookup lowercases the path and asks the
   * router table for every outline of it with literal parts, so a one-time
   * login hash or a cron key in the path reaches a recorded query value as
   * "/user/reset/2/%/abc-def".
   */
  public function addSecret(string $value): void {
    if (strlen($value) < RequestDescriber::MIN_SECRET_LENGTH) {
      return;
    }
    foreach ([$value, mb_strtolower($value)] as $form) {
      $this->secrets[$form] = TRUE;
      $this->secrets[addcslashes($form, '\\%_')] = TRUE;
    }
  }

  /**
   * Returns the secrets to keep out of the capture, longest first.
   *
   * @return list<string>
   *   The secrets.
   */
  public function secretList(): array {
    $list = array_map('strval', array_keys($this->secrets));
    usort($list, static fn (string $a, string $b) => strlen($b) <=> strlen($a));
    return $list;
  }

  /**
   * Constructs a Recording.
   *
   * @param string $token
   *   The random token the profile is stored and fetched under.
   * @param int $uid
   *   The account the recording belongs to.
   * @param string $mode
   *   One of the MODE_* constants.
   * @param float $requestTime
   *   When PHP started handling the request (REQUEST_TIME_FLOAT).
   * @param array<string, int|float|bool> $limits
   *   The capture limits from configuration, copied so a config change in the
   *   middle of a request cannot change the shape of what is recorded.
   */
  public function __construct(
    public readonly string $token,
    public readonly int $uid,
    public readonly string $mode,
    public readonly float $requestTime,
    public readonly array $limits,
  ) {
    $this->memoryStart = memory_get_usage();
    $this->startedHr = hrtime(TRUE);
    $this->startedAt = microtime(TRUE);
  }

  /**
   * Returns milliseconds elapsed since PHP started handling the request.
   */
  public function sinceRequestStart(): float {
    return round((microtime(TRUE) - $this->requestTime) * 1000, 3);
  }

  /**
   * Returns a capture limit.
   */
  public function limit(string $name): int|float|bool {
    return $this->limits[$name];
  }

  /**
   * Adds a note about something this recording could not capture.
   *
   * @param string $code
   *   A machine-readable code, explained when the profile is displayed.
   * @param array<string, string|int|float> $args
   *   Values for the explanation.
   */
  public function note(string $code, array $args = []): void {
    foreach ($this->notes as $note) {
      if ($note['code'] === $code) {
        return;
      }
    }
    $this->notes[] = ['code' => $code, 'args' => $args];
  }

}
