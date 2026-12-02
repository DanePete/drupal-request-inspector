<?php

declare(strict_types=1);

namespace Drupal\request_inspector_test\Controller;

use Drupal\Core\Cache\CacheableJsonResponse;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Database\Connection;
use Drupal\Core\Security\TrustedCallbackInterface;
use Drupal\Core\Url;
use Drupal\request_inspector_test\Form\AcmeServiceForm;
use GuzzleHttp\ClientInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Pages whose cacheability, queries and errors the tests know in advance.
 */
final class TestController extends ControllerBase implements TrustedCallbackInterface {

  public function __construct(
    private readonly Connection $database,
    private readonly ClientInterface $httpClient,
    #[Autowire(service: 'logger.channel.default')]
    private readonly LoggerInterface $testLogger,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function trustedCallbacks(): array {
    return ['lazyGreeting'];
  }

  /**
   * A page Dynamic Page Cache can store: one cached part, nothing per user.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  public function cacheable(): array {
    return [
      'part' => [
        '#cache' => ['keys' => ['request_inspector_test', 'cacheable']],
        'text' => ['#type' => 'html_tag', '#tag' => 'p', '#value' => 'Acme catalogue'],
      ],
    ];
  }

  /**
   * A page with a cached part that contains something uncacheable.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  public function uncacheable(): array {
    return [
      'part' => [
        '#cache' => ['keys' => ['request_inspector_test', 'uncacheable']],
        'fresh' => [
          '#type' => 'html_tag',
          '#tag' => 'p',
          '#value' => 'Northwind stock level',
          '#cache' => ['max-age' => 0],
        ],
      ],
    ];
  }

  /**
   * A page that varies per user without a placeholder.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  public function userContext(): array {
    return [
      'part' => [
        '#cache' => ['keys' => ['request_inspector_test', 'user_context']],
        'greeting' => [
          '#theme' => 'item_list',
          '#items' => ['Hello'],
          '#cache' => ['contexts' => ['user']],
        ],
      ],
    ];
  }

  /**
   * A page whose per-user part is built lazily, so it becomes a placeholder.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  public function lazy(): array {
    return [
      'static' => ['#markup' => 'Acme'],
      'greeting' => [
        '#lazy_builder' => [self::class . '::lazyGreeting', []],
        '#cache' => ['contexts' => ['user']],
      ],
    ];
  }

  /**
   * Builds the per-user greeting.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  public static function lazyGreeting(): array {
    // Logged so a test can tell that rendering it was captured, including
    // when BigPipe renders it while the response is being streamed.
    \Drupal::logger('request_inspector_test')->info('Acme greeting rendered.');
    return ['#markup' => 'Hello', '#cache' => ['contexts' => ['user']]];
  }

  /**
   * A page that adds a status message, which triggers the kill switch.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  public function message(): array {
    $this->messenger()->addStatus('Acme order saved.');
    return ['#markup' => 'Saved'];
  }

  /**
   * A page that remembers what a visitor viewed in their session.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  public function session(Request $request): array {
    $request->getSession()->set('acme_recently_viewed', ['acme-1']);
    return ['#markup' => 'Recently viewed', '#cache' => ['contexts' => ['session']]];
  }

  /**
   * A page that does a bit of everything the inspector records.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  public function noisy(): array {
    for ($i = 0; $i < 3; $i++) {
      $this->database->query('SELECT 1 AS [one]')?->fetchField();
    }
    for ($uid = 1; $uid <= 6; $uid++) {
      $this->database->select('users_field_data', 'u')->fields('u', ['uid'])->condition('uid', $uid)->execute()?->fetchField();
    }
    try {
      $this->database->query('SELECT [nope] FROM {request_inspector_test_missing}')?->fetchField();
    }
    catch (\Exception) {
      // The failure is what is being tested.
    }
    @trigger_error('request_inspector_test_old() is deprecated in drupal:11.3.0 and is removed from drupal:12.0.0. Use request_inspector_test_new() instead. See https://www.drupal.org/node/1', E_USER_DEPRECATED);
    @trigger_error('Northwind warehouse code missing', E_USER_WARNING);
    $this->testLogger->warning('Northwind order @id could not be synced.', ['@id' => 42]);
    $this->httpClient->request('GET', 'https://user:pass@example.test/stock?sku=acme-1&token=s3cret', ['timeout' => 5]);
    try {
      $this->httpClient->request('GET', 'https://example.test/fail?api_key=acme-k3y');
    }
    catch (\Exception) {
      // The failure is what is being tested.
    }
    return ['#markup' => 'Noisy', '#cache' => ['max-age' => 0]];
  }

  /**
   * A page that runs many queries, for the scale benchmark.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  public function heavy(Request $request): array {
    $count = min(5000, max(1, (int) $request->query->get('n', 1000)));
    for ($i = 0; $i < $count; $i++) {
      $this->database->select('users_field_data', 'u')->fields('u', ['uid'])->condition('uid', $i % 50)->execute()?->fetchField();
    }
    return ['#markup' => 'Heavy', '#cache' => ['max-age' => 0]];
  }

  /**
   * A page of many cached parts, for captures that reach the size limit.
   *
   * The parts share one cache tag: tests send every tag of a page in a
   * response header, and a web server refuses a header that is too long.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  public function parts(Request $request): array {
    $build = [];
    $count = min(1000, max(1, (int) $request->query->get('n', 1000)));
    for ($i = 0; $i < $count; $i++) {
      $build['part' . $i] = [
        '#cache' => [
          'keys' => ['request_inspector_test', 'part', (string) $i],
          'tags' => ['acme_catalogue'],
        ],
        '#markup' => 'Acme part ' . $i,
      ];
    }
    return $build;
  }

  /**
   * A page with a link to a CSRF-protected route.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  public function links(): array {
    return [
      'link' => [
        '#type' => 'link',
        '#title' => 'Acme protected action',
        '#url' => Url::fromRoute('request_inspector_test.protected'),
      ],
    ];
  }

  /**
   * A route reached only with a CSRF token in its URL.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  public function protectedAction(): array {
    return ['#markup' => 'Acme protected action done', '#cache' => ['max-age' => 0]];
  }

  /**
   * A page the test module marks as publicly cacheable, after core.
   *
   * A CDN or proxy may keep it whoever asked for it, so the inspector must
   * not add its headers to it.
   *
   * @see \Drupal\request_inspector_test\EventSubscriber\TestSubscriber::onResponse()
   */
  public function publicResponse(): Response {
    return new Response('Acme public price list');
  }

  /**
   * Keeps a remote service's settings sent as JSON, as a decoupled form does.
   */
  public function acmeServiceJson(Request $request): JsonResponse {
    $data = json_decode((string) $request->getContent(), TRUE);
    $settings = is_array($data['settings'] ?? NULL) ? $data['settings'] : [];
    $this->state()->set(AcmeServiceForm::STATE_KEY, $settings);
    return new JsonResponse(['saved' => TRUE]);
  }

  /**
   * A cacheable JSON response, for API clients.
   */
  public function api(): CacheableJsonResponse {
    $response = new CacheableJsonResponse(['product' => 'acme-1', 'user' => (int) $this->currentUser()->id()]);
    $response->addCacheableDependency((new CacheableMetadata())->setCacheContexts(['user']));
    return $response;
  }

}
