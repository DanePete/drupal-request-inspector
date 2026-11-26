<?php

declare(strict_types=1);

namespace Drupal\request_inspector\Activation;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Utility\Crypt;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\PrivateKey;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Site\Settings;
use Drupal\Core\State\StateInterface;
use Drupal\request_inspector\StackMiddleware\InspectorMiddleware;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

/**
 * Turns the inspector on and off for one developer, and recognizes it.
 *
 * Browsers carry the activation as a flag in the developer's own session,
 * which is server-side data and cannot be forged. API clients without a
 * session send a short-lived token signed with the site's private key and hash
 * salt. Both carry an "epoch": an administrator can raise it to switch off
 * every activation on the site at once.
 */
final class ActivationManager {

  /**
   * The session key that holds a browser activation.
   */
  public const string SESSION_KEY = InspectorMiddleware::SESSION_KEY;

  /**
   * The request header an API client sends its token in.
   */
  public const string HEADER = InspectorMiddleware::HEADER;

  /**
   * The state key that holds the current epoch.
   */
  public const string EPOCH_STATE_KEY = 'request_inspector.epoch';

  /**
   * The version prefix of tokens issued by this class.
   */
  private const string TOKEN_VERSION = 'ri1';

  public function __construct(
    private readonly StateInterface $state,
    private readonly PrivateKey $privateKey,
    private readonly TimeInterface $time,
    private readonly ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * Returns how long a new activation lasts, in seconds.
   */
  public function lifetime(): int {
    return 60 * (int) $this->configFactory->get('request_inspector.settings')->get('activation_minutes');
  }

  /**
   * Turns the inspector on for the account that owns this session.
   *
   * @return int
   *   When the activation expires, as a Unix timestamp.
   */
  public function enable(SessionInterface $session, AccountInterface $account, ?int $lifetime = NULL): int {
    self::assertNotAnonymous($account);
    $expires = $this->time->getRequestTime() + ($lifetime ?? $this->lifetime());
    $session->set(self::SESSION_KEY, [
      'uid' => (int) $account->id(),
      'expires' => $expires,
      'epoch' => $this->epoch(),
    ]);
    return $expires;
  }

  /**
   * Turns the inspector off for this session.
   */
  public function disable(SessionInterface $session): void {
    $session->remove(self::SESSION_KEY);
  }

  /**
   * Returns the activation stored in a session, if it is still valid.
   */
  public function fromSession(SessionInterface $session): ?Activation {
    $flag = $session->get(self::SESSION_KEY);
    if (!is_array($flag) || !isset($flag['uid'], $flag['expires'], $flag['epoch'])) {
      return NULL;
    }
    if ((int) $flag['expires'] <= $this->time->getCurrentTime() || (int) $flag['epoch'] !== $this->epoch()) {
      return NULL;
    }
    return new Activation((int) $flag['uid'], (int) $flag['expires'], Activation::CARRIER_SESSION);
  }

  /**
   * Returns the activation a request carries, if any.
   *
   * The caller has already made the cheap check that the header or the
   * session flag is present; this does the verification.
   */
  public function fromRequest(Request $request): ?Activation {
    $token = $request->headers->get(self::HEADER);
    if ($token !== NULL) {
      return $this->verifyToken($token);
    }
    if (!$request->hasSession()) {
      return NULL;
    }
    $session = $request->getSession();
    $activation = $this->fromSession($session);
    if ($activation === NULL) {
      // Expired, malformed or switched off by an administrator: tidy up so
      // the next request does not even reach this method.
      if ($session->has(self::SESSION_KEY)) {
        $session->remove(self::SESSION_KEY);
      }
      return NULL;
    }
    // The flag belongs to the account the session was started for. Logging
    // in as someone else in the same browser keeps session data, so a
    // mismatch here means the flag is stale.
    if ((int) $session->get('uid', 0) !== $activation->uid) {
      $session->remove(self::SESSION_KEY);
      return NULL;
    }
    return $activation;
  }

  /**
   * Issues a signed token for API clients.
   *
   * The token names the account, so it is useless without that account's own
   * credentials on the same request: the profiler only confirms it when the
   * authenticated user is the account the token was issued to.
   */
  public function issueToken(AccountInterface $account, ?int $lifetime = NULL): string {
    self::assertNotAnonymous($account);
    $payload = [
      'u' => (int) $account->id(),
      'e' => $this->time->getRequestTime() + ($lifetime ?? $this->lifetime()),
      'p' => $this->epoch(),
      'n' => Crypt::randomBytesBase64(9),
    ];
    $encoded = self::base64UrlEncode((string) json_encode($payload));
    return self::TOKEN_VERSION . '.' . $encoded . '.' . $this->sign($encoded);
  }

  /**
   * Verifies a token and returns its activation, or NULL if it is not valid.
   */
  public function verifyToken(string $token): ?Activation {
    // Reject anything that is not exactly three short, URL-safe parts before
    // doing any work on it. \z, not $, which would allow a trailing newline.
    if (strlen($token) > 512 || !preg_match('/^' . self::TOKEN_VERSION . '\.([A-Za-z0-9_-]+)\.([A-Za-z0-9_-]+)\z/', $token, $matches)) {
      return NULL;
    }
    if (!hash_equals($this->sign($matches[1]), $matches[2])) {
      return NULL;
    }
    $payload = json_decode((string) self::base64UrlDecode($matches[1]), TRUE);
    if (!is_array($payload) || !isset($payload['u'], $payload['e'], $payload['p']) || !is_int($payload['u']) || !is_int($payload['e']) || !is_int($payload['p'])) {
      return NULL;
    }
    if ($payload['e'] <= $this->time->getCurrentTime() || $payload['p'] !== $this->epoch()) {
      return NULL;
    }
    return new Activation($payload['u'], $payload['e'], Activation::CARRIER_TOKEN);
  }

  /**
   * Switches off every activation on the site, sessions and tokens alike.
   */
  public function revokeAll(): void {
    $this->state->set(self::EPOCH_STATE_KEY, $this->epoch() + 1);
  }

  /**
   * Returns the current epoch.
   */
  public function epoch(): int {
    return (int) $this->state->get(self::EPOCH_STATE_KEY, 0);
  }

  /**
   * Signs data with a key derived from the private key and the hash salt.
   */
  private function sign(string $data): string {
    $key = hash_hmac('sha256', 'request_inspector', $this->privateKey->get() . Settings::getHashSalt(), TRUE);
    return Crypt::hmacBase64($data, $key);
  }

  /**
   * Encodes data as URL-safe base64 without padding.
   */
  private static function base64UrlEncode(string $data): string {
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
  }

  /**
   * Decodes URL-safe base64 without padding.
   */
  private static function base64UrlDecode(string $data): string|false {
    return base64_decode(strtr($data, '-_', '+/'), TRUE);
  }

  /**
   * Refuses the anonymous account.
   *
   * Every anonymous visitor shares uid 0, so captures made as anonymous would
   * be every anonymous visitor's to read. The permission is restricted, but a
   * site could still grant it to the anonymous role by mistake.
   *
   * @throws \InvalidArgumentException
   *   For the anonymous account.
   */
  public static function assertNotAnonymous(AccountInterface $account): void {
    if ($account->isAnonymous()) {
      throw new \InvalidArgumentException('The request inspector cannot be turned on for the anonymous account.');
    }
  }

}
