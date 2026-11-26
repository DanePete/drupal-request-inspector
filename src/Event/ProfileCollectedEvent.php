<?php

declare(strict_types=1);

namespace Drupal\request_inspector\Event;

use Drupal\Component\EventDispatcher\Event;

/**
 * Dispatched when a profile is complete, just before it is stored.
 *
 * It runs after the response has been sent. Subscribers can add a section of
 * their own, shown as a table on the profile page, or read the profile, for
 * example to forward a summary elsewhere. Values are stored and shown as plain
 * text, so they are always escaped.
 */
final class ProfileCollectedEvent extends Event {

  /**
   * Sections added by subscribers.
   *
   * @var array<string, array{label: string, header: list<string>, rows: list<list<string>>}>
   */
  private array $sections = [];

  /**
   * Constructs a ProfileCollectedEvent.
   *
   * @param array<string, mixed> $profile
   *   The profile, read-only.
   */
  public function __construct(
    public readonly array $profile,
  ) {}

  /**
   * Adds a table to the profile.
   *
   * @param string $id
   *   A machine name for the section, unique to your module.
   * @param string $label
   *   The section's heading, already translated.
   * @param list<string> $header
   *   Column headings, already translated.
   * @param list<list<string|int|float|bool|null>> $rows
   *   Rows of plain values. At most 500 rows are kept.
   */
  public function addSection(string $id, string $label, array $header, array $rows): void {
    $this->sections[$id] = [
      'label' => $label,
      'header' => array_map('strval', $header),
      'rows' => array_map(
        static fn (array $row) => array_map(static fn ($value) => is_bool($value) ? ($value ? 'TRUE' : 'FALSE') : (string) $value, $row),
        array_slice($rows, 0, 500),
      ),
    ];
  }

  /**
   * Returns the sections added so far.
   *
   * @return array<string, array{label: string, header: list<string>, rows: list<list<string>>}>
   *   The sections.
   */
  public function getSections(): array {
    return $this->sections;
  }

}
