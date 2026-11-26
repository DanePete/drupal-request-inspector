<?php

declare(strict_types=1);

namespace Drupal\request_inspector\Display;

use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\StringTranslation\TranslationInterface;

/**
 * Turns the codes stored in a profile into sentences.
 *
 * Profiles store codes and values rather than text, so they read in the
 * language of whoever views them, and so the explainer's rules can be tested
 * without depending on wording. Every value is passed as an "@" or "%"
 * placeholder, which escapes it.
 */
final class Messages {

  use StringTranslationTrait;

  /**
   * Lazy builder callbacks core uses, with the names people know them by.
   */
  private const array KNOWN_CALLBACKS = [
    'Drupal\Core\Render\Element\StatusMessages::renderMessages' => 'status_messages',
    'form_builder:renderPlaceholderFormAction' => 'form_action',
    'form_builder:renderFormTokenPlaceholder' => 'form_token',
    'Drupal\block\BlockViewBuilder::lazyBuilder' => 'block',
    'Drupal\user\ToolbarLinkBuilder::renderToolbarLinks' => 'toolbar_user',
    'Drupal\user\ToolbarLinkBuilder::renderDisplayName' => 'toolbar_name',
  ];

  public function __construct(TranslationInterface $stringTranslation) {
    $this->stringTranslation = $stringTranslation;
  }

  /**
   * Returns the label of a severity.
   */
  public function severity(string $severity): TranslatableMarkup {
    return match ($severity) {
      'problem' => $this->t('Problem'),
      'warning' => $this->t('Warning'),
      'ok' => $this->t('Good'),
      default => $this->t('Note'),
    };
  }

  /**
   * Returns the label of a verdict status.
   */
  public function status(string $status): TranslatableMarkup {
    return match ($status) {
      'hit' => $this->t('Served from cache'),
      'stored' => $this->t('Cached'),
      'not_stored' => $this->t('Not cached'),
      'not_applicable' => $this->t('Does not apply'),
      'off' => $this->t('Off'),
      default => $this->t('Unknown'),
    };
  }

  /**
   * Returns the name of a cache layer.
   */
  public function layer(string $layer): TranslatableMarkup {
    return match ($layer) {
      'dpc' => $this->t('Dynamic Page Cache'),
      'page_cache' => $this->t('Page Cache (anonymous visitors)'),
      'http' => $this->t('Browsers and CDNs'),
      'render' => $this->t('Rendering'),
      default => $this->t('Advice'),
    };
  }

  /**
   * Returns the sentence for a verdict or finding code.
   *
   * @param string $code
   *   The code.
   * @param array<string, string|int|float> $args
   *   Its values.
   */
  public function explain(string $code, array $args = []): TranslatableMarkup {
    if ($code === 'render.placeholders') {
      return $this->formatPlural((int) ($args['@count'] ?? 0), 'One part of the page became a placeholder. It is rendered separately on every request, or taken from the render cache, so it does not stop the rest of the page from being cached:', '@count parts of the page became placeholders. Each is rendered separately on every request, or taken from the render cache, so it does not stop the rest of the page from being cached:');
    }
    $args += [
      '@method' => '',
      '@header' => '',
      '@status' => '',
      '@sub' => '',
      '@contexts' => '',
      '@context' => '',
      '@tag' => '',
      '@max_age' => '',
      '@ttl' => '',
      '@seconds' => '',
      '@tags' => '',
      '@class' => '',
      '@route' => '',
      '@keys' => '',
      '@arguments' => '',
      '@count' => '',
    ];
    return match ($code) {
      'dpc.off' => $this->t('Dynamic Page Cache is not enabled on this site, so every page is built from its parts on every request.'),
      'cache.unsafe_method' => $this->t('Does not apply to @method requests: only GET and HEAD responses are cached.', $args),
      'dpc.no_header' => $this->t('Dynamic Page Cache did not judge this response. It was produced before Dynamic Page Cache runs, for example by a redirect issued during routing, or by a module that answered the request itself.'),
      'dpc.hit' => $this->t('Served from Dynamic Page Cache: apart from placeholders, nothing on the page was rendered for this request.'),
      'dpc.stored' => $this->t('Stored in Dynamic Page Cache, varying by: @contexts. The next request with the same route and the same values of those contexts is served from it.', $args),
      'dpc.poor_cacheability' => $this->t('Not stored: the page cannot be cached, or varies too much to be worth caching.'),
      'dpc.request_policy' => $this->t('Not stored: a request policy rule excludes this request.'),
      'dpc.response_policy' => $this->t('Not stored: a response policy rule excludes this response.'),
      'dpc.plain_response' => $this->t('Not stored: the response has no cacheability metadata (it does not implement CacheableResponseInterface), so the caches cannot know when it would go stale.'),
      'dpc.subrequest' => $this->t('Not stored for this URL: the @status page was built by a sub-request, which Dynamic Page Cache judged on its own (@sub).', $args),
      'dpc.error_page' => $this->t('Not stored for this URL: the request was refused while routing, so the @status page is built by a sub-request, which Dynamic Page Cache stores and serves on its own.', $args),
      'dpc.other' => $this->t('Dynamic Page Cache reported: @header', $args),
      'dpc.max_age' => $this->t('The page has max-age @max_age, so it cannot be cached. These parts of it made it so:', $args),
      'dpc.context' => $this->t('The page varies by the %context cache context, which has a separate value for every user or session, so Dynamic Page Cache does not store it. These parts vary by it. Building them with a #lazy_builder lets Drupal render them as placeholders, so the rest of the page can be cached:', ['%context' => $args['@context']]),
      'dpc.tag' => $this->t('The page has the %tag cache tag, which this site configures as too frequently invalidated to cache (renderer.config auto_placeholder_conditions).', ['%tag' => $args['@tag']]),
      'dpc.admin_route' => $this->t('Administration pages are never stored by Dynamic Page Cache.'),
      'page_cache.off' => $this->t('The Internal Page Cache module is not enabled, so every anonymous page is built on every request. Dynamic Page Cache can still help.'),
      'page_cache.authenticated' => $this->t('Does not apply: Page Cache serves anonymous visitors only, and you are logged in. Check this page as an anonymous visitor to see what they get.'),
      'page_cache.request_policy' => $this->t('Not stored: a request policy rule excludes this request.'),
      'page_cache.plain_response' => $this->t('Not stored: the response has no cacheability metadata (it does not implement CacheableResponseInterface).'),
      'page_cache.streamed' => $this->t('Not stored: file downloads and streamed responses are never stored.'),
      'page_cache.response_policy' => $this->t('Not stored: a response policy rule excludes this response.'),
      'page_cache.client_error_off' => $this->t("Not stored: @status responses are not cached on this site, because \$settings['cache_ttl_4xx'] is 0.", $args),
      'page_cache.client_error' => $this->t("Stored for @ttl seconds: Page Cache keeps @status responses for the time set in \$settings['cache_ttl_4xx'].", $args),
      'page_cache.expires' => $this->t('Stored until the time in its Expires header, @seconds seconds from the request.', $args),
      'page_cache.stored' => $this->t('Stored in Page Cache: anonymous visitors get this copy until one of its @tags cache tags is invalidated.', $args),
      'page_cache.session_cookie' => $this->t('The request carries a session cookie, and Page Cache never serves or stores those.'),
      'page_cache.basic_auth' => $this->t('Requests with HTTP Basic credentials are never cached.'),
      'page_cache.session_started' => $this->t('This page writes to the session of an anonymous visitor (@keys). That gives them a session cookie, so from their next request on, neither Page Cache nor a CDN gives them a cached page.', $args),
      'page_cache.currently_cached' => $this->t('Page Cache holds a copy of this URL right now.'),
      'page_cache.not_currently_cached' => $this->t('Page Cache holds no copy of this URL right now; the next anonymous visit builds one and stores it.'),
      'page_cache.ignores_max_age' => $this->t('The page says max-age @max_age, but Page Cache ignores max-age: anonymous visitors get the stored copy until a cache tag is invalidated. If these parts must be fresh on every visit, they will be stale. Load them with JavaScript, or exclude the route from caching:', $args),
      'cache.kill_switch' => $this->t('The page cache kill switch was triggered during this request, which stops both caches from storing it. The most common reason is a status message: adding one pulls the switch. Triggered from:'),
      'cache.kill_switch_unknown' => $this->t('The page cache kill switch was triggered, but who triggered it is unknown: another module has replaced the kill switch service.'),
      'cache.no_cache_route' => $this->t('The route %route is marked no_cache, so it is never cached.', ['%route' => $args['@route']]),
      'cache.server_error' => $this->t('The response is a server error (@status); server errors are never cached.', $args),
      'cache.private_image' => $this->t('Private image style derivatives are never cached.'),
      'cache.node_preview' => $this->t('Content previews are never cached.'),
      'cache.policy_rule' => $this->t('The rule %class excludes it.', ['%class' => $args['@class']]),
      'cache.rule_unknown' => $this->t('The cache said no, but none of the rules the inspector can list did; a rule added outside the usual service tags is responsible.'),
      'http.authenticated' => $this->t('Responses to logged-in users are private: browsers may keep them, but shared caches and CDNs must not.'),
      'http.public' => $this->t('Browsers and CDNs may cache it for @max_age seconds (Cache-Control: public).', $args),
      'http.max_age_setting_zero' => $this->t('Browsers and CDNs are told not to cache it, because the "Browser and proxy cache maximum age" setting on the Performance page is "No caching". A CDN in front of the site will fetch every anonymous page from Drupal.'),
      'http.not_cacheable' => $this->t('Browsers and CDNs are told not to cache it.'),
      'render.big_pipe' => $this->t('BigPipe is on, so for logged-in users these placeholders are streamed after the rest of the page.'),
      'render.partial_observation' => $this->t('The renderer had started before the inspector, so some parts of the page could not be seen one by one.'),
      'render.no_observation' => $this->t('Rendering could not be observed on this request.'),
      'render.dpc_hit' => $this->t('Nothing was rendered, because Dynamic Page Cache served the page. To see the parts that make it up, check it as an anonymous visitor, or clear the cache and reload it.'),
      'advice.query_args' => $this->t('The URL has query arguments (@arguments) that no cache context on the page varies by. Page Cache keys its copies on the whole URL, but Dynamic Page Cache and the render cache do not. If anything on the page is built from these arguments, add the url.query_args:NAME cache context where it is read, or cached copies will show the value from one visitor to the next.', $args),
      default => $this->t('@code', ['@code' => $code]),
    };
  }

  /**
   * Returns the sentence for a highlight.
   *
   * @param string $code
   *   The highlight's code.
   * @param array<string, string|int|float> $args
   *   Its values.
   */
  public function highlight(string $code, array $args = []): TranslatableMarkup {
    $args += ['@count' => 0, '@ms' => 0, '@message' => '', '@class' => '', '@percent' => 0];
    return match ($code) {
      'php.fatal' => $this->t('A fatal error stopped the request: @message', $args),
      'php.exception' => $this->t('An uncaught @class produced an error page.', $args),
      'php.errors' => $this->formatPlural((int) $args['@count'], '1 PHP warning, notice or error.', '@count PHP warnings, notices or errors.'),
      'php.drupal_12' => $this->formatPlural((int) $args['@count'], '1 deprecated API that is removed in Drupal 12 was used.', '@count deprecated APIs that are removed in Drupal 12 were used.'),
      'php.deprecations' => $this->formatPlural((int) $args['@count'], '1 deprecation notice.', '@count deprecation notices.'),
      'cache.dpc_not_stored' => $this->t('Dynamic Page Cache could not store this page.'),
      'cache.kill_switch' => $this->t('The page cache kill switch was triggered.'),
      'db.failed' => $this->formatPlural((int) $args['@count'], '1 query failed.', '@count queries failed.'),
      'db.many' => $this->t('@count database queries.', $args),
      'db.repeated' => $this->t('One query ran @count times with different values: the usual sign of loading items one by one in a loop.', $args),
      'db.duplicates' => $this->t('@count duplicate queries: the same query with the same values, run again.', $args),
      'db.slow' => $this->formatPlural((int) $args['@count'], '1 query took longer than @ms ms.', '@count queries took longer than @ms ms.', ['@ms' => $args['@ms']]),
      'http.failed' => $this->formatPlural((int) $args['@count'], '1 outbound call failed.', '@count outbound calls failed.'),
      'http.slow' => $this->formatPlural((int) $args['@count'], '1 outbound call took longer than @ms ms.', '@count outbound calls took longer than @ms ms.', ['@ms' => $args['@ms']]),
      'http.long_timeout' => $this->formatPlural((int) $args['@count'], '1 outbound call could hold this request for more than 10 seconds: it has no timeout, or a long one.', '@count outbound calls could hold this request for more than 10 seconds: they have no timeout, or a long one.'),
      'logs.problems' => $this->formatPlural((int) $args['@count'], '1 log entry at warning level or worse.', '@count log entries at warning level or worse.'),
      'time.slow' => $this->t('The request took @ms ms.', $args),
      'memory.high' => $this->t('Peak memory reached @percent% of the memory limit.', $args),
      default => $this->t('@code', ['@code' => $code]),
    };
  }

  /**
   * Returns the sentence for a note about what a recording could not see.
   *
   * @param string $code
   *   The note's code.
   * @param array<string, string|int|float> $args
   *   Its values.
   */
  public function note(string $code, array $args = []): TranslatableMarkup {
    $args += ['@class' => '', '@collector' => ''];
    return match ($code) {
      'kill_switch_unavailable' => $this->t('Another module replaced the page cache kill switch (@class), so who triggers it cannot be shown.', $args),
      'dpc_contexts_failed' => $this->t("Dynamic Page Cache's cache context check could not be repeated (@class).", $args),
      'collector_failed' => $this->t('The @collector collector failed (@class) and was skipped; the rest of the request was recorded.', $args),
      'headers_withheld' => $this->t('The inspector did not add its response headers, because a cache could have kept this response for other visitors: either Page Cache could have stored it (an authentication method that lets authenticated responses into Page Cache is a security problem worth fixing), or the response is marked publicly cacheable, so a CDN or proxy may keep it.'),
      'incomplete' => $this->t('PHP stopped before the request finished normally. This is what was recorded until then.'),
      default => $this->t('@code', ['@code' => $code]),
    };
  }

  /**
   * Describes what a part of the page is.
   *
   * @param array<string, string> $subject
   *   A subject from the render node labeler or the explainer.
   */
  public function subject(array $subject): TranslatableMarkup {
    $kind = $subject['kind'] ?? 'other';
    switch ($kind) {
      case 'block':
        if (($subject['label'] ?? '') !== '') {
          return ($subject['region'] ?? '') !== ''
            ? $this->t('Block “@label” (@id) in the @region region', [
              '@label' => $subject['label'],
              '@id' => $subject['id'],
              '@region' => $subject['region'],
            ])
            : $this->t('Block “@label” (@id)', ['@label' => $subject['label'], '@id' => $subject['id']]);
        }
        return $this->t('Block @id', ['@id' => $subject['id'] ?? '']);

      case 'entity':
        return ($subject['label'] ?? '') !== ''
          ? $this->t('@type @id “@label”, @view_mode view mode', [
            '@type' => $subject['entity_type'],
            '@id' => $subject['id'],
            '@label' => $subject['label'],
            '@view_mode' => $subject['view_mode'] ?? '',
          ])
          : $this->t('@type @id, @view_mode view mode', [
            '@type' => $subject['entity_type'] ?? '',
            '@id' => $subject['id'] ?? '',
            '@view_mode' => $subject['view_mode'] ?? '',
          ]);

      case 'view':
        return $this->t('View @id, display @display', [
          '@id' => $subject['id'] ?? '',
          '@display' => $subject['display'] ?? '',
        ]);

      case 'callback':
        return $this->callback((string) ($subject['callback'] ?? ''));

      case 'main_content':
        return $this->t('The main content of the %route route', ['%route' => $subject['route'] ?? '']);

      case 'page':
        return $this->t('The page outside its blocks: page attachments or the theme');

      case 'page_level':
        return $this->t('The page itself, outside any block, entity or view that has cache keys');

      case 'response':
        return $this->t("The response outside rendering: the route's access result or the controller's response object");

      default:
        return $this->t('Cached element @keys', ['@keys' => $subject['keys'] ?? '']);
    }
  }

  /**
   * Describes a lazy builder callback.
   */
  public function callback(string $callback): TranslatableMarkup {
    return match (self::KNOWN_CALLBACKS[$callback] ?? '') {
      'status_messages' => $this->t('Status messages'),
      'form_action' => $this->t("A form's action URL"),
      'form_token' => $this->t("A form's security token"),
      'block' => $this->t('A block'),
      'toolbar_user' => $this->t("The toolbar's user links"),
      'toolbar_name' => $this->t("The toolbar's user name"),
      default => $this->t('Callback @callback', ['@callback' => $callback]),
    };
  }

  /**
   * Describes an element without cache keys.
   *
   * @param array{what?: string, name?: string, arg?: string} $element
   *   An element description from the cache collector.
   */
  public function element(array $element): TranslatableMarkup {
    $name = (string) ($element['name'] ?? '');
    return match ($element['what'] ?? '') {
      'lazy_builder' => ($element['arg'] ?? '') !== ''
        ? $this->t('@callback, for @arg', ['@callback' => $this->callback($name), '@arg' => $element['arg']])
        : $this->callback($name),
      'form' => $this->t('the form @name', ['@name' => $name]),
      'theme' => $this->t('an element themed with @name', ['@name' => $name]),
      'type' => $this->t('a @name element', ['@name' => $name]),
      default => $this->t('an element with markup'),
    };
  }

  /**
   * Explains why an element became a placeholder.
   *
   * @param string $reason
   *   One of "max_age", "context", "tag" or "requested".
   * @param list<string> $contexts
   *   The high-cardinality contexts, for "context".
   */
  public function placeholderReason(string $reason, array $contexts): TranslatableMarkup {
    return match ($reason) {
      'max_age' => $this->t('cannot be cached (max-age 0)'),
      'context' => $this->t('varies by @contexts', ['@contexts' => implode(', ', $contexts)]),
      'tag' => $this->t('has a frequently invalidated cache tag'),
      default => $this->t('asked to be a placeholder'),
    };
  }

  /**
   * Returns the label of a request kind.
   */
  public function kind(string $kind): TranslatableMarkup {
    return match ($kind) {
      'htmx' => $this->t('HTMX'),
      'ajax' => $this->t('AJAX'),
      'dialog' => $this->t('Dialog'),
      'api' => $this->t('API'),
      'form' => $this->t('Form submission'),
      default => $this->t('Page'),
    };
  }

  /**
   * Keeps a path, route name or class name left to right in any language.
   *
   * Inside right-to-left text, the leading slash of "/node/1" would otherwise
   * be drawn on the wrong side. Unicode's directional isolates work in markup
   * and in plain text alike (the live list writes its rows as text), and are
   * invisible.
   */
  public static function ltr(string $text): string {
    return "\u{2066}" . $text . "\u{2069}";
  }

}
