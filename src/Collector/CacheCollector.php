<?php

declare(strict_types=1);

namespace Drupal\request_inspector\Collector;

use Drupal\Component\Utility\NestedArray;
use Drupal\Core\Cache\Cache;
use Drupal\Core\Cache\CacheableDependencyInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Cache\CacheableResponseInterface;
use Drupal\Core\Cache\Context\CacheContextsManager;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Render\MainContent\HtmlRenderer;
use Drupal\Core\Render\MainContent\HtmxRenderer;
use Drupal\Core\Render\PlaceholderGenerator;
use Drupal\Core\Render\RenderCacheInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\Site\Settings;
use Drupal\request_inspector\Cache\CacheabilityExplainer;
use Drupal\request_inspector\Cache\PolicyInspector;
use Drupal\request_inspector\Cache\RenderNodeLabeler;
use Drupal\request_inspector\InspectionContext;
use Drupal\request_inspector\PageCache\InspectableKillSwitch;
use Drupal\request_inspector\Profile\CallerResolver;
use Drupal\request_inspector\Profile\RequestDescriber;
use Drupal\request_inspector\Recording;
use Drupal\request_inspector\Render\ObservingPlaceholderGenerator;
use Drupal\request_inspector\Render\ObservingRenderCache;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Route;

/**
 * Gathers everything needed to explain whether a page was cached, and why.
 *
 * Three sources:
 * - The render pipeline. For an inspected request only, the render cache and
 *   placeholder generator in the container are swapped for observers before
 *   the renderer exists, so every cacheable subtree (block, entity, view) and
 *   every placeholder is seen with the cacheability it ended up with.
 * - The page cache kill switch, which reports who triggered it.
 * - Snapshots of the response at the moment each cache layer judged it, plus
 *   each cache policy rule's answer.
 *
 * The verdicts are worked out afterwards by CacheabilityExplainer.
 */
final class CacheCollector implements CollectorInterface {

  /**
   * Cacheable subtrees kept per request.
   */
  private const int MAX_NODES = 1500;

  /**
   * Placeholders kept per request.
   */
  private const int MAX_PLACEHOLDERS = 300;

  /**
   * Kill switch triggers kept per request.
   */
  private const int MAX_KILL_SWITCH = 20;

  /**
   * Uncacheable elements without cache keys kept per request.
   */
  private const int MAX_SOURCES = 300;

  /**
   * Services given the render cache; if one exists, observation is partial.
   */
  private const array RENDER_CACHE_CONSUMERS = [
    'renderer',
    'main_content_renderer.html',
    'main_content_renderer.htmx',
    'placeholder_strategy.cached',
  ];

  /**
   * Cacheable subtrees being rendered, innermost last.
   *
   * @var list<int>
   */
  private array $open = [];

  /**
   * How complete the observation was when the observers were swapped in.
   */
  private ?string $swapped = NULL;

  /**
   * Which part of the response is being rendered.
   *
   * "main" until the main content is done, then "page" while the regions are
   * rendered, then "placeholder" while placeholders are replaced.
   */
  private string $phase = 'main';

  /**
   * The auto-placeholder conditions, read once per recording.
   *
   * @var array{max-age: int, contexts: list<string>, tags: list<string>}|null
   */
  private ?array $conditions = NULL;

  /**
   * The index of the source recorded for the element being rendered, if any.
   */
  private ?int $lastSource = NULL;

  /**
   * Constructs a CacheCollector.
   *
   * @param \Drupal\request_inspector\InspectionContext $context
   *   The inspection context.
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The service container, to swap the render observers in.
   * @param \Drupal\Core\Cache\Context\CacheContextsManager $cacheContextsManager
   *   The cache contexts manager.
   * @param \Drupal\Core\Extension\ModuleHandlerInterface $moduleHandler
   *   The module handler.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param \Drupal\Core\Session\AccountProxyInterface $currentUser
   *   The current user.
   * @param \Drupal\request_inspector\Profile\CallerResolver $callers
   *   The caller resolver.
   * @param array<string, mixed> $rendererConfig
   *   The renderer.config container parameter.
   * @param \Closure $policies
   *   Returns the policy inspector.
   * @param \Closure $labeler
   *   Returns the render node labeler.
   */
  public function __construct(
    private readonly InspectionContext $context,
    #[Autowire(service: 'service_container')]
    private readonly ContainerInterface $container,
    #[Autowire(service: 'cache_contexts_manager')]
    private readonly CacheContextsManager $cacheContextsManager,
    private readonly ModuleHandlerInterface $moduleHandler,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly AccountProxyInterface $currentUser,
    private readonly CallerResolver $callers,
    #[Autowire(param: 'renderer.config')]
    private readonly array $rendererConfig,
    #[AutowireServiceClosure(PolicyInspector::class)]
    private readonly \Closure $policies,
    #[AutowireServiceClosure(RenderNodeLabeler::class)]
    private readonly \Closure $labeler,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function start(Recording $recording): void {
    $recording->data['cache'] = [
      'observation' => 'none',
      'nodes' => [],
      'dropped_nodes' => 0,
      'placeholders' => [],
      'dropped_placeholders' => 0,
      'kill_switch' => [],
      'kill_switch_available' => FALSE,
      'sources' => [],
      'dropped_sources' => 0,
      'main_content' => NULL,
      'page' => NULL,
      'final' => NULL,
      'dpc' => [],
      'page_cache' => [],
    ];
    $this->open = [];
    $this->phase = 'main';
    $this->conditions = NULL;
    $this->lastSource = NULL;
    $recording->data['cache']['observation'] = $this->observeRendering();
    $killSwitch = $this->service('page_cache_kill_switch');
    if ($killSwitch instanceof InspectableKillSwitch) {
      $killSwitch->setObserver($this->killSwitchTriggered(...));
      $recording->data['cache']['kill_switch_available'] = TRUE;
    }
    else {
      $recording->note('kill_switch_unavailable', ['@class' => get_debug_type($killSwitch)]);
    }
  }

  /**
   * {@inheritdoc}
   */
  public function stop(Recording $recording): void {
    $killSwitch = $this->service('page_cache_kill_switch');
    if ($killSwitch instanceof InspectableKillSwitch) {
      $killSwitch->setObserver(NULL);
    }
    $this->open = [];
  }

  /**
   * Puts the render observers in place before a request renders anything.
   *
   * For the anonymous check's own route, called from the middleware before
   * kernel.request. The check renders a page inside its request, and by the
   * time its controller runs, core's controller wrapper has already created
   * the renderer, with whatever render cache existed then. Until a recording
   * starts, the observers pass every call straight through.
   */
  public function prepareObservers(): void {
    $this->observeRendering();
  }

  /**
   * Puts the render observers into the container, if it is not too late.
   *
   * The observers pass every call to the same render cache and placeholder
   * generator instances the rest of the request uses, so swapping them never
   * changes behavior; it only decides how much this request can see.
   *
   * @return string
   *   "full", "partial" when something already holds the real render cache,
   *   or "none".
   */
  private function observeRendering(): string {
    if ($this->container->initialized('render_cache') && $this->service('render_cache') instanceof ObservingRenderCache) {
      // Already swapped earlier in this PHP request: as complete as it was
      // then, never more.
      return $this->swapped ?? 'full';
    }
    $partial = FALSE;
    foreach (self::RENDER_CACHE_CONSUMERS as $id) {
      if ($this->container->has($id) && $this->container->initialized($id)) {
        $partial = TRUE;
      }
    }
    try {
      // The generator first: the render cache is given it when created.
      $generator = $this->service('render_placeholder_generator');
      if ($generator instanceof PlaceholderGenerator && get_class($generator) === PlaceholderGenerator::class) {
        $this->container->set('render_placeholder_generator', new ObservingPlaceholderGenerator($generator, $this));
      }
      $renderCache = $this->service('render_cache');
      if ($renderCache instanceof RenderCacheInterface && !$renderCache instanceof ObservingRenderCache) {
        $this->container->set('render_cache', new ObservingRenderCache($renderCache, $this));
      }
    }
    catch (\Throwable) {
      return 'none';
    }
    return $this->swapped = $partial ? 'partial' : 'full';
  }

  /**
   * Records an element without cache keys that is itself uncacheable.
   *
   * Called for every element the renderer renders, so it returns as fast as
   * possible for the great majority: those whose own cacheability neither
   * forbids caching nor varies per user or session. Elements with cache keys
   * are recorded as nodes instead.
   *
   * @param array<string|int, mixed> $element
   *   The element, before it is rendered.
   */
  public function elementSeen(array $element): void {
    $this->lastSource = NULL;
    $recording = $this->context->recording;
    if ($recording === NULL || !isset($element['#cache']) || !is_array($element['#cache']) || isset($element['#cache']['keys'])) {
      return;
    }
    $conditions = $this->conditions ??= $this->conditions();
    $maxAge = $element['#cache']['max-age'] ?? NULL;
    $maxAgeZero = is_int($maxAge) && $maxAge !== Cache::PERMANENT && $maxAge <= $conditions['max-age'];
    $contexts = isset($element['#cache']['contexts']) && is_array($element['#cache']['contexts'])
      ? array_values(array_intersect($element['#cache']['contexts'], $conditions['contexts']))
      : [];
    if (!$maxAgeZero && !$contexts) {
      return;
    }
    $cache = &$recording->data['cache'];
    if (count($cache['sources']) >= self::MAX_SOURCES) {
      $cache['dropped_sources']++;
      return;
    }
    $cache['sources'][] = [
      'parent' => $this->open ? $this->open[array_key_last($this->open)] : NULL,
      'phase' => $this->phase,
      'element' => self::describeElement($element),
      'max_age_zero' => $maxAgeZero,
      'high_contexts' => $contexts,
      'placeholder' => FALSE,
    ];
    $this->lastSource = array_key_last($cache['sources']);
  }

  /**
   * Describes an element without cache keys by what it is.
   *
   * @param array<string|int, mixed> $element
   *   The element.
   *
   * @return array{what: string, name: string, arg: string}
   *   What identifies the element: a lazy builder, form, theme hook or type.
   */
  private static function describeElement(array $element): array {
    $arg = '';
    if (isset($element['#lazy_builder'][0])) {
      $first = $element['#lazy_builder'][1][0] ?? NULL;
      $arg = is_scalar($first) ? RequestDescriber::truncate((string) $first, 80) : '';
      return ['what' => 'lazy_builder', 'name' => self::callableName($element['#lazy_builder'][0]), 'arg' => $arg];
    }
    if (isset($element['#form_id']) && is_string($element['#form_id'])) {
      return ['what' => 'form', 'name' => $element['#form_id'], 'arg' => $arg];
    }
    if (isset($element['#theme'])) {
      $theme = is_array($element['#theme']) ? (string) reset($element['#theme']) : (string) $element['#theme'];
      return ['what' => 'theme', 'name' => $theme, 'arg' => $arg];
    }
    if (isset($element['#type']) && is_string($element['#type'])) {
      return ['what' => 'type', 'name' => $element['#type'], 'arg' => $arg];
    }
    return ['what' => 'markup', 'name' => '', 'arg' => $arg];
  }

  /**
   * Returns a service without assuming its class.
   *
   * A site may have replaced any of the services the inspector observes, so
   * their class is checked at run time rather than taken from the container
   * definition.
   */
  private function service(string $id): ?object {
    return $this->container->get($id, ContainerInterface::NULL_ON_INVALID_REFERENCE);
  }

  /**
   * Records a render cache lookup for an element with cache keys.
   *
   * @param array<string|int, mixed> $elements
   *   The element being looked up.
   * @param array<string|int, mixed>|false $result
   *   The cached element, or FALSE on a miss.
   */
  public function renderCacheGet(array $elements, array|false $result): void {
    $recording = $this->context->recording;
    if ($recording === NULL || !isset($recording->data['cache'])) {
      return;
    }
    $id = $this->addNode($recording, $elements, $result === FALSE ? 'miss' : 'hit');
    if ($id === NULL) {
      return;
    }
    if ($result !== FALSE) {
      $recording->data['cache']['nodes'][$id]['bubbled'] = $this->metadata($result, 30);
    }
    else {
      $this->open[] = $id;
    }
  }

  /**
   * Records an element that finished rendering and was handed to the cache.
   *
   * @param array<string|int, mixed> $elements
   *   The rendered element, with its children's cacheability.
   * @param array<string|int, mixed> $preBubbling
   *   The element's own cacheability before rendering.
   */
  public function renderCacheSet(array $elements, array $preBubbling): void {
    $recording = $this->context->recording;
    if ($recording === NULL || !isset($recording->data['cache'])) {
      return;
    }
    $keys = self::keys($elements);
    $id = NULL;
    for ($i = count($this->open) - 1; $i >= 0; $i--) {
      if ($recording->data['cache']['nodes'][$this->open[$i]]['keys'] === $keys) {
        $id = $this->open[$i];
        // Anything opened inside it and never closed (an exception while
        // rendering) is closed with it.
        array_splice($this->open, $i);
        break;
      }
    }
    $id ??= $this->addNode($recording, $preBubbling + ['#cache' => ['keys' => $keys]], 'miss');
    if ($id !== NULL) {
      $bubbled = $this->metadata($elements, 30);
      $recording->data['cache']['nodes'][$id]['bubbled'] = $bubbled;
      $recording->data['cache']['nodes'][$id]['stored'] = $bubbled['max-age'] !== 0;
    }
  }

  /**
   * Records placeholders served from the render cache in one go.
   *
   * @param array<string|int, array<string|int, mixed>> $multiple
   *   The placeholder render arrays looked up.
   * @param array<string|int, array<string|int, mixed>> $results
   *   The ones found, keyed like $multiple.
   */
  public function renderCacheGetMultiple(array $multiple, array $results): void {
    $recording = $this->context->recording;
    if ($recording === NULL || !isset($recording->data['cache'])) {
      return;
    }
    // Misses are rendered next and pass through get() and set(), so only
    // hits are recorded here.
    foreach ($results as $key => $result) {
      if (!isset($multiple[$key])) {
        continue;
      }
      $id = $this->addNode($recording, $multiple[$key], 'hit');
      if ($id !== NULL) {
        $recording->data['cache']['nodes'][$id]['bubbled'] = $this->metadata($result, 30);
      }
    }
  }

  /**
   * Records the cacheability of the main content or of the whole page.
   *
   * The HTML renderer asks the render cache for a cacheable copy of the main
   * content once it is rendered, and of the whole page at the end. Neither
   * has cache keys of its own, so this is the only point where their
   * cacheability, children included, can be seen.
   *
   * @param array<string|int, mixed> $elements
   *   The cacheable render array.
   * @param string $caller
   *   The class and method that asked.
   */
  public function renderArrayFinished(array $elements, string $caller): void {
    $recording = $this->context->recording;
    if ($recording === NULL || !isset($recording->data['cache'])) {
      return;
    }
    if ($caller === HtmlRenderer::class . '::prepare') {
      $recording->data['cache']['main_content'] = $this->metadata($elements, 100);
      $this->phase = 'page';
    }
    elseif ($caller === HtmlRenderer::class . '::renderResponse' || $caller === HtmxRenderer::class . '::renderResponse') {
      $recording->data['cache']['page'] = $this->metadata($elements, 100);
      $this->phase = 'placeholder';
    }
  }

  /**
   * Records an element that was turned into a placeholder.
   *
   * @param array<string|int, mixed> $element
   *   The element.
   * @param bool $automatic
   *   TRUE if Drupal decided to placeholder it because of its cacheability,
   *   FALSE if the element asked for it.
   */
  public function placeholderCreated(array $element, bool $automatic): void {
    $recording = $this->context->recording;
    if ($recording === NULL || !isset($recording->data['cache'])) {
      return;
    }
    if (count($recording->data['cache']['placeholders']) >= self::MAX_PLACEHOLDERS) {
      $recording->data['cache']['dropped_placeholders']++;
      return;
    }
    $builder = $element['#lazy_builder'] ?? [NULL, []];
    $args = [];
    foreach (array_slice(is_array($builder[1] ?? NULL) ? $builder[1] : [], 0, 6) as $arg) {
      $args[] = $arg === NULL ? 'NULL' : RequestDescriber::truncate(is_scalar($arg) ? (string) $arg : get_debug_type($arg), 80);
    }
    // A placeholder is rendered after Dynamic Page Cache has stored the page,
    // so an uncacheable element that became one no longer affects it.
    if ($this->lastSource !== NULL && isset($recording->data['cache']['sources'][$this->lastSource])) {
      $recording->data['cache']['sources'][$this->lastSource]['placeholder'] = TRUE;
      $this->lastSource = NULL;
    }
    $parent = $this->open ? $this->open[array_key_last($this->open)] : NULL;
    $recording->data['cache']['placeholders'][] = [
      'callback' => self::callableName($builder[0] ?? NULL),
      'args' => $args,
      'keys' => self::keys($element),
      'own' => $this->metadata($element, 30),
      'automatic' => $automatic,
      'parent' => $parent,
      'phase' => $this->phase,
    ];
  }

  /**
   * Records who triggered the page cache kill switch.
   */
  public function killSwitchTriggered(): void {
    $recording = $this->context->recording;
    if ($recording === NULL || !isset($recording->data['cache']) || count($recording->data['cache']['kill_switch']) >= self::MAX_KILL_SWITCH) {
      return;
    }
    $recording->data['cache']['kill_switch'][] = [
      'stack' => CallerResolver::frames(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 30), ['Drupal\request_inspector\\'], 8),
      'at' => $recording->sinceRequestStart(),
      'phase' => $this->phase,
    ];
  }

  /**
   * Snapshots the response just before Dynamic Page Cache judges it.
   *
   * This repeats Dynamic Page Cache's own cacheability test, step by step, on
   * the same response at the same moment, so each part of its decision can be
   * explained.
   */
  public function beforeDynamicPageCache(Request $request, Response $response): void {
    $recording = $this->context->recording;
    if ($recording === NULL || !isset($recording->data['cache'])) {
      return;
    }
    $dpc = [
      'cacheable_response' => $response instanceof CacheableResponseInterface,
      'decision' => NULL,
      // A header already there was set by a sub-request: the error page's
      // own verdict. Drupal 11.4 quotes it as "sub-request: …"; 11.3 may
      // replace it.
      'header_before' => $response->headers->get('X-Drupal-Dynamic-Cache'),
    ];
    if ($response instanceof CacheableResponseInterface) {
      $cacheability = CacheableMetadata::createFromObject($response->getCacheableMetadata());
      // Core judges max-age on the response's own value, before cache
      // contexts are converted to keys; so does this.
      $maxAge = $cacheability->getCacheMaxAge();
      try {
        $cacheability->addCacheableDependency($this->cacheContextsManager->convertTokensToKeys($cacheability->getCacheContexts()));
        $cacheability->setCacheContexts($this->cacheContextsManager->optimizeTokens($cacheability->getCacheContexts()));
      }
      catch (\Throwable $e) {
        $recording->note('dpc_contexts_failed', ['@class' => get_class($e)]);
      }
      $conditions = $this->conditions();
      $dpc['decision'] = [
        'max-age' => $maxAge,
        'max_age_zero' => $maxAge !== Cache::PERMANENT && $maxAge <= $conditions['max-age'],
        'contexts' => $cacheability->getCacheContexts(),
        'high_contexts' => array_values(array_intersect($cacheability->getCacheContexts(), $conditions['contexts'])),
        'high_tags' => array_values(array_intersect($cacheability->getCacheTags(), $conditions['tags'])),
        'tag_count' => count($cacheability->getCacheTags()),
      ];
    }
    $killSwitch = $this->service('page_cache_kill_switch');
    $dpc['kill_switch_triggered'] = $killSwitch instanceof InspectableKillSwitch ? $killSwitch->isTriggered() : NULL;
    $policy = ($this->policies)()->dynamicPageCacheResponse($response, $request);
    $dpc['response_policy'] = $policy;
    $recording->data['cache']['dpc'] = $dpc + $recording->data['cache']['dpc'];
  }

  /**
   * Records Dynamic Page Cache's verdict, just after it was given.
   */
  public function afterDynamicPageCache(Response $response): void {
    $recording = $this->context->recording;
    if ($recording === NULL || !isset($recording->data['cache'])) {
      return;
    }
    $recording->data['cache']['dpc']['header'] = $response->headers->get('X-Drupal-Dynamic-Cache');
  }

  /**
   * Records the final response, and evaluates the cache policies on it.
   *
   * Called from the middleware once the kernel has produced the response,
   * which is when Page Cache judges it too.
   */
  public function finalResponse(Recording $recording, Request $request, Response $response): void {
    if (!isset($recording->data['cache'])) {
      return;
    }
    $cache = &$recording->data['cache'];
    $policies = ($this->policies)();
    $cache['final'] = $response instanceof CacheableResponseInterface ? $this->metadata($response->getCacheableMetadata(), 500) : NULL;
    $cache['dpc']['enabled'] = $this->moduleHandler->moduleExists('dynamic_page_cache');
    $cache['dpc']['request_policy'] = $policies->dynamicPageCacheRequest($request);
    $cache['dpc']['header'] ??= $response->headers->get('X-Drupal-Dynamic-Cache');
    $expires = $response->getExpires();
    $cache['page_cache'] = [
      'enabled' => $this->moduleHandler->moduleExists('page_cache'),
      'header' => $response->headers->get('X-Drupal-Cache'),
      'request_policy' => $policies->pageCacheRequest($request),
      'response_policy' => $policies->pageCacheResponse($response, $request),
      'cacheable_response' => $response instanceof CacheableResponseInterface,
      'binary_or_streamed' => $response instanceof BinaryFileResponse || $response instanceof StreamedResponse,
      'status' => $response->getStatusCode(),
      'expires' => $expires ? $expires->getTimestamp() : NULL,
      'request_time' => (int) $request->server->get('REQUEST_TIME', time()),
    ] + $cache['page_cache'];
    $route = $request->attributes->get('_route_object');
    $route = $route instanceof Route ? $route : NULL;
    $cache['request'] = [
      'method' => $request->getMethod(),
      'cacheable_method' => $request->isMethodCacheable(),
      'query_args' => array_map('strval', array_keys($request->query->all())),
      'route' => (string) ($request->attributes->get('_route') ?? ''),
      'admin_route' => (bool) $route?->getOption('_admin_route'),
      'no_cache_route' => (bool) $route?->getOption('no_cache'),
      'anonymous' => $this->currentUser->isAnonymous(),
    ];
    $cache['headers'] = array_intersect_key(RequestDescriber::headers($response->headers), array_flip([
      'cache-control',
      'expires',
      'vary',
      'x-drupal-cache',
      'x-drupal-dynamic-cache',
      'surrogate-control',
      'set-cookie',
    ]));
    $cache['settings'] = [
      'browser_max_age' => (int) $this->configFactory->get('system.performance')->get('cache.page.max_age'),
      'ttl_4xx' => (int) Settings::get('cache_ttl_4xx', 3600),
      'conditions' => $this->conditions(),
      'big_pipe' => $this->moduleHandler->moduleExists('big_pipe'),
    ];
  }

  /**
   * Returns the auto-placeholder conditions, which Dynamic Page Cache shares.
   *
   * @return array{max-age: int, contexts: list<string>, tags: list<string>}
   *   The conditions.
   */
  public function conditions(): array {
    $conditions = $this->rendererConfig['auto_placeholder_conditions'] ?? [];
    return [
      'max-age' => (int) ($conditions['max-age'] ?? 0),
      'contexts' => array_values($conditions['contexts'] ?? ['session', 'user']),
      'tags' => array_values($conditions['tags'] ?? []),
    ];
  }

  /**
   * Adds a cacheable subtree.
   *
   * @param \Drupal\request_inspector\Recording $recording
   *   The recording.
   * @param array<string|int, mixed> $elements
   *   The element, as it was before rendering.
   * @param string $state
   *   Either "hit" or "miss".
   *
   * @return int|null
   *   The node's index, or NULL when the cap was reached.
   */
  private function addNode(Recording $recording, array $elements, string $state): ?int {
    $cache = &$recording->data['cache'];
    if (count($cache['nodes']) >= self::MAX_NODES) {
      $cache['dropped_nodes']++;
      return NULL;
    }
    $cache['nodes'][] = [
      'keys' => self::keys($elements),
      'parent' => $this->open ? $this->open[array_key_last($this->open)] : NULL,
      'state' => $state,
      'phase' => $this->phase,
      'own' => $this->metadata($elements, 30),
      'bubbled' => NULL,
      'stored' => NULL,
      'lazy_builder' => isset($elements['#lazy_builder'][0]) ? self::callableName($elements['#lazy_builder'][0]) : NULL,
    ];
    return array_key_last($cache['nodes']);
  }

  /**
   * Returns the cacheability of a render array or object, for storage.
   *
   * @param array<string|int, mixed>|\Drupal\Core\Cache\CacheableDependencyInterface $source
   *   The render array or object.
   * @param int $maxTags
   *   The most tags to keep; the count is always kept.
   *
   * @return array{max-age: int, contexts: list<string>, tags: list<string>, tag_count: int, high_tags: list<string>}
   *   The cacheability.
   */
  private function metadata(array|CacheableDependencyInterface $source, int $maxTags): array {
    if (is_array($source)) {
      $cache = isset($source['#cache']) && is_array($source['#cache']) ? $source['#cache'] : [];
      $maxAge = isset($cache['max-age']) ? (int) $cache['max-age'] : Cache::PERMANENT;
      $contexts = isset($cache['contexts']) && is_array($cache['contexts']) ? $cache['contexts'] : [];
      $tags = isset($cache['tags']) && is_array($cache['tags']) ? $cache['tags'] : [];
    }
    else {
      $maxAge = $source->getCacheMaxAge();
      $contexts = $source->getCacheContexts();
      $tags = $source->getCacheTags();
    }
    $tags = array_values(array_unique(array_map('strval', $tags)));
    return [
      'max-age' => $maxAge,
      'contexts' => array_values(array_unique(array_map('strval', $contexts))),
      'tags' => array_slice($tags, 0, $maxTags),
      'tag_count' => count($tags),
      'high_tags' => array_values(array_intersect($tags, $this->conditions()['tags'])),
    ];
  }

  /**
   * Returns an element's cache keys as strings.
   *
   * @param array<string|int, mixed> $elements
   *   The element.
   *
   * @return list<string>
   *   The keys.
   */
  private static function keys(array $elements): array {
    $keys = NestedArray::getValue($elements, ['#cache', 'keys']);
    return is_array($keys) ? array_values(array_map(static fn ($key) => is_scalar($key) ? (string) $key : get_debug_type($key), $keys)) : [];
  }

  /**
   * Returns a readable name for a lazy builder callback.
   */
  private static function callableName(mixed $callable): string {
    if (is_string($callable)) {
      return $callable;
    }
    if (is_array($callable) && isset($callable[0], $callable[1])) {
      return (is_object($callable[0]) ? get_class($callable[0]) : (string) $callable[0]) . '::' . $callable[1];
    }
    return get_debug_type($callable);
  }

  /**
   * {@inheritdoc}
   */
  public function export(Recording $recording): array {
    $cache = $recording->data['cache'] ?? NULL;
    if ($cache === NULL) {
      return [];
    }
    $conditions = $this->conditions();
    $flag = function (?array $metadata) use ($conditions): ?array {
      if ($metadata === NULL) {
        return NULL;
      }
      try {
        $optimized = $this->cacheContextsManager->optimizeTokens($metadata['contexts']);
      }
      catch (\Throwable) {
        $optimized = $metadata['contexts'];
      }
      $metadata['max_age_zero'] = $metadata['max-age'] !== Cache::PERMANENT && $metadata['max-age'] <= $conditions['max-age'];
      $metadata['high_contexts'] = array_values(array_intersect($optimized, $conditions['contexts']));
      return $metadata;
    };
    foreach ($cache['nodes'] as &$node) {
      $node['own'] = $flag($node['own']);
      $node['bubbled'] = $flag($node['bubbled']);
    }
    unset($node);
    foreach ($cache['placeholders'] as &$placeholder) {
      $placeholder['own'] = $flag($placeholder['own']);
    }
    unset($placeholder);
    foreach (['main_content', 'page', 'final'] as $part) {
      $cache[$part] = $flag($cache[$part]);
    }
    foreach ($cache['kill_switch'] as &$trigger) {
      $trigger['stack'] = $this->callers->relativizeFrames($trigger['stack']);
      $trigger['component'] = $this->callers->responsible($trigger['stack'])['name'];
    }
    unset($trigger);
    ($this->labeler)()->label($cache);
    $cache['explanation'] = CacheabilityExplainer::explain($cache);
    return $cache;
  }

}
