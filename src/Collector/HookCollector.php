<?php

declare(strict_types=1);

namespace Drupal\request_inspector\Collector;

use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\request_inspector\Extension\InspectableModuleHandler;
use Drupal\request_inspector\Recording;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Measures hook implementations, one module at a time.
 *
 * Timing hooks needs a module handler that can report each implementation it
 * calls, which means replacing core's class for every request on the site. So
 * it is off unless a site opts in from settings.php:
 *
 * @code
 * $settings['request_inspector_hook_timing'] = TRUE;
 * @endcode
 *
 * Without that setting the module handler is core's own and this collector
 * only records that hook timing is off.
 */
final class HookCollector implements CollectorInterface {

  /**
   * The setting that turns hook timing on.
   */
  public const string SETTING = 'request_inspector_hook_timing';

  /**
   * The recording being written to.
   */
  private ?Recording $recording = NULL;

  /**
   * Open hook calls.
   */
  private TimingStack $timing;

  public function __construct(
    #[Autowire(service: 'module_handler')]
    private readonly ModuleHandlerInterface $moduleHandler,
  ) {
    $this->timing = new TimingStack();
  }

  /**
   * Returns whether hook timing is available on this site.
   */
  public function isAvailable(): bool {
    return $this->moduleHandler instanceof InspectableModuleHandler;
  }

  /**
   * {@inheritdoc}
   */
  public function start(Recording $recording): void {
    $recording->data['hooks'] = ['enabled' => $this->isAvailable(), 'entries' => []];
    if ($this->moduleHandler instanceof InspectableModuleHandler) {
      $this->recording = $recording;
      $this->timing->reset();
      $this->moduleHandler->setHookObserver($this);
    }
  }

  /**
   * {@inheritdoc}
   */
  public function stop(Recording $recording): void {
    if ($this->moduleHandler instanceof InspectableModuleHandler) {
      $this->moduleHandler->setHookObserver(NULL);
    }
    $this->recording = NULL;
    $this->timing->reset();
  }

  /**
   * Starts measuring a hook implementation.
   */
  public function enter(): void {
    $this->timing->enter();
  }

  /**
   * Records a hook implementation that finished.
   */
  public function leave(string $hook, string $module): void {
    $call = $this->timing->leave();
    if ($this->recording === NULL) {
      return;
    }
    $key = $hook . ' ' . $module;
    $entries = &$this->recording->data['hooks']['entries'];
    $entries[$key] ??= ['hook' => $hook, 'module' => $module, 'calls' => 0, 'total' => 0, 'self' => 0, 'max' => 0];
    $entries[$key]['calls']++;
    $entries[$key]['total'] += $call['total'];
    $entries[$key]['self'] += $call['self'];
    $entries[$key]['max'] = max($entries[$key]['max'], $call['total']);
  }

  /**
   * {@inheritdoc}
   */
  public function export(Recording $recording): array {
    $hooks = $recording->data['hooks'] ?? NULL;
    if ($hooks === NULL) {
      return [];
    }
    $entries = array_map(static fn (array $entry) => [
      'hook' => $entry['hook'],
      'module' => $entry['module'],
      'calls' => $entry['calls'],
      'total' => round($entry['total'] / 1e6, 3),
      'self' => round($entry['self'] / 1e6, 3),
      'max' => round($entry['max'] / 1e6, 3),
    ], array_values($hooks['entries']));
    usort($entries, static fn (array $a, array $b) => $b['self'] <=> $a['self']);
    $byModule = [];
    foreach ($entries as $entry) {
      $byModule[$entry['module']] = round(($byModule[$entry['module']] ?? 0) + $entry['self'], 3);
    }
    arsort($byModule);
    return [
      'enabled' => $hooks['enabled'],
      'invocations' => array_sum(array_column($entries, 'calls')),
      'entries' => $entries,
      'by_module' => $byModule,
    ];
  }

}
