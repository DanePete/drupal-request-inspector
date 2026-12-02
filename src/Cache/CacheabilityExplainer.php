<?php

declare(strict_types=1);

namespace Drupal\request_inspector\Cache;

/**
 * Works out, from what was collected, why each cache layer did what it did.
 *
 * Pure logic over plain arrays, so every rule here is unit tested. It
 * produces verdicts (one per layer: Dynamic Page Cache, Page Cache, and the
 * Cache-Control header browsers and CDNs obey) and findings, each a code with
 * arguments and, where relevant, the elements responsible. The words come
 * later, when the profile is displayed, so they are translated into the
 * viewer's language.
 *
 * Where Drupal's caches report their decision (the X-Drupal-Dynamic-Cache
 * header), that decision is taken as the truth and only explained here; it is
 * never second-guessed.
 */
final class CacheabilityExplainer {

  /**
   * Query parameters Drupal itself adds, which never need a cache context.
   */
  private const array SYSTEM_QUERY_ARGS = [
    '_wrapper_format',
    '_format',
    'ajax_form',
    '_drupal_ajax',
    '_triggering_element_name',
    '_triggering_element_value',
    'destination',
    'check_logged_in',
  ];

  /**
   * Policy rules with a specific explanation, by class.
   */
  private const array RULE_CODES = [
    'Drupal\Core\PageCache\ResponsePolicy\KillSwitch' => 'cache.kill_switch',
    'Drupal\request_inspector\PageCache\InspectableKillSwitch' => 'cache.kill_switch',
    'Drupal\Core\PageCache\ResponsePolicy\DenyNoCacheRoutes' => 'cache.no_cache_route',
    'Drupal\Core\PageCache\ResponsePolicy\NoServerError' => 'cache.server_error',
    'Drupal\dynamic_page_cache\PageCache\ResponsePolicy\DenyAdminRoutes' => 'dpc.admin_route',
    'Drupal\image\PageCache\DenyPrivateImageStyleDownload' => 'cache.private_image',
    'Drupal\node\PageCache\DenyNodePreview' => 'cache.node_preview',
    'Drupal\Core\PageCache\RequestPolicy\CommandLineOrUnsafeMethod' => 'cache.unsafe_method',
    'Drupal\Core\PageCache\RequestPolicy\NoSessionOpen' => 'page_cache.session_cookie',
    'Drupal\basic_auth\PageCache\DisallowBasicAuthRequests' => 'page_cache.basic_auth',
    'Drupal\request_inspector\Cache\ProbeBypassPolicy' => 'probe.bypass',
  ];

  /**
   * Explains a cache section collected by the cache collector.
   *
   * @param array<string, mixed> $cache
   *   The cache section, with node flags computed.
   *
   * @return array{verdicts: array<string, array<string, mixed>>, findings: list<array<string, mixed>>}
   *   Verdicts keyed by layer, and findings in order of importance.
   */
  public static function explain(array $cache): array {
    $findings = [];
    $verdicts = [
      'dpc' => self::dynamicPageCache($cache, $findings),
      'page_cache' => self::pageCache($cache, $findings),
      'http' => self::http($cache, $findings),
    ];
    self::placeholders($cache, $findings);
    self::queryArguments($cache, $verdicts, $findings);
    self::observation($cache, $verdicts, $findings);
    $order = ['problem' => 0, 'warning' => 1, 'info' => 2, 'ok' => 3];
    usort($findings, static fn (array $a, array $b) => $order[$a['severity']] <=> $order[$b['severity']]);
    return ['verdicts' => $verdicts, 'findings' => $findings];
  }

  /**
   * Explains Dynamic Page Cache, which serves everyone, logged in or not.
   *
   * @param array<string, mixed> $cache
   *   The cache section.
   * @param list<array<string, mixed>> $findings
   *   Findings, added to.
   *
   * @return array<string, mixed>
   *   The verdict.
   */
  private static function dynamicPageCache(array $cache, array &$findings): array {
    $dpc = $cache['dpc'] ?? [];
    $request = $cache['request'] ?? [];
    if (empty($dpc['enabled'])) {
      $findings[] = self::finding('dpc.off', 'info', 'dpc');
      return self::verdict('off', 'dpc.off');
    }
    if (isset($request['cacheable_method']) && !$request['cacheable_method']) {
      return self::verdict('not_applicable', 'cache.unsafe_method', ['@method' => (string) ($request['method'] ?? '')]);
    }
    $header = isset($dpc['header']) ? (string) $dpc['header'] : NULL;
    if (!empty($cache['probe'])) {
      // A 403 or 404 raised while routing never reaches Dynamic Page Cache's
      // request listener; core then caches the error page's own sub-request,
      // not this URL, as it does for a request inspected normally.
      if (array_key_exists('request_reached', $dpc) && !$dpc['request_reached']) {
        $status = (string) ($cache['page_cache']['status'] ?? '');
        $findings[] = self::finding('dpc.error_page', 'info', 'dpc', ['@status' => $status]);
        return self::verdict('not_stored', 'dpc.error_page', ['@status' => $status]);
      }
      // The probe makes Dynamic Page Cache render the page afresh, so its
      // header only says "request policy"; work out what it would decide.
      return self::dynamicPageCacheWouldDo($cache, $findings);
    }
    if ($header === NULL) {
      $findings[] = self::finding('dpc.no_header', 'info', 'dpc');
      return self::verdict('unknown', 'dpc.no_header');
    }
    // Drupal 11.4 and later say in the header itself that the request was
    // answered before Dynamic Page Cache saw it, and what the error page's
    // sub-request got.
    if (preg_match('/^UNCACHEABLE \((\d{3})(?:, sub-request: (.+))?\)$/', $header, $matches)) {
      $findings[] = self::finding('dpc.subrequest', 'info', 'dpc', [
        '@status' => $matches[1],
        '@sub' => $matches[2] ?? '',
      ]);
      return self::verdict('not_stored', 'dpc.subrequest', ['@status' => $matches[1]]);
    }
    // Drupal 11.3 judges the response before it checks that its request
    // listener saw the request, so a 403 or 404 raised while routing carries
    // the error page's own verdict ("MISS", "HIT"), or "UNCACHEABLE (poor
    // cacheability)" when the exception made the page uncacheable. Neither
    // is about this URL, which Dynamic Page Cache never stores. The explanation
    // is the one 11.4 gives, from the same two facts core 11.4 uses: whether
    // the request reached its listener, and the header the response carried
    // when it reached the response listener.
    if (($dpc['request_reached'] ?? TRUE) === FALSE) {
      $status = (string) ($cache['page_cache']['status'] ?? '');
      $findings[] = self::finding('dpc.subrequest', 'info', 'dpc', [
        '@status' => $status,
        '@sub' => (string) ($dpc['header_before'] ?? ''),
      ]);
      $findings[] = self::finding('dpc.legacy_header', 'info', 'dpc', ['@header' => $header]);
      return self::verdict('not_stored', 'dpc.subrequest', ['@status' => $status]);
    }
    if ($header === 'HIT') {
      $findings[] = self::finding('dpc.hit', 'ok', 'dpc');
      return self::verdict('hit', 'dpc.hit');
    }
    if ($header === 'MISS') {
      $contexts = $dpc['decision']['contexts'] ?? [];
      $findings[] = self::finding('dpc.stored', 'ok', 'dpc', ['@contexts' => implode(', ', $contexts)]);
      return self::verdict('stored', 'dpc.stored');
    }
    if ($header === 'UNCACHEABLE (poor cacheability)') {
      self::poorCacheability($cache, $findings);
      return self::verdict('not_stored', 'dpc.poor_cacheability');
    }
    if ($header === 'UNCACHEABLE (request policy)') {
      self::ruleFindings($cache, $dpc['request_policy']['rules'] ?? [], 'dpc', $findings);
      return self::verdict('not_stored', 'dpc.request_policy');
    }
    if ($header === 'UNCACHEABLE (response policy)') {
      self::ruleFindings($cache, $dpc['response_policy']['rules'] ?? [], 'dpc', $findings);
      return self::verdict('not_stored', 'dpc.response_policy');
    }
    if ($header === 'UNCACHEABLE (no cacheability)') {
      $findings[] = self::finding('dpc.plain_response', 'info', 'dpc');
      return self::verdict('not_stored', 'dpc.plain_response');
    }
    $findings[] = self::finding('dpc.other', 'info', 'dpc', ['@header' => $header]);
    return self::verdict('unknown', 'dpc.other', ['@header' => $header]);
  }

  /**
   * Works out what Dynamic Page Cache would do, for the anonymous probe.
   *
   * @param array<string, mixed> $cache
   *   The cache section.
   * @param list<array<string, mixed>> $findings
   *   Findings, added to.
   *
   * @return array<string, mixed>
   *   The verdict.
   */
  private static function dynamicPageCacheWouldDo(array $cache, array &$findings): array {
    $dpc = $cache['dpc'] ?? [];
    if (empty($dpc['cacheable_response'])) {
      $findings[] = self::finding('dpc.plain_response', 'info', 'dpc');
      return self::verdict('not_stored', 'dpc.plain_response');
    }
    $decision = $dpc['decision'] ?? [];
    if (!empty($decision['max_age_zero']) || !empty($decision['high_contexts']) || !empty($decision['high_tags'])) {
      self::poorCacheability($cache, $findings);
      return self::verdict('not_stored', 'dpc.poor_cacheability');
    }
    $rules = array_filter($dpc['response_policy']['rules'] ?? [], static fn (array $rule) => $rule['result'] === 'deny');
    if ($rules) {
      self::ruleFindings($cache, $rules, 'dpc', $findings);
      return self::verdict('not_stored', 'dpc.response_policy');
    }
    $findings[] = self::finding('dpc.stored', 'ok', 'dpc', ['@contexts' => implode(', ', $decision['contexts'] ?? [])]);
    return self::verdict('stored', 'dpc.stored');
  }

  /**
   * Explains "poor cacheability": max-age, contexts or tags.
   *
   * @param array<string, mixed> $cache
   *   The cache section.
   * @param list<array<string, mixed>> $findings
   *   Findings, added to.
   */
  private static function poorCacheability(array $cache, array &$findings): void {
    $decision = $cache['dpc']['decision'] ?? [];
    if (!empty($decision['max_age_zero'])) {
      $items = self::culprits($cache, static fn (array $metadata) => !empty($metadata['max_age_zero']), TRUE);
      $findings[] = self::finding('dpc.max_age', 'problem', 'dpc', ['@max_age' => (int) ($decision['max-age'] ?? 0)], $items);
    }
    foreach ($decision['high_contexts'] ?? [] as $context) {
      $items = self::culprits($cache, static fn (array $metadata) => in_array($context, $metadata['high_contexts'] ?? [], TRUE), TRUE);
      $findings[] = self::finding('dpc.context', 'problem', 'dpc', ['@context' => (string) $context], $items);
    }
    foreach ($decision['high_tags'] ?? [] as $tag) {
      $findings[] = self::finding('dpc.tag', 'problem', 'dpc', ['@tag' => (string) $tag]);
    }
  }

  /**
   * Explains Page Cache, which serves anonymous visitors only.
   *
   * @param array<string, mixed> $cache
   *   The cache section.
   * @param list<array<string, mixed>> $findings
   *   Findings, added to.
   *
   * @return array<string, mixed>
   *   The verdict.
   */
  private static function pageCache(array $cache, array &$findings): array {
    $pc = $cache['page_cache'] ?? [];
    $request = $cache['request'] ?? [];
    if (empty($pc['enabled'])) {
      $findings[] = self::finding('page_cache.off', 'info', 'page_cache');
      return self::verdict('off', 'page_cache.off');
    }
    if (empty($request['anonymous'])) {
      $findings[] = self::finding('page_cache.authenticated', 'info', 'page_cache');
      return self::verdict('not_applicable', 'page_cache.authenticated');
    }
    if (isset($request['cacheable_method']) && !$request['cacheable_method']) {
      return self::verdict('not_applicable', 'cache.unsafe_method', ['@method' => (string) ($request['method'] ?? '')]);
    }
    if (!empty($cache['session']['started'])) {
      $findings[] = self::finding('page_cache.session_started', 'problem', 'page_cache', ['@keys' => implode(', ', $cache['session']['keys'] ?? [])]);
    }
    if (($pc['request_policy']['result'] ?? NULL) !== 'allow') {
      self::ruleFindings($cache, array_filter($pc['request_policy']['rules'] ?? [], static fn (array $rule) => $rule['result'] === 'deny'), 'page_cache', $findings);
      return self::verdict('not_stored', 'page_cache.request_policy');
    }
    if (empty($pc['cacheable_response'])) {
      $findings[] = self::finding('page_cache.plain_response', 'info', 'page_cache');
      return self::verdict('not_stored', 'page_cache.plain_response');
    }
    if (!empty($pc['binary_or_streamed'])) {
      $findings[] = self::finding('page_cache.streamed', 'info', 'page_cache');
      return self::verdict('not_stored', 'page_cache.streamed');
    }
    if (($pc['response_policy']['result'] ?? NULL) === 'deny') {
      self::ruleFindings($cache, array_filter($pc['response_policy']['rules'] ?? [], static fn (array $rule) => $rule['result'] === 'deny'), 'page_cache', $findings);
      return self::verdict('not_stored', 'page_cache.response_policy');
    }
    $status = (int) ($pc['status'] ?? 200);
    $requestTime = (int) ($pc['request_time'] ?? 0);
    self::currentlyCached($cache, $findings);
    if ($status >= 400 && $status < 500) {
      $ttl = (int) ($cache['settings']['ttl_4xx'] ?? 3600);
      if ($ttl <= 0) {
        $findings[] = self::finding('page_cache.client_error_off', 'info', 'page_cache', ['@status' => $status]);
        return self::verdict('not_stored', 'page_cache.client_error_off', ['@status' => $status]);
      }
      $findings[] = self::finding('page_cache.client_error', 'info', 'page_cache', [
        '@status' => $status,
        '@ttl' => $ttl,
      ]);
      return self::verdict('stored', 'page_cache.client_error', ['@status' => $status, '@ttl' => $ttl]);
    }
    $expires = isset($pc['expires']) ? (int) $pc['expires'] : NULL;
    self::maxAgeIgnored($cache, $findings);
    $tags = (int) ($cache['final']['tag_count'] ?? 0);
    if ($expires !== NULL && $expires > $requestTime) {
      $findings[] = self::finding('page_cache.expires', 'ok', 'page_cache', [
        '@seconds' => $expires - $requestTime,
        '@tags' => $tags,
      ]);
      return self::verdict('stored', 'page_cache.expires', ['@seconds' => $expires - $requestTime]);
    }
    $findings[] = self::finding('page_cache.stored', 'ok', 'page_cache', ['@tags' => $tags]);
    return self::verdict('stored', 'page_cache.stored', ['@tags' => $tags]);
  }

  /**
   * Warns when a page that says "do not cache" will be cached anyway.
   *
   * Page Cache keeps pages until their cache tags are invalidated and ignores
   * max-age, as core documents in PageCache::storeResponse().
   *
   * @param array<string, mixed> $cache
   *   The cache section.
   * @param list<array<string, mixed>> $findings
   *   Findings, added to.
   */
  private static function maxAgeIgnored(array $cache, array &$findings): void {
    $limit = isset($cache['final']['max-age']) ? (int) $cache['final']['max-age'] : -1;
    if ($limit === -1) {
      return;
    }
    $items = self::culprits($cache, static fn (array $metadata): bool => isset($metadata['max-age']) && $metadata['max-age'] !== -1 && $metadata['max-age'] <= $limit, FALSE);
    $severity = $limit === 0 ? 'warning' : 'info';
    $findings[] = self::finding('page_cache.ignores_max_age', $severity, 'page_cache', ['@max_age' => $limit], $items);
  }

  /**
   * Reports whether the anonymous probe found the page in Page Cache already.
   *
   * @param array<string, mixed> $cache
   *   The cache section.
   * @param list<array<string, mixed>> $findings
   *   Findings, added to.
   */
  private static function currentlyCached(array $cache, array &$findings): void {
    if (!isset($cache['page_cache']['currently_cached'])) {
      return;
    }
    $findings[] = self::finding($cache['page_cache']['currently_cached'] ? 'page_cache.currently_cached' : 'page_cache.not_currently_cached', 'info', 'page_cache');
  }

  /**
   * Explains the Cache-Control header, which browsers and CDNs obey.
   *
   * @param array<string, mixed> $cache
   *   The cache section.
   * @param list<array<string, mixed>> $findings
   *   Findings, added to.
   *
   * @return array<string, mixed>
   *   The verdict.
   */
  private static function http(array $cache, array &$findings): array {
    $request = $cache['request'] ?? [];
    $settings = $cache['settings'] ?? [];
    $control = (string) ($cache['headers']['cache-control'] ?? '');
    if (empty($request['anonymous'])) {
      return self::verdict('not_applicable', 'http.authenticated', ['@header' => $control]);
    }
    if (!empty($cache['probe'])) {
      // Core sets Cache-Control only on main requests, so for the probe the
      // header is worked out the way FinishResponseSubscriber would set it.
      $pc = $cache['page_cache'] ?? [];
      $cacheable = ($pc['request_policy']['result'] ?? NULL) === 'allow' && ($pc['response_policy']['result'] ?? NULL) !== 'deny' && !empty($pc['cacheable_response']);
      $maxAge = (int) ($settings['browser_max_age'] ?? 0);
      if ($cacheable && $maxAge > 0) {
        $findings[] = self::finding('http.public', 'ok', 'http', ['@max_age' => $maxAge]);
        return self::verdict('stored', 'http.public', ['@max_age' => $maxAge]);
      }
      if ($cacheable) {
        $findings[] = self::finding('http.max_age_setting_zero', 'warning', 'http');
        return self::verdict('not_stored', 'http.max_age_setting_zero');
      }
      return self::verdict('not_stored', 'http.not_cacheable');
    }
    if (preg_match('/(?:^|,)\s*(?:public|s-maxage=\d+)/i', $control) && preg_match('/max-age=(\d+)/i', $control, $matches) && (int) $matches[1] > 0) {
      $findings[] = self::finding('http.public', 'ok', 'http', ['@max_age' => (int) $matches[1]]);
      return self::verdict('stored', 'http.public', ['@max_age' => (int) $matches[1]]);
    }
    if ((int) ($settings['browser_max_age'] ?? 0) === 0) {
      $findings[] = self::finding('http.max_age_setting_zero', 'warning', 'http');
      return self::verdict('not_stored', 'http.max_age_setting_zero');
    }
    return self::verdict('not_stored', 'http.not_cacheable', ['@header' => $control]);
  }

  /**
   * Lists the elements that became placeholders, and why.
   *
   * @param array<string, mixed> $cache
   *   The cache section.
   * @param list<array<string, mixed>> $findings
   *   Findings, added to.
   */
  private static function placeholders(array $cache, array &$findings): void {
    $placeholders = $cache['placeholders'] ?? [];
    if (!$placeholders) {
      return;
    }
    $items = [];
    foreach ($placeholders as $placeholder) {
      $own = $placeholder['own'] ?? [];
      $reason = 'requested';
      if (!empty($placeholder['automatic'])) {
        $reason = !empty($own['max_age_zero']) ? 'max_age' : (!empty($own['high_contexts']) ? 'context' : 'tag');
      }
      $items[] = [
        'subject' => $placeholder['subject'] ?? ['kind' => 'callback', 'callback' => $placeholder['callback'] ?? ''],
        'reason' => $reason,
        'contexts' => $own['high_contexts'] ?? [],
      ];
    }
    $findings[] = self::finding('render.placeholders', 'info', 'render', ['@count' => count($items)], $items);
    if (!empty($cache['settings']['big_pipe']) && empty($cache['request']['anonymous'])) {
      $findings[] = self::finding('render.big_pipe', 'info', 'render');
    }
  }

  /**
   * Warns about query arguments that no cache context varies by.
   *
   * Page Cache keys entries on the full URL, query string included, so it is
   * safe; Dynamic Page Cache and the render cache vary only by cache
   * contexts. A value read from the query string without the matching
   * context is served to whoever asks next.
   *
   * @param array<string, mixed> $cache
   *   The cache section.
   * @param array<string, array<string, mixed>> $verdicts
   *   The verdicts so far.
   * @param list<array<string, mixed>> $findings
   *   Findings, added to.
   */
  private static function queryArguments(array $cache, array $verdicts, array &$findings): void {
    $arguments = array_diff($cache['request']['query_args'] ?? [], self::SYSTEM_QUERY_ARGS);
    if (!$arguments) {
      return;
    }
    $contexts = $cache['dpc']['decision']['contexts'] ?? $cache['final']['contexts'] ?? [];
    if (in_array('url', $contexts, TRUE) || in_array('url.query_args', $contexts, TRUE)) {
      return;
    }
    $unvaried = [];
    foreach ($arguments as $argument) {
      if (in_array('url.query_args:' . $argument, $contexts, TRUE)) {
        continue;
      }
      if ($argument === 'page' && preg_grep('/^url\.query_args\.pagers/', $contexts)) {
        continue;
      }
      $unvaried[] = $argument;
    }
    if (!$unvaried) {
      return;
    }
    $cached = in_array($verdicts['dpc']['status'] ?? '', ['hit', 'stored'], TRUE);
    $findings[] = self::finding('advice.query_args', $cached ? 'warning' : 'info', 'advice', ['@arguments' => implode(', ', $unvaried)]);
  }

  /**
   * Notes when the render tree could not be seen completely.
   *
   * @param array<string, mixed> $cache
   *   The cache section.
   * @param array<string, array<string, mixed>> $verdicts
   *   The verdicts so far.
   * @param list<array<string, mixed>> $findings
   *   Findings, added to.
   */
  private static function observation(array $cache, array $verdicts, array &$findings): void {
    $observation = $cache['observation'] ?? 'none';
    if ($observation === 'partial') {
      $findings[] = self::finding('render.partial_observation', 'info', 'render');
    }
    elseif ($observation === 'none') {
      $findings[] = self::finding('render.no_observation', 'info', 'render');
    }
    if (($verdicts['dpc']['status'] ?? '') === 'hit' && empty($cache['nodes'])) {
      $findings[] = self::finding('render.dpc_hit', 'info', 'render');
    }
  }

  /**
   * Turns the policy rules that said no into findings.
   *
   * @param array<string, mixed> $cache
   *   The cache section.
   * @param array<array{class: string, result: string|null}> $rules
   *   Rule results.
   * @param string $layer
   *   The cache layer.
   * @param list<array<string, mixed>> $findings
   *   Findings, added to.
   */
  private static function ruleFindings(array $cache, array $rules, string $layer, array &$findings): void {
    $denied = array_filter($rules, static fn (array $rule) => ($rule['result'] ?? NULL) === 'deny');
    if (!$denied) {
      $findings[] = self::finding('cache.rule_unknown', 'warning', $layer);
      return;
    }
    foreach ($denied as $rule) {
      $code = self::RULE_CODES[$rule['class']] ?? 'cache.policy_rule';
      $args = ['@class' => $rule['class']];
      $items = [];
      $severity = 'problem';
      switch ($code) {
        case 'cache.kill_switch':
          foreach ($cache['kill_switch'] ?? [] as $trigger) {
            $items[] = [
              'stack' => array_slice($trigger['stack'] ?? [], 0, 3),
              'component' => $trigger['component'] ?? '',
              'phase' => $trigger['phase'] ?? '',
            ];
          }
          if (!$items && empty($cache['kill_switch_available'])) {
            $code = 'cache.kill_switch_unknown';
          }
          break;

        case 'cache.no_cache_route':
          $args['@route'] = (string) ($cache['request']['route'] ?? '');
          $severity = 'info';
          break;

        case 'cache.server_error':
          $args['@status'] = (int) ($cache['page_cache']['status'] ?? 500);
          break;

        case 'dpc.admin_route':
        case 'cache.unsafe_method':
        case 'cache.node_preview':
        case 'cache.private_image':
        case 'page_cache.session_cookie':
        case 'page_cache.basic_auth':
        case 'probe.bypass':
          $severity = 'info';
          break;
      }
      if ($code === 'probe.bypass') {
        continue;
      }
      $findings[] = self::finding($code, $severity, $layer, $args, $items);
    }
  }

  /**
   * Finds the elements responsible for a cacheability property.
   *
   * The property bubbles up: a block is uncacheable because something inside
   * it is. So the culprits are the deepest cacheable subtrees that have it,
   * each with the uncacheable elements inside it that have no cache keys of
   * their own. If no subtree has it, the main content, the page or the
   * response itself is named instead.
   *
   * @param array<string, mixed> $cache
   *   The cache section.
   * @param callable(array<string, mixed>): bool $has
   *   Tests flagged cacheability metadata for the property.
   * @param bool $beforePlaceholders
   *   TRUE to leave out placeholders and what rendered inside them, which
   *   happen after Dynamic Page Cache has stored the page.
   *
   * @return list<array<string, mixed>>
   *   The culprits.
   */
  public static function culprits(array $cache, callable $has, bool $beforePlaceholders): array {
    $nodes = $cache['nodes'] ?? [];
    $matching = [];
    foreach ($nodes as $id => $node) {
      if ($beforePlaceholders && ($node['phase'] ?? '') === 'placeholder') {
        continue;
      }
      $metadata = $node['bubbled'] ?? $node['own'] ?? NULL;
      if (is_array($metadata) && $has($metadata)) {
        $matching[$id] = TRUE;
      }
    }
    // Keep only the deepest: drop every matching ancestor of a match.
    $deepest = $matching;
    foreach (array_keys($matching) as $id) {
      $parent = $nodes[$id]['parent'] ?? NULL;
      $guard = 0;
      while ($parent !== NULL && $guard++ < 200) {
        unset($deepest[$parent]);
        $parent = $nodes[$parent]['parent'] ?? NULL;
      }
    }
    $sources = [];
    foreach ($cache['sources'] ?? [] as $source) {
      if ($beforePlaceholders && (!empty($source['placeholder']) || ($source['phase'] ?? '') === 'placeholder')) {
        continue;
      }
      if ($has([
        'max_age_zero' => $source['max_age_zero'] ?? FALSE,
        'high_contexts' => $source['high_contexts'] ?? [],
        'max-age' => !empty($source['max_age_zero']) ? 0 : -1,
      ])) {
        $sources[$source['parent'] ?? 'none'][] = $source['element'];
      }
    }
    $items = [];
    foreach (array_keys($deepest) as $id) {
      $node = $nodes[$id];
      $items[] = [
        'subject' => $node['subject'] ?? ['kind' => 'other', 'keys' => implode(':', $node['keys'] ?? [])],
        'state' => $node['state'] ?? '',
        'own' => is_array($node['own'] ?? NULL) && $has($node['own']),
        'because' => $sources[$id] ?? [],
      ];
      unset($sources[$id]);
    }
    // Sources whose enclosing subtree did not itself match, or that sit in
    // no subtree at all.
    foreach ($sources as $parent => $elements) {
      $subject = $parent !== 'none' && isset($nodes[$parent])
        ? ($nodes[$parent]['subject'] ?? ['kind' => 'other', 'keys' => implode(':', $nodes[$parent]['keys'] ?? [])])
        : ['kind' => 'page_level'];
      $items[] = ['subject' => $subject, 'state' => '', 'own' => FALSE, 'because' => $elements];
    }
    if (!$items) {
      foreach (['main_content' => 'main_content', 'page' => 'page', 'final' => 'response'] as $part => $kind) {
        $metadata = $cache[$part] ?? NULL;
        if (is_array($metadata) && $has($metadata)) {
          $items[] = [
            'subject' => ['kind' => $kind, 'route' => (string) ($cache['request']['route'] ?? '')],
            'state' => '',
            'own' => TRUE,
            'because' => [],
          ];
          break;
        }
      }
    }
    return $items;
  }

  /**
   * Builds a finding.
   *
   * @param string $code
   *   The finding's code.
   * @param string $severity
   *   One of "problem", "warning", "info" or "ok".
   * @param string $layer
   *   The layer it is about.
   * @param array<string, string|int> $args
   *   Values for the explanation.
   * @param list<array<string, mixed>> $items
   *   The elements responsible, if any.
   *
   * @return array<string, mixed>
   *   The finding.
   */
  private static function finding(string $code, string $severity, string $layer, array $args = [], array $items = []): array {
    return ['code' => $code, 'severity' => $severity, 'layer' => $layer, 'args' => $args, 'items' => $items];
  }

  /**
   * Builds a verdict.
   *
   * @param string $status
   *   One of "hit", "stored", "not_stored", "not_applicable", "off" or
   *   "unknown".
   * @param string $code
   *   The code of the verdict's headline.
   * @param array<string, string|int> $args
   *   Values for the headline.
   *
   * @return array<string, mixed>
   *   The verdict.
   */
  private static function verdict(string $status, string $code, array $args = []): array {
    return ['status' => $status, 'code' => $code, 'args' => $args];
  }

}
