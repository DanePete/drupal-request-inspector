<?php

declare(strict_types=1);

namespace Drupal\Tests\request_inspector\Unit;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\PrivateKey;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Site\Settings;
use Drupal\Core\State\StateInterface;
use Drupal\request_inspector\Activation\Activation;
use Drupal\request_inspector\Activation\ActivationManager;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

// cspell:ignore Gpzb Ijoi
/**
 * Tests turning the inspector on and recognizing who turned it on.
 */
#[CoversClass(ActivationManager::class)]
#[CoversClass(Activation::class)]
#[Group('request_inspector')]
final class ActivationManagerTest extends UnitTestCase {

  /**
   * The current time.
   */
  private int $now = 1764000000;

  /**
   * The epoch in state.
   */
  private int $epoch = 0;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    new Settings(['hash_salt' => 'northwind-salt']);
  }

  /**
   * Builds the manager with a clock and state the test controls.
   */
  private function manager(string $privateKey = 'acme-private-key'): ActivationManager {
    $state = $this->createMock(StateInterface::class);
    $state->method('get')->willReturnCallback(fn () => $this->epoch);
    $state->method('set')->willReturnCallback(function (string $key, int $value): void {
      $this->epoch = $value;
    });
    $key = $this->createMock(PrivateKey::class);
    $key->method('get')->willReturn($privateKey);
    $time = $this->createMock(TimeInterface::class);
    $time->method('getRequestTime')->willReturnCallback(fn () => $this->now);
    $time->method('getCurrentTime')->willReturnCallback(fn () => $this->now);
    $config = $this->getConfigFactoryStub(['request_inspector.settings' => ['activation_minutes' => 60]]);
    return new ActivationManager($state, $key, $time, $config);
  }

  /**
   * Returns an account with an ID.
   */
  private function account(int $uid): AccountInterface {
    $account = $this->createMock(AccountInterface::class);
    $account->method('id')->willReturn($uid);
    return $account;
  }

  /**
   * Returns a session logged in as an account.
   */
  private function session(int $uid): Session {
    $session = new Session(new MockArraySessionStorage());
    $session->set('uid', $uid);
    return $session;
  }

  /**
   * Tests a browser activation from start to expiry.
   */
  public function testSessionActivation(): void {
    $manager = $this->manager();
    $session = $this->session(7);
    $this->assertSame($this->now + 3600, $manager->enable($session, $this->account(7)));
    $request = Request::create('/acme');
    $request->setSession($session);

    $activation = $manager->fromRequest($request);
    $this->assertNotNull($activation);
    $this->assertSame(7, $activation->uid);
    $this->assertSame(Activation::CARRIER_SESSION, $activation->carrier);

    // Expired: not recognized, and the flag is tidied away.
    $this->now += 3600;
    $this->assertNull($manager->fromRequest($request));
    $this->assertFalse($session->has(ActivationManager::SESSION_KEY));
  }

  /**
   * Tests that a flag does not survive a change of account or a revocation.
   */
  public function testSessionFlagInvalidated(): void {
    $manager = $this->manager();
    $session = $this->session(7);
    $manager->enable($session, $this->account(7));
    $request = Request::create('/acme');
    $request->setSession($session);

    // Someone else logs in in the same browser; session data is kept.
    $session->set('uid', 8);
    $this->assertNull($manager->fromRequest($request));
    $this->assertFalse($session->has(ActivationManager::SESSION_KEY));

    $session->set('uid', 7);
    $manager->enable($session, $this->account(7));
    $manager->revokeAll();
    $this->assertNull($manager->fromRequest($request));

    $manager->enable($session, $this->account(7), 300);
    $this->assertNotNull($manager->fromSession($session));
    $manager->disable($session);
    $this->assertNull($manager->fromSession($session));

    $session->set(ActivationManager::SESSION_KEY, 'not an array');
    $this->assertNull($manager->fromSession($session));
  }

  /**
   * Tests tokens for API clients.
   */
  public function testTokens(): void {
    $manager = $this->manager();
    $token = $manager->issueToken($this->account(9));
    $this->assertMatchesRegularExpression('/^ri1\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/', $token);

    $request = Request::create('/acme');
    $request->headers->set(ActivationManager::HEADER, $token);
    $activation = $manager->fromRequest($request);
    $this->assertSame(9, $activation?->uid);
    $this->assertSame(Activation::CARRIER_TOKEN, $activation->carrier);
    $this->assertSame($this->now + 3600, $activation->expires);

    // Another site's key does not verify it.
    $this->assertNull($this->manager('other-key')->verifyToken($token));

    // A changed payload breaks the signature.
    [$version, $payload, $signature] = explode('.', $token);
    $forged = base64_encode((string) json_encode(['u' => 1, 'e' => $this->now + 3600, 'p' => 0, 'n' => 'x']));
    $this->assertNull($manager->verifyToken($version . '.' . rtrim(strtr($forged, '+/', '-_'), '=') . '.' . $signature));

    foreach ([
      '',
      'ri1',
      'ri1..',
      'ri2.' . $payload . '.' . $signature,
      $token . '.extra',
      str_repeat('a', 600),
      "ri1.$payload.$signature\n",
    ] as $bad) {
      $this->assertNull($manager->verifyToken($bad), "Rejects '$bad'.");
    }

    $short = $manager->issueToken($this->account(9), 300);
    $this->now += 301;
    $this->assertNull($manager->verifyToken($short));
    $this->assertNotNull($manager->verifyToken($token));

    $manager->revokeAll();
    $this->assertNull($manager->verifyToken($token));
    $this->assertSame(1, $manager->epoch());
  }

  /**
   * Tests a signed but malformed payload.
   */
  public function testSignedGarbage(): void {
    $manager = $this->manager();
    $method = new \ReflectionMethod($manager, 'sign');
    foreach (['bm90IGpzb24', 'eyJ1IjoiNyJ9'] as $payload) {
      $token = 'ri1.' . $payload . '.' . $method->invoke($manager, $payload);
      $this->assertNull($manager->verifyToken($token));
    }
  }

  /**
   * Tests a request with neither a token nor a session.
   */
  public function testNothingCarried(): void {
    $this->assertNull($this->manager()->fromRequest(Request::create('/acme')));
    $this->assertSame(3600, $this->manager()->lifetime());
  }

}
