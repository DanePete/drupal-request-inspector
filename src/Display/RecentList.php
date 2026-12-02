<?php

declare(strict_types=1);

namespace Drupal\request_inspector\Display;

use Drupal\Component\Render\PlainTextOutput;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\Core\Url;

/**
 * Builds the list of a developer's captured requests.
 *
 * The same items feed the table rendered with the page and the JSON the
 * live view polls, so both always show the same columns and words. The JSON
 * carries plain text only; the script writes it into the page with
 * textContent, never as markup.
 */
final class RecentList {

  use StringTranslationTrait;

  public function __construct(
    private readonly Messages $messages,
    private readonly DateFormatterInterface $dateFormatter,
    TranslationInterface $stringTranslation,
  ) {
    $this->stringTranslation = $stringTranslation;
  }

  /**
   * Returns the column headings.
   *
   * @return list<\Drupal\Core\StringTranslation\TranslatableMarkup>
   *   The headings.
   */
  public function header(): array {
    return [
      $this->t('Time'),
      $this->t('Request'),
      $this->t('Kind'),
      $this->t('Status'),
      $this->t('ms'),
      $this->t('Queries'),
      $this->t('Dynamic Page Cache'),
      $this->t('Worth a look'),
    ];
  }

  /**
   * Turns summaries into list items of plain text.
   *
   * @param list<array<string, mixed>> $summaries
   *   Profile summaries, newest first.
   *
   * @return list<array<string, string>>
   *   Items, each with a token, a URL and one string per column.
   */
  public function items(array $summaries): array {
    $items = [];
    foreach ($summaries as $summary) {
      $attention = [];
      if ($summary['problems'] > 0) {
        $attention[] = (string) $this->formatPlural($summary['problems'], '1 problem', '@count problems');
      }
      if ($summary['warnings'] > 0) {
        $attention[] = (string) $this->formatPlural($summary['warnings'], '1 warning', '@count warnings');
      }
      $request = $summary['method'] . ' ' . $summary['uri'];
      $items[] = [
        'token' => (string) $summary['token'],
        'url' => Url::fromRoute('request_inspector.profile', ['token' => $summary['token']])->toString(),
        'time' => $this->dateFormatter->format((int) $summary['created'], 'custom', 'H:i:s'),
        'request' => $request,
        // Plain text, like every column: the table and the live list escape
        // it where it is shown.
        'parent' => $summary['parent'] !== NULL ? PlainTextOutput::renderFromHtml((string) $this->t('from @path', ['@path' => Messages::ltr((string) $summary['parent'])])) : '',
        'kind' => (string) $this->messages->kind((string) $summary['kind']),
        'status' => $summary['status'] !== NULL ? (string) $summary['status'] : '—',
        'total' => number_format((float) $summary['total'], 1),
        'queries' => (string) $summary['queries'],
        'dpc' => $summary['dpc'] !== '' ? (string) $this->messages->status($summary['dpc']) : '—',
        'attention' => implode(', ', $attention),
        'severity' => $summary['problems'] > 0 ? 'problem' : ($summary['warnings'] > 0 ? 'warning' : 'ok'),
      ];
    }
    return $items;
  }

  /**
   * Builds the table rendered with the page.
   *
   * @param list<array<string, string>> $items
   *   Items from ::items().
   *
   * @return array<string, mixed>
   *   A render array.
   */
  public function table(array $items): array {
    $rows = [];
    foreach ($items as $item) {
      $rows[] = [
        'data' => [
          ['data' => ['#plain_text' => $item['time']]],
          [
            'data' => [
              'link' => [
                '#type' => 'link',
                '#title' => $item['request'],
                '#url' => Url::fromRoute('request_inspector.profile', ['token' => $item['token']]),
              ],
              'parent' => $item['parent'] !== '' ? [
                '#plain_text' => $item['parent'],
                '#prefix' => '<span class="ri-parent">',
                '#suffix' => '</span>',
              ] : [],
            ],
          ],
          ['data' => ['#plain_text' => $item['kind']]],
          ['data' => ['#plain_text' => $item['status']]],
          ['data' => ['#plain_text' => $item['total']]],
          ['data' => ['#plain_text' => $item['queries']]],
          ['data' => ['#plain_text' => $item['dpc']]],
          ['data' => ['#plain_text' => $item['attention']]],
        ],
        'class' => ['ri-row--' . $item['severity']],
        'data-ri-token' => $item['token'],
      ];
    }
    $caption = $this->t('Your captured requests, newest first');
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
        '#header' => $this->header(),
        '#rows' => $rows,
        '#empty' => $this->t('Nothing captured yet. Turn the inspector on, then use the site in another tab or window: your requests appear here as they happen.'),
        '#attributes' => ['class' => ['ri-table', 'ri-recent'], 'data-ri-recent' => 'true'],
        '#sticky' => FALSE,
      ],
    ];
  }

}
