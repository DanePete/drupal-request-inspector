<?php

declare(strict_types=1);

namespace Drupal\request_inspector;

use Drupal\Component\Utility\Crypt;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\Url;
use Drupal\request_inspector\Activation\Activation;
use Drupal\request_inspector\Cache\AnonymousProbe;
use Drupal\request_inspector\Cache\PolicyInspector;
use Drupal\request_inspector\Collector\CacheCollector;
use Drupal\request_inspector\Collector\DatabaseCollector;
use Drupal\request_inspector\Collector\ErrorCollector;
use Drupal\request_inspector\Collector\EventCollector;
use Drupal\request_inspector\Collector\HookCollector;
use Drupal\request_inspector\Collector\HttpClientMiddleware;
use Drupal\request_inspector\Collector\LogCollector;
use Drupal\request_inspector\Event\InspectionStartedEvent;
use Drupal\request_inspector\Profile\ProfileBuilder;
use Drupal\request_inspector\Profile\ProfileStorage;
use Drupal\request_inspector\Profile\RequestDescriber;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\KernelEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Route;

/**
 * Runs one inspection, from the middleware to the stored profile.
 *
 * Nothing here is registered with the event dispatcher in advance. When an
 * inspection starts, the profiler adds its own listeners at the points of the
 * request it needs, starts the collectors, and removes it all again once the
 * profile is stored. A request nobody inspects never constructs this class.
 *
 * Lifecycle:
 * - start(), from the middleware: collectors attach, the timed event
 *   listeners go in, and the recording is provisional.
 * - kernel.request, just after authentication: the activation is confirmed
 *   against the logged-in account and its permission, or everything is torn
 *   down and nothing is kept.
 * - kernel.request, just after routing: requests for the inspector's own
 *   pages are dropped.
 * - kernel.response, either side of Dynamic Page Cache: snapshots.
 * - handleResponse(), from the middleware: response facts, cache policies,
 *   and the inspector's response headers.
 * - kernel.terminate, after the response has been sent: the profile is
 *   built and stored, so the developer's response is not delayed.
 * - If PHP stops before kernel.terminate, a shutdown function stores what
 *   was recorded.
 */
final class Profiler {

  /**
   * The header that carries the token of an inspected response.
   */
  public const string TOKEN_HEADER = 'X-Request-Inspector-Token';

  /**
   * The header that carries the URL of an inspected response's profile.
   */
  public const string URL_HEADER = 'X-Request-Inspector-Url';

  /**
   * Where a capture ends: before every other kernel.terminate listener.
   *
   * Work done after the response (automated cron at 100, search indexing,
   * queues) belongs to no request in particular: recorded, it would put cron's
   * queries, log lines and other users' data into the developer's capture.
   * BigPipe streams its placeholders while the response is sent, before
   * kernel.terminate, so they stay in.
   */
  private const int TERMINATE_PRIORITY = 100000;

  /**
   * Where the controller is read: before anything wraps it.
   */
  private const int CONTROLLER_PRIORITY = 1000;

  /**
   * The anonymous probe's own request, while it runs.
   */
  private ?Request $probeRequest = NULL;

  /**
   * Listeners added for the inspection in progress.
   *
   * @var list<array{0: string, 1: callable}>
   */
  private array $listeners = [];

  /**
   * Whether the shutdown function has been registered in this PHP request.
   */
  private bool $shutdownRegistered = FALSE;

  public function __construct(
    private readonly InspectionContext $context,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly AccountProxyInterface $currentUser,
    #[Autowire(service: 'event_dispatcher')]
    private readonly EventDispatcherInterface $eventDispatcher,
    private readonly DatabaseCollector $database,
    private readonly ErrorCollector $errors,
    private readonly LogCollector $logs,
    private readonly EventCollector $events,
    private readonly HookCollector $hooks,
    private readonly CacheCollector $cache,
    private readonly HttpClientMiddleware $http,
    private readonly ProfileBuilder $builder,
    private readonly ProfileStorage $storage,
    private readonly PolicyInspector $policies,
    #[Autowire(service: 'logger.channel.request_inspector')]
    private readonly LoggerInterface $logger,
  ) {}

  /**
   * Returns the capture limits from configuration.
   *
   * @return array<string, int|float|bool>
   *   The limits.
   */
  public function limits(): array {
    $config = $this->configFactory->get('request_inspector.settings');
    return [
      'max_queries' => (int) $config->get('max_queries'),
      'slow_query_ms' => (float) $config->get('slow_query_ms'),
      'slow_http_ms' => (float) $config->get('slow_http_ms'),
      'record_query_arguments' => (bool) $config->get('record_query_arguments'),
      'record_backtraces' => (bool) $config->get('record_backtraces'),
      'server_timing' => (bool) $config->get('server_timing'),
      'max_profile_size' => 1024 * (int) $config->get('max_profile_kb'),
      'profile_lifetime' => 60 * (int) $config->get('retention_minutes'),
      'profiles_per_user' => (int) $config->get('profiles_per_user'),
    ];
  }

  /**
   * Starts inspecting a request.
   */
  public function start(Request $request, Activation $activation): void {
    if ($this->context->recording !== NULL) {
      return;
    }
    $recording = new Recording(
      self::newToken(),
      $activation->uid,
      Recording::MODE_REQUEST,
      (float) $request->server->get('REQUEST_TIME_FLOAT', microtime(TRUE)),
      $this->limits(),
    );
    // The session middleware has started the session by now. Its ID, and the
    // hash the sessions table is keyed on, are redacted wherever they appear,
    // and so is every secret the request carries in its URL and headers:
    // core's route cache ID and path alias lookups hold the raw query string
    // and path, out of reach of redaction by name.
    if ($request->hasSession() && $request->getSession()->isStarted()) {
      $id = $request->getSession()->getId();
      $recording->addSecret($id);
      $recording->addSecret(Crypt::hashBase64($id));
    }
    foreach (RequestDescriber::secretsIn($request) as $secret) {
      $recording->addSecret($secret);
    }
    $recording->request = [
      'carrier' => $activation->carrier,
      'method' => $request->getMethod(),
      'uri' => RequestDescriber::uri($request),
      'kind' => RequestDescriber::kind($request),
      'parent' => RequestDescriber::parentPath($request),
      'headers' => RequestDescriber::headers($request->headers),
      'started_ms' => $recording->sinceRequestStart(),
    ];
    $this->context->recording = $recording;
    $this->startCollectors($recording);
    // Whether the request gets as far as Dynamic Page Cache's request
    // listener (priority 27). Drupal 11.3's header does not say when it
    // did not, as for a 403 or 404 raised while routing; 11.4's does.
    if (isset($recording->data['cache'])) {
      $recording->data['cache']['dpc']['request_reached'] = FALSE;
    }
    $this->listen(KernelEvents::REQUEST, [$this, 'onRequestAuthenticated'], 299);
    $this->listen(KernelEvents::REQUEST, [$this, 'onRequestRouted'], 31);
    $this->listen(KernelEvents::REQUEST, [$this, 'onRequestReachingDynamicPageCache'], 28);
    $this->listen(KernelEvents::CONTROLLER, [$this, 'onController'], self::CONTROLLER_PRIORITY);
    $this->listen(KernelEvents::EXCEPTION, [$this, 'onException'], 1000);
    $this->listen(KernelEvents::RESPONSE, [$this, 'beforeDynamicPageCache'], 8);
    $this->listen(KernelEvents::RESPONSE, [$this, 'afterDynamicPageCache'], 6);
    $this->listen(KernelEvents::TERMINATE, [$this, 'onTerminate'], self::TERMINATE_PRIORITY);
    if (!$this->shutdownRegistered) {
      register_shutdown_function([$this, 'onShutdown']);
      $this->shutdownRegistered = TRUE;
    }
  }

  /**
   * Starts recording the anonymous probe's sub-request.
   *
   * @internal
   *   For \Drupal\request_inspector\Cache\AnonymousProbe.
   */
  public function startProbe(Request $request, int $uid): ?Recording {
    if ($this->context->recording !== NULL) {
      return NULL;
    }
    $recording = new Recording(self::newToken(), $uid, Recording::MODE_PROBE, microtime(TRUE), $this->limits());
    $recording->confirmed = TRUE;
    foreach (RequestDescriber::secretsIn($request) as $secret) {
      $recording->addSecret($secret);
    }
    $recording->request = [
      'method' => $request->getMethod(),
      'uri' => RequestDescriber::uri($request),
      'kind' => 'page',
    ];
    $this->context->recording = $recording;
    $this->startCollectors($recording);
    // Whether the probe's request gets as far as Dynamic Page Cache's request
    // listener (priority 27). A 403 or 404 raised while routing never does,
    // and then core caches the error page's own sub-request, never the page.
    $recording->data['cache']['dpc']['request_reached'] = FALSE;
    $this->probeRequest = $request;
    $this->listen(KernelEvents::REQUEST, [$this, 'onProbeRequest'], 26);
    $this->listen(KernelEvents::RESPONSE, [$this, 'beforeDynamicPageCache'], 8);
    $this->listen(KernelEvents::RESPONSE, [$this, 'afterDynamicPageCache'], 6);
    $this->listen(KernelEvents::CONTROLLER, [$this, 'onController'], self::CONTROLLER_PRIORITY);
    $this->listen(KernelEvents::EXCEPTION, [$this, 'onException'], 1000);
    return $recording;
  }

  /**
   * Notes that the main request is about to reach Dynamic Page Cache.
   *
   * Just before its request listener rather than after it: a Dynamic Page
   * Cache hit ends the request event there.
   */
  public function onRequestReachingDynamicPageCache(RequestEvent $event): void {
    $recording = $this->context->recording;
    if ($recording !== NULL && $recording->mode === Recording::MODE_REQUEST && $event->isMainRequest() && isset($recording->data['cache'])) {
      $recording->data['cache']['dpc']['request_reached'] = TRUE;
    }
  }

  /**
   * Notes that the probe's own request got past Dynamic Page Cache's listener.
   *
   * The error page's sub-request is a different request object, so it does
   * not count.
   */
  public function onProbeRequest(RequestEvent $event): void {
    $recording = $this->context->recording;
    if ($recording !== NULL && $recording->mode === Recording::MODE_PROBE && $event->getRequest() === $this->probeRequest) {
      $recording->data['cache']['dpc']['request_reached'] = TRUE;
    }
  }

  /**
   * Records the probe's response and evaluates the cache policies on it.
   *
   * @internal
   *   For \Drupal\request_inspector\Cache\AnonymousProbe, which calls it
   *   while the probe's request is current and the account is anonymous.
   */
  public function probeResponse(Recording $recording, Request $request, Response $response): void {
    $recording->response = RequestDescriber::response($response);
    $recording->request['route'] = $request->attributes->get('_route');
    $this->cache->finalResponse($recording, $request, $response);
    $recording->data['cache']['probe'] = TRUE;
  }

  /**
   * Stops recording the probe and returns its profile.
   *
   * @return array<string, mixed>
   *   The probe's profile.
   *
   * @internal
   *   For \Drupal\request_inspector\Cache\AnonymousProbe.
   */
  public function finishProbe(Recording $recording): array {
    $recording->data['timing']['finished'] = round((microtime(TRUE) - $recording->startedAt) * 1000, 3);
    $this->stopCollectors($recording);
    $this->unlisten();
    $this->context->recording = NULL;
    $this->probeRequest = NULL;
    $recording->finished = TRUE;
    return $this->builder->build($recording, $this->exportAll($recording));
  }

  /**
   * Abandons the probe after a failure.
   *
   * @internal
   *   For \Drupal\request_inspector\Cache\AnonymousProbe.
   */
  public function abortProbe(Recording $recording): void {
    $this->probeRequest = NULL;
    $this->stopCollectors($recording);
    $this->unlisten();
    if ($this->context->recording === $recording) {
      $this->context->recording = NULL;
    }
  }

  /**
   * Returns the collectors, in start order.
   *
   * The cache collector goes before the event collector: swapping the render
   * observers in must happen before anything that might create the renderer.
   *
   * @return array<string, \Drupal\request_inspector\Collector\CollectorInterface>
   *   Collectors keyed by profile section.
   */
  private function collectors(): array {
    return [
      'cache' => $this->cache,
      'database' => $this->database,
      'errors' => $this->errors,
      'logs' => $this->logs,
      'http' => $this->http,
      'hooks' => $this->hooks,
      'events' => $this->events,
    ];
  }

  /**
   * Starts every collector; a collector that fails is noted and skipped.
   */
  private function startCollectors(Recording $recording): void {
    foreach ($this->collectors() as $name => $collector) {
      try {
        $collector->start($recording);
      }
      catch (\Throwable $e) {
        unset($recording->data[$name]);
        $recording->note('collector_failed', ['@collector' => $name, '@class' => get_class($e)]);
      }
    }
  }

  /**
   * Stops every collector.
   */
  private function stopCollectors(Recording $recording): void {
    foreach (array_reverse($this->collectors()) as $name => $collector) {
      try {
        $collector->stop($recording);
      }
      catch (\Throwable $e) {
        $recording->note('collector_failed', ['@collector' => $name, '@class' => get_class($e)]);
      }
    }
  }

  /**
   * Exports every collector's section.
   *
   * @return array<string, array<string, mixed>>
   *   Sections keyed by name.
   */
  private function exportAll(Recording $recording): array {
    $sections = [];
    foreach ($this->collectors() as $name => $collector) {
      if (!isset($recording->data[$name])) {
        continue;
      }
      try {
        $sections[$name] = $collector->export($recording);
      }
      catch (\Throwable $e) {
        $recording->note('collector_failed', ['@collector' => $name, '@class' => get_class($e)]);
      }
    }
    return $sections;
  }

  /**
   * Confirms the activation once the account is known.
   */
  public function onRequestAuthenticated(RequestEvent $event): void {
    $recording = $this->context->recording;
    if (!$event->isMainRequest() || $recording === NULL || $recording->confirmed) {
      return;
    }
    // A token issued to someone else, a session flag that outlived a change
    // of account, or a developer who lost the permission: stop, keep nothing.
    if ($this->currentUser->isAnonymous() || (int) $this->currentUser->id() !== $recording->uid || !$this->currentUser->hasPermission('use request inspector')) {
      $this->abort();
      return;
    }
    $recording->confirmed = TRUE;
    $this->eventDispatcher->dispatch(new InspectionStartedEvent($recording->token, $event->getRequest()));
  }

  /**
   * Records the route, and drops requests for the inspector's own pages.
   */
  public function onRequestRouted(RequestEvent $event): void {
    $recording = $this->context->recording;
    if (!$event->isMainRequest() || $recording === NULL) {
      return;
    }
    $route = $event->getRequest()->attributes->get('_route');
    if (is_string($route) && str_starts_with($route, 'request_inspector.')) {
      $this->abort();
      return;
    }
    $recording->request['route'] = is_string($route) ? $route : NULL;
    $object = $event->getRequest()->attributes->get('_route_object');
    $recording->request['route_path'] = $object instanceof Route ? $object->getPath() : NULL;
  }

  /**
   * Records which controller handles the main request.
   *
   * Core's EarlyRenderingControllerWrapperSubscriber replaces every controller
   * with a closure at priority 0, so this runs before it. A controller that is
   * still a closure is named by the route's _controller where it can be.
   */
  public function onController(ControllerEvent $event): void {
    $recording = $this->context->recording;
    if ($recording === NULL || !$event->isMainRequest() || isset($recording->request['controller'])) {
      return;
    }
    $controller = $event->getController();
    $routed = $event->getRequest()->attributes->get('_controller');
    $recording->request['controller'] = match (TRUE) {
      is_array($controller) => (is_object($controller[0]) ? get_class($controller[0]) : (string) $controller[0]) . '::' . $controller[1],
      $controller instanceof \Closure => is_string($routed) && $routed !== '' ? ltrim($routed, '\\') : 'Closure',
      is_object($controller) => get_class($controller) . '::__invoke',
      default => is_string($controller) ? $controller : get_debug_type($controller),
    };
  }

  /**
   * Records an exception the kernel is about to turn into an error page.
   */
  public function onException(ExceptionEvent $event): void {
    $recording = $this->context->recording;
    if ($recording !== NULL) {
      $this->errors->recordException($recording, $event->getThrowable(), $event->isMainRequest() ? 'main' : 'sub-request');
    }
  }

  /**
   * Snapshots the response before Dynamic Page Cache judges it.
   */
  public function beforeDynamicPageCache(ResponseEvent $event): void {
    if ($this->isRecorded($event)) {
      $this->cache->beforeDynamicPageCache($event->getRequest(), $event->getResponse());
    }
  }

  /**
   * Records Dynamic Page Cache's verdict.
   */
  public function afterDynamicPageCache(ResponseEvent $event): void {
    if ($this->isRecorded($event)) {
      $this->cache->afterDynamicPageCache($event->getResponse());
    }
  }

  /**
   * Returns whether a kernel event belongs to the request being recorded.
   *
   * For an inspected request that is the main request. The probe is itself a
   * sub-request, so for it, the first level of sub-request.
   */
  private function isRecorded(KernelEvent $event): bool {
    $recording = $this->context->recording;
    if ($recording === NULL) {
      return FALSE;
    }
    if ($recording->mode === Recording::MODE_PROBE) {
      return $event->getRequest()->attributes->get(AnonymousProbe::ATTRIBUTE) === TRUE;
    }
    return $event->isMainRequest();
  }

  /**
   * Records the response and adds the inspector's headers to it.
   *
   * Only headers: the response body, which the page's caches may store, is
   * never touched.
   */
  public function handleResponse(Request $request, Response $response): void {
    $recording = $this->context->recording;
    if ($recording === NULL || $recording->mode !== Recording::MODE_REQUEST) {
      return;
    }
    if (!$recording->confirmed) {
      // The request never reached authentication (a middleware answered it
      // first), so the activation could not be confirmed.
      $this->abort();
      return;
    }
    $recording->response = RequestDescriber::response($response);
    $recording->data['timing']['handled'] = $recording->sinceRequestStart();
    $recording->data['timing']['memory_peak_handled'] = memory_get_peak_usage();
    $this->cache->finalResponse($recording, $request, $response);

    // Never add headers to a response a cache might store and serve to
    // someone else: one Page Cache might store (an inspected request is
    // always authenticated, so only if an authentication method lets
    // authenticated responses in, which the explainer reports), or one the
    // controller made publicly cacheable, which a CDN or proxy may keep.
    $cacheControl = $response->headers;
    if ($this->policies->pageCacheMayStore($request) || $cacheControl->hasCacheControlDirective('public') || $cacheControl->hasCacheControlDirective('s-maxage')) {
      $recording->note('headers_withheld');
      return;
    }
    $response->headers->set(self::TOKEN_HEADER, $recording->token);
    $response->headers->set(self::URL_HEADER, Url::fromRoute('request_inspector.profile', ['token' => $recording->token])->toString());
    if ($recording->limit('server_timing')) {
      $timing = ServerTiming::forRecording($recording);
      if ($timing !== '') {
        $response->headers->set('Server-Timing', $timing, FALSE);
      }
    }
  }

  /**
   * Records an exception that escaped the kernel.
   */
  public function recordUncaught(\Throwable $exception): void {
    $recording = $this->context->recording;
    if ($recording !== NULL) {
      $this->errors->recordException($recording, $exception, 'uncaught');
    }
  }

  /**
   * Ends the capture and stores it, as kernel.terminate starts.
   */
  public function onTerminate(TerminateEvent $event): void {
    $this->finish();
  }

  /**
   * Returns the log message and context for a capture that was not stored.
   *
   * Never the exception's message: for a database error, core builds it from
   * the query and print_r() of its arguments, which here is the whole
   * capture, and the site log is readable by far more people than captures.
   *
   * @param \Throwable $e
   *   What went wrong.
   * @param string $token
   *   The capture's token.
   * @param array<string, mixed>|null $profile
   *   The capture, if it was built.
   *
   * @return array{0: string, 1: array<string, string|int>}
   *   The message and its context.
   */
  public static function storeFailure(\Throwable $e, string $token, ?array $profile): array {
    return [
      'Captured request @token (@size bytes) could not be stored: @class.',
      [
        '@token' => $token,
        '@size' => $profile === NULL ? 0 : strlen(serialize($profile)),
        '@class' => get_class($e),
      ],
    ];
  }

  /**
   * Stores what was recorded if PHP stopped before kernel.terminate.
   */
  public function onShutdown(): void {
    $recording = $this->context->recording;
    if ($recording === NULL || $recording->finished || $recording->mode !== Recording::MODE_REQUEST || !$recording->confirmed) {
      return;
    }
    $error = error_get_last();
    if (is_array($error) && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], TRUE)) {
      $this->errors->recordFatal($recording, $error);
    }
    $recording->note('incomplete');
    $this->finish();
  }

  /**
   * Builds and stores the profile, then detaches everything.
   */
  private function finish(): void {
    $recording = $this->context->recording;
    if ($recording === NULL || $recording->finished || $recording->mode !== Recording::MODE_REQUEST) {
      return;
    }
    $recording->finished = TRUE;
    $recording->data['timing']['finished'] = $recording->sinceRequestStart();
    $recording->data['timing']['memory_peak'] = memory_get_peak_usage();
    // Detach first, so storing the profile is not itself recorded.
    $this->stopCollectors($recording);
    $this->unlisten();
    $profile = NULL;
    try {
      if ($recording->confirmed) {
        $profile = $this->builder->build($recording, $this->exportAll($recording));
        $this->storage->save($profile, $recording->limits);
      }
    }
    catch (\Throwable $e) {
      $this->logger->error(...self::storeFailure($e, $recording->token, $profile));
    }
    finally {
      $this->context->recording = NULL;
    }
  }

  /**
   * Abandons the inspection, keeping nothing.
   */
  private function abort(): void {
    $recording = $this->context->recording;
    if ($recording === NULL) {
      return;
    }
    $this->stopCollectors($recording);
    $this->unlisten();
    $this->context->recording = NULL;
  }

  /**
   * Adds a listener for the inspection in progress.
   */
  private function listen(string $eventName, callable $listener, int $priority): void {
    $this->eventDispatcher->addListener($eventName, $listener, $priority);
    $this->listeners[] = [$eventName, $listener];
  }

  /**
   * Removes every listener added for the inspection.
   */
  private function unlisten(): void {
    foreach ($this->listeners as [$eventName, $listener]) {
      $this->eventDispatcher->removeListener($eventName, $listener);
    }
    $this->listeners = [];
  }

  /**
   * Returns a new random token for a profile.
   *
   * 18 random bytes in URL-safe base64. Never one that starts with "-": a
   * command line reads that as an option, so Drush could not be given it. A
   * draw that does is thrown away and another made, which leaves the first
   * character one of 63 and the token as unguessable as before.
   */
  private static function newToken(): string {
    do {
      $token = Crypt::randomBytesBase64(18);
    } while (str_starts_with($token, '-'));
    return $token;
  }

}
