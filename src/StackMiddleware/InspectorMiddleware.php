<?php

declare(strict_types=1);

namespace Drupal\request_inspector\StackMiddleware;

use Drupal\request_inspector\Activation\ActivationManager;
use Drupal\request_inspector\Collector\CacheCollector;
use Drupal\request_inspector\Profiler;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Starts an inspection when, and only when, a developer has asked for one.
 *
 * This is the only code the module runs on requests nobody is inspecting, so
 * it is kept to a cheap check: one header lookup and one look into session
 * data that is already in memory. It sits inside the session middleware
 * (priority 50), so the session has been read, and inside the page cache
 * (priority 200), so anonymous page cache hits never reach it at all.
 *
 * The services that do the real work are injected as closures, so they are
 * not even constructed until an inspection starts.
 */
final class InspectorMiddleware implements HttpKernelInterface {

  /**
   * The session key that holds a browser activation.
   *
   * Defined here, not in ActivationManager, which refers to it: reading a
   * class constant loads the class, and the check below must not load any
   * class on requests nobody inspects.
   */
  public const string SESSION_KEY = 'request_inspector';

  /**
   * The request header an API client sends its token in.
   */
  public const string HEADER = 'X-Request-Inspector';

  /**
   * The same header, as the web server passes it to PHP.
   */
  private const string SERVER_HEADER = 'HTTP_X_REQUEST_INSPECTOR';

  /**
   * The inspector's own pages, which are never inspected.
   *
   * Polling the list of captured requests must not capture itself. A
   * language prefix ("/fr") may come first, and the prefix must end there:
   * "/admin/reports/request-inspectors" is someone else's page.
   */
  private const string OWN_PATH = '#^(?:/[^/]+)?/admin/reports/request-inspector(?:/|$)#';

  /**
   * The anonymous check's own route.
   */
  private const string CHECK_PATH = '#^(?:/[^/]+)?/admin/reports/request-inspector/[A-Za-z0-9_-]{16,64}/check$#';

  public function __construct(
    private readonly HttpKernelInterface $httpKernel,
    #[AutowireServiceClosure(ActivationManager::class)]
    private readonly \Closure $activationManager,
    #[AutowireServiceClosure(Profiler::class)]
    private readonly \Closure $profiler,
    #[AutowireServiceClosure(CacheCollector::class)]
    private readonly \Closure $cacheCollector,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = TRUE): Response {
    if ($type !== self::MAIN_REQUEST) {
      return $this->httpKernel->handle($request, $type, $catch);
    }
    if (!$this->isRequested($request)) {
      if ($this->isAnonymousCheck($request)) {
        /** @var \Drupal\request_inspector\Collector\CacheCollector $collector */
        $collector = ($this->cacheCollector)();
        $collector->prepareObservers();
      }
      return $this->httpKernel->handle($request, $type, $catch);
    }

    $activation = ($this->activationManager)()->fromRequest($request);
    if ($activation === NULL) {
      return $this->httpKernel->handle($request, $type, $catch);
    }

    /** @var \Drupal\request_inspector\Profiler $profiler */
    $profiler = ($this->profiler)();
    $profiler->start($request, $activation);
    try {
      $response = $this->httpKernel->handle($request, $type, $catch);
    }
    catch (\Throwable $e) {
      $profiler->recordUncaught($e);
      throw $e;
    }
    $profiler->handleResponse($request, $response);
    return $response;
  }

  /**
   * Makes the cheap check: does this request carry an activation at all?
   *
   * Measured inside real requests, most of what this costs is the first call
   * in the request to the methods it uses, so it uses ones earlier
   * middlewares have already called: the header is looked up among the web
   * server's variables, and the session is looked into only once it has
   * really been started. An anonymous visitor's session is started lazily,
   * and cannot hold an activation (the anonymous account is refused one).
   * For a logged-in user it is read with get(), as core's cookie
   * authentication reads it moments later, so that call finds the path
   * already warm: most of the cost is moved, not added.
   */
  private function isRequested(Request $request): bool {
    if ($request->server->has(self::SERVER_HEADER)) {
      return !$this->isOwnPage($request);
    }
    if (!$request->hasSession()) {
      return FALSE;
    }
    $session = $request->getSession();
    return $session->isStarted()
      && $session->get(self::SESSION_KEY) !== NULL
      && !$this->isOwnPage($request);
  }

  /**
   * Returns whether the request is for one of the inspector's own pages.
   */
  private function isOwnPage(Request $request): bool {
    return (bool) preg_match(self::OWN_PATH, $request->getPathInfo());
  }

  /**
   * Returns whether the request is for the anonymous check's own route.
   *
   * Every request that is not inspected asks this, so it looks at the raw
   * request URI first, which is already in memory.
   */
  private function isAnonymousCheck(Request $request): bool {
    return str_contains((string) $request->server->get('REQUEST_URI', ''), '/check')
      && preg_match(self::CHECK_PATH, $request->getPathInfo());
  }

}
