<?php

declare(strict_types=1);

namespace Drupal\Tests\request_inspector\Functional;

use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\request_inspector\Traits\InspectorTestTrait;
use Drush\TestTraits\DrushTestTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the Drush commands a script or deploy uses.
 */
#[Group('request_inspector')]
#[RunTestsInSeparateProcesses]
final class DrushCommandsTest extends BrowserTestBase {

  use DrushTestTrait;
  use InspectorTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['request_inspector', 'request_inspector_test', 'basic_auth'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * Tests token, show, list, status and reset, end to end.
   */
  public function testCommands(): void {
    $developer = $this->drupalCreateUser(['use request inspector']);
    $plain = $this->drupalCreateUser(['access content']);
    /** @var string $password */
    $password = $developer->passRaw;

    $this->drush('request-inspector:token', [$developer->getAccountName()], ['minutes' => 10]);
    $token = trim($this->getOutput());
    $this->assertStringStartsWith('ri1.', $token);

    // A script uses the token with the account's own credentials.
    $response = $this->request('/request-inspector-test/api', [
      'X-Request-Inspector' => $token,
      'Authorization' => 'Basic ' . base64_encode($developer->getAccountName() . ':' . $password),
    ], FALSE);
    $captured = $response->getHeaderLine('X-Request-Inspector-Token');
    $this->assertNotSame('', $captured);
    $this->waitForProfile($captured, (int) $developer->id());

    $this->drush('request-inspector:show', [$developer->getAccountName(), $captured]);
    $shown = json_decode($this->getOutput(), TRUE);
    $this->assertSame($captured, $shown['summary']['token']);
    $this->assertSame('/request-inspector-test/api', $shown['summary']['uri']);
    $this->assertGreaterThan(0, $shown['queries']);
    $this->assertArrayHasKey('dpc', $shown['cache']);

    // A capture whose ID starts with "-", as 1.0.0 could make, is reached
    // past "--", which ends the options.
    $dashed = '-acmeDashedToken01234567';
    $original = $this->profiles()->loadOwn($captured, (int) $developer->id());
    $this->assertIsArray($original);
    $limits = ['profile_lifetime' => 3600, 'profiles_per_user' => 50];
    $this->profiles()->save(['token' => $dashed, 'summary' => ['token' => $dashed] + $original['summary']] + $original, $limits);
    $this->drush('request-inspector:show', [$developer->getAccountName(), '--', $dashed]);
    $this->assertSame($dashed, json_decode($this->getOutput(), TRUE)['summary']['token']);
    // Back to the one capture the rest of the test expects.
    $this->profiles()->deleteForUser((int) $developer->id());
    $this->profiles()->save($original, $limits);

    $this->drush('request-inspector:list', [(string) $developer->id()], ['format' => 'json']);
    $this->assertSame([$captured], array_column(json_decode($this->getOutput(), TRUE), 'token'));

    $this->drush('request-inspector:status', [], ['format' => 'json']);
    $status = json_decode($this->getOutput(), TRUE);
    $this->assertSame(1, $status['profiles']);
    $this->assertSame(60, $status['activation_minutes']);
    $this->assertFalse($status['hook_timing']);

    // Refusals.
    $this->drush('request-inspector:token', [$plain->getAccountName()], [], NULL, NULL, 1);
    $this->assertStringContainsString('does not have the "Use the request inspector" permission', $this->getErrorOutput());
    $this->drush('request-inspector:token', [$developer->getAccountName()], ['minutes' => 1000], NULL, NULL, 1);
    $this->drush('request-inspector:show', [$developer->getAccountName(), 'doesNotExist0123456789ab'], [], NULL, NULL, 1);
    $this->drush('request-inspector:show', [$plain->getAccountName(), $captured], [], NULL, NULL, 1);

    // Reset turns it off for everyone: the token stops working, and the
    // captures are gone.
    $this->drush('request-inspector:reset');
    // Drush prints status messages to either stream depending on version and
    // wraps long ones; compare both streams with the line breaks folded.
    $this->assertStringContainsString('The request inspector is off for everyone and every captured request was deleted.', (string) preg_replace('/\s+/', ' ', $this->getErrorOutput() . ' ' . $this->getOutput()));
    $after = $this->request('/request-inspector-test/api', [
      'X-Request-Inspector' => $token,
      'Authorization' => 'Basic ' . base64_encode($developer->getAccountName() . ':' . $password),
    ], FALSE);
    $this->assertSame('', $after->getHeaderLine('X-Request-Inspector-Token'));
    $this->assertSame([], $this->profiles()->list((int) $developer->id()));
  }

}
