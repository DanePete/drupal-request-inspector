<?php

declare(strict_types=1);

namespace Drupal\request_inspector\Drush\Commands;

use Consolidation\OutputFormatters\StructuredData\PropertyList;
use Consolidation\OutputFormatters\StructuredData\RowsOfFields;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Site\Settings;
use Drupal\request_inspector\Activation\ActivationManager;
use Drupal\request_inspector\Collector\HookCollector;
use Drupal\request_inspector\Profile\ProfileStorage;
use Drupal\user\UserInterface;
use Drush\Attributes as CLI;
use Drush\Commands\AutowireTrait;
use Drush\Commands\DrushCommands;

/**
 * Drush commands for scripts, deploys and operators.
 *
 * "request-inspector:token" and "request-inspector:show" let a script turn
 * the inspector on for its own requests and read the result, which is how a
 * performance budget can be checked in CI.
 */
final class RequestInspectorCommands extends DrushCommands {

  use AutowireTrait;

  public function __construct(
    private readonly ActivationManager $activationManager,
    private readonly ProfileStorage $storage,
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {
    parent::__construct();
  }

  /**
   * Shows the inspector's settings and how much it is storing.
   *
   * @param array<string, mixed> $options
   *   The command options.
   */
  #[CLI\Command(name: 'request-inspector:status', aliases: ['ri-status'])]
  #[CLI\Usage(name: 'drush request-inspector:status --format=json', description: 'Show settings and stored captures as JSON.')]
  #[
    CLI\FieldLabels(labels: [
      'activation_minutes' => 'Minutes on',
      'developers' => 'Developers with captures',
      'profiles' => 'Captures stored',
      'hook_timing' => 'Hook timing',
      'epoch' => 'Epoch',
    ]),
  ]
  public function status(array $options = ['format' => 'table']): PropertyList {
    $usage = $this->storage->usage();
    return new PropertyList([
      'activation_minutes' => intdiv($this->activationManager->lifetime(), 60),
      'developers' => $usage['users'],
      'profiles' => $usage['profiles'],
      'hook_timing' => (bool) Settings::get(HookCollector::SETTING, FALSE),
      'epoch' => $this->activationManager->epoch(),
    ]);
  }

  /**
   * Prints a token that turns the inspector on for a user's API requests.
   *
   * The token must be sent in the X-Request-Inspector header, and the
   * request must also be authenticated as that user.
   *
   * @param string $name
   *   The user name or ID.
   * @param array<string, mixed> $options
   *   The command options.
   */
  #[CLI\Command(name: 'request-inspector:token', aliases: ['ri-token'])]
  #[CLI\Argument(name: 'name', description: 'The user name or ID.')]
  #[CLI\Option(name: 'minutes', description: 'How long the token works, from 5 to 480 minutes. Defaults to the configured time.')]
  #[CLI\Usage(name: 'curl -s -o /dev/null -D - -u dev -H "X-Request-Inspector: $(drush request-inspector:token dev)" https://example.test/jsonapi/node/article', description: 'Inspect one JSON:API request from a script. HTTP Basic (-u) works only on routes that accept it; for an HTML page, send a session cookie instead.')]
  public function token(string $name, array $options = ['minutes' => self::REQ]): string {
    $account = $this->loadUser($name);
    if (!$account->hasPermission('use request inspector')) {
      throw new \RuntimeException(dt('@name does not have the "Use the request inspector" permission.', ['@name' => $account->getAccountName()]));
    }
    $lifetime = NULL;
    if ($options['minutes'] !== NULL && $options['minutes'] !== self::REQ) {
      $minutes = (int) $options['minutes'];
      if ($minutes < 5 || $minutes > 480) {
        throw new \InvalidArgumentException(dt('--minutes must be between 5 and 480.'));
      }
      $lifetime = 60 * $minutes;
    }
    return $this->activationManager->issueToken($account, $lifetime);
  }

  /**
   * Shows a captured request, for scripts that check performance budgets.
   *
   * @param string $name
   *   The user name or ID.
   * @param string $token
   *   The capture's token.
   * @param array<string, mixed> $options
   *   The command options.
   *
   * @return array<string, mixed>
   *   The profile's summary, highlights and totals.
   */
  #[CLI\Command(name: 'request-inspector:show', aliases: ['ri-show'])]
  #[CLI\Argument(name: 'name', description: 'The user name or ID the request belongs to.')]
  #[CLI\Argument(name: 'token', description: 'The token from the X-Request-Inspector-Token response header.')]
  #[CLI\Option(name: 'full', description: 'Print the whole profile, not only its summary.')]
  #[CLI\Usage(name: 'drush request-inspector:show dev TOKEN --format=json', description: 'Print a captured request as JSON.')]
  public function show(string $name, string $token, array $options = ['format' => 'json', 'full' => FALSE]): array {
    $account = $this->loadUser($name);
    $profile = $this->storage->loadOwn($token, (int) $account->id());
    if ($profile === NULL) {
      throw new \RuntimeException(dt('No captured request @token for @name; it may have expired.', [
        '@token' => $token,
        '@name' => $account->getAccountName(),
      ]));
    }
    if ($options['full']) {
      return $profile;
    }
    return [
      'summary' => $profile['summary'],
      'highlights' => array_column($profile['highlights'], 'code'),
      'timing' => $profile['timing'],
      'memory_peak' => $profile['memory']['peak'],
      'queries' => $profile['sections']['database']['count'] ?? NULL,
      'duplicate_queries' => $profile['sections']['database']['duplicate_count'] ?? NULL,
      'http_calls' => $profile['sections']['http']['count'] ?? NULL,
      'cache' => $profile['sections']['cache']['explanation']['verdicts'] ?? [],
      'errors' => $profile['sections']['errors']['counts'] ?? [],
    ];
  }

  /**
   * Lists a user's captured requests.
   *
   * @param string $name
   *   The user name or ID.
   * @param array<string, mixed> $options
   *   The command options.
   */
  #[CLI\Command(name: 'request-inspector:list', aliases: ['ri-list'])]
  #[CLI\Argument(name: 'name', description: 'The user name or ID.')]
  #[
    CLI\FieldLabels(labels: [
      'token' => 'Token',
      'method' => 'Method',
      'uri' => 'Request',
      'status' => 'Status',
      'total' => 'ms',
      'queries' => 'Queries',
      'dpc' => 'Dynamic Page Cache',
    ]),
  ]
  #[CLI\DefaultTableFields(fields: ['token', 'method', 'uri', 'status', 'total', 'queries', 'dpc'])]
  public function list(string $name, array $options = ['format' => 'table']): RowsOfFields {
    $account = $this->loadUser($name);
    return new RowsOfFields($this->storage->list((int) $account->id()));
  }

  /**
   * Turns the inspector off for everyone and deletes every capture.
   *
   * @param array<string, mixed> $options
   *   The command options.
   */
  #[CLI\Command(name: 'request-inspector:reset', aliases: ['ri-reset'])]
  #[CLI\Option(name: 'keep-captures', description: 'Turn it off for everyone but keep the captured requests.')]
  public function reset(array $options = ['keep-captures' => FALSE]): void {
    $this->activationManager->revokeAll();
    if (!$options['keep-captures']) {
      $this->storage->deleteAll();
    }
    // Not the logger: Drush 14's has no "success" level and throws on it.
    $this->io()->success($options['keep-captures']
      ? dt('The request inspector is off for everyone.')
      : dt('The request inspector is off for everyone and every captured request was deleted.'));
  }

  /**
   * Loads a user by name or ID.
   */
  private function loadUser(string $name): UserInterface {
    $storage = $this->entityTypeManager->getStorage('user');
    $accounts = ctype_digit($name) ? $storage->loadMultiple([(int) $name]) : $storage->loadByProperties(['name' => $name]);
    $account = reset($accounts);
    if (!$account instanceof UserInterface || $account->isAnonymous()) {
      throw new \InvalidArgumentException(dt('No user @name.', ['@name' => $name]));
    }
    return $account;
  }

}
