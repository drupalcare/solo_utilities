<?php

declare(strict_types=1);

namespace Drupal\Tests\solo_utilities\Unit;

use Drupal\Core\Site\Settings;
use Drupal\Tests\UnitTestCase;
use Drupal\solo_utilities\Css\ThemeAssetFiles;
use Drupal\solo_utilities\Css\ThemeCssBuilder;
use Drupal\solo_utilities\Css\ThemeLibraryRegistrar;
use Drupal\solo_utilities\Theme\SoloThemeDetectionInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * The typed script is registered by a docroot path, and only then.
 *
 * Locale throws on a script path with a colon (HTTP 500 on every page), and
 * the library parser prefixes a bare relative path with the module folder.
 *
 * @group solo_utilities
 *
 * @license SPDX-License-Identifier: GPL-2.0-or-later
 */
#[Group('solo_utilities')]
class ScriptPathTest extends UnitTestCase {

  /**
   * Public file paths and the script path each gives.
   *
   * @return array<string, array{string, string|null}>
   *   The public path setting and the expected script path.
   */
  public static function publicPaths(): array {
    return [
      'relative' => ['sites/default/files', '/sites/default/files/solo/solo/custom.0123456789.js'],
      'trailing slash' => ['sites/x/files/', '/sites/x/files/solo/solo/custom.0123456789.js'],
      'absolute, outside the docroot' => ['/var/files', NULL],
      'stream URL' => ['vfs://root/files', NULL],
    ];
  }

  /**
   * The script path follows the public path, or is refused.
   */
  #[DataProvider('publicPaths')]
  public function testScriptPath(string $public, ?string $expected): void {
    new Settings(['file_public_path' => $public]);
    $registrar = new ThemeLibraryRegistrar(
      // Final classes; scriptPath() reads neither.
      (new \ReflectionClass(ThemeCssBuilder::class))->newInstanceWithoutConstructor(),
      (new \ReflectionClass(ThemeAssetFiles::class))->newInstanceWithoutConstructor(),
      $this->createMock(SoloThemeDetectionInterface::class),
    );
    $this->assertSame($expected, $registrar->scriptPath('public://solo/solo/custom.0123456789.js'));
  }

  /**
   * Only the generated script moves to the last group.
   */
  public function testOnlyTheGeneratedScriptMoves(): void {
    new Settings(['file_public_path' => 'sites/default/files']);
    $files = (new \ReflectionClass(ThemeAssetFiles::class))->newInstanceWithoutConstructor();
    $registrar = new ThemeLibraryRegistrar(
      (new \ReflectionClass(ThemeCssBuilder::class))->newInstanceWithoutConstructor(),
      $files,
      $this->createMock(SoloThemeDetectionInterface::class),
    );
    $generated = 'sites/default/files/solo/solo_sub/custom.0123456789.js';
    $other = 'sites/default/files/solo/solo/other.0123456789.js';
    $javascript = [
      $generated => ['data' => $generated, 'group' => 100],
      'themes/solo/js/solo.js' => ['data' => 'themes/solo/js/solo.js', 'group' => 100],
      $other => ['data' => $other, 'group' => 100],
    ];

    $registrar->moveScriptAfterThemes($javascript);

    $this->assertSame(ThemeLibraryRegistrar::GROUP, $javascript[$generated]['group']);
    $this->assertSame(100, $javascript['themes/solo/js/solo.js']['group'], 'Control: a theme script stays.');
    $this->assertSame(100, $javascript[$other]['group'], 'Control: another file in the folder stays.');
    $this->assertTrue($files->isGeneratedScript('/' . $generated), 'The library form, with a leading slash, matches too.');
  }

}
