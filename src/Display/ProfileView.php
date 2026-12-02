<?php

declare(strict_types=1);

namespace Drupal\request_inspector\Display;

use Drupal\Component\Utility\Html;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Logger\RfcLogLevel;
use Drupal\Core\Render\Markup;
use Drupal\Core\StringTranslation\ByteSizeMarkup;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\Core\Url;

/**
 * Builds the page that shows one captured request.
 *
 * Every value that came from the request, the database or a log is rendered
 * with #plain_text, so it is escaped: SQL, URLs and messages are shown exactly
 * as they were, never interpreted as markup. Severity is always written out in
 * words as well as styled, so nothing depends on color.
 */
final class ProfileView {

  use StringTranslationTrait;

  /**
   * Rows shown per table before the rest are left out.
   */
  private const int MAX_ROWS = 1000;

  public function __construct(
    private readonly Messages $messages,
    private readonly DateFormatterInterface $dateFormatter,
    TranslationInterface $stringTranslation,
  ) {
    $this->stringTranslation = $stringTranslation;
  }

  /**
   * Builds the page for a profile.
   *
   * @param array<string, mixed> $profile
   *   The profile.
   * @param array<string, mixed> $probeForm
   *   The anonymous probe form, placed in the cacheability section.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  public function build(array $profile, array $probeForm): array {
    $sections = $profile['sections'] ?? [];
    $build = [
      '#attached' => ['library' => ['request_inspector/inspector']],
      '#attributes' => ['class' => ['ri-profile']],
      '#type' => 'container',
      'summary' => $this->summary($profile),
      'highlights' => $this->highlights($profile['highlights'] ?? []),
      'nav' => $this->nav($profile),
      'cache' => $this->section('cache', $this->t('Cacheability: why is this page cached, or not?'), [
        'intro' => $this->paragraph($this->t('Each layer is explained in turn. The anonymous check renders this URL as a logged-out visitor would get it, without logging you out.')),
        'verdicts' => $this->verdicts($sections['cache']['explanation'] ?? [], $this->t('For your request')),
        'findings' => $this->findings($sections['cache']['explanation']['findings'] ?? []),
        'details' => $this->cacheDetails($sections['cache'] ?? [], $this->t('Cacheability details for your request')),
        'probe_form' => $probeForm,
        'probe' => $this->probe($profile['probe'] ?? NULL),
      ]),
      'database' => $this->database($sections['database'] ?? []),
      'http' => $this->http($sections['http'] ?? []),
      'errors' => $this->errors($sections['errors'] ?? []),
      'logs' => $this->logs($sections['logs'] ?? []),
      'timeline' => $this->timeline($sections['events'] ?? [], $sections['hooks'] ?? []),
      'request' => $this->requestDetails($profile),
    ];
    foreach ($profile['custom'] ?? [] as $id => $custom) {
      $build['custom_' . $id] = $this->section('custom-' . Html::getClass((string) $id), $this->plainHeading($custom['label']), [
        'table' => $this->table($custom['header'], $custom['rows'], $custom['label']),
      ]);
    }
    $build['notes'] = $this->notes($profile);
    return $build;
  }

  /**
   * Builds the summary at the top of the page.
   *
   * @param array<string, mixed> $profile
   *   The profile.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  private function summary(array $profile): array {
    $request = $profile['request'] ?? [];
    $sections = $profile['sections'] ?? [];
    $items = [
      [$this->t('Status'), (string) ($profile['response']['status'] ?? '—')],
      [$this->t('Time'), $this->t('@ms ms', ['@ms' => self::number($profile['timing']['total'] ?? 0)])],
      [
        $this->t('Database'),
        $this->formatPlural((int) ($sections['database']['count'] ?? 0), '1 query, @ms ms', '@count queries, @ms ms', ['@ms' => self::number($sections['database']['time'] ?? 0)]),
      ],
      [
        $this->t('Outbound HTTP'),
        $this->formatPlural((int) ($sections['http']['count'] ?? 0), '1 call, @ms ms', '@count calls, @ms ms', ['@ms' => self::number($sections['http']['time'] ?? 0)]),
      ],
      [$this->t('Peak memory'), ByteSizeMarkup::create((int) ($profile['memory']['peak'] ?? 0))],
      [$this->t('Kind'), $this->messages->kind((string) ($request['kind'] ?? 'page'))],
      [$this->t('Route'), Messages::ltr((string) ($request['route'] ?? '—'))],
      [$this->t('Controller'), Messages::ltr((string) ($request['controller'] ?? '—'))],
      [$this->t('Captured'), $this->dateFormatter->format((int) $profile['created'], 'custom', 'Y-m-d H:i:s')],
    ];
    if (!empty($request['parent'])) {
      $items[] = [$this->t('Requested from'), Messages::ltr((string) $request['parent'])];
    }
    $list = ['#type' => 'html_tag', '#tag' => 'dl', '#attributes' => ['class' => ['ri-summary']]];
    foreach ($items as $index => [$term, $value]) {
      $list['t' . $index] = ['#type' => 'html_tag', '#tag' => 'dt', '#value' => $term];
      $list['d' . $index] = [
        '#type' => 'html_tag',
        '#tag' => 'dd',
        'value' => $value instanceof TranslatableMarkup ? ['#markup' => $value] : ['#plain_text' => $value],
      ];
    }
    return $list;
  }

  /**
   * Builds the list of highlights.
   *
   * @param list<array{code: string, severity: string, args: array<string, string|int|float>}> $highlights
   *   The highlights.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  private function highlights(array $highlights): array {
    if (!$highlights) {
      return $this->section('highlights', $this->t('Worth a look'), [
        'none' => $this->paragraph($this->t('Nothing stands out on this request.'), ['ri-highlights-empty']),
      ]);
    }
    $items = [];
    foreach ($highlights as $highlight) {
      $items[] = [
        '#wrapper_attributes' => ['class' => ['ri-severity', 'ri-severity--' . $highlight['severity']]],
        'label' => $this->badge($highlight['severity']),
        'text' => ['#markup' => $this->messages->highlight($highlight['code'], $highlight['args'])],
      ];
    }
    return $this->section('highlights', $this->t('Worth a look'), [
      'list' => [
        '#theme' => 'item_list',
        '#items' => $items,
        '#attributes' => ['class' => ['ri-highlights']],
      ],
    ]);
  }

  /**
   * Builds the jump links to each section.
   *
   * @param array<string, mixed> $profile
   *   The profile.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  private function nav(array $profile): array {
    $links = [
      'cache' => $this->t('Cacheability'),
      'database' => $this->t('Database'),
      'http' => $this->t('Outbound HTTP'),
      'errors' => $this->t('PHP errors'),
      'logs' => $this->t('Logs'),
      'timeline' => $this->t('Events and hooks'),
      'request' => $this->t('Request and response'),
    ];
    $items = [];
    foreach ($links as $id => $label) {
      $items[] = ['#type' => 'link', '#title' => $label, '#url' => Url::fromUserInput('#ri-' . $id)];
    }
    return [
      '#type' => 'html_tag',
      '#tag' => 'nav',
      '#attributes' => ['class' => ['ri-nav'], 'aria-label' => $this->t('Sections of this captured request')],
      'list' => ['#theme' => 'item_list', '#items' => $items],
    ];
  }

  /**
   * Builds the verdict cards of an explanation.
   *
   * @param array<string, mixed> $explanation
   *   The explanation.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup|null $caption
   *   Says whose request the verdicts are about, or NULL where a heading
   *   already does.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  private function verdicts(array $explanation, ?TranslatableMarkup $caption): array {
    $build = [
      '#type' => 'container',
      '#attributes' => ['class' => ['ri-verdicts']],
    ];
    if ($caption !== NULL) {
      $build['caption'] = ['#type' => 'html_tag', '#tag' => 'h3', '#value' => $caption];
    }
    foreach (['dpc', 'page_cache', 'http'] as $layer) {
      $verdict = $explanation['verdicts'][$layer] ?? NULL;
      if ($verdict === NULL) {
        continue;
      }
      $build[$layer] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['ri-verdict', 'ri-verdict--' . Html::getClass($verdict['status'])]],
        'layer' => ['#type' => 'html_tag', '#tag' => 'h4', '#value' => $this->messages->layer($layer)],
        'status' => [
          '#type' => 'html_tag',
          '#tag' => 'p',
          '#attributes' => ['class' => ['ri-verdict__status']],
          '#value' => $this->messages->status($verdict['status']),
        ],
        'text' => $this->paragraph($this->messages->explain($verdict['code'], $verdict['args'] ?? [])),
      ];
    }
    return $build;
  }

  /**
   * Builds the list of findings of an explanation.
   *
   * @param list<array<string, mixed>> $findings
   *   The findings.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  private function findings(array $findings): array {
    $items = [];
    foreach ($findings as $finding) {
      $item = [
        '#wrapper_attributes' => ['class' => ['ri-finding', 'ri-severity', 'ri-severity--' . $finding['severity']]],
        'label' => $this->badge($finding['severity']),
        'layer' => [
          '#markup' => $this->messages->layer($finding['layer']),
          '#prefix' => '<span class="ri-finding__layer">',
          '#suffix' => '</span> ',
        ],
        'text' => ['#markup' => $this->messages->explain($finding['code'], $finding['args'] ?? [])],
      ];
      if (!empty($finding['items'])) {
        $list = array_map($this->findingItem(...), $finding['items']);
        $more = (int) ($finding['items_total'] ?? 0) - count($finding['items']);
        if ($more > 0) {
          $list[] = $this->formatPlural($more, 'and 1 more, left out to keep the capture under its size limit', 'and @count more, left out to keep the capture under its size limit');
        }
        $item['items'] = ['#theme' => 'item_list', '#items' => $list];
      }
      $items[] = $item;
    }
    if (!$items) {
      return [];
    }
    return ['#theme' => 'item_list', '#items' => $items, '#attributes' => ['class' => ['ri-findings']]];
  }

  /**
   * Builds one element named by a finding.
   *
   * @param array<string, mixed> $item
   *   A culprit, placeholder or kill switch caller.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  private function findingItem(array $item): array {
    if (isset($item['stack'])) {
      $frames = array_map(fn (array $frame) => $this->t('@call at @at', [
        '@call' => $frame['call'],
        '@at' => $frame['at'],
      ]), $item['stack']);
      return [
        'component' => ['#markup' => $this->t('From @component:', ['@component' => $item['component'] ?: $this->t('unknown')])],
        'stack' => [
          '#theme' => 'item_list',
          '#items' => $frames,
          '#list_type' => 'ol',
          '#attributes' => ['class' => ['ri-stack']],
        ],
      ];
    }
    $build = ['subject' => ['#markup' => $this->messages->subject($item['subject'] ?? [])]];
    if (isset($item['reason'])) {
      $build['reason'] = ['#markup' => $this->t(': @reason', ['@reason' => $this->messages->placeholderReason($item['reason'], $item['contexts'] ?? [])])];
    }
    elseif (!empty($item['because'])) {
      $because = array_map(fn (array $element) => $this->messages->element($element), array_slice($item['because'], 0, 10));
      // Each description is already escaped markup; join without escaping
      // it a second time.
      $build['because'] = ['#markup' => $this->t(', because of @elements', ['@elements' => Markup::create(implode('; ', array_map('strval', $because)))])];
    }
    elseif (!empty($item['own'])) {
      $build['because'] = ['#markup' => $this->t(', which sets it itself')];
    }
    if (($item['state'] ?? '') === 'hit') {
      $build['state'] = ['#markup' => $this->t('(served from the render cache)'), '#prefix' => ' '];
    }
    return $build;
  }

  /**
   * Builds the result of the anonymous check, if it was run.
   *
   * @param array<string, mixed>|null $probe
   *   The probe's profile.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  private function probe(?array $probe): array {
    if ($probe === NULL) {
      return [];
    }
    $explanation = $probe['sections']['cache']['explanation'] ?? [];
    return [
      '#type' => 'container',
      '#attributes' => ['class' => ['ri-probe'], 'id' => 'ri-probe'],
      'heading' => ['#type' => 'html_tag', '#tag' => 'h3', '#value' => $this->t('For an anonymous visitor')],
      'meta' => $this->paragraph($this->t('@path returned @status in @ms ms with @queries queries, checked @time.', [
        '@path' => Messages::ltr((string) ($probe['probe_path'] ?? '')),
        '@status' => (string) ($probe['response']['status'] ?? ''),
        '@ms' => self::number($probe['timing']['total'] ?? 0),
        '@queries' => (int) ($probe['sections']['database']['count'] ?? 0),
        '@time' => $this->dateFormatter->format((int) ($probe['created'] ?? 0), 'custom', 'H:i:s'),
      ])),
      'verdicts' => $this->verdicts($explanation, NULL),
      'findings' => $this->findings($explanation['findings'] ?? []),
      'details' => $this->cacheDetails($probe['sections']['cache'] ?? [], $this->t('Cacheability details for the anonymous visitor')),
    ];
  }

  /**
   * Builds the collapsible details of a cache section.
   *
   * @param array<string, mixed> $cache
   *   The cache section.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup $title
   *   The title of the collapsible section.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  private function cacheDetails(array $cache, TranslatableMarkup $title): array {
    if (!$cache || !isset($cache['nodes'])) {
      return [];
    }
    $final = $cache['final'] ?? $cache['page'] ?? NULL;
    $build = [
      '#type' => 'details',
      '#title' => $title,
      '#open' => FALSE,
    ];
    if ($final !== NULL) {
      $build['final'] = $this->table([$this->t('Property'), $this->t('Value')], [
        [$this->t('Max-age'), $this->maxAge((int) $final['max-age'])],
        [$this->t('Cache contexts'), implode(', ', $final['contexts']) ?: '—'],
        [
          $this->t('Cache tags'),
          $this->formatPlural((int) $final['tag_count'], '1 tag: @tags', '@count tags: @tags', ['@tags' => implode(', ', $final['tags'])]),
        ],
      ], $this->t('The response'));
    }
    $rows = [];
    foreach ($cache['nodes'] as $id => $node) {
      $bubbled = $node['bubbled'] ?? $node['own'] ?? [];
      $rows[] = [
        [
          'data' => [
            'indent' => ['#plain_text' => str_repeat('· ', self::depth($cache['nodes'], (int) $id))],
            'subject' => ['#markup' => $this->messages->subject($node['subject'] ?? [])],
          ],
        ],
        match ($node['state'] ?? '') {
          'hit' => $this->t('From render cache'),
          default => $this->t('Rendered'),
        },
        $this->maxAge((int) ($bubbled['max-age'] ?? -1)),
        implode(', ', $bubbled['contexts'] ?? []),
        match ($node['phase'] ?? '') {
          'main' => $this->t('Main content'),
          'placeholder' => $this->t('Placeholder'),
          default => $this->t('Page'),
        },
      ];
    }
    $build['nodes'] = $this->table(
      [
        $this->t('Part of the page'),
        $this->t('Source'),
        $this->t('Max-age'),
        $this->t('Cache contexts'),
        $this->t('Rendered as'),
      ],
      $rows,
      $this->t('Parts of the page with cache keys, in render order; nested parts are indented'),
      $this->t('No part of the page with cache keys was rendered.'),
    );
    $policyRows = [];
    foreach (['dpc' => 'dpc', 'page_cache' => 'page_cache'] as $layer => $key) {
      foreach (['request_policy' => $this->t('Request'), 'response_policy' => $this->t('Response')] as $policy => $label) {
        foreach ($cache[$key][$policy]['rules'] ?? [] as $rule) {
          $policyRows[] = [
            $this->messages->layer($layer),
            $label,
            $rule['class'],
            match ($rule['result']) {
              'allow' => $this->t('Allow'),
              'deny' => $this->t('Deny'),
              default => isset($rule['error']) ? $this->t('Failed: @error', ['@error' => $rule['error']]) : $this->t('No opinion'),
            },
          ];
        }
      }
    }
    $build['policies'] = $this->table(
      [$this->t('Cache'), $this->t('Policy'), $this->t('Rule'), $this->t('Answer')],
      $policyRows,
      $this->t('Each cache policy rule, asked on its own'),
    );
    return $build;
  }

  /**
   * Builds the database section.
   *
   * @param array<string, mixed> $db
   *   The database section.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  private function database(array $db): array {
    if (!$db) {
      return $this->section('database', $this->t('Database'), ['empty' => $this->paragraph($this->t('Database queries were not recorded.'))]);
    }
    $content = [
      'summary' => $this->paragraph($this->t('@count queries took @ms ms. @slow were slower than @threshold ms; @duplicates were exact duplicates.', [
        '@count' => $db['count'],
        '@ms' => self::number($db['time']),
        '@slow' => $db['slow_count'],
        '@threshold' => self::number($db['slow_threshold']),
        '@duplicates' => $db['duplicate_count'],
      ])),
    ];
    if ($db['dropped'] > 0) {
      $content['dropped'] = $this->paragraph($this->t('Only the first @recorded queries were recorded in full; the totals above include all of them.', ['@recorded' => $db['recorded']]));
    }
    if (!$db['arguments_recorded']) {
      $content['arguments'] = $this->paragraph($this->t('Query values are not recorded on this site.'));
    }
    $content['components'] = $this->table(
      [$this->t('Component'), $this->t('Queries'), $this->t('Time (ms)')],
      array_map(static fn (array $component) => [
        $component['name'],
        $component['count'],
        self::number($component['time']),
      ], $db['components'] ?? []),
      $this->t('Queries by the module or theme that set them in motion'),
    );
    // A capture cut down to fit the size limit keeps the totals only.
    if (!empty($db['repeated'])) {
      $content['repeated'] = $this->table(
        [$this->t('Times'), $this->t('Time (ms)'), $this->t('Query'), $this->t('Called from')],
        array_map(fn (array $shape) => [
          $shape['count'],
          self::number($shape['time']),
          ['data' => $this->code($shape['sql'])],
          implode("\n", $shape['callers']),
        ], $db['repeated']),
        $this->t('The same query run many times with different values'),
      );
    }
    if (!empty($db['duplicates'])) {
      $content['duplicates'] = $this->table(
        [$this->t('Times'), $this->t('Query'), $this->t('Called from')],
        array_map(fn (array $duplicate) => [
          $duplicate['count'],
          ['data' => $this->code($duplicate['sql'])],
          implode("\n", $duplicate['callers']),
        ], $db['duplicates']),
        $this->t('Exact duplicates: the same query with the same values'),
      );
    }
    $duplicateHashes = array_flip($db['duplicate_hashes'] ?? []);
    $rows = [];
    foreach (array_slice($db['queries'] ?? [], 0, self::MAX_ROWS) as $query) {
      $flags = [];
      if ($query['slow']) {
        $flags[] = $this->t('Slow');
      }
      if ($query['error'] !== NULL) {
        $flags[] = $this->t('Failed: @error', ['@error' => $query['error']]);
      }
      if ($query['identical'] !== NULL && isset($duplicateHashes[$query['identical']])) {
        $flags[] = $this->t('Duplicate');
      }
      $detail = [];
      if ($query['args']) {
        $detail['args'] = $this->table([$this->t('Placeholder'), $this->t('Value')], array_map(static fn ($key, $value) => [
          $key,
          $value,
        ], array_keys($query['args']), $query['args']), $this->t('Values'));
      }
      if ($query['stack']) {
        $detail['stack'] = $this->stack($query['stack']);
      }
      $rows[] = [
        'data' => [
          $query['index'] + 1,
          self::number($query['ms']),
          [
            'data' => [
              'sql' => $this->code($query['sql']),
              // Who ran it, under the query rather than in columns of its
              // own, so the SQL gets the width.
              'caller' => [
                '#plain_text' => ($query['stack'][0]['call'] ?? '—') . ' · ' . $query['component'],
                '#prefix' => '<span class="ri-caller">',
                '#suffix' => '</span>',
              ],
              'detail' => $detail ? [
                '#type' => 'details',
                '#title' => $this->t('Values and call stack'),
                '#attributes' => ['class' => ['ri-detail']],
                'content' => $detail,
              ] : [],
            ],
          ],
          self::joined($flags),
        ],
        'class' => $query['slow'] || $query['error'] !== NULL ? ['ri-row--flagged'] : [],
      ];
    }
    $content['filter'] = $this->filter('ri-queries');
    $content['queries'] = $this->table(
      ['#', $this->t('ms'), $this->t('Query, and the code and module that ran it'), $this->t('Flags')],
      $rows,
      $this->t('Every recorded query, in the order it ran'),
      NULL,
      'ri-queries',
    );
    return $this->section('database', $this->t('Database'), $content);
  }

  /**
   * Builds the outbound HTTP section.
   *
   * @param array<string, mixed> $http
   *   The outbound HTTP section.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  private function http(array $http): array {
    $rows = [];
    foreach ($http['calls'] ?? [] as $call) {
      $flags = [];
      if (!empty($call['slow'])) {
        $flags[] = $this->t('Slow');
      }
      if (!empty($call['long_timeout'])) {
        $flags[] = $call['timeout'] === NULL || $call['timeout'] <= 0 ? $this->t('No timeout') : $this->t('Timeout @seconds s', ['@seconds' => $call['timeout']]);
      }
      if ($call['error'] !== NULL) {
        $flags[] = $this->t('Failed: @error', ['@error' => $call['error']]);
      }
      $rows[] = [
        'data' => [
          $call['method'],
          ['data' => $this->code($call['url'])],
          $call['status'] ?? '—',
          $call['ms'] === NULL ? '—' : self::number($call['ms']),
          $call['component'],
          self::joined($flags),
          ['data' => $call['stack'] ? $this->stack($call['stack']) : []],
        ],
        'class' => $flags ? ['ri-row--flagged'] : [],
      ];
    }
    $content = [
      'summary' => $this->paragraph($this->formatPlural((int) ($http['count'] ?? 0), '1 outbound call took @ms ms.', '@count outbound calls took @ms ms.', ['@ms' => self::number($http['time'] ?? 0)])),
      'table' => $this->table(
        [
          $this->t('Method'),
          $this->t('URL'),
          $this->t('Status'),
          $this->t('ms'),
          $this->t('Component'),
          $this->t('Flags'),
          $this->t('Called from'),
        ],
        $rows,
        $this->t("Calls made through Drupal's HTTP client"),
        $this->t('No outbound HTTP calls were made.'),
      ),
    ];
    return $this->section('http', $this->t('Outbound HTTP'), $content);
  }

  /**
   * Builds the PHP errors section.
   *
   * @param array<string, mixed> $errors
   *   The errors section.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  private function errors(array $errors): array {
    $content = [];
    if (!empty($errors['fatal'])) {
      $content['fatal'] = $this->paragraph($this->t('@type: @message at @at', [
        '@type' => $errors['fatal']['type'],
        '@message' => $errors['fatal']['message'],
        '@at' => $errors['fatal']['at'],
      ]), ['ri-severity', 'ri-severity--problem']);
    }
    if (!empty($errors['exceptions'])) {
      $content['exceptions'] = $this->table(
        [$this->t('Exception'), $this->t('Message'), $this->t('Where'), $this->t('Status')],
        array_map(static fn (array $exception) => [
          $exception['class'],
          $exception['message'],
          $exception['at'],
          $exception['status'] ?? '—',
        ], $errors['exceptions']),
        $this->t('Exceptions handled by the kernel'),
      );
    }
    $deprecations = [];
    $other = [];
    foreach ($errors['entries'] ?? [] as $entry) {
      $row = [
        'data' => [
          $entry['suppressed'] ? $this->t('@type (suppressed)', ['@type' => $entry['type']]) : $entry['type'],
          $entry['message'],
          $entry['culprit'],
          $entry['component'],
          $entry['count'],
        ],
      ];
      if ($entry['kind'] === 'deprecation') {
        $removed = $entry['removed_from'];
        $row['data'][] = $removed === NULL ? '—' : $removed['project'] . ' ' . $removed['version'];
        $deprecations[] = $row;
      }
      else {
        $other[] = $row;
      }
    }
    $content['summary'] = $this->paragraph($this->t('@errors errors, @warnings warnings, @notices notices and @deprecations deprecations. @drupal12 distinct deprecated APIs are removed in Drupal 12.', [
      '@errors' => $errors['counts']['error'] ?? 0,
      '@warnings' => $errors['counts']['warning'] ?? 0,
      '@notices' => $errors['counts']['notice'] ?? 0,
      '@deprecations' => $errors['counts']['deprecation'] ?? 0,
      '@drupal12' => $errors['drupal_12'] ?? 0,
    ]));
    $suppressed = (int) ($errors['suppressed']['error'] ?? 0) + (int) ($errors['suppressed']['warning'] ?? 0) + (int) ($errors['suppressed']['notice'] ?? 0);
    if ($suppressed > 0) {
      $content['suppressed'] = $this->paragraph($this->formatPlural($suppressed, 'One of the errors, warnings and notices was suppressed, with @ or by the error_reporting level: the code that raised it expected it, so it is listed here but not raised under Worth a look.', '@count of the errors, warnings and notices were suppressed, with @ or by the error_reporting level: the code that raised them expected them, so they are listed here but not raised under Worth a look.'));
    }
    $content['other'] = $this->table(
      [$this->t('Type'), $this->t('Message'), $this->t('Where'), $this->t('Component'), $this->t('Times')],
      $other,
      $this->t('Errors, warnings and notices'),
      $this->t('No PHP errors, warnings or notices.'),
    );
    $content['deprecations'] = $this->table(
      [
        $this->t('Type'),
        $this->t('Message'),
        $this->t('Called from'),
        $this->t('Component'),
        $this->t('Times'),
        $this->t('Removed in'),
      ],
      $deprecations,
      $this->t('Deprecations, by the code that calls the deprecated API: what to change before upgrading'),
      $this->t('No deprecated code ran.'),
    );
    return $this->section('errors', $this->t('PHP errors and deprecations'), $content);
  }

  /**
   * Builds the logs section.
   *
   * @param array<string, mixed> $logs
   *   The logs section.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  private function logs(array $logs): array {
    $levels = RfcLogLevel::getLevels();
    $rows = array_map(static fn (array $entry) => [
      'data' => [
        self::number($entry['at']),
        $levels[$entry['level']] ?? $entry['level'],
        $entry['channel'],
        $entry['message'],
      ],
      'class' => $entry['level'] <= RfcLogLevel::WARNING ? ['ri-row--flagged'] : [],
    ], $logs['entries'] ?? []);
    return $this->section('logs', $this->t('Log entries'), [
      'table' => $this->table(
        [$this->t('At (ms)'), $this->t('Severity'), $this->t('Channel'), $this->t('Message')],
        $rows,
        $this->t('Log entries written during this request'),
        $this->t('Nothing was logged.'),
      ),
    ]);
  }

  /**
   * Builds the events, hooks and timeline section.
   *
   * @param array<string, mixed> $events
   *   The events section.
   * @param array<string, mixed> $hooks
   *   The hooks section.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  private function timeline(array $events, array $hooks): array {
    $content = [];
    $content['events'] = $this->table(
      [
        $this->t('Event'),
        $this->t('Listener'),
        $this->t('Component'),
        $this->t('Calls'),
        $this->t('Own time (ms)'),
        $this->t('Total (ms)'),
      ],
      array_map(static fn (array $listener) => [
        $listener['event'],
        $listener['listener'],
        $listener['component'],
        $listener['calls'],
        self::number($listener['self']),
        self::number($listener['total']),
      ], array_slice($events['listeners'] ?? [], 0, 100)),
      $this->t('Kernel event listeners by their own time; total time includes nested work'),
      $this->t('No event listeners were timed.'),
    );
    $timeline = [];
    $end = 0.0;
    foreach ($events['timeline'] ?? [] as $entry) {
      $end = max($end, $entry['start'] + $entry['ms']);
    }
    foreach ($events['timeline'] ?? [] as $entry) {
      $timeline[] = [
        self::number($entry['start']),
        self::number($entry['ms']),
        str_repeat('· ', (int) $entry['depth']) . $entry['event'],
        $entry['listener'],
        ['data' => self::bar($entry['start'], $entry['ms'], $end)],
      ];
    }
    if ($timeline) {
      $content['timeline'] = [
        '#type' => 'details',
        '#title' => $this->t('Timeline'),
        'table' => $this->table([
          $this->t('Start (ms)'),
          $this->t('ms'),
          $this->t('Event'),
          $this->t('Listener'),
          $this->t('When'),
        ], $timeline, $this->t('Listener calls longer than 0.1 ms, in the order they started')),
      ];
    }
    if (!empty($hooks['enabled'])) {
      $content['hooks'] = $this->table(
        [$this->t('Hook'), $this->t('Module'), $this->t('Calls'), $this->t('Own time (ms)'), $this->t('Total (ms)')],
        array_map(static fn (array $hook) => [
          $hook['hook'],
          $hook['module'],
          $hook['calls'],
          self::number($hook['self']),
          self::number($hook['total']),
        ], array_slice($hooks['entries'] ?? [], 0, 150)),
        $this->t('Hook implementations by their own time'),
        $this->t('No hooks were invoked.'),
      );
    }
    else {
      $content['hooks'] = $this->paragraph($this->t('Hook timing is off. It needs a small addition to every hook call on the site, so it is opt-in: add <code>@line</code> to settings.php and rebuild the cache.', [
        '@line' => "\$settings['request_inspector_hook_timing'] = TRUE;",
      ]));
    }
    return $this->section('timeline', $this->t('Events and hooks'), $content);
  }

  /**
   * Builds the request and response details.
   *
   * @param array<string, mixed> $profile
   *   The profile.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  private function requestDetails(array $profile): array {
    $header = [$this->t('Header'), $this->t('Value')];
    $toRows = static fn (array $headers) => array_map(static fn ($name, $value) => [$name, $value], array_keys($headers), $headers);
    return $this->section('request', $this->t('Request and response'), [
      'uri' => $this->paragraph($this->t('@method @uri', [
        '@method' => $profile['request']['method'] ?? '',
        '@uri' => Messages::ltr((string) ($profile['request']['uri'] ?? '')),
      ])),
      'request' => $this->table($header, $toRows($profile['request']['headers'] ?? []), $this->t('Request headers (secrets redacted)')),
      'response' => $this->table($header, $toRows($profile['response']['headers'] ?? []), $this->t('Response headers (secrets redacted)')),
    ]);
  }

  /**
   * Builds the notes about what could not be recorded.
   *
   * @param array<string, mixed> $profile
   *   The profile.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  private function notes(array $profile): array {
    $items = array_map(fn (array $note) => $this->messages->note($note['code'], $note['args'] ?? []), $profile['notes'] ?? []);
    $truncated = [
      'query_arguments' => $this->t('query values'),
      'stacks' => $this->t('call stacks'),
      'queries' => $this->t('all but the 200 slowest queries'),
      'lists' => $this->t('long lists'),
      'details' => $this->t('most details'),
      'explanation_items' => $this->t('all but the first ten parts named by each cacheability finding'),
      'everything' => $this->t('every section: only what the request was is kept'),
    ];
    if (!empty($profile['truncated'])) {
      $items[] = $this->t('This request was too big to store in full, so these were left out: @parts.', ['@parts' => implode(', ', array_map(static fn ($part) => (string) ($truncated[$part] ?? $part), $profile['truncated']))]);
    }
    if (!$items) {
      return [];
    }
    return $this->section('notes', $this->t('About this capture'), [
      'list' => [
        '#theme' => 'item_list',
        '#items' => $items,
        '#attributes' => ['class' => ['ri-notes']],
      ],
    ]);
  }

  /**
   * Wraps content in a titled section.
   *
   * @param string $id
   *   The section's id, without the prefix.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup|array<string, mixed> $title
   *   The heading.
   * @param array<string, mixed> $content
   *   The content.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  private function section(string $id, TranslatableMarkup|array $title, array $content): array {
    return [
      '#type' => 'html_tag',
      '#tag' => 'section',
      '#attributes' => ['id' => 'ri-' . $id, 'class' => ['ri-section'], 'aria-labelledby' => 'ri-' . $id . '-title'],
      'title' => is_array($title)
        ? ['#type' => 'html_tag', '#tag' => 'h2', '#attributes' => ['id' => 'ri-' . $id . '-title']] + $title
        : ['#type' => 'html_tag', '#tag' => 'h2', '#attributes' => ['id' => 'ri-' . $id . '-title'], '#value' => $title],
    ] + $content;
  }

  /**
   * Returns heading content from a plain string.
   *
   * @return array<string, mixed>
   *   Children for an html_tag heading.
   */
  private function plainHeading(string $text): array {
    return ['text' => ['#plain_text' => $text]];
  }

  /**
   * Builds a paragraph.
   *
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup $text
   *   The text.
   * @param list<string> $classes
   *   Classes for the paragraph.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  private function paragraph(TranslatableMarkup $text, array $classes = []): array {
    return [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $text,
      '#attributes' => $classes ? ['class' => $classes] : [],
    ];
  }

  /**
   * Builds a severity label.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  private function badge(string $severity): array {
    return [
      '#markup' => $this->messages->severity($severity),
      '#prefix' => '<span class="ri-badge ri-badge--' . Html::getClass($severity) . '">',
      '#suffix' => '</span> ',
    ];
  }

  /**
   * Builds a code block for a plain string.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  private function code(string $text): array {
    return ['#plain_text' => $text, '#prefix' => '<code class="ri-code">', '#suffix' => '</code>'];
  }

  /**
   * Builds a call stack list.
   *
   * @param list<array{call: string, at: string}> $stack
   *   The stack.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  private function stack(array $stack): array {
    return [
      '#theme' => 'item_list',
      '#list_type' => 'ol',
      '#items' => array_map(fn (array $frame) => $this->t('@call at @at', [
        '@call' => $frame['call'],
        '@at' => $frame['at'],
      ]), $stack),
      '#attributes' => ['class' => ['ri-stack']],
    ];
  }

  /**
   * Builds a text box that filters a table's rows, for the inspector script.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  private function filter(string $tableId): array {
    // Plain tags rather than a form element: this box filters rows in the
    // browser and is never submitted.
    $id = $tableId . '-filter';
    return [
      '#type' => 'container',
      '#attributes' => ['class' => ['ri-filter-wrapper', 'js-show', 'form-item']],
      'label' => [
        '#type' => 'html_tag',
        '#tag' => 'label',
        '#attributes' => ['for' => $id, 'class' => ['form-item__label']],
        '#value' => $this->t('Filter queries'),
      ],
      'input' => [
        '#type' => 'html_tag',
        '#tag' => 'input',
        '#attributes' => [
          'type' => 'search',
          'id' => $id,
          'class' => ['ri-filter', 'form-search', 'form-element'],
          'data-ri-filter' => $tableId,
          'autocomplete' => 'off',
          'aria-describedby' => $id . '-description',
        ],
      ],
      'description' => [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#attributes' => ['id' => $id . '-description', 'class' => ['form-item__description']],
        '#value' => $this->t('Shows only the rows that contain this text.'),
      ],
    ];
  }

  /**
   * Builds a table with escaped cells.
   *
   * @param array<int|string, mixed> $header
   *   Column headings.
   * @param array<int|string, mixed> $rows
   *   Rows. Scalars and translatable markup become text cells; arrays with a
   *   "data" render array or a "data" list of cells are passed through.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup|string $caption
   *   The table's caption. A string must already be escaped.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup|null $empty
   *   Text shown when there are no rows.
   * @param string|null $id
   *   An id for the table.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  private function table(array $header, array $rows, TranslatableMarkup|string $caption, ?TranslatableMarkup $empty = NULL, ?string $id = NULL): array {
    $built = [];
    foreach (array_slice($rows, 0, self::MAX_ROWS) as $row) {
      $cells = isset($row['data']) && is_array($row['data']) && array_is_list($row['data']) ? $row['data'] : $row;
      $built[] = [
        'data' => array_map(static function ($cell) {
          if (is_array($cell)) {
            return $cell;
          }
          if ($cell instanceof TranslatableMarkup) {
            return ['data' => ['#markup' => $cell]];
          }
          return ['data' => ['#plain_text' => (string) $cell]];
        }, $cells),
        'class' => isset($row['class']) && is_array($row['class']) ? $row['class'] : [],
      ];
    }
    // A wide table scrolls inside its own region, which keyboard users can
    // reach and scroll, never the whole page.
    return [
      '#type' => 'container',
      '#attributes' => [
        'class' => ['ri-scroll'],
        'tabindex' => '0',
        'role' => 'region',
        'aria-label' => (string) $caption,
      ],
      'table' => [
        '#type' => 'table',
        '#caption' => $caption,
        '#header' => $header,
        '#rows' => $built,
        '#empty' => $empty ?? $this->t('Nothing to show.'),
        '#attributes' => array_filter(['class' => ['ri-table'], 'id' => $id]),
        '#sticky' => FALSE,
      ],
    ];
  }

  /**
   * Builds a bar showing when a listener ran within the request.
   *
   * @return array<string, mixed>
   *   A render array; the bar is decoration, the numbers are in the row.
   */
  private static function bar(float $start, float $ms, float $end): array {
    $left = $end > 0 ? round(100 * $start / $end, 2) : 0;
    $width = $end > 0 ? max(0.5, round(100 * $ms / $end, 2)) : 0;
    return [
      '#type' => 'html_tag',
      '#tag' => 'span',
      // The script applies these as custom properties through the CSSOM,
      // which a strict Content-Security-Policy allows where an inline style
      // attribute would be blocked.
      '#attributes' => [
        'class' => ['ri-bar'],
        'aria-hidden' => 'true',
        'data-ri-bar-left' => (string) $left,
        'data-ri-bar-width' => (string) $width,
      ],
    ];
  }

  /**
   * Joins translated flags into one cell without escaping them twice.
   *
   * @param list<\Drupal\Core\StringTranslation\TranslatableMarkup> $flags
   *   The flags; their placeholders are already escaped.
   *
   * @return array<string, mixed>
   *   A table cell.
   */
  private static function joined(array $flags): array {
    return ['data' => ['#markup' => Markup::create(implode(', ', array_map('strval', $flags)))]];
  }

  /**
   * Returns how deeply a node is nested.
   *
   * @param array<int, array<string, mixed>> $nodes
   *   All nodes.
   * @param int $id
   *   The node.
   */
  private static function depth(array $nodes, int $id): int {
    $depth = 0;
    $parent = $nodes[$id]['parent'] ?? NULL;
    while ($parent !== NULL && $depth < 50) {
      $depth++;
      $parent = $nodes[$parent]['parent'] ?? NULL;
    }
    return $depth;
  }

  /**
   * Formats a max-age.
   */
  private function maxAge(int $maxAge): TranslatableMarkup|string {
    return $maxAge === -1 ? $this->t('Permanent') : (string) $maxAge;
  }

  /**
   * Formats milliseconds or other measurements.
   */
  private static function number(int|float|string $value): string {
    return number_format((float) $value, (float) $value >= 100 ? 0 : 1);
  }

}
