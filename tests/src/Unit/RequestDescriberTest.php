<?php

declare(strict_types=1);

namespace Drupal\Tests\request_inspector\Unit;

use Drupal\request_inspector\Profile\RequestDescriber;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\HeaderBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

// cspell:ignore Bredacted cret
/**
 * Tests how requests are described and how secrets are kept out.
 */
#[CoversClass(RequestDescriber::class)]
#[Group('request_inspector')]
final class RequestDescriberTest extends UnitTestCase {

  /**
   * Tests recognizing the kind of a request.
   *
   * @param string $uri
   *   The URI.
   * @param string $method
   *   The method.
   * @param array<string, string> $headers
   *   Request headers.
   * @param string $kind
   *   The expected kind.
   */
  #[DataProvider('providerKind')]
  public function testKind(string $uri, string $method, array $headers, string $kind): void {
    $request = Request::create($uri, $method);
    foreach ($headers as $name => $value) {
      $request->headers->set($name, $value);
    }
    $this->assertSame($kind, RequestDescriber::kind($request));
  }

  /**
   * Provides requests and their kinds.
   *
   * @return array<string, array{string, string, array<string, string>, string}>
   *   Test cases.
   */
  public static function providerKind(): array {
    return [
      'page' => ['/node/1', 'GET', [], 'page'],
      'form' => ['/node/add', 'POST', [], 'form'],
      'htmx header' => ['/acme', 'GET', ['HX-Request' => 'true'], 'htmx'],
      'htmx wrapper' => ['/acme?_wrapper_format=drupal_htmx', 'GET', [], 'htmx'],
      'ajax wrapper' => ['/acme?_wrapper_format=drupal_ajax', 'POST', [], 'ajax'],
      'ajax form' => ['/acme?ajax_form=1', 'POST', [], 'ajax'],
      'dialog' => ['/acme?_wrapper_format=drupal_dialog.off_canvas', 'GET', [], 'dialog'],
      'modal' => ['/acme?_wrapper_format=drupal_modal', 'GET', [], 'dialog'],
      'json format' => ['/node/1?_format=json', 'GET', [], 'api'],
      'json:api' => ['/jsonapi/node/article', 'GET', ['Accept' => 'application/vnd.api+json'], 'api'],
      'token' => ['/acme', 'GET', ['X-Request-Inspector' => 'ri1.a.b'], 'api'],
      'xhr' => ['/acme', 'GET', ['X-Requested-With' => 'XMLHttpRequest'], 'ajax'],
      'browser accept' => [
        '/acme',
        'GET',
        ['Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8'],
        'page',
      ],
      'xml client' => ['/acme', 'GET', ['Accept' => 'application/xml'], 'api'],
      'json body' => ['/acme', 'POST', ['Content-Type' => 'application/json; charset=utf-8'], 'api'],
    ];
  }

  /**
   * Tests that secret query parameters are redacted, and others kept.
   */
  public function testRedactQuery(): void {
    $this->assertSame('sku=acme-1&token=%5Bredacted%5D&page=2', RequestDescriber::redactQuery('sku=acme-1&token=s3cret&page=2'));
    $this->assertSame('api_key=%5Bredacted%5D&Password=%5Bredacted%5D&q', RequestDescriber::redactQuery('api_key=abc&Password=hunter2&q'));
    $this->assertSame('', RequestDescriber::redactQuery(''));
    $request = Request::create('/search?keys=northwind&hash=abc123');
    // Symfony normalizes the query string, sorting its parameters.
    $this->assertSame('/search?hash=%5Bredacted%5D&keys=northwind', RequestDescriber::uri($request));
  }

  /**
   * Tests that credentials and cookies never reach the profile.
   */
  public function testHeaders(): void {
    $headers = new HeaderBag([
      'Authorization' => 'Basic ZGV2OnBhc3M=',
      'Cookie' => 'SESSabc=123',
      'X-Request-Inspector' => 'ri1.token.sig',
      'X-CSRF-Token' => 'abc',
      'Accept' => 'text/html',
    ]);
    $result = RequestDescriber::headers($headers);
    $this->assertSame('[redacted]', $result['authorization']);
    $this->assertSame('[redacted]', $result['cookie']);
    $this->assertSame('[redacted]', $result['x-request-inspector']);
    $this->assertSame('[redacted]', $result['x-csrf-token']);
    $this->assertSame('text/html', $result['accept']);

    $response = new Response('Acme', 200);
    $response->headers->set('Set-Cookie', 'SESSabc=secret-value; path=/; HttpOnly');
    $response->headers->set('Location', 'https://example.test/acme?token=northwind-value');
    $described = RequestDescriber::response($response);
    $this->assertSame('SESSabc=[redacted]', $described['headers']['set-cookie']);
    $this->assertSame('https://example.test/acme?token=%5Bredacted%5D', $described['headers']['location']);
    $this->assertSame(4, $described['size']);
  }

  /**
   * Tests that credentials are redacted by value, whatever the header.
   *
   * Symfony decodes a Basic Authorization header into PHP_AUTH_USER and
   * PHP_AUTH_PW, which are dropped altogether.
   */
  public function testCredentialsByValue(): void {
    $request = Request::create('/acme', 'GET', [], [], [], [
      'HTTP_AUTHORIZATION' => 'Basic ' . base64_encode('dev:northwind-password'),
      'HTTP_X_AUTH' => 'Bearer acme-bearer-value',
      'HTTP_X_CUSTOM' => 'Digest username="dev", response="acme-digest-value"',
      'HTTP_X_JWT' => 'eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiJhY21lIn0.signature',
      'HTTP_X_SHOPIFY_HMAC_SHA256' => 'acme-hmac-value',
      'HTTP_REFERER' => 'https://example.test/node/1?api_key=acme-key-value',
      'HTTP_ACCEPT' => 'text/html',
    ]);
    $result = RequestDescriber::headers($request->headers);
    $this->assertArrayNotHasKey('php-auth-user', $result);
    $this->assertArrayNotHasKey('php-auth-pw', $result);
    $this->assertSame('[redacted]', $result['authorization']);
    $this->assertSame('[redacted]', $result['x-auth']);
    $this->assertSame('[redacted]', $result['x-custom']);
    $this->assertSame('[redacted]', $result['x-jwt']);
    $this->assertSame('[redacted]', $result['x-shopify-hmac-sha256']);
    $this->assertSame('https://example.test/node/1?api_key=%5Bredacted%5D', $result['referer']);
    $this->assertSame('text/html', $result['accept']);
    $everything = serialize($result);
    foreach (['northwind-password', 'acme-bearer-value', 'acme-digest-value', 'acme-hmac-value', 'acme-key-value'] as $secret) {
      $this->assertStringNotContainsString($secret, $everything);
    }
  }

  /**
   * Tests that core's paths with a secret in them are redacted.
   */
  public function testSecretPaths(): void {
    $reset = Request::create('/user/reset/2/1700000000/acmeHashValue/login?destination=acme');
    $this->assertSame('/user/reset/[redacted]?destination=acme', RequestDescriber::uri($reset));
    $this->assertSame('/fr/cron/[redacted]', RequestDescriber::uri(Request::create('/fr/cron/acmeCronKey')));
    // Any one leading segment counts as a language prefix, custom prefixes
    // included, so "/blog/cron/jobs" loses its last part too: the safe way
    // to be wrong. Deeper paths are left alone.
    $this->assertSame('/blog/cron/[redacted]', RequestDescriber::uri(Request::create('/blog/cron/jobs')));
    $this->assertSame('/blog/archive/cron/jobs', RequestDescriber::uri(Request::create('/blog/archive/cron/jobs')));
    $this->assertSame('https://example.test/cron/[redacted]', RequestDescriber::redactUrl('https://example.test/cron/acmeCronKey'));
    $after = Request::create('http://example.test/user/2');
    $after->headers->set('Referer', 'http://example.test/user/reset/2/1700000000/acmeHashValue/login');
    $this->assertSame('/user/reset/[redacted]', RequestDescriber::parentPath($after));
  }

  /**
   * Tests that URLs inside error messages are redacted.
   */
  public function testUrlsInText(): void {
    $text = 'cURL error 28: Operation timed out for https://api.example.test/v1/stock?api_key=acme-key-value';
    $this->assertSame('cURL error 28: Operation timed out for https://api.example.test/v1/stock?api_key=%5Bredacted%5D', RequestDescriber::redactUrlsIn($text));
  }

  /**
   * Tests that outbound URLs lose credentials and secret parameters.
   */
  public function testRedactUrl(): void {
    $this->assertSame('https://[redacted]@example.test:8443/stock?sku=acme-1&token=%5Bredacted%5D', RequestDescriber::redactUrl('https://user:pass@example.test:8443/stock?sku=acme-1&token=s3cret'));
    $this->assertSame('https://example.test/', RequestDescriber::redactUrl('https://example.test/'));
  }

  /**
   * Tests the path of the page a request came from.
   */
  public function testParentPath(): void {
    $request = Request::create('http://example.test/acme');
    $request->headers->set('Referer', 'http://example.test/node/1?token=abc');
    $this->assertSame('/node/1?token=%5Bredacted%5D', RequestDescriber::parentPath($request));
    $request->headers->set('Referer', 'https://elsewhere.test/page');
    $this->assertNull(RequestDescriber::parentPath($request));
    $request->headers->set('HX-Current-URL', 'http://example.test/northwind');
    $this->assertSame('/northwind', RequestDescriber::parentPath($request));
    $request->headers->remove('HX-Current-URL');
    $request->headers->remove('Referer');
    $this->assertNull(RequestDescriber::parentPath($request));
  }

  /**
   * Tests truncation that never splits a character.
   */
  public function testTruncate(): void {
    $this->assertSame('Acme', RequestDescriber::truncate('Acme', 10));
    $truncated = RequestDescriber::truncate(str_repeat('é', 10), 9);
    $this->assertLessThanOrEqual(9, strlen($truncated));
    $this->assertTrue(mb_check_encoding($truncated, 'UTF-8'));
    $this->assertStringEndsWith('…', $truncated);
  }

  /**
   * Tests the wider name rule and the value checks.
   *
   * Headers ending in -key, and the shapes of widely used keys, built here so
   * that secret scanners do not take the fixtures for real ones.
   */
  public function testWiderNamesAndShapes(): void {
    $stripe = implode('_', ['sk', 'live', str_repeat('a1', 12)]);
    $github = implode('_', ['ghp', str_repeat('b2', 12)]);
    $request = Request::create('/acme', 'GET', [], [], [], [
      'HTTP_OCP_APIM_SUBSCRIPTION_KEY' => 'acme-subscription-value',
      'HTTP_X_FUNCTIONS_KEY' => 'acme-functions-value',
      'HTTP_X_ACCESS_KEY' => 'acme-access-value',
      'HTTP_X_CONSUMER_KEY' => 'acme-consumer-value',
      'HTTP_X_PASS' => 'acme-pass-value',
      'HTTP_X_PAYMENTS' => $stripe,
      'HTTP_X_CUSTOM' => 'token ' . $github,
      'HTTP_X_MONKEY' => 'not-a-secret',
    ]);
    $result = RequestDescriber::headers($request->headers);
    $secret = [
      'ocp-apim-subscription-key',
      'x-functions-key',
      'x-access-key',
      'x-consumer-key',
      'x-pass',
      'x-payments',
      'x-custom',
    ];
    foreach ($secret as $name) {
      $this->assertSame('[redacted]', $result[$name], $name);
    }
    $this->assertSame('not-a-secret', $result['x-monkey']);

    $jwt = 'eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiJhY21lIn0.acmeSignature';
    $query = RequestDescriber::uri(Request::create('/acme', 'GET', [
      'pwd' => 'acme-pwd-value',
      'pass' => 'acme-pass-value',
      'otp' => '123456',
      'ticket' => 'ST-acme-ticket',
      'next' => $jwt,
      'page' => '2',
    ]));
    $this->assertSame('/acme?next=%5Bredacted%5D&otp=%5Bredacted%5D&page=2&pass=%5Bredacted%5D&pwd=%5Bredacted%5D&ticket=%5Bredacted%5D', $query);
    $this->assertSame('/user/2/cancel/confirm/[redacted]', RequestDescriber::uri(Request::create('/user/2/cancel/confirm/1700000000/acmeCancelHash')));
  }

  /**
   * Tests that every secret a request carries is found, to be kept out.
   */
  public function testSecretsIn(): void {
    $request = Request::create('/user/reset/2/1700000000/acmeResetHash/login?api_key=northwind-key-value&page=2', 'GET', [], [
      'SESSacme' => 'acme-session-cookie-value',
    ], [], [
      'HTTP_AUTHORIZATION' => 'Bearer acme-bearer-value',
      'HTTP_REFERER' => 'http://localhost/node/1?token=acme-csrf-value',
    ]);
    $secrets = RequestDescriber::secretsIn($request);
    $expected = [
      'northwind-key-value',
      'acmeResetHash',
      '2/1700000000/acmeResetHash/login',
      'acme-bearer-value',
      'Bearer acme-bearer-value',
      'acme-csrf-value',
      'acme-session-cookie-value',
    ];
    foreach ($expected as $secret) {
      $this->assertContains($secret, $secrets);
    }
    $this->assertNotContains('1700000000', $secrets, 'A timestamp alone is not a secret.');
    $this->assertNotContains('2', $secrets);
    // Longest first, so a secret inside another is replaced as part of it.
    $lengths = array_map('strlen', $secrets);
    $sorted = $lengths;
    rsort($sorted);
    $this->assertSame($sorted, $lengths);
    $this->assertSame('route:[query]=api_key=[redacted]&page=2', RequestDescriber::scrub('route:[query]=api_key=northwind-key-value&page=2', $secrets));
  }

  /**
   * Tests that array-shaped parameter names follow the name rule.
   */
  public function testArrayNames(): void {
    $request = Request::create('/acme', 'GET', [
      'key' => ['ArrayKeySecret111'],
      'pass' => ['x' => 'ArrayPassSecret222'],
      'api' => ['key' => 'ArrayApiSecret333'],
      'page' => ['2'],
    ]);
    $uri = RequestDescriber::uri($request);
    foreach (['ArrayKeySecret111', 'ArrayPassSecret222', 'ArrayApiSecret333'] as $secret) {
      $this->assertStringNotContainsString($secret, $uri);
      $this->assertContains($secret, RequestDescriber::secretsIn($request));
    }
    // An array of ordinary parameters is left alone.
    $this->assertStringContainsString('page%5B0%5D=2', $uri);
  }

  /**
   * Tests that words are not taken for secrets where words are common.
   *
   * A search for "basic income" is not a credential, and a word-valued
   * cookie or key-named parameter is not looked for elsewhere in a capture,
   * although the parameter itself is still redacted where it was sent.
   */
  public function testWords(): void {
    $request = Request::create('/acme', 'GET', [
      'q' => 'basic income',
      'sort_key' => 'created',
      'api_key' => 'northwind-key-value',
    ], ['acme_pref' => 'created']);
    $uri = RequestDescriber::uri($request);
    $this->assertStringContainsString('q=basic%20income', $uri);
    $this->assertStringContainsString('sort_key=%5Bredacted%5D', $uri);
    $secrets = RequestDescriber::secretsIn($request);
    $this->assertNotContains('created', $secrets);
    $this->assertNotContains('basic income', $secrets);
    $this->assertContains('northwind-key-value', $secrets);
    // A credential in a query string is still one: a scheme and a token.
    $this->assertStringContainsString('auth_header=%5Bredacted%5D', RequestDescriber::uri(Request::create('/acme', 'GET', ['auth_header' => 'x'])));
    $this->assertStringContainsString('h=%5Bredacted%5D', RequestDescriber::uri(Request::create('/acme', 'GET', ['h' => 'Bearer acmeBearer0123'])));
  }

  /**
   * Tests that secret fields of a form or JSON body are found too.
   *
   * The body is never stored, but the page that receives it may write a
   * field to the database: a settings form keeping a remote service's key.
   */
  public function testBodyFields(): void {
    $form = Request::create('/acme/settings', 'POST', [
      'account' => 'northwind-trading',
      'pass' => ['pass1' => 'NorthwindPass1', 'pass2' => 'NorthwindPass1'],
      'acme' => ['client_secret' => 'northwind-client-secret'],
      'sort_key' => 'created',
      'note' => 'Bearer acmeBearer0123',
    ]);
    $secrets = RequestDescriber::secretsIn($form);
    foreach (['NorthwindPass1', 'northwind-client-secret', 'Bearer acmeBearer0123'] as $secret) {
      $this->assertContains($secret, $secrets);
    }
    $this->assertNotContains('northwind-trading', $secrets);
    $this->assertNotContains('created', $secrets, 'A word is not looked for elsewhere.');

    $body = (string) json_encode(['data' => ['attributes' => ['label' => 'Acme', 'api_key' => 'northwind-json-key']]]);
    $json = Request::create('/jsonapi/acme', 'PATCH', [], [], [], [
      'CONTENT_TYPE' => 'application/vnd.api+json',
      'HTTP_CONTENT_LENGTH' => (string) strlen($body),
    ], $body);
    $this->assertContains('northwind-json-key', RequestDescriber::secretsIn($json));
    // GraphQL variables beside a deeply nested document, such as a rich text
    // editor's: PHP's json_decode() gives up on all of it past its depth
    // limit, not only on the deep part.
    $deep = [];
    for ($level = 0; $level < 100; $level++) {
      $deep = ['children' => [$deep]];
    }
    $body = (string) json_encode([
      'query' => 'mutation ($input: AcmeInput!) { saveAcme(input: $input) { id } }',
      'variables' => ['input' => ['client_secret' => 'northwind-graphql-secret', 'document' => $deep]],
    ]);
    $graphql = Request::create('/graphql', 'POST', [], [], [], [
      'CONTENT_TYPE' => 'application/json',
      'HTTP_CONTENT_LENGTH' => (string) strlen($body),
    ], $body);
    $this->assertContains('northwind-graphql-secret', RequestDescriber::secretsIn($graphql));
    // A body too large to read for this, or one that is not JSON, is left
    // alone.
    $text = Request::create('/acme', 'POST', [], [], [], ['CONTENT_TYPE' => 'text/plain'], $body);
    $this->assertNotContains('northwind-json-key', RequestDescriber::secretsIn($text));
  }

  /**
   * Tests the path given to the anonymous check, as it is stored.
   */
  public function testRedactPathAndQuery(): void {
    $this->assertSame('/request-inspector-test/cacheable?api_key=%5Bredacted%5D&page=2', RequestDescriber::redactPathAndQuery('/request-inspector-test/cacheable?api_key=ProbePathKey123456&page=2'));
    $this->assertSame('/user/reset/[redacted]', RequestDescriber::redactPathAndQuery('/user/reset/2/1700000000/acmeHash'));
    $this->assertSame('/node/1', RequestDescriber::redactPathAndQuery('/node/1'));
  }

  /**
   * Tests that SQL keeps its identifiers, while its literals are scrubbed.
   */
  public function testScrubSql(): void {
    $sql = 'SELECT "cid", "data", "created" FROM "cache_data" WHERE "cid" = \'route:created\' AND "tags" LIKE \'it\'\'s created\'';
    $this->assertSame('SELECT "cid", "data", "created" FROM "cache_data" WHERE "cid" = \'route:[redacted]\' AND "tags" LIKE \'it\'\'s [redacted]\'', RequestDescriber::scrubSql($sql, ['created']));
    // A statement truncated inside a literal still loses the secret.
    $this->assertSame('SELECT 1 WHERE "token" = \'[redacted]', RequestDescriber::scrubSql('SELECT 1 WHERE "token" = \'hunter2secret', ['hunter2secret']));
  }

}
