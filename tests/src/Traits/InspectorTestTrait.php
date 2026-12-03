<?php

declare(strict_types=1);

namespace Drupal\Tests\request_inspector\Traits;

use Drupal\request_inspector\Profile\ProfileStorage;
use Psr\Http\Message\ResponseInterface;

/**
 * Helpers for tests that drive the inspector through a browser.
 */
trait InspectorTestTrait {

  /**
   * Turns the inspector on for the logged-in user, through the form.
   */
  protected function turnInspectorOn(): void {
    $this->drupalGet('/admin/reports/request-inspector');
    $this->submitForm([], 'Turn on for 60 minutes');
    $this->assertSession()->pageTextContains('The inspector is on for your requests');
  }

  /**
   * Visits a path with the browser, letting the test page's deprecation by.
   *
   * The noisy test page raises a made-up deprecation on purpose, for the
   * inspector to record. Core passes every deprecation a test site raises on
   * to the test runner, where Drupal 12 counts it against the test. Only that
   * one message is dropped here; any other deprecation is still reported.
   */
  protected function drupalGetPastTestDeprecation(string $path): void {
    $previous = NULL;
    $previous = set_error_handler(static function (int $level, string $message, string $file = '', int $line = 0) use (&$previous): bool {
      if ($level === E_USER_DEPRECATED && str_starts_with($message, 'request_inspector_test_old() is deprecated')) {
        return TRUE;
      }
      return $previous !== NULL && $previous($level, $message, $file, $line) !== FALSE;
    });
    try {
      $this->drupalGet($path);
    }
    finally {
      restore_error_handler();
    }
  }

  /**
   * Requests a path with the browser's cookies and extra headers.
   *
   * Mink keeps request headers for every later request, so requests that
   * need their own headers go through Guzzle instead.
   *
   * @param string $path
   *   The path.
   * @param array<string, string> $headers
   *   Extra request headers.
   * @param bool $withSession
   *   Whether to send the logged-in browser's cookies.
   * @param array<string, string> $query
   *   Query parameters.
   */
  protected function request(string $path, array $headers = [], bool $withSession = TRUE, array $query = []): ResponseInterface {
    $options = ['headers' => $headers, 'http_errors' => FALSE, 'allow_redirects' => FALSE];
    if ($withSession) {
      $options['cookies'] = $this->getSessionCookies();
    }
    // An empty "query" option would replace a query string in $path.
    $url = $this->buildUrl($path, ['absolute' => TRUE] + ($query ? ['query' => $query] : []));
    return $this->getHttpClient()->request('GET', $url, $options);
  }

  /**
   * Returns the profile storage.
   */
  protected function profiles(): ProfileStorage {
    return $this->container->get(ProfileStorage::class);
  }

  /**
   * Waits until a captured request has been stored, and returns it.
   *
   * The site stores a profile after it has sent the response, so the test
   * can see the response first. This waits on the profile appearing, with a
   * generous time limit (test machines can be busy), rather than for a fixed
   * time.
   *
   * @return array<string, mixed>
   *   The profile.
   */
  protected function waitForProfile(string $token, int $uid): array {
    $deadline = microtime(TRUE) + 60;
    do {
      // The summary is written just after the profile; wait for both.
      $profile = $this->profiles()->loadOwn($token, $uid);
      if ($profile !== NULL && in_array($token, array_column($this->profiles()->list($uid), 'token'), TRUE)) {
        return $profile;
      }
      usleep(50000);
    } while (microtime(TRUE) < $deadline);
    $this->fail("The captured request $token was not stored.");
  }

  /**
   * Returns the inspector token of the last browser response.
   */
  protected function lastToken(): string {
    $token = $this->getSession()->getResponseHeader('X-Request-Inspector-Token');
    $this->assertIsString($token, 'The response carries an inspector token.');
    return $token;
  }

}
