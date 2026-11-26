<?php

declare(strict_types=1);

namespace Drupal\request_inspector\Cache;

use Drupal\Core\PageCache\RequestPolicy\CommandLineOrUnsafeMethod;
use Drupal\Core\PageCache\RequestPolicy\NoSessionOpen;
use Drupal\Core\PageCache\RequestPolicyInterface;
use Drupal\Core\PageCache\ResponsePolicyInterface;
use Drupal\Core\Session\SessionConfigurationInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Evaluates the Page Cache and Dynamic Page Cache policies rule by rule.
 *
 * The caches only ask their policy chains for a single yes or no. To say which
 * rule said no, this asks the chain itself, for the authoritative answer, and
 * then each rule on its own. The rules come from the same service tags the
 * chains are built from, so they are the same instances. The two rules core
 * adds inside the default request policies' constructors carry no tag, so
 * they are evaluated from fresh instances; they hold no state.
 *
 * Every rule is a pure check of the request and response, but a contributed
 * one could still throw; any exception is reported, never passed on.
 */
final class PolicyInspector {

  /**
   * Constructs a PolicyInspector.
   *
   * @param \Drupal\Core\PageCache\RequestPolicyInterface $pageCacheRequestPolicy
   *   The page cache request policy chain.
   * @param \Drupal\Core\PageCache\ResponsePolicyInterface $pageCacheResponsePolicy
   *   The page cache response policy chain.
   * @param \Drupal\Core\PageCache\RequestPolicyInterface|null $dynamicPageCacheRequestPolicy
   *   The Dynamic Page Cache request policy chain, if that module is on.
   * @param \Drupal\Core\PageCache\ResponsePolicyInterface|null $dynamicPageCacheResponsePolicy
   *   The Dynamic Page Cache response policy chain, if that module is on.
   * @param iterable<\Drupal\Core\PageCache\RequestPolicyInterface> $pageCacheRequestRules
   *   The tagged page cache request rules.
   * @param iterable<\Drupal\Core\PageCache\ResponsePolicyInterface> $pageCacheResponseRules
   *   The tagged page cache response rules.
   * @param iterable<\Drupal\Core\PageCache\RequestPolicyInterface> $dynamicPageCacheRequestRules
   *   The tagged Dynamic Page Cache request rules.
   * @param iterable<\Drupal\Core\PageCache\ResponsePolicyInterface> $dynamicPageCacheResponseRules
   *   The tagged Dynamic Page Cache response rules.
   * @param \Drupal\Core\Session\SessionConfigurationInterface $sessionConfiguration
   *   The session configuration, for core's built-in session rule.
   */
  public function __construct(
    private readonly RequestPolicyInterface $pageCacheRequestPolicy,
    private readonly ResponsePolicyInterface $pageCacheResponsePolicy,
    private readonly ?RequestPolicyInterface $dynamicPageCacheRequestPolicy,
    private readonly ?ResponsePolicyInterface $dynamicPageCacheResponsePolicy,
    private readonly iterable $pageCacheRequestRules,
    private readonly iterable $pageCacheResponseRules,
    private readonly iterable $dynamicPageCacheRequestRules,
    private readonly iterable $dynamicPageCacheResponseRules,
    private readonly SessionConfigurationInterface $sessionConfiguration,
  ) {}

  /**
   * Evaluates the page cache request policy.
   *
   * @return array{result: string|null, rules: list<array{class: string, result: string|null, error?: string}>}
   *   The chain's answer ("allow", "deny" or NULL for no opinion) and each
   *   rule's.
   */
  public function pageCacheRequest(Request $request): array {
    $builtIn = [new CommandLineOrUnsafeMethod(), new NoSessionOpen($this->sessionConfiguration)];
    return $this->request($this->pageCacheRequestPolicy, [...$builtIn, ...$this->pageCacheRequestRules], $request);
  }

  /**
   * Evaluates the page cache response policy.
   *
   * @return array{result: string|null, rules: list<array{class: string, result: string|null, error?: string}>}
   *   The chain's answer and each rule's.
   */
  public function pageCacheResponse(Response $response, Request $request): array {
    return $this->response($this->pageCacheResponsePolicy, $this->pageCacheResponseRules, $response, $request);
  }

  /**
   * Evaluates the Dynamic Page Cache request policy.
   *
   * @return array{result: string|null, rules: list<array{class: string, result: string|null, error?: string}>}|null
   *   The chain's answer and each rule's, or NULL if the module is off.
   */
  public function dynamicPageCacheRequest(Request $request): ?array {
    if ($this->dynamicPageCacheRequestPolicy === NULL) {
      return NULL;
    }
    return $this->request($this->dynamicPageCacheRequestPolicy, [
      new CommandLineOrUnsafeMethod(),
      ...$this->dynamicPageCacheRequestRules,
    ], $request);
  }

  /**
   * Evaluates the Dynamic Page Cache response policy.
   *
   * @return array{result: string|null, rules: list<array{class: string, result: string|null, error?: string}>}|null
   *   The chain's answer and each rule's, or NULL if the module is off.
   */
  public function dynamicPageCacheResponse(Response $response, Request $request): ?array {
    if ($this->dynamicPageCacheResponsePolicy === NULL) {
      return NULL;
    }
    return $this->response($this->dynamicPageCacheResponsePolicy, $this->dynamicPageCacheResponseRules, $response, $request);
  }

  /**
   * Returns whether a request could have its response stored by Page Cache.
   *
   * The inspector never adds its own headers to a response that might be
   * stored and served to someone else.
   */
  public function pageCacheMayStore(Request $request): bool {
    return $this->pageCacheRequestPolicy->check($request) === RequestPolicyInterface::ALLOW;
  }

  /**
   * Evaluates a request policy chain and its rules.
   *
   * @param \Drupal\Core\PageCache\RequestPolicyInterface $chain
   *   The chain.
   * @param iterable<\Drupal\Core\PageCache\RequestPolicyInterface> $rules
   *   Its rules.
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request.
   *
   * @return array{result: string|null, rules: list<array{class: string, result: string|null, error?: string}>}
   *   The answers.
   */
  private function request(RequestPolicyInterface $chain, iterable $rules, Request $request): array {
    $evaluated = [];
    foreach ($rules as $rule) {
      try {
        $evaluated[] = ['class' => get_class($rule), 'result' => self::name($rule->check($request))];
      }
      catch (\Throwable $e) {
        $evaluated[] = ['class' => get_class($rule), 'result' => NULL, 'error' => get_class($e)];
      }
    }
    try {
      $result = self::name($chain->check($request));
    }
    catch (\Throwable) {
      $result = NULL;
    }
    return ['result' => $result, 'rules' => $evaluated];
  }

  /**
   * Evaluates a response policy chain and its rules.
   *
   * @param \Drupal\Core\PageCache\ResponsePolicyInterface $chain
   *   The chain.
   * @param iterable<\Drupal\Core\PageCache\ResponsePolicyInterface> $rules
   *   Its rules.
   * @param \Symfony\Component\HttpFoundation\Response $response
   *   The response.
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request.
   *
   * @return array{result: string|null, rules: list<array{class: string, result: string|null, error?: string}>}
   *   The answers.
   */
  private function response(ResponsePolicyInterface $chain, iterable $rules, Response $response, Request $request): array {
    $evaluated = [];
    foreach ($rules as $rule) {
      try {
        $evaluated[] = ['class' => get_class($rule), 'result' => self::name($rule->check($response, $request))];
      }
      catch (\Throwable $e) {
        $evaluated[] = ['class' => get_class($rule), 'result' => NULL, 'error' => get_class($e)];
      }
    }
    try {
      $result = self::name($chain->check($response, $request));
    }
    catch (\Throwable) {
      $result = NULL;
    }
    return ['result' => $result, 'rules' => $evaluated];
  }

  /**
   * Turns a policy constant into "allow", "deny" or NULL.
   */
  private static function name(?string $result): ?string {
    if ($result === RequestPolicyInterface::ALLOW) {
      return 'allow';
    }
    // Request and response policies share the same "deny" value.
    return $result === ResponsePolicyInterface::DENY ? 'deny' : NULL;
  }

}
