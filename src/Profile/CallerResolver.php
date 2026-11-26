<?php

declare(strict_types=1);

namespace Drupal\request_inspector\Profile;

use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\Extension\ThemeExtensionList;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Turns PHP backtraces into short call stacks, and files into components.
 *
 * A database query's direct caller is almost always core infrastructure (an
 * entity storage handler, a cache backend). What a developer wants to know is
 * which module or theme set that in motion, so every stack is kept, trimmed
 * of the layers that only pass the call along, and the first frame that
 * belongs to a contributed or custom extension is named as the component.
 */
final class CallerResolver {

  /**
   * Paths of installed extensions relative to the app root, keyed by name.
   *
   * @var array<string, array{type: string, name: string}>|null
   */
  private ?array $extensionPaths = NULL;

  /**
   * Extension directories reached through a symlink, by their real path.
   *
   * PHP reports the real path of every file, so a module symlinked into the
   * site (as Composer path repositories do) would otherwise appear to be
   * outside the app root.
   *
   * @var array<string, string>|null
   */
  private ?array $realPaths = NULL;

  public function __construct(
    #[Autowire(param: 'app.root')]
    private readonly string $appRoot,
    private readonly ModuleExtensionList $moduleList,
    private readonly ThemeExtensionList $themeList,
  ) {}

  /**
   * Normalizes a debug_backtrace() result into a short call stack.
   *
   * @param list<array<string, mixed>> $trace
   *   A trace from debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS).
   * @param list<string> $skipPrefixes
   *   Class name prefixes of layers that only pass the call along, such as the
   *   database layer and the event dispatcher. The unbroken run of such frames
   *   at the top of the stack is dropped. Only the top run: the whole request
   *   runs inside an event listener, so the dispatcher also appears far down
   *   the stack, and cutting there would throw away the caller.
   * @param int $limit
   *   The most frames to return.
   *
   * @return list<array{call: string, at: string}>
   *   Frames from the innermost caller outwards: "call" is the function that
   *   was running and "at" is the file and line it was running.
   */
  public static function frames(array $trace, array $skipPrefixes, int $limit): array {
    $count = count($trace);
    $start = 0;
    for ($i = 0; $i < $count; $i++) {
      $class = $trace[$i]['class'] ?? '';
      $passThrough = FALSE;
      if (is_string($class) && $class !== '') {
        foreach ($skipPrefixes as $prefix) {
          if (str_starts_with($class, $prefix)) {
            $passThrough = TRUE;
            break;
          }
        }
      }
      if (!$passThrough) {
        break;
      }
      // Frame $i is a call into a pass-through layer; its file and line are
      // where that call was made, so it is the first frame worth keeping
      // unless the next one is pass-through too.
      $start = $i;
    }
    $frames = [];
    for ($i = $start; $i < $count && count($frames) < $limit; $i++) {
      $file = $trace[$i]['file'] ?? NULL;
      if (!is_string($file)) {
        // A frame without a file is a call made by PHP itself, such as a
        // callback; it adds nothing a developer can open.
        continue;
      }
      $next = $trace[$i + 1] ?? NULL;
      $frames[] = [
        'call' => $next === NULL ? '{main}' : self::functionName($next),
        'at' => $file . ':' . (int) ($trace[$i]['line'] ?? 0),
      ];
    }
    return $frames;
  }

  /**
   * Returns "Class::method" or "function" for a backtrace frame.
   *
   * @param array<string, mixed> $frame
   *   A backtrace frame.
   */
  public static function functionName(array $frame): string {
    $function = is_string($frame['function'] ?? NULL) ? $frame['function'] : '?';
    if (isset($frame['class']) && is_string($frame['class'])) {
      return $frame['class'] . '::' . $function;
    }
    return $function;
  }

  /**
   * Makes a file path relative to the app root, for display.
   *
   * Files outside the app root (Composer's vendor directory, usually) are
   * shown relative to the app root's parent directory.
   */
  public function relativize(string $path): string {
    foreach ($this->realPaths() as $real => $relative) {
      if (str_starts_with($path, $real)) {
        return $relative . substr($path, strlen($real));
      }
    }
    $root = rtrim($this->appRoot, '/') . '/';
    if (str_starts_with($path, $root)) {
      return substr($path, strlen($root));
    }
    $parent = dirname(rtrim($this->appRoot, '/')) . '/';
    if ($parent !== '//' && str_starts_with($path, $parent)) {
      return '../' . substr($path, strlen($parent));
    }
    return $path;
  }

  /**
   * Makes every location relative and leaves out the inspector's own frames.
   *
   * While a request is inspected, the inspector's timing wrappers sit in the
   * stack of almost everything (every kernel event listener runs inside
   * one). They are not part of what the request did, so they are left out,
   * and can never be named as the component responsible.
   *
   * @param list<array{call: string, at: string}> $frames
   *   Frames from ::frames().
   *
   * @return list<array{call: string, at: string}>
   *   The frames that are not the inspector's, with relative locations.
   */
  public function relativizeFrames(array $frames): array {
    $result = [];
    foreach ($frames as $frame) {
      if (str_starts_with($frame['call'], 'Drupal\\request_inspector\\')) {
        continue;
      }
      $frame['at'] = $this->relativize($frame['at']);
      $result[] = $frame;
    }
    return $result;
  }

  /**
   * Returns the extension a file belongs to.
   *
   * @param string $relativePath
   *   A path from ::relativize(), optionally followed by ":line".
   *
   * @return array{type: string, name: string}
   *   The type is "module", "theme", "core" or "vendor", or "other".
   */
  public function component(string $relativePath): array {
    $path = preg_replace('/:\d+$/', '', $relativePath) ?? $relativePath;
    if (str_starts_with($path, '../vendor/')) {
      $parts = explode('/', $path);
      return ['type' => 'vendor', 'name' => isset($parts[3]) ? $parts[2] . '/' . $parts[3] : 'vendor'];
    }
    $best = NULL;
    $bestLength = 0;
    foreach ($this->extensionPaths() as $prefix => $extension) {
      $length = strlen($prefix);
      if ($length > $bestLength && str_starts_with($path, $prefix)) {
        $best = $extension;
        $bestLength = $length;
      }
    }
    if ($best !== NULL) {
      return $best;
    }
    if (str_starts_with($path, 'core/')) {
      return ['type' => 'core', 'name' => 'core'];
    }
    return ['type' => 'other', 'name' => ''];
  }

  /**
   * Returns the component responsible for a stack.
   *
   * That is the first contributed or custom module, theme or profile in the
   * stack, or, when the whole stack is core, the first core module.
   *
   * @param list<array{call: string, at: string}> $frames
   *   Frames with relative locations.
   *
   * @return array{type: string, name: string}
   *   The component.
   */
  public function responsible(array $frames): array {
    $firstCore = NULL;
    foreach ($frames as $frame) {
      $component = $this->component($frame['at']);
      if (in_array($component['type'], ['module', 'theme', 'profile'], TRUE) && !str_starts_with($frame['at'], 'core/')) {
        return $component;
      }
      if ($firstCore === NULL && $component['type'] === 'module') {
        $firstCore = $component;
      }
    }
    return $firstCore ?? ['type' => 'core', 'name' => 'core'];
  }

  /**
   * Returns the real paths of extensions whose directory is a symlink.
   *
   * @return array<string, string>
   *   Relative directories with a trailing slash, keyed by real directory
   *   with a trailing slash, longest first.
   */
  private function realPaths(): array {
    if ($this->realPaths === NULL) {
      $this->realPaths = [];
      $root = rtrim($this->appRoot, '/') . '/';
      foreach (array_keys($this->extensionPaths()) as $relative) {
        $real = realpath($root . $relative);
        if ($real !== FALSE && $real . '/' !== $root . $relative) {
          $this->realPaths[$real . '/'] = $relative;
        }
      }
      uksort($this->realPaths, static fn (string $a, string $b) => strlen($b) <=> strlen($a));
    }
    return $this->realPaths;
  }

  /**
   * Returns installed extension paths, longest match wins.
   *
   * @return array<string, array{type: string, name: string}>
   *   Extensions keyed by their directory relative to the app root, with a
   *   trailing slash.
   */
  private function extensionPaths(): array {
    if ($this->extensionPaths === NULL) {
      $this->extensionPaths = [];
      foreach (array_keys($this->moduleList->getAllInstalledInfo()) as $name) {
        $type = $this->moduleList->get($name)->getType() === 'profile' ? 'profile' : 'module';
        $this->extensionPaths[$this->moduleList->getPath($name) . '/'] = ['type' => $type, 'name' => $name];
      }
      foreach (array_keys($this->themeList->getAllInstalledInfo()) as $name) {
        $this->extensionPaths[$this->themeList->getPath($name) . '/'] = ['type' => 'theme', 'name' => $name];
      }
    }
    return $this->extensionPaths;
  }

}
