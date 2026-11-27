<?php

declare(strict_types=1);

namespace Drupal\Tests\request_inspector\Unit;

use Drupal\request_inspector\Display\Messages;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that every sentence still reads when a value in it is empty.
 *
 * A list of cache contexts, a sub-request detail or a class name can be
 * empty in a real capture, and a sentence written around it then shows "()"
 * or "varying by: .". The codes and placeholders are read from the source of
 * Messages, so a sentence added later is checked too.
 */
#[CoversClass(Messages::class)]
#[Group('request_inspector')]
final class MessagesEmptyValuesTest extends UnitTestCase {

  /**
   * Text that only appears when a value is missing from a sentence.
   */
  private const array BROKEN = ['()', '( ', ' )', ': .', ':.', ', .', ',,', '  ', ' .', ' ,', ' ;', ' :', '“”', '""'];

  /**
   * Returns the source of one method of Messages.
   */
  private static function source(string $method): string {
    $reflection = new \ReflectionMethod(Messages::class, $method);
    $lines = file((string) $reflection->getFileName()) ?: [];
    $start = (int) $reflection->getStartLine();
    return implode('', array_slice($lines, $start - 1, (int) $reflection->getEndLine() - $start + 1));
  }

  /**
   * Returns the codes a method's match arms or switch cases name.
   *
   * @return list<string>
   *   The codes.
   */
  private static function codes(string $method): array {
    preg_match_all("/^\\s*(?:case )?'([a-z_0-9.]+)'(?: =>|:)/m", self::source($method), $matches);
    return array_values(array_unique($matches[1]));
  }

  /**
   * Returns the "@" placeholders a method's sentences use.
   *
   * @return list<string>
   *   The placeholders.
   */
  private static function placeholders(string $method): array {
    preg_match_all("/'(@[a-z_0-9]+)'/", self::source($method), $matches);
    return array_values(array_unique($matches[1]));
  }

  /**
   * Sentences that do not read, each with what produced it.
   *
   * @var list<string>
   */
  private array $broken = [];

  /**
   * Notes a sentence that shows a trace of a missing value.
   *
   * Every problem is collected, so one run lists all of them.
   */
  private function check(string|\Stringable $sentence, string $what): void {
    $text = html_entity_decode(strip_tags((string) $sentence), ENT_QUOTES);
    $found = array_filter(self::BROKEN, static fn (string $broken) => str_contains($text, $broken));
    if ($text === '' || trim($text) !== $text || $found) {
      $this->broken[] = "$what: \"$text\"";
    }
  }

  /**
   * Returns argument sets: none at all, then each value empty in turn.
   *
   * @param list<string> $placeholders
   *   The placeholders.
   *
   * @return array<string, array<string, string>>
   *   Argument sets, keyed by a description.
   */
  private static function argumentSets(array $placeholders): array {
    $sets = ['no values' => []];
    $filled = array_fill_keys($placeholders, 'acme');
    foreach ($placeholders as $placeholder) {
      $sets["only $placeholder empty"] = [$placeholder => ''] + $filled;
    }
    return $sets;
  }

  /**
   * Tests explanations, highlights and notes with empty values.
   */
  public function testCodedSentences(): void {
    $messages = new Messages($this->getStringTranslationStub());
    foreach (['explain', 'highlight', 'note'] as $method) {
      $codes = self::codes($method);
      $this->assertGreaterThan(3, count($codes), "Codes were found in $method().");
      if ($method === 'explain') {
        $codes[] = 'render.placeholders';
      }
      foreach ($codes as $code) {
        foreach (self::argumentSets(self::placeholders($method)) as $description => $args) {
          $this->check($messages->$method($code, $args), "$method('$code') with $description");
        }
      }
    }
    $this->assertSame([], array_values(array_unique($this->broken)), 'Every sentence reads with an empty value.');
  }

  /**
   * Tests descriptions of parts of the page with empty values.
   */
  public function testDescriptions(): void {
    $messages = new Messages($this->getStringTranslationStub());

    $kinds = self::codes('subject');
    $this->assertContains('block', $kinds);
    $kinds[] = 'something_else';
    $fields = ['label', 'id', 'region', 'entity_type', 'view_mode', 'display', 'callback', 'route', 'keys'];
    foreach ($kinds as $kind) {
      $this->check($messages->subject(['kind' => $kind]), "subject('$kind') with no values");
      $filled = array_fill_keys($fields, 'acme');
      foreach ($fields as $field) {
        $this->check($messages->subject(['kind' => $kind, $field => ''] + $filled), "subject('$kind') with only $field empty");
      }
    }

    $this->check($messages->callback(''), 'callback() with no callback');
    $known = (new \ReflectionClassConstant(Messages::class, 'KNOWN_CALLBACKS'))->getValue();
    foreach (array_keys($known) as $callback) {
      $this->check($messages->callback((string) $callback), "callback('$callback')");
    }

    $whats = self::codes('element');
    $this->assertContains('form', $whats);
    $whats[] = 'something_else';
    foreach ($whats as $what) {
      foreach ([['name' => '', 'arg' => ''], ['name' => 'acme', 'arg' => ''], ['name' => '', 'arg' => 'acme']] as $values) {
        $this->check($messages->element(['what' => $what] + $values), "element('$what') with " . json_encode($values));
      }
    }

    $reasons = self::codes('placeholderReason');
    $this->assertContains('context', $reasons);
    $reasons[] = 'something_else';
    foreach ($reasons as $reason) {
      $this->check($messages->placeholderReason($reason, []), "placeholderReason('$reason') with no contexts");
      $this->check($messages->placeholderReason($reason, ['']), "placeholderReason('$reason') with an empty context");
    }

    foreach (['severity', 'status', 'layer', 'kind'] as $method) {
      foreach ([...self::codes($method), ''] as $code) {
        $this->check($messages->$method($code), "$method('$code')");
      }
    }
    $this->assertSame([], array_values(array_unique($this->broken)), 'Every description reads with an empty value.');
  }

}
