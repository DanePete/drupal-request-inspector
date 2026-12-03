<?php

declare(strict_types=1);

namespace Drupal\request_inspector\Profile;

use Drupal\request_inspector\Activation\ActivationManager;
use Symfony\Component\HttpFoundation\HeaderBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Describes requests and responses without keeping secrets.
 *
 * Credentials, cookies, CSRF tokens and anything named like a key or token
 * are replaced by "[redacted]" before they are stored, and so is any value
 * that carries credentials whatever its header is called. Request bodies are
 * never stored.
 */
final class RequestDescriber {

  /**
   * Text stored instead of a secret value.
   */
  public const string REDACTED = '[redacted]';

  /**
   * Header and parameter names whose values are never stored.
   *
   * A name is secret if it contains token, secret, passw, signature, session,
   * cookie, authorization, credential, hmac, csrf or api-key (any
   * separator); ends in key; is or has as a part auth, pass, pwd or otp; or is
   * key, sig, code, hash or ticket. The README states this rule.
   */
  private const string SENSITIVE_NAME = '/(authorization|cookie|token|secret|passw|signature|session|api[-_]?key|credential|hmac|csrf|x-request-inspector|(^|[-_])key$|(^|[-_])(auth|pass|pwd|otp)($|[-_])|^(key|sig|code|hash|ticket)$)/i';

  /**
   * Values that carry credentials, whatever their name.
   *
   * HTTP authentication schemes (Basic, Bearer, Digest, "token" and so on),
   * JSON Web Tokens, and the shapes of a few widely used keys: Stripe
   * (sk_live_…), GitHub (ghp_…), Slack (xoxb-…) and AWS access key IDs.
   */
  private const string SENSITIVE_VALUE = '/^\s*(basic|bearer|digest|negotiate|ntlm|hoba|mutual|aws4-hmac-sha256|token)\s|' . self::KEY_SHAPES . '/i';

  /**
   * The same for a query parameter's value, where words are common.
   *
   * "basic income" is a search, not a credential: in a query string an
   * authentication scheme counts only when a token follows it alone.
   */
  private const string SENSITIVE_QUERY_VALUE = '/^\s*(basic|bearer|digest|negotiate|ntlm|hoba|mutual|aws4-hmac-sha256|token)\s+[A-Za-z0-9._~+\/=-]{8,}\s*$|' . self::KEY_SHAPES . '/i';

  /**
   * JSON Web Tokens, and the shapes of widely used keys.
   */
  private const string KEY_SHAPES = '\beyJ[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}\.|\b[srp]k_(live|test)_[A-Za-z0-9]{10,}|\bgh[pousr]_[A-Za-z0-9]{20,}|\bxox[abposr]-[A-Za-z0-9-]{10,}|\bAKIA[0-9A-Z]{16}\b';

  /**
   * Values that are plain words: never looked for elsewhere in a capture.
   *
   * A cookie or a key-named parameter often holds a word ("created",
   * "grid"); looked for everywhere, it would turn up in unrelated text. It is
   * still redacted where it was sent.
   */
  private const string WORD = '/^[A-Za-z]{1,11}$/';

  /**
   * Secrets shorter than this are not looked for elsewhere in a capture.
   *
   * Every value removed from the request is also looked for in everything
   * else the capture holds (a query's values, a cache ID, a log line), and
   * a very short one would match unrelated text.
   */
  public const int MIN_SECRET_LENGTH = 6;

  /**
   * What ::truncate() puts where it cut a value short.
   */
  private const string CUT = '…';

  /**
   * The shortest first part of a cut secret that is redacted.
   */
  private const int CUT_MIN_LENGTH = 4;

  /**
   * The largest JSON request body read for secret fields, in bytes.
   */
  private const int MAX_JSON_BODY = 1048576;

  /**
   * The most request body fields read for secrets.
   */
  private const int MAX_BODY_FIELDS = 2000;

  /**
   * Headers PHP and Symfony derive from Authorization; never stored at all.
   *
   * Symfony's ServerBag decodes a Basic Authorization header into
   * PHP_AUTH_USER and PHP_AUTH_PW, so a request bag holds the password in
   * plain text next to the redacted Authorization header.
   */
  private const array DERIVED_CREDENTIALS = ['php-auth-user', 'php-auth-pw', 'php-auth-digest', 'php-auth-type'];

  /**
   * Core's paths that carry a secret in the path itself.
   *
   * One-time login links (/user/reset/{uid}/{timestamp}/{hash}), account
   * cancellation links (/user/{uid}/cancel/confirm/{timestamp}/{hash}) and
   * cron's key (/cron/{key}), after an optional language prefix. Any one
   * leading segment counts as a prefix, since sites can choose their own; a
   * content path such as /blog/cron/jobs then loses its last part, which is
   * the safe way to be wrong. The second group is the secret part.
   */
  private const array SECRET_PATHS = [
    '#^((?:/[^/]+)?/user/reset/)([^?\#]+)#',
    '#^((?:/[^/]+)?/user/\d+/cancel/confirm/)([^?\#]+)#',
    '#^((?:/[^/]+)?/cron/)([^/?\#]+)#',
  ];

  /**
   * Headers whose values are URLs, stored with secret parameters redacted.
   */
  private const array URL_HEADERS = [
    'referer',
    'location',
    'content-location',
    'hx-current-url',
    'x-original-url',
    'x-rewrite-url',
  ];

  /**
   * Returns what kind of request this is.
   *
   * @return string
   *   One of "htmx", "ajax", "dialog", "api", "form" or "page".
   */
  public static function kind(Request $request): string {
    if ($request->headers->has('HX-Request')) {
      return 'htmx';
    }
    $wrapper = (string) ($request->query->get('_wrapper_format') ?? $request->request->get('_wrapper_format') ?? '');
    if ($wrapper === 'drupal_ajax' || $request->query->has('ajax_form') || $request->request->has('ajax_form')) {
      return 'ajax';
    }
    if (str_starts_with($wrapper, 'drupal_dialog') || $wrapper === 'drupal_modal') {
      return 'dialog';
    }
    if ($wrapper === 'drupal_htmx') {
      return 'htmx';
    }
    $format = (string) ($request->query->get('_format') ?? '');
    // Browsers list application/xml in Accept too, so only the type a client
    // prefers most counts.
    $accept = trim((string) strtok((string) $request->headers->get('Accept', ''), ',;'));
    $type = (string) $request->headers->get('Content-Type', '');
    $data = '#^application/(?:[a-z.+-]*\+)?(?:json|xml)$#';
    if (($format !== '' && $format !== 'html')
      || preg_match($data, $accept)
      || preg_match($data, trim((string) strtok($type, ';')))
      || $request->headers->has(ActivationManager::HEADER)) {
      return 'api';
    }
    if ($request->headers->get('X-Requested-With') === 'XMLHttpRequest') {
      return 'ajax';
    }
    return $request->isMethodSafe() ? 'page' : 'form';
  }

  /**
   * Returns the path of the page that made this request, on the same site.
   *
   * HTMX sends the page's URL in HX-Current-URL; other requests rely on the
   * Referer header, which browsers may trim or leave out.
   */
  public static function parentPath(Request $request): ?string {
    $url = $request->headers->get('HX-Current-URL') ?? $request->headers->get('Referer');
    if (!is_string($url) || $url === '') {
      return NULL;
    }
    $parts = parse_url($url);
    if (!is_array($parts) || (isset($parts['host']) && strcasecmp($parts['host'], $request->getHost()) !== 0)) {
      return NULL;
    }
    $path = $parts['path'] ?? '/';
    $base = $request->getBasePath();
    if ($base !== '' && str_starts_with($path, $base)) {
      $path = substr($path, strlen($base)) ?: '/';
    }
    return self::truncate(self::redactPath($path) . (isset($parts['query']) ? '?' . self::redactQuery($parts['query']) : ''), 512);
  }

  /**
   * Returns the path and query of a request, with secret values redacted.
   */
  public static function uri(Request $request): string {
    $query = $request->getQueryString();
    return self::truncate(self::redactPath($request->getPathInfo()) . ($query !== NULL && $query !== '' ? '?' . self::redactQuery($query) : ''), 2048);
  }

  /**
   * Redacts the secret part of core's paths that carry one.
   *
   * Secrets in the paths of other modules' pages, or of outbound calls (a
   * webhook URL, say), cannot be recognized, and are stored as they are.
   */
  public static function redactPath(string $path): string {
    return preg_replace(self::SECRET_PATHS, '$1' . self::REDACTED, $path) ?? $path;
  }

  /**
   * Redacts a path with its query string, as given to the anonymous check.
   */
  public static function redactPathAndQuery(string $path): string {
    $parts = explode('?', $path, 2);
    $query = $parts[1] ?? '';
    return self::truncate(self::redactPath($parts[0]) . ($query !== '' ? '?' . self::redactQuery($query) : ''), 2048);
  }

  /**
   * Replaces secrets in an SQL statement's string literals only.
   *
   * Identifiers ("created") and keywords are never touched, so a secret
   * that is also a column name leaves the statement readable. Values reach
   * a statement as placeholders anyway, and are scrubbed with its arguments.
   * A literal left open at the end, as by truncation, is scrubbed too.
   *
   * @param string $sql
   *   The statement.
   * @param list<string> $secrets
   *   The secrets, longest first.
   */
  public static function scrubSql(string $sql, array $secrets): string {
    return preg_replace_callback("/'(?:[^'\\\\]|\\\\.|'')*(?:'|$)/s", static fn (array $match) => self::scrub($match[0], $secrets), $sql) ?? $sql;
  }

  /**
   * Replaces every occurrence of some secrets in a string.
   *
   * @param string $text
   *   The text.
   * @param list<string> $secrets
   *   The secrets, longest first.
   */
  public static function scrub(string $text, array $secrets): string {
    foreach ($secrets as $secret) {
      if (str_contains($text, $secret)) {
        $text = str_replace($secrets, self::REDACTED, $text);
        break;
      }
    }
    return str_contains($text, self::CUT) ? self::scrubCut($text, $secrets) : $text;
  }

  /**
   * Replaces the first part of a secret that a size limit cut off.
   *
   * Values are shortened as they are recorded (::truncate()), and scrubbed
   * when the capture is built: a secret that straddles the cut is no longer
   * whole there, so the part of it before each "…" goes too. A part shorter
   * than CUT_MIN_LENGTH is left, since that much would often match by chance.
   *
   * @param string $text
   *   The text.
   * @param list<string> $secrets
   *   The secrets, longest first.
   */
  private static function scrubCut(string $text, array $secrets): string {
    $offset = 0;
    while (($at = strpos($text, self::CUT, $offset)) !== FALSE) {
      foreach ($secrets as $secret) {
        // The longest end of the text before the cut that begins the secret:
        // look for the secret's first characters in the last stretch of it.
        $from = max(0, $at - strlen($secret) + 1);
        $start = substr($secret, 0, self::CUT_MIN_LENGTH);
        while (strlen($secret) > self::CUT_MIN_LENGTH && ($found = strpos($text, $start, $from)) !== FALSE && $found <= $at - self::CUT_MIN_LENGTH) {
          if (str_starts_with($secret, substr($text, $found, $at - $found))) {
            $text = substr($text, 0, $found) . self::REDACTED . substr($text, $at);
            $at = $found + strlen(self::REDACTED);
            break 2;
          }
          $from = $found + 1;
        }
      }
      $offset = $at + strlen(self::CUT);
    }
    return $text;
  }

  /**
   * Redacts the values of sensitive parameters in a query string.
   */
  public static function redactQuery(string $query): string {
    $pairs = [];
    foreach (explode('&', $query) as $pair) {
      if ($pair === '') {
        continue;
      }
      [$name, $value] = array_pad(explode('=', $pair, 2), 2, NULL);
      $name = (string) $name;
      $pairs[] = $value !== NULL && self::isSecretParameter($name, $value) ? $name . '=' . rawurlencode(self::REDACTED) : $pair;
    }
    return implode('&', $pairs);
  }

  /**
   * Returns headers for storage, with secret values redacted.
   *
   * @return array<string, string>
   *   Header values keyed by lower-case name. Multiple values are joined.
   */
  public static function headers(HeaderBag $headers): array {
    $result = [];
    foreach ($headers->all() as $name => $values) {
      $name = strtolower((string) $name);
      if (in_array($name, self::DERIVED_CREDENTIALS, TRUE)) {
        continue;
      }
      if ($name === 'set-cookie') {
        // Keep the cookie names, which explain caching behavior, not values.
        $names = array_map(static fn ($value) => strtok((string) $value, '=') . '=' . self::REDACTED, $values);
        $result[$name] = self::truncate(implode('; ', $names), 1024);
        continue;
      }
      $value = implode(', ', array_map('strval', $values));
      if (preg_match(self::SENSITIVE_NAME, $name) || self::isSecretValue($value)) {
        $result[$name] = self::REDACTED;
      }
      elseif (in_array($name, self::URL_HEADERS, TRUE)) {
        $result[$name] = self::redactUrl($value);
      }
      else {
        $result[$name] = self::truncate($value, 1024);
      }
    }
    ksort($result);
    return $result;
  }

  /**
   * Returns whether a query parameter is secret, by its name or its value.
   *
   * @param string $name
   *   The name, URL-encoded as it was sent.
   * @param string $value
   *   The value, URL-encoded as it was sent.
   */
  private static function isSecretParameter(string $name, string $value): bool {
    // An array-shaped name ("key[]", "pass[x]", "api[key]") is secret if the
    // whole name, or any part of it, is.
    $decoded = urldecode($name);
    $parts = preg_split('/[\[\]]+/', $decoded, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    foreach ([$decoded, ...$parts] as $part) {
      if (preg_match(self::SENSITIVE_NAME, $part)) {
        return TRUE;
      }
    }
    return (bool) preg_match(self::SENSITIVE_QUERY_VALUE, urldecode($value));
  }

  /**
   * Returns every secret value a request carries, to be kept out of a capture.
   *
   * These are the values the rest of this class redacts: secret query
   * parameters (of the request, and of the page it came from), the secret
   * part of core's secret paths, headers that carry credentials (and the
   * credential after an authentication scheme), the password PHP decodes from
   * Basic authentication, and cookie values. They also turn up where no
   * redaction by name can reach them: core's route cache ID holds the whole
   * query string, path alias lookups hold the raw path, and a key may be
   * looked up in the database by its value. Fields of the request body are
   * included by the same rules as query parameters, since the page that
   * receives them may write them to the database. Each is returned as it was
   * sent and URL-encoded, only if at least MIN_SECRET_LENGTH long.
   *
   * @return list<string>
   *   The secrets, longest first.
   */
  public static function secretsIn(Request $request): array {
    $secrets = [];
    $add = static function (string $value, bool $wordsToo = TRUE) use (&$secrets): void {
      $value = trim($value);
      if (!$wordsToo && preg_match(self::WORD, $value)) {
        return;
      }
      if (strlen($value) >= self::MIN_SECRET_LENGTH) {
        foreach ([$value, rawurlencode($value), urlencode($value)] as $form) {
          $secrets[$form] = TRUE;
        }
      }
    };
    $urls = [(string) $request->getRequestUri()];
    foreach (['HX-Current-URL', 'Referer'] as $header) {
      $url = $request->headers->get($header);
      if (is_string($url) && $url !== '') {
        $urls[] = $url;
      }
    }
    foreach ($urls as $url) {
      $parts = parse_url($url);
      if (!is_array($parts)) {
        continue;
      }
      foreach (explode('&', $parts['query'] ?? '') as $pair) {
        [$name, $value] = array_pad(explode('=', $pair, 2), 2, NULL);
        if ($value !== NULL && self::isSecretParameter((string) $name, $value)) {
          $add(urldecode($value), FALSE);
          $add($value, FALSE);
        }
      }
      $path = $parts['path'] ?? '';
      $base = $request->getBasePath();
      if ($base !== '' && str_starts_with($path, $base)) {
        $path = substr($path, strlen($base));
      }
      foreach (self::SECRET_PATHS as $pattern) {
        if (preg_match($pattern, $path, $matches)) {
          $add($matches[2]);
          // The hash on its own, as a query might carry it.
          foreach (explode('/', $matches[2]) as $segment) {
            if (!ctype_digit($segment)) {
              $add($segment);
            }
          }
        }
      }
    }
    // Values sent in the body under a secret name: a form's password field,
    // or a remote service's key on a settings form or from a decoupled front
    // end. The body itself is never stored, but the page that receives them
    // may write them to the database.
    foreach (self::bodyFields($request) as [$names, $value]) {
      foreach ($names as $name) {
        if (preg_match(self::SENSITIVE_NAME, $name)) {
          $add($value, FALSE);
          continue 2;
        }
      }
      if (preg_match(self::SENSITIVE_QUERY_VALUE, $value)) {
        $add($value, FALSE);
      }
    }
    foreach ($request->cookies->all() as $value) {
      if (is_string($value)) {
        $add($value, FALSE);
      }
    }
    foreach ($request->headers->all() as $name => $values) {
      $name = strtolower((string) $name);
      foreach ($values as $value) {
        $value = (string) $value;
        if ($name === 'cookie') {
          // Its values are in the cookie bag, added above.
          continue;
        }
        if ($name === 'php-auth-pw' || $name === 'php-auth-digest') {
          $add($value);
        }
        elseif (preg_match(self::SENSITIVE_NAME, $name) || self::isSecretValue($value)) {
          $add($value);
          if (preg_match('/^\s*[A-Za-z0-9-]+\s+(\S.*)$/', $value, $matches)) {
            $add($matches[1]);
          }
        }
      }
    }
    $list = array_map('strval', array_keys($secrets));
    usort($list, static fn (string $a, string $b) => strlen($b) <=> strlen($a));
    return $list;
  }

  /**
   * Returns the text fields of a request body, with the names leading to each.
   *
   * A form body as PHP parsed it, or a JSON body (up to MAX_JSON_BODY bytes)
   * decoded. Each field comes with every name on its way ("pass", "pass1"
   * for pass[pass1]), so a field is secret if any of them is. At most
   * MAX_BODY_FIELDS fields are looked at.
   *
   * @return list<array{0: list<string>, 1: string}>
   *   The names and the value of each field.
   */
  private static function bodyFields(Request $request): array {
    $data = $request->request->all();
    if ($data === []) {
      $type = strtolower(trim((string) strtok((string) $request->headers->get('Content-Type', ''), ';')));
      $length = $request->headers->get('Content-Length');
      if (!preg_match('#^application/(?:[a-z0-9.+-]*\+)?json$#', $type) || !is_numeric($length) || (int) $length > self::MAX_JSON_BODY) {
        return [];
      }
      // PHP's own depth limit: json_decode() gives up on the whole body
      // past it, so a lower one would lose a shallow secret field beside a
      // deeply nested document.
      $data = json_decode((string) $request->getContent(), TRUE, 512);
      if (!is_array($data)) {
        return [];
      }
    }
    $fields = [];
    self::collectFields($data, [], $fields);
    return $fields;
  }

  /**
   * Adds the text fields of nested body data to a list, with their names.
   *
   * @param array<mixed> $values
   *   The fields at this level.
   * @param list<string> $names
   *   The names leading to them.
   * @param list<array{0: list<string>, 1: string}> $fields
   *   The fields found so far, added to.
   */
  private static function collectFields(array $values, array $names, array &$fields): void {
    foreach ($values as $name => $value) {
      if (count($fields) >= self::MAX_BODY_FIELDS) {
        return;
      }
      $path = is_string($name) ? [...$names, $name] : $names;
      if (is_array($value)) {
        self::collectFields($value, $path, $fields);
      }
      elseif (is_string($value) || is_int($value) || is_float($value)) {
        $fields[] = [$path, (string) $value];
      }
    }
  }

  /**
   * Returns whether a value carries credentials, whatever it is called.
   */
  public static function isSecretValue(string $value): bool {
    return (bool) preg_match(self::SENSITIVE_VALUE, $value);
  }

  /**
   * Redacts every URL found in a piece of text, such as an error message.
   *
   * Transport errors end with " for <url>", and the URL can carry a key.
   */
  public static function redactUrlsIn(string $text): string {
    return preg_replace_callback('#\b[a-z][a-z0-9+.-]*://[^\s"\'<>]+#i', static fn (array $match) => self::redactUrl($match[0]), $text) ?? $text;
  }

  /**
   * Returns a URL with credentials and secret parameters redacted.
   */
  public static function redactUrl(string $url): string {
    $parts = parse_url($url);
    if (!is_array($parts)) {
      return self::truncate($url, 2048);
    }
    $result = (isset($parts['scheme']) ? $parts['scheme'] . '://' : '')
      . (isset($parts['user']) ? self::REDACTED . '@' : '')
      . ($parts['host'] ?? '')
      . (isset($parts['port']) ? ':' . $parts['port'] : '')
      . self::redactPath($parts['path'] ?? '')
      . (isset($parts['query']) ? '?' . self::redactQuery($parts['query']) : '');
    return self::truncate($result, 2048);
  }

  /**
   * Returns facts about a response worth keeping.
   *
   * @return array<string, mixed>
   *   The status, content type, size where known, class and headers.
   */
  public static function response(Response $response): array {
    $content = $response->getContent();
    return [
      'status' => $response->getStatusCode(),
      'content_type' => (string) $response->headers->get('Content-Type', ''),
      'size' => is_string($content) ? strlen($content) : NULL,
      'class' => get_class($response),
      'headers' => self::headers($response->headers),
    ];
  }

  /**
   * Truncates a string to a number of bytes without splitting a character.
   */
  public static function truncate(string $value, int $bytes): string {
    if (strlen($value) <= $bytes) {
      return $value;
    }
    return mb_strcut($value, 0, $bytes - 3, 'UTF-8') . self::CUT;
  }

}
