<?php

declare(strict_types=1);

namespace Drupal\Tests\solo_utilities\Kernel;

use Drupal\Core\Asset\AttachedAssets;
use Drupal\KernelTests\KernelTestBase;
use Drupal\solo_utilities\Asset\AssetAttacher;
use Drupal\solo_utilities\Css\ThemeLibraryRegistrar;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The typed CSS and JavaScript are libraries that aggregate and load last.
 *
 * A script must be registered by a docroot-relative path (locale throws on
 * public://) and without attributes (core never aggregates a script that
 * has them).
 *
 * @group solo_utilities
 *
 * @license SPDX-License-Identifier: GPL-2.0-or-later
 */
#[Group('solo_utilities')]
#[RunTestsInSeparateProcesses]
class DynamicScriptLibraryTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'filter',
    'text',
    'node',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['system']);
    $this->container->get('module_installer')->install(['solo_utilities']);
    $this->container->get('theme_installer')->install(['solo']);
    $this->config('system.theme')->set('default', 'solo')->save();
    $this->config('solo.settings')
      ->set('custom_code.css_file', '#solo-page-wrapper { line-height: 1.4; }')
      ->set('custom_code.js_file', 'window.soloDynamicTest = 1;')
      ->set('custom_code.inline_css', '.solo-injector-test { color: red; }')
      ->save();
    $this->container->get('library.discovery')->clear();
  }

  /**
   * A public directory outside the docroot gets no script library.
   *
   * The test site's files are on vfs://, which no library path can name.
   */
  public function testNoScriptLibraryOutsideTheDocroot(): void {
    $library = $this->container->get('library.discovery')->getLibraryByName(ThemeLibraryRegistrar::EXTENSION, 'theme-script--solo');
    $this->assertFalse($library, 'No script library when the public path is a stream URL.');
  }

  /**
   * The typed stylesheet is aggregated and sits in the last group.
   */
  public function testStylesheetAggregatesInTheLastGroup(): void {
    $assets = AttachedAssets::createFromRenderArray([
      '#attached' => [
        'library' => ['solo_utilities/theme-settings--solo'],
      ],
    ]);
    $language = $this->container->get('language_manager')->getCurrentLanguage();
    $resolver = $this->container->get('asset.resolver');

    $css = $resolver->getCssAssets($assets, FALSE, $language);
    $sheets = array_values(array_filter($css, static fn (array $item): bool => str_contains((string) $item['data'], '/solo/solo/custom.')));
    $this->assertCount(1, $sheets);
    $this->assertTrue($sheets[0]['preprocess'], 'The typed stylesheet is aggregated.');
    $this->assertSame(ThemeLibraryRegistrar::GROUP, $sheets[0]['group'], 'The typed stylesheet loads after the theme stylesheets.');
  }

  /**
   * The CSS injector prints in the head on every page, never as a file.
   *
   * Checked on two builds, so it is not a one-response fallback.
   */
  public function testInjectorPrintsInTheHeadEveryTime(): void {
    $attacher = $this->container->get(AssetAttacher::class);
    $first = [];
    $attacher->attachGeneratedAssets($first, 'solo');
    $this->container->get('library.discovery')->clear();
    $second = [];
    $attacher->attachGeneratedAssets($second, 'solo');

    foreach ([$first, $second] as $build) {
      $heads = array_column($build['#attached']['html_head'] ?? [], 0, 1);
      $this->assertArrayHasKey('inline_css', $heads, 'The injector is a head tag.');
      $this->assertSame('style', $heads['inline_css']['#tag']);
      $this->assertSame('solo-css-injector', $heads['inline_css']['#attributes']['id']);
      $this->assertStringContainsString('.solo-injector-test{color:red', (string) $heads['inline_css']['#value']);
    }
    $library = $this->container->get('library.discovery')->getLibraryByName(ThemeLibraryRegistrar::EXTENSION, 'theme-settings--solo');
    $files = implode(' ', array_column($library['css'] ?? [], 'data'));
    $this->assertStringNotContainsString('/inline.', $files, 'No injector file in the library.');
    $this->assertStringContainsString('/custom.', $files, 'CSS dynamic stays a library file.');
  }

  /**
   * A closing style tag hidden by a comment is refused, not printed.
   *
   * Minifying removes the comment, so the check must see the minified text.
   */
  public function testInjectorRefusesStyleTagJoinedByMinify(): void {
    $this->config('solo.settings')->set('custom_code.inline_css', 'a{color:red}</sty/**/le><b>')->save();
    $build = [];
    $this->container->get(AssetAttacher::class)->attachGeneratedAssets($build, 'solo');

    $heads = array_column($build['#attached']['html_head'] ?? [], 0, 1);
    $this->assertArrayNotHasKey('inline_css', $heads, 'The box is refused.');
    foreach ($heads as $element) {
      $this->assertStringNotContainsStringIgnoringCase('</style', (string) ($element['#value'] ?? ''));
    }
  }

}
