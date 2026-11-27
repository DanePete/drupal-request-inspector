<?php

declare(strict_types=1);

namespace Drupal\request_inspector\Hook;

use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Site\Settings;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;
use Drupal\request_inspector\Collector\HookCollector;
use Drupal\request_inspector\Extension\InspectableModuleHandler;
use Drupal\request_inspector\PageCache\InspectableKillSwitch;
use Drupal\request_inspector\Profile\ProfileStorage;
use Drupal\user\RoleInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;

/**
 * Hook implementations for the request inspector.
 *
 * Help runs wherever a Help block is placed, front-end pages included, so it
 * does nothing but compare the route name, and every service is a closure.
 * The status report and user deletion are rare.
 */
final class RequestInspectorHooks {

  use StringTranslationTrait;

  /**
   * Constructs the hooks.
   *
   * @param \Closure $storage
   *   Returns the profile storage.
   * @param \Closure $killSwitch
   *   Returns the page cache kill switch.
   * @param \Drupal\Core\Extension\ModuleHandlerInterface $moduleHandler
   *   The module handler.
   * @param \Closure $entityTypeManager
   *   Returns the entity type manager.
   * @param \Closure $state
   *   Returns the state service.
   * @param \Closure $time
   *   Returns the time service.
   */
  public function __construct(
    #[AutowireServiceClosure(ProfileStorage::class)]
    private readonly \Closure $storage,
    #[AutowireServiceClosure('page_cache_kill_switch')]
    private readonly \Closure $killSwitch,
    #[Autowire(service: 'module_handler')]
    private readonly ModuleHandlerInterface $moduleHandler,
    #[AutowireServiceClosure('entity_type.manager')]
    private readonly \Closure $entityTypeManager,
    #[AutowireServiceClosure('state')]
    private readonly \Closure $state,
    #[AutowireServiceClosure('datetime.time')]
    private readonly \Closure $time,
  ) {}

  /**
   * Implements hook_help().
   */
  #[Hook('help')]
  public function help(string $route_name, RouteMatchInterface $route_match): ?string {
    if ($route_name === 'help.page.request_inspector') {
      $output = '<h2>' . $this->t('About') . '</h2>';
      $output .= '<p>' . $this->t('The Request Inspector shows a developer what happened during their own requests: database queries, whether and why the page was cached, outbound HTTP calls, PHP errors and deprecations, log entries, memory, and the time spent in each event listener. It is safe to use on a live site: it is off for everyone unless a developer turns it on for themselves, and on every other request it costs one quick check.') . '</p>';
      $output .= '<h2>' . $this->t('Uses') . '</h2>';
      $output .= '<dl>';
      $output .= '<dt>' . $this->t('Inspecting your requests') . '</dt>';
      $output .= '<dd>' . $this->t('Give trusted developers the "Use the request inspector" permission. They turn it on from the <a href=":url">Request inspector page</a> under Reports, then use the site in another tab: each request they make appears on that page as it happens. Nothing is added to the pages themselves, so their markup and their cache entries are never changed.', [':url' => Url::fromRoute('request_inspector.list')->toString()]) . '</dd>';
      $output .= '<dt>' . $this->t('Finding out why a page is not cached') . '</dt>';
      $output .= '<dd>' . $this->t('Each captured request explains, in plain words, what Dynamic Page Cache, Page Cache and the Cache-Control header did with it, and names the blocks, entities and elements responsible. "Check as an anonymous visitor" renders the same URL logged out, to show what Page Cache does for visitors.') . '</dd>';
      $output .= '<dt>' . $this->t('API clients') . '</dt>';
      $output .= '<dd>' . $this->t('Scripts and decoupled front ends can send a token in the X-Request-Inspector header together with their usual credentials, if the route accepts them: HTTP Basic works on routes that allow it, such as JSON:API and REST resources, and HTML pages need the session cookie. Inspected responses carry a Server-Timing header.') . '</dd>';
      $output .= '<dt>' . $this->t('Turning it off for everyone') . '</dt>';
      $output .= '<dd>' . $this->t('Users with "Administer the request inspector" can <a href=":url">turn it off for everyone</a> and delete every capture.', [':url' => Url::fromRoute('request_inspector.reset')->toString()]) . '</dd>';
      $output .= '</dl>';
      return $output;
    }
    if ($route_name === 'request_inspector.list') {
      return '<p>' . $this->t('Turn the inspector on, then use the site in another tab or window. Your requests, AJAX and HTMX calls included, appear below as they happen. Nobody else is affected.') . '</p>';
    }
    return NULL;
  }

  /**
   * Implements hook_runtime_requirements().
   *
   * @return array<string, array<string, mixed>>
   *   Status report entries.
   */
  #[Hook('runtime_requirements')]
  public function runtimeRequirements(): array {
    $requirements = [];
    $usage = ($this->storage)()->usage();
    $requirements['request_inspector'] = [
      'title' => $this->t('Request inspector'),
      'value' => $usage['profiles'] > 0
        ? $this->formatPlural($usage['profiles'], '1 captured request stored', '@count captured requests stored, for @users developers', ['@users' => $usage['users']])
        : $this->t('No captured requests stored'),
      'description' => $this->t('Off for everyone unless a developer turns it on for their own requests. <a href=":url">Settings</a>.', [':url' => Url::fromRoute('request_inspector.settings')->toString()]),
      'severity' => RequirementSeverity::Info,
    ];

    // Granted to everyone by mistake: every anonymous visitor shares one
    // account, and every logged-in user could read their own requests'
    // queries and headers.
    $everyone = [RoleInterface::ANONYMOUS_ID, RoleInterface::AUTHENTICATED_ID];
    $roles = ($this->entityTypeManager)()->getStorage('user_role')->loadMultiple($everyone);
    $wide = [];
    foreach ($roles as $role) {
      if ($role instanceof RoleInterface && ($role->hasPermission('use request inspector') || $role->hasPermission('administer request inspector'))) {
        $wide[] = (string) $role->label();
      }
    }
    if ($wide) {
      $requirements['request_inspector_permissions'] = [
        'title' => $this->t('Request inspector: permissions'),
        'value' => $this->t('Granted to: @roles', ['@roles' => implode(', ', $wide)]),
        'description' => $this->t('The request inspector shows queries, headers and errors, and is meant for a few trusted developers. Grant its permissions to a developer role instead; anonymous visitors cannot use it at all.'),
        'severity' => RequirementSeverity::Error,
      ];
    }

    // Expired captures leave the database when cron runs.
    $cronLast = (int) ($this->state)()->get('system.cron_last', 0);
    if ($cronLast < ($this->time)()->getRequestTime() - 86400 && ($this->storage)()->hasCaptures()) {
      $requirements['request_inspector_cron'] = [
        'title' => $this->t('Request inspector: expired captures'),
        'value' => $this->t('Cron has not run for over a day'),
        'description' => $this->t('Captured requests expire on their own, but the database removes expired rows only when cron runs. Until it does, they take up space.'),
        'severity' => RequirementSeverity::Warning,
      ];
    }

    if (!($this->killSwitch)() instanceof InspectableKillSwitch) {
      $requirements['request_inspector_kill_switch'] = [
        'title' => $this->t('Request inspector: page cache kill switch'),
        'value' => $this->t('Replaced by another module'),
        'description' => $this->t('Another module replaced the page cache kill switch service, so the request inspector cannot say who triggers it. Everything else works.'),
        'severity' => RequirementSeverity::Warning,
      ];
    }
    if (Settings::get(HookCollector::SETTING, FALSE)) {
      $available = $this->moduleHandler instanceof InspectableModuleHandler;
      $requirements['request_inspector_hooks'] = [
        'title' => $this->t('Request inspector: hook timing'),
        'value' => $available ? $this->t('On') : $this->t('Requested, but unavailable'),
        'description' => $available
          ? $this->t("Hook timing is on, set in settings.php. Every hook call on the site does one extra check; turn it off when you no longer need it by removing \$settings['request_inspector_hook_timing'].")
          : $this->t('settings.php asks for hook timing, but it cannot be provided: another module replaced the module handler, or this version of Drupal core changed the parts of it that hook timing relies on.'),
        'severity' => $available ? RequirementSeverity::Info : RequirementSeverity::Warning,
      ];
    }
    return $requirements;
  }

  /**
   * Implements hook_user_delete().
   *
   * A deleted account's captured requests are removed straight away rather
   * than left to expire.
   */
  #[Hook('user_delete')]
  public function userDelete(AccountInterface $account): void {
    ($this->storage)()->deleteForUser((int) $account->id());
  }

}
