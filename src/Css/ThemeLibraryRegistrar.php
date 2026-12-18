<?php

declare(strict_types=1);

namespace Drupal\solo_utilities\Css;

use Drupal\Core\StreamWrapper\PublicStream;
use Drupal\solo_utilities\Theme\SoloThemeDetectionInterface;

/**
 * Defines the libraries of each Solo theme's generated stylesheets and script.
 *
 * Uses the same library shape as paragraphs_bundles and w3css_paragraphs.
 *
 * @internal
 */
final class ThemeLibraryRegistrar {

  /**
   * The module that owns the libraries.
   */
  public const EXTENSION = 'solo_utilities';

  /**
   * Prefix of a library name; the theme machine name follows.
   */
  private const LIBRARY_PREFIX = 'theme-settings--';

  /**
   * Prefix of a script library name; the theme machine name follows.
   */
  private const SCRIPT_LIBRARY_PREFIX = 'theme-script--';

  /**
   * The library holding what typed JavaScript may use without including it.
   */
  public const SCRIPT_DEPENDENCY = 'solo/theme-js-dynamic';

  /**
   * The aggregation group of the generated stylesheets.
   *
   * A module library is parsed into CSS_AGGREGATE_DEFAULT (0), before every
   * theme stylesheet (CSS_AGGREGATE_THEME, 100), and core sorts by group
   * before weight. AssetResolver::sort() invites modules to define their own
   * group; this one loads after Solo, its schemes and any sub-theme.
   *
   * @see \Drupal\Core\Asset\LibraryDiscoveryParser::buildByExtension()
   * @see \Drupal\Core\Asset\AssetResolver::sort()
   */
  public const GROUP = 200;

  public function __construct(
    private readonly ThemeCssBuilder $builder,
    private readonly ThemeAssetFiles $files,
    private readonly SoloThemeDetectionInterface $themeDetection,
  ) {}

  /**
   * The library name of a theme.
   *
   * @param string $theme
   *   The theme machine name.
   */
  public function libraryName(string $theme): string {
    return self::LIBRARY_PREFIX . $theme;
  }

  /**
   * The script library name of a theme.
   *
   * @param string $theme
   *   The theme machine name.
   */
  public function scriptLibraryName(string $theme): string {
    return self::SCRIPT_LIBRARY_PREFIX . $theme;
  }

  /**
   * The docroot-relative path a generated script is registered by.
   *
   * Not the public:// URI: locale throws on a colon in a script path, which
   * would make every page HTTP 500. The leading slash stops the library parser
   * prefixing the module's directory.
   *
   * @param string $uri
   *   The generated script's public:// URI.
   *
   * @return string|null
   *   The path with a leading slash, or NULL when the public files directory
   *   is outside the docroot; the attacher then prints a deferred tag.
   */
  public function scriptPath(string $uri): ?string {
    $raw = PublicStream::basePath();
    $base = trim($raw, '/');
    // An absolute path or a stream URL (vfs://) is not under the docroot.
    if ($base === '' || str_starts_with($raw, '/') || str_contains($raw, ':') || !str_starts_with($uri, 'public://')) {
      return NULL;
    }
    return '/' . $base . '/' . substr($uri, strlen('public://'));
  }

  /**
   * Builds the libraries of every installed Solo theme.
   *
   * @return array<string, array<string, mixed>>
   *   Library definitions keyed by library name.
   */
  public function buildLibraries(): array {
    $libraries = [];
    foreach ($this->themeDetection->chainOnDisk() as $theme) {
      if (!$this->themeDetection->isInHierarchy($theme)) {
        continue;
      }
      $assets = $this->builder->build($theme);
      $css = $this->stylesheets($theme, $assets);
      if ($css !== []) {
        $libraries[$this->libraryName($theme)] = [
          'header' => FALSE,
          'css' => ['theme' => $css],
        ];
      }
      $path = $assets->customJs === '' ? NULL : $this->scriptPath($this->files->customJsUri($theme, $assets->customJs));
      if ($path !== NULL) {
        $libraries[$this->scriptLibraryName($theme)] = [
          'header' => FALSE,
          // No attributes: core never aggregates a script that has them.
          'js' => [$path => []],
          'dependencies' => [self::SCRIPT_DEPENDENCY],
        ];
      }
    }
    return $libraries;
  }

  /**
   * The stylesheets a theme's library lists, by URI.
   *
   * The public:// URI and not a URL: the library parser treats a leading slash
   * as docroot-relative, which breaks sites in a subdirectory.
   *
   * Typed CSS has its own file, so an unclosed brace cannot swallow the
   * generated rules.
   *
   * Order is the array's insertion order, with no weights (custom CSS weights
   * are deprecated in drupal:11.5.0): region colors and back to top first, CSS
   * dynamic last. The CSS injector is not a file; it prints in the head
   * (AssetAttacher::attachInjector()).
   *
   * @param string $theme
   *   The theme machine name.
   * @param \Drupal\solo_utilities\Css\GeneratedAssets $assets
   *   What the theme's settings produce.
   *
   * @return array<string, array<string, mixed>>
   *   Asset options keyed by URI, in load order.
   */
  public function stylesheets(string $theme, GeneratedAssets $assets): array {
    $css = [];
    if ($assets->settingsCss !== '') {
      $uri = $this->files->settingsCssUri($theme, $assets->settingsCss);
      $css[$uri] = ['minified' => TRUE];
    }
    if ($assets->customCss !== '') {
      $uri = $this->files->customCssUri($theme, $assets->customCss);
      $css[$uri] = ['minified' => TRUE];
    }
    return $css;
  }

  /**
   * Moves the generated stylesheets into their own group, after the themes.
   *
   * The parser sets every module stylesheet's group unconditionally, so the
   * group can only be set once the page's CSS is collected, before core sorts
   * it. Inside the group the files keep the order stylesheets() lists them in.
   *
   * @param array<string, array<string, mixed>> $css
   *   The page's CSS assets keyed by data, as hook_css_alter() passes them.
   */
  public function moveAfterThemes(array &$css): void {
    foreach ($css as $key => $options) {
      if ($this->files->isGeneratedStylesheet((string) ($options['data'] ?? $key))) {
        $css[$key]['group'] = self::GROUP;
      }
    }
  }

  /**
   * Moves the generated script after every theme script.
   *
   * A module script defaults to JS_DEFAULT (0), before theme scripts (JS_THEME,
   * 100); this group keeps the site owner's code last, as the stylesheets are.
   *
   * @param array<string, array<string, mixed>> $javascript
   *   The page's JavaScript assets keyed by data, as hook_js_alter() passes
   *   them.
   */
  public function moveScriptAfterThemes(array &$javascript): void {
    foreach ($javascript as $key => $options) {
      $data = (string) ($options['data'] ?? $key);
      if ($this->files->isGeneratedScript($data)) {
        $javascript[$key]['group'] = self::GROUP;
      }
    }
  }

}
