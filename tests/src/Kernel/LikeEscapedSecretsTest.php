<?php

declare(strict_types=1);

namespace Drupal\Tests\request_inspector\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\request_inspector\Collector\DatabaseCollector;
use Drupal\request_inspector\Profile\ProfileBuilder;
use Drupal\request_inspector\Profile\RequestDescriber;
use Drupal\request_inspector\Recording;
use Drupal\Tests\request_inspector\Traits\RecordingTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests that a secret escaped for a LIKE pattern stays out of a capture.
 *
 * Core looks up the alias of every incoming path with LIKE, and escapes the
 * path first (Connection::escapeLike()), so the hash of a one-time login link
 * reaches the recorded query value with a backslash before each underscore.
 * Core's hashes are base64url, so about half of them have an underscore.
 */
#[CoversClass(Recording::class)]
#[CoversClass(DatabaseCollector::class)]
#[Group('request_inspector')]
#[RunTestsInSeparateProcesses]
final class LikeEscapedSecretsTest extends KernelTestBase {

  use RecordingTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['request_inspector', 'system', 'user', 'path_alias'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['request_inspector']);
    $this->installEntitySchema('path_alias');
  }

  /**
   * Looks up the alias of a one-time login path, as routing does.
   */
  public function testAliasLookupOfResetPath(): void {
    $hash = 'acme_Reset-Hash_0123456789';
    $path = '/user/reset/2/1700000000/' . $hash;
    $recording = $this->startRecording();
    foreach (RequestDescriber::secretsIn(Request::create($path)) as $secret) {
      $recording->addSecret($secret);
    }
    $collector = $this->container->get(DatabaseCollector::class);
    $collector->start($recording);
    $this->assertSame($path, $this->container->get('path_alias.manager')->getPathByAlias($path));
    $collector->stop($recording);

    $export = ProfileBuilder::scrub(['database' => $collector->export($recording)], $recording->secretList());
    $values = implode("\n", array_map(static fn (array $query) => implode(' ', (array) $query['args']), $export['database']['queries']));
    $escaped = addcslashes($hash, '\%_');
    $this->assertNotSame($hash, $escaped);
    // The lookup was recorded, with the hash where it was.
    $this->assertStringContainsString('/user/reset/[redacted]', $values, $values);
    $everything = serialize($export);
    $this->assertStringNotContainsString($hash, $everything, $values);
    $this->assertStringNotContainsString($escaped, $everything, $values);
  }

  /**
   * Tests that a secret is also kept in its LIKE-escaped form.
   */
  public function testEscapedFormKept(): void {
    $recording = $this->startRecording();
    $recording->addSecret('northwind_key%value');
    $recording->addSecret('northwind-plain-value');
    $this->assertSame([
      'northwind\_key\%value',
      'northwind-plain-value',
      'northwind_key%value',
    ], $recording->secretList());
  }

}
