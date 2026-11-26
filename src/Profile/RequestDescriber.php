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
   */
  private const string SENSITIVE_NAME = '/(authorization|cookie|token|secret|passw|signature|session|api[-_]?key|credential|hmac|(^|[-_])auth($|[-_])|^key$|^sig$|^code$|^hash$|csrf|x-request-inspector)/i';

  /**
   * Values that carry credentials, whatever the header is called.
   *
   * HTTP authentication schemes (Basic, Bearer, Digest and so on), and JSON
   * Web Tokens.
   */
  private const string SENSITIVE_VALUE = '/^\s*(basic|bearer|digest|negotiate|ntlm|hoba|mutual|aws4-hmac-sha256)\s|\beyJ[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}\./i';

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
   * One-time login links (/user/reset/{uid}/{timestamp}/{hash}) and cron's
   * key (/cron/{key}), after an optional language prefix. Any one leading
   * segment counts as a prefix, since sites can choose their own; a content
   * path such as /blog/cron/jobs then loses its last part, which is the safe
   * way to be wrong.
   */
  private const array SECRET_PATHS = [
    '#^((?:/[^/]+)?/user/reset/)[^?\#]+#',
    '#^((?:/[^/]+)?/cron/)[^/?\#]+#',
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
      $decoded = urldecode($name);
      $pairs[] = $value !== NULL && preg_match(self::SENSITIVE_NAME, $decoded) ? $name . '=' . rawurlencode(self::REDACTED) : $pair;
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
    return mb_strcut($value, 0, $bytes - 3, 'UTF-8') . '…';
  }

}
