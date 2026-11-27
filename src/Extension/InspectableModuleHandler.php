<?php

declare(strict_types=1);

namespace Drupal\request_inspector\Extension;

use Drupal\Core\Extension\ModuleHandler;
use Drupal\request_inspector\Collector\HookCollector;

/**
 * Core's module handler, able to report how long each implementation takes.
 *
 * Used only when a site opts in with the request_inspector_hook_timing
 * setting. Each override does one NULL check and hands straight to core when
 * no hook observer is set, which is the case on every request nobody is
 * inspecting. Nothing about how hooks are found, ordered or called changes:
 * the overrides wrap the callbacks core already uses, and never re-implement
 * core's logic.
 *
 * @see \Drupal\request_inspector\Collector\HookCollector
 */
class InspectableModuleHandler extends ModuleHandler {

  /**
   * The collector to report to, while a request is inspected.
   */
  protected ?HookCollector $hookObserver = NULL;

  /**
   * Starts or stops reporting hook calls.
   */
  public function setHookObserver(?HookCollector $observer): void {
    $this->hookObserver = $observer;
    // Alter hook listeners are cached per alter type the first time each is
    // called. Drop that cache so the next calls use (or stop using) the timed
    // wrappers built in getCombinedListeners().
    $this->alterHookListeners = [];
  }

  /**
   * {@inheritdoc}
   */
  public function invokeAllWith(string $hook, callable $callback): void {
    $observer = $this->hookObserver;
    if ($observer === NULL) {
      parent::invokeAllWith($hook, $callback);
      return;
    }
    parent::invokeAllWith($hook, static function (callable $listener, string $module) use ($callback, $hook, $observer): void {
      $observer->enter();
      try {
        $callback($listener, $module);
      }
      finally {
        $observer->leave($hook, $module);
      }
    });
  }

  /**
   * {@inheritdoc}
   *
   * @param string $module
   *   The module.
   * @param string $hook
   *   The hook, without the "hook_" prefix.
   * @param array<int|string, mixed> $args
   *   Arguments for the implementation.
   */
  public function invoke($module, $hook, array $args = []): mixed {
    $observer = $this->hookObserver;
    if ($observer === NULL) {
      return parent::invoke($module, $hook, $args);
    }
    $observer->enter();
    try {
      return parent::invoke($module, $hook, $args);
    }
    finally {
      $observer->leave($hook, $module);
    }
  }

  /**
   * {@inheritdoc}
   *
   * Core's alter() calls each listener as $listener($data, $context1,
   * $context2), always with three variables. The wrapper takes the same three
   * parameters by reference, so changes the implementation makes reach the
   * caller exactly as before.
   */
  protected function getCombinedListeners(array $hooks): array {
    $listeners = parent::getCombinedListeners($hooks);
    $observer = $this->hookObserver;
    if ($observer === NULL || !$listeners) {
      return $listeners;
    }
    // Map each listener back to its module and the specific alter hook it
    // implements, which core's combined list leaves out.
    $owners = [];
    foreach ($hooks as $hook) {
      $list = $this->getHookImplementationList($hook);
      foreach ($list->listeners as $index => $listener) {
        $owners[self::listenerKey($listener)] ??= [$hook, $list->modules[$index]];
      }
    }
    $wrapped = [];
    foreach ($listeners as $listener) {
      [$hook, $module] = $owners[self::listenerKey($listener)] ?? [$hooks[0], 'unknown'];
      $wrapped[] = static function (&$data, &$context1 = NULL, &$context2 = NULL) use ($listener, $hook, $module, $observer): void {
        $observer->enter();
        try {
          $listener($data, $context1, $context2);
        }
        finally {
          $observer->leave($hook, $module);
        }
      };
    }
    return $wrapped;
  }

  /**
   * Returns a key that identifies a hook listener.
   */
  private static function listenerKey(callable $listener): string {
    if (is_array($listener)) {
      return (is_object($listener[0]) ? spl_object_id($listener[0]) . get_class($listener[0]) : (string) $listener[0]) . '::' . $listener[1];
    }
    if (is_object($listener)) {
      return (string) spl_object_id($listener);
    }
    return is_string($listener) ? $listener : get_debug_type($listener);
  }

}
