<?php

declare(strict_types=1);

namespace Drupal\Tests\request_inspector\Kernel;

use Drupal\Core\Session\UserSession;
use Drupal\KernelTests\KernelTestBase;
use Drupal\request_inspector\Activation\ActivationManager;
use Drupal\request_inspector\Profile\ProfileStorage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Tests storage, configuration and what uninstalling leaves behind.
 */
#[CoversClass(ProfileStorage::class)]
#[Group('request_inspector')]
#[RunTestsInSeparateProcesses]
final class StorageConfigAndUninstallTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['request_inspector', 'system', 'user'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['request_inspector']);
  }

  /**
   * Returns a minimal profile.
   *
   * @return array<string, mixed>
   *   The profile.
   */
  private static function profile(string $token, int $uid, int $created): array {
    return [
      'token' => $token,
      'uid' => $uid,
      'created' => $created,
      'expires' => $created + 3600,
      'summary' => ['token' => $token, 'created' => $created],
    ];
  }

  /**
   * Tests saving, listing, pruning, ownership and deletion.
   */
  public function testStorage(): void {
    $storage = $this->container->get(ProfileStorage::class);
    $limits = ['profile_lifetime' => 3600, 'profiles_per_user' => 3];
    $now = $this->container->get('datetime.time')->getRequestTime();
    foreach (range(1, 5) as $i) {
      $storage->save(self::profile('acmeToken000000000000000' . $i, 7, $now - 100 + $i), $limits);
    }
    $storage->save(self::profile('northwindToken0000000001', 8, $now), $limits);

    // Only the newest three are kept, newest first.
    $this->assertSame(['acmeToken0000000000000005', 'acmeToken0000000000000004', 'acmeToken0000000000000003'], array_column($storage->list(7), 'token'));
    $this->assertNull($storage->loadOwn('acmeToken0000000000000001', 7));
    $this->assertNotNull($storage->loadOwn('acmeToken0000000000000005', 7));
    // Someone else's token is not found.
    $this->assertNull($storage->loadOwn('acmeToken0000000000000005', 8));
    $this->assertSame(['users' => 2, 'profiles' => 4], $storage->usage());

    // Stored with an expiry, in expirable storage.
    $expire = $this->container->get('database')->select('key_value_expire', 'k')
      ->fields('k', ['expire'])
      ->condition('collection', ProfileStorage::PROFILES)
      ->condition('name', 'acmeToken0000000000000005')
      ->execute()?->fetchField();
    $this->assertEqualsWithDelta($now + 3600, (int) $expire, 5);

    $profile = $storage->loadOwn('acmeToken0000000000000005', 7);
    $profile['probe'] = ['probe_path' => '/acme'];
    $storage->replace($profile);
    $this->assertSame('/acme', $storage->loadOwn('acmeToken0000000000000005', 7)['probe']['probe_path'] ?? NULL);

    $storage->deleteForUser(7);
    $this->assertSame([], $storage->list(7));
    $this->assertNull($storage->loadOwn('acmeToken0000000000000005', 7));
    $this->assertSame(['users' => 1, 'profiles' => 1], $storage->usage());

    // Deleting an account deletes its captures.
    $this->installEntitySchema('user');
    $this->installSchema('user', ['users_data']);
    $account = $this->container->get('entity_type.manager')->getStorage('user')->create([
      'name' => 'northwind',
      'uid' => 8,
    ]);
    $account->save();
    $account->delete();
    $this->assertSame([], $storage->list(8));
  }

  /**
   * Tests that captures made in the same second keep their order.
   *
   * A page and its AJAX, BigPipe or asset requests often share a second; the
   * list and the pruning go by when each request arrived, and by token when
   * even that is the same, never by storage order.
   */
  public function testSameSecondOrder(): void {
    $storage = $this->container->get(ProfileStorage::class);
    $limits = ['profile_lifetime' => 3600, 'profiles_per_user' => 3];
    $now = $this->container->get('datetime.time')->getRequestTime();
    // Saved out of order; tokens chosen so storage order would be wrong.
    $arrivals = [
      'zzzzToken00000000000000a' => $now + 0.100001,
      'aaaaToken00000000000000b' => $now + 0.300002,
      'mmmmToken00000000000000c' => $now + 0.200003,
      'bbbbToken00000000000000d' => $now + 0.300002,
    ];
    foreach ($arrivals as $token => $started) {
      $profile = self::profile($token, 9, $now);
      $profile['summary']['started'] = $started;
      $storage->save($profile, $limits);
    }
    // Newest first; the two that arrived together, by token; the oldest
    // pruned.
    $this->assertSame(['bbbbToken00000000000000d', 'aaaaToken00000000000000b', 'mmmmToken00000000000000c'], array_column($storage->list(9), 'token'));
    $this->assertNull($storage->loadOwn('zzzzToken00000000000000a', 9));
  }

  /**
   * Tests the shipped configuration against its schema and constraints.
   */
  public function testConfiguration(): void {
    $config = $this->config('request_inspector.settings');
    $this->assertSame(60, $config->get('activation_minutes'));
    $this->assertTrue($config->get('server_timing'));
    $typed = $this->container->get('config.typed');
    $this->assertCount(0, $typed->createFromNameAndData('request_inspector.settings', $config->getRawData())->validate());
    $bad = ['activation_minutes' => 1, 'max_profile_kb' => 100000, 'profiles_per_user' => 1] + $config->getRawData();
    $violations = $typed->createFromNameAndData('request_inspector.settings', $bad)->validate();
    $this->assertCount(3, $violations);
  }

  /**
   * Tests that uninstalling removes every capture and the state it kept.
   */
  public function testUninstall(): void {
    $this->installSchema('user', ['users_data']);
    $storage = $this->container->get(ProfileStorage::class);
    $storage->save(self::profile('acmeToken0000000000000001', 7, time()), [
      'profile_lifetime' => 3600,
      'profiles_per_user' => 10,
    ]);
    $this->container->get(ActivationManager::class)->revokeAll();
    $this->container->get('module_installer')->uninstall(['request_inspector']);

    $keyValue = $this->container->get('keyvalue.expirable');
    $this->assertSame([], $keyValue->get(ProfileStorage::PROFILES)->getAll());
    $this->assertSame([], $keyValue->get(ProfileStorage::SUMMARIES . '7')->getAll());
    $this->assertSame([], $this->container->get('keyvalue')->get(ProfileStorage::USERS)->getAll());
    $this->assertNull($this->container->get('state')->get(ActivationManager::EPOCH_STATE_KEY));
    $this->assertTrue($this->config('request_inspector.settings')->isNew());
  }

  /**
   * Tests that installing again does not bring old activations back.
   *
   * A developer's session flag outlives the module (it is in the session,
   * not in the module's storage), and an API token is signed with the site's
   * own keys. Both name the epoch they were made in. Turned off for
   * everyone, then uninstalled and installed again within the hour, neither
   * may work again.
   */
  public function testReinstallKeepsOldActivationsOff(): void {
    $this->installSchema('user', ['users_data']);
    $manager = $this->container->get(ActivationManager::class);
    $developer = new UserSession(['uid' => 7, 'roles' => ['authenticated']]);
    $session = new Session(new MockArraySessionStorage());
    $manager->enable($session, $developer);
    $token = $manager->issueToken($developer);
    $this->assertNotNull($manager->fromSession($session));
    $this->assertNotNull($manager->verifyToken($token));

    $manager->revokeAll();
    $this->assertNull($manager->fromSession($session));
    $installer = $this->container->get('module_installer');
    $installer->uninstall(['request_inspector']);
    $installer->install(['request_inspector']);

    $manager = \Drupal::service(ActivationManager::class);
    $this->assertNull($manager->fromSession($session), 'A session flag revoked before uninstalling works again.');
    $this->assertNull($manager->verifyToken($token), 'A token revoked before uninstalling works again.');
  }

}
