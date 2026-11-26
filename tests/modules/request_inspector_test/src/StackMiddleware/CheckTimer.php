<?php

declare(strict_types=1);

namespace Drupal\request_inspector_test\StackMiddleware;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Times the inspector's middleware from either side, on real requests.
 *
 * Registered in pairs. "check": outside the inspector's middleware
 * (priority 46) it notes the time; inside it (priority 44) it reports the
 * time since then in the X-Test-Check-Ns header: the inspector's check plus
 * one call into a middleware, with Drupal's real session handling. "hop": the
 * same with nothing in between (priorities 48 and 47), reported in
 * X-Test-Hop-Ns, so the check's own cost is the difference.
 */
final class CheckTimer implements HttpKernelInterface {

  public function __construct(
    private readonly HttpKernelInterface $httpKernel,
    private readonly bool $outer,
    private readonly string $name,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = TRUE): Response {
    if ($type !== self::MAIN_REQUEST) {
      return $this->httpKernel->handle($request, $type, $catch);
    }
    $attribute = '_request_inspector_test_' . $this->name;
    if ($this->outer) {
      $request->attributes->set($attribute, hrtime(TRUE));
      return $this->httpKernel->handle($request, $type, $catch);
    }
    $elapsed = hrtime(TRUE) - (int) $request->attributes->get($attribute, 0);
    $response = $this->httpKernel->handle($request, $type, $catch);
    $response->headers->set('X-Test-' . ucfirst($this->name) . '-Ns', (string) $elapsed);
    return $response;
  }

}
