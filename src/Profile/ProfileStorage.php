<?php

declare(strict_types=1);

namespace Drupal\request_inspector\Profile;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\KeyValueStore\KeyValueExpirableFactoryInterface;
use Drupal\Core\KeyValueStore\KeyValueFactoryInterface;
use Drupal\Core\KeyValueStore\KeyValueStoreExpirableInterface;
use Drupal\Core\KeyValueStore\KeyValueStoreInterface;

/**
 * Keeps captured requests in expirable key-value storage.
 *
 * Each profile is stored under its random token, with a small summary in a
 * collection of the owner's own, so listing a developer's requests never loads
 * full profiles. Everything expires on its own; system cron removes expired
 * rows from the database backend.
 *
 * The ids of developers with stored profiles are kept in a key-value
 * collection, one key each, so that deleting everything (on uninstall, or
 * from Drush) does not depend on the storage backend being able to list its
 * collections, and two developers' first captures cannot overwrite each
 * other's entry.
 */
final class ProfileStorage {

  /**
   * The collection that holds full profiles.
   */
  public const string PROFILES = 'request_inspector.profile';

  /**
   * The prefix of the per-developer summary collections.
   */
  public const string SUMMARIES = 'request_inspector.summary.';

  /**
   * The collection listing developers with stored profiles, keyed by uid.
   */
  public const string USERS = 'request_inspector.users';

  public function __construct(
    private readonly KeyValueExpirableFactoryInterface $keyValue,
    private readonly KeyValueFactoryInterface $keyValueStore,
    private readonly TimeInterface $time,
  ) {}

  /**
   * Stores a profile and its summary, and prunes the owner's oldest.
   *
   * @param array<string, mixed> $profile
   *   The profile, with "token", "uid" and "summary".
   * @param array<string, int|float|bool> $limits
   *   The capture limits the profile was recorded with.
   */
  public function save(array $profile, array $limits): void {
    $ttl = (int) $limits['profile_lifetime'];
    $uid = (int) $profile['uid'];
    $token = (string) $profile['token'];
    $this->profiles()->setWithExpire($token, $profile, $ttl);
    $summaries = $this->summaries($uid);
    $summaries->setWithExpire($token, $profile['summary'], $ttl);

    $this->users()->setIfNotExists((string) $uid, TRUE);

    $all = $summaries->getAll();
    $excess = count($all) - (int) $limits['profiles_per_user'];
    if ($excess > 0) {
      // Oldest first.
      uasort($all, static fn (array $a, array $b) => self::newestFirst($b, $a));
      $oldest = array_slice(array_keys($all), 0, $excess);
      $summaries->deleteMultiple($oldest);
      $this->profiles()->deleteMultiple($oldest);
    }
  }

  /**
   * Replaces a stored profile, keeping it until it would have expired.
   *
   * @param array<string, mixed> $profile
   *   The profile.
   */
  public function replace(array $profile): void {
    $remaining = (int) $profile['expires'] - $this->time->getCurrentTime();
    if ($remaining <= 0) {
      return;
    }
    $this->profiles()->setWithExpire((string) $profile['token'], $profile, $remaining);
    $this->summaries((int) $profile['uid'])->setWithExpire((string) $profile['token'], $profile['summary'], $remaining);
  }

  /**
   * Loads a profile owned by an account.
   *
   * @return array<string, mixed>|null
   *   The profile, or NULL if there is none with that token for that account.
   *   Someone else's token is treated exactly like one that does not exist.
   */
  public function loadOwn(string $token, int $uid): ?array {
    $profile = $this->profiles()->get($token);
    if (!is_array($profile) || (int) ($profile['uid'] ?? -1) !== $uid) {
      return NULL;
    }
    return $profile;
  }

  /**
   * Returns an account's profile summaries, newest first.
   *
   * @return list<array<string, mixed>>
   *   The summaries.
   */
  public function list(int $uid): array {
    $all = array_values(array_filter($this->summaries($uid)->getAll(), 'is_array'));
    usort($all, self::newestFirst(...));
    return $all;
  }

  /**
   * Orders summaries newest first, the same way every time.
   *
   * By the time the request arrived, to the microsecond, then by token, so
   * requests made in the same second never swap places.
   *
   * @param array<string, mixed> $a
   *   A summary.
   * @param array<string, mixed> $b
   *   Another summary.
   */
  private static function newestFirst(array $a, array $b): int {
    return ((float) ($b['started'] ?? $b['created'] ?? 0)) <=> ((float) ($a['started'] ?? $a['created'] ?? 0))
      ?: strcmp((string) ($b['token'] ?? ''), (string) ($a['token'] ?? ''));
  }

  /**
   * Deletes every profile of one account.
   */
  public function deleteForUser(int $uid): void {
    $summaries = $this->summaries($uid);
    $tokens = array_keys($summaries->getAll());
    if ($tokens) {
      $this->profiles()->deleteMultiple($tokens);
    }
    $summaries->deleteAll();
    $this->users()->delete((string) $uid);
  }

  /**
   * Deletes every stored profile on the site.
   */
  public function deleteAll(): void {
    foreach (array_keys($this->users()->getAll()) as $uid) {
      $this->summaries((int) $uid)->deleteAll();
    }
    $this->profiles()->deleteAll();
    $this->users()->deleteAll();
  }

  /**
   * Returns how many developers have profiles, and how many in total.
   *
   * @return array{users: int, profiles: int}
   *   The counts.
   */
  public function usage(): array {
    $users = 0;
    $profiles = 0;
    foreach (array_keys($this->users()->getAll()) as $uid) {
      $count = count($this->summaries((int) $uid)->getAll());
      if ($count > 0) {
        $users++;
        $profiles += $count;
      }
    }
    return ['users' => $users, 'profiles' => $profiles];
  }

  /**
   * Returns whether any developer has had captures stored, expired or not.
   *
   * Expired captures stay in the database until cron removes them.
   */
  public function hasCaptures(): bool {
    return $this->users()->getAll() !== [];
  }

  /**
   * Returns the collection listing developers with stored profiles.
   */
  private function users(): KeyValueStoreInterface {
    return $this->keyValueStore->get(self::USERS);
  }

  /**
   * Returns the profile collection.
   */
  private function profiles(): KeyValueStoreExpirableInterface {
    return $this->keyValue->get(self::PROFILES);
  }

  /**
   * Returns an account's summary collection.
   */
  private function summaries(int $uid): KeyValueStoreExpirableInterface {
    return $this->keyValue->get(self::SUMMARIES . $uid);
  }

}
