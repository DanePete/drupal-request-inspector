<?php

declare(strict_types=1);

namespace Drupal\request_inspector;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\DependencyInjection\ServiceModifierInterface;
use Drupal\Core\Extension\ModuleHandler;
use Drupal\Core\PageCache\ResponsePolicy\KillSwitch;
use Drupal\Core\Site\Settings;
use Drupal\request_inspector\Collector\HookCollector;
use Drupal\request_inspector\Extension\InspectableModuleHandler;
use Drupal\request_inspector\PageCache\InspectableKillSwitch;

/**
 * Swaps in the two core subclasses the inspector needs.
 *
 * - The page cache kill switch, always: its subclass only adds an observer
 *   check to trigger(), which almost no request calls.
 * - The module handler, only when settings.php opts in to hook timing,
 *   because its subclass adds a check to every hook invocation.
 *
 * Each swap happens only while the service still has core's own class, so a
 * site that already replaced either service keeps its replacement; the
 * status report then says what the inspector cannot show.
 */
final class RequestInspectorServiceProvider implements ServiceModifierInterface {

  /**
   * {@inheritdoc}
   */
  public function alter(ContainerBuilder $container): void {
    if ($container->hasDefinition('page_cache_kill_switch')) {
      $definition = $container->getDefinition('page_cache_kill_switch');
      if ($definition->getClass() === KillSwitch::class) {
        $definition->setClass(InspectableKillSwitch::class);
      }
    }
    if (Settings::get(HookCollector::SETTING, FALSE) && $container->hasDefinition('module_handler')) {
      $definition = $container->getDefinition('module_handler');
      if ($definition->getClass() === ModuleHandler::class && self::hookTimingCompatible()) {
        $definition->setClass(InspectableModuleHandler::class);
      }
    }
  }

  /**
   * Returns whether core still has what the hook-timing subclass relies on.
   *
   * The subclass overrides three methods and reads core internals
   * (ImplementationList is @internal). Declaring it against a core that
   * changed them would be a fatal error while the container is built, so
   * this checks by reflection, without loading the subclass; if anything
   * differs, hook timing is simply unavailable and the status report says so.
   */
  public static function hookTimingCompatible(): bool {
    $list = 'Drupal\Core\Hook\ImplementationList';
    if (!class_exists($list) || !property_exists($list, 'listeners') || !property_exists($list, 'modules')) {
      return FALSE;
    }
    $handler = new \ReflectionClass(ModuleHandler::class);
    if (!$handler->hasProperty('alterHookListeners') || !$handler->hasMethod('getHookImplementationList')) {
      return FALSE;
    }
    $expected = [
      'invokeAllWith' => '(string $hook, callable $callback): void',
      'invoke' => '($module, $hook, array $args = [])',
      'getCombinedListeners' => '(array $hooks): array',
    ];
    foreach ($expected as $method => $signature) {
      if (!$handler->hasMethod($method) || self::signature($handler->getMethod($method)) !== $signature) {
        return FALSE;
      }
    }
    return TRUE;
  }

  /**
   * Writes a method's parameters and return type as they appear in code.
   */
  private static function signature(\ReflectionMethod $method): string {
    $parameters = [];
    foreach ($method->getParameters() as $parameter) {
      $type = $parameter->getType();
      $text = ($type !== NULL ? $type . ' ' : '') . '$' . $parameter->getName();
      if ($parameter->isDefaultValueAvailable()) {
        $text .= ' = ' . ($parameter->getDefaultValue() === [] ? '[]' : var_export($parameter->getDefaultValue(), TRUE));
      }
      $parameters[] = $text;
    }
    $return = $method->getReturnType();
    return '(' . implode(', ', $parameters) . ')' . ($return !== NULL ? ': ' . $return : '');
  }

}
