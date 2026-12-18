<?php

declare(strict_types=1);

namespace Drupal\Tests\solo_utilities\Kernel;

use Drupal\Core\File\FileSystemInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\solo_utilities\Upgrade\PostMigrationSteps;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * A 1.0.39 site that gets this module from Solo's post-update is fully moved.
 *
 * On a Solo 1.x site, Solo's post-update installs this module, and core marks
 * its post-updates as already run, so hook_modules_installed must run every
 * step.
 * Each assertion below goes red if it skips one.
 *
 * The site is built the way 1.0.39 left it: Solo installed (in core.extension
 * only, as Solo 2 cannot be installed without this module) and solo.settings
 * on its Solo 1 keys, written straight to config storage as a database from
 * 1.0.39 holds them: Solo 1 keys have no Solo 2 schema, and every save the
 * upgrade makes is still checked against the Solo 2 schema.
 *
 * @group solo_utilities
 *
 * @license SPDX-License-Identifier: GPL-2.0-or-later
 */
#[Group('solo_utilities')]
#[RunTestsInSeparateProcesses]
class InstallPathPostMigrationStepsTest extends KernelTestBase {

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

    // Solo as 1.0.39 left it: installed, with Solo 1 setting names.
    $extensions = $this->config('core.extension');
    $extensions->set('theme', ['solo' => 0] + ($extensions->get('theme') ?? []))->save();
    $this->container->get('theme_handler')->reset();
    $this->writeSoloOneSettings(1000);
  }

  /**
   * Solo 1 Dynamic CSS, with one id already on its Solo 2 name.
   */
  private const SOLO_ONE_DYNAMIC_CSS = "#page-wrapper { font-size: 0.95rem; }\n@media (min-width: 62rem) { #main-container-inner { grid-template-columns: 14fr 72fr 14fr; } }\n#solo-header { margin: 0; }";

  /**
   * Writes solo.settings on its Solo 1 keys, as a 1.0.39 database holds it.
   *
   * @param int $z_index
   *   The stored popup login z-index.
   */
  private function writeSoloOneSettings(int $z_index): void {
    $this->container->get('config.storage')->write('solo.settings', [
      'site_css_injector' => ".bottom-box { color: #333; }\n.not-a-solo-class { margin: 0; }",
      'site_css_dynamic' => self::SOLO_ONE_DYNAMIC_CSS,
      'popup_login_z_index' => $z_index,
    ]);
    $this->container->get('config.factory')->reset('solo.settings');
  }

  /**
   * Installing the module renames inline and Dynamic CSS, raises the z-index.
   */
  public function testInstallRunsTheStepsCoreMarksAsRun(): void {
    // Control: the fixture really is on Solo 1 names before the install.
    $this->assertSame(1000, $this->config('solo.settings')->get('popup_login_z_index'));
    $this->assertNull($this->config('solo.settings')->get('custom_code.inline_css'));

    $this->container->get('module_installer')->install(['solo_utilities']);

    $settings = $this->container->get('config.factory')->get('solo.settings');
    $css = $settings->get('custom_code.inline_css');
    $this->assertIsString($css, 'The settings migration moved the inline CSS to its Solo 2 key.');
    $this->assertStringContainsString('.solo-region-box--bottom', $css, 'The Solo 1 class in the inline CSS was renamed on the install path.');
    $this->assertStringNotContainsString('.bottom-box ', $css);
    $this->assertStringContainsString('.not-a-solo-class', $css, 'A class that is not Solo\'s is left alone.');
    $this->assertSame(10000, (int) $settings->get('popup_login.z_index'), 'A z-index below the sidebar menu layer was raised on the install path.');

    $dynamic = $settings->get('custom_code.css_file');
    $this->assertIsString($dynamic, 'The settings migration moved the Dynamic CSS to its Solo 2 key.');
    $this->assertStringContainsString('#solo-page-wrapper {', $dynamic, 'The Solo 1 id in the Dynamic CSS was renamed on the install path.');
    $this->assertStringContainsString('#solo-main-container-inner {', $dynamic, 'An id inside a media query was renamed too.');
    $this->assertStringNotContainsString('#page-wrapper', $dynamic);
    $this->assertStringContainsString('#solo-header {', $dynamic, 'An id already on its Solo 2 name is left alone.');
    $this->assertStringNotContainsString('solo-solo-', $dynamic, 'No id is prefixed twice.');
  }

  /**
   * Writes a Solo 1 Dynamic CSS or JS file, as Solo 1 left it in public://.
   *
   * @param string $key
   *   The setting key the file was written from.
   * @param string $code
   *   The file's content.
   */
  private function writeSoloOneDynamicFile(string $key, string $code): string {
    $uri = PostMigrationSteps::SOLO1_DYNAMIC_FILES[$key];
    $file_system = $this->container->get('file_system');
    $directory = $file_system->dirname($uri);
    $file_system->prepareDirectory($directory, FileSystemInterface::CREATE_DIRECTORY);
    file_put_contents($uri, $code);
    return $uri;
  }

  /**
   * The Solo 1 Dynamic CSS file goes when a setting holds the same code.
   *
   * The file holds the Solo 1 text; the install path renames the setting
   * after this check, so the match is made before any rename.
   */
  public function testInstallDeletesSoloOneFileWhenSettingHoldsTheCode(): void {
    $uri = $this->writeSoloOneDynamicFile('custom_code.css_file', self::SOLO_ONE_DYNAMIC_CSS);
    $this->assertFileExists($uri, 'Control: the Solo 1 file exists before the install.');

    $this->container->get('module_installer')->install(['solo_utilities']);

    $this->assertFileDoesNotExist($uri, 'The Solo 1 Dynamic CSS file was deleted on the install path.');
    $summary = \Drupal::service(PostMigrationSteps::class)->takeInstallSummary();
    $this->assertStringContainsString('Solo 1 Dynamic CSS/JS files deleted: ' . $uri . '.', (string) $summary);
  }

  /**
   * A Solo 1 file whose code no setting holds is kept: it is the only copy.
   */
  public function testPostUpdateKeepsSoloOneFileWhenNoSettingHoldsTheSameCode(): void {
    $this->container->get('module_installer')->install(['solo_utilities']);
    $this->container->get('config.factory')->getEditable('solo.settings')
      ->set('custom_code.css_file', '#solo-header { margin: 0; }')
      ->set('custom_code.js_file', "console.log('kept');")
      ->save();
    $css = $this->writeSoloOneDynamicFile('custom_code.css_file', '#page-wrapper { line-height: 1.4; }');
    $js = $this->writeSoloOneDynamicFile('custom_code.js_file', "console.log('only copy');");
    $this->container->get('module_handler')->loadInclude('solo_utilities', 'php', 'solo_utilities.post_update');

    $message = solo_utilities_post_update_remove_solo1_dynamic_files();

    $this->assertFileExists($css, 'Other code in the setting does not make the CSS file a copy.');
    $this->assertFileExists($js, 'Other code in the setting does not make the JS file a copy.');
    $this->assertStringContainsString('Kept, because no Solo theme setting holds the same code: ' . $css . ', ' . $js, $message);
  }

  /**
   * The update deletes the injector file Solo Utilities 2.0.0 wrote.
   */
  public function testPostUpdateDeletesInjectorFile(): void {
    $this->container->get('module_installer')->install(['solo_utilities']);
    $this->config('system.theme')->set('default', 'solo')->save();
    $uri = 'public://solo/solo/inline.0123456789.css';
    $directory = 'public://solo/solo';
    $this->container->get('file_system')->prepareDirectory($directory, FileSystemInterface::CREATE_DIRECTORY);
    file_put_contents($uri, 'a{color:red}');
    $this->container->get('module_handler')->loadInclude('solo_utilities', 'php', 'solo_utilities.post_update');

    solo_utilities_post_update_remove_solo1_dynamic_files();

    $this->assertFileDoesNotExist($uri);
  }

  /**
   * A Solo 1 JS file goes when a setting holds the same code.
   */
  public function testPostUpdateDeletesSoloOneJsFileWhenSettingHoldsTheCode(): void {
    $this->container->get('module_installer')->install(['solo_utilities']);
    $code = "console.log('copy');\n";
    $this->container->get('config.factory')->getEditable('solo.settings')->set('custom_code.js_file', $code)->save();
    $uri = $this->writeSoloOneDynamicFile('custom_code.js_file', $code);
    $this->container->get('module_handler')->loadInclude('solo_utilities', 'php', 'solo_utilities.post_update');

    $message = solo_utilities_post_update_remove_solo1_dynamic_files();

    $this->assertFileDoesNotExist($uri);
    $this->assertStringContainsString('deleted: ' . $uri . '.', $message);
  }

  /**
   * Dynamic JS is never rewritten, and the update names it with the list link.
   */
  public function testPostUpdateWarnsAboutDynamicJsAndLeavesIt(): void {
    $this->container->get('module_installer')->install(['solo_utilities']);
    $js = "document.querySelector('#page-wrapper');";
    $this->container->get('config.factory')->getEditable('solo.settings')->set('custom_code.js_file', $js)->save();
    $this->container->get('module_handler')->loadInclude('solo_utilities', 'php', 'solo_utilities.post_update');

    $message = solo_utilities_post_update_warn_dynamic_js();

    $this->assertSame($js, $this->container->get('config.factory')->get('solo.settings')->get('custom_code.js_file'), 'Dynamic JS is left as typed.');
    $this->assertStringContainsString('solo (1 Solo 1 name(s) found)', $message);
    $this->assertStringContainsString(PostMigrationSteps::CLASS_LIST_URL, $message);

    $this->container->get('config.factory')->getEditable('solo.settings')->set('custom_code.js_file', '')->save();
    $this->assertSame('Solo Dynamic JS: none.', solo_utilities_post_update_warn_dynamic_js(), 'No Dynamic JS, no warning.');
  }

  /**
   * The update renames Solo 1 ids in Dynamic CSS on a site with Solo 2 keys.
   */
  public function testPostUpdateRenamesDynamicCssOnUpdatedSite(): void {
    $this->container->get('module_installer')->install(['solo_utilities']);
    // Solo 2 keys with Solo 1 ids in the stored CSS.
    $this->container->get('config.factory')->getEditable('solo.settings')
      ->set('custom_code.css_file', "#page-wrapper { line-height: 1.4; }")
      ->save();
    $this->container->get('module_handler')->loadInclude('solo_utilities', 'php', 'solo_utilities.post_update');

    $message = solo_utilities_post_update_rename_classes_in_dynamic_css();

    $this->assertSame('#solo-page-wrapper { line-height: 1.4; }', $this->container->get('config.factory')->get('solo.settings')->get('custom_code.css_file'));
    $this->assertStringContainsString('Solo Dynamic CSS: 1 line(s) renamed.', $message);
    $this->assertStringContainsString('Solo Dynamic CSS: 0 line(s) renamed.', solo_utilities_post_update_rename_classes_in_dynamic_css(), 'A second run changes nothing.');
  }

  /**
   * A z-index at or above the floor is never changed on the install path.
   */
  public function testInstallKeepsZindexAboveTheFloor(): void {
    $this->writeSoloOneSettings(6000);

    $this->container->get('module_installer')->install(['solo_utilities']);

    $this->assertSame(6000, (int) $this->container->get('config.factory')->get('solo.settings')->get('popup_login.z_index'));
  }

  /**
   * The install leaves the summary Solo's post-update returns to the owner.
   */
  public function testInstallLeavesSummaryWithTheCounts(): void {
    $this->container->get('module_installer')->install(['solo_utilities']);

    // The module installer rebuilds the container; read the live one.
    $steps = \Drupal::service(PostMigrationSteps::class);
    $summary = $steps->takeInstallSummary();
    $this->assertIsString($summary, 'The install path left a summary for the post-update to return.');
    $this->assertStringContainsString('Solo settings checked for', $summary);
    $this->assertStringContainsString('changed for 1: solo', $summary, 'The theme whose settings changed is named.');
    $this->assertStringContainsString('Solo inline CSS: 1 line(s) renamed.', $summary, 'The renamed class count is reported.');
    $this->assertStringContainsString('raised to 10000 where it was below 5002: solo 1000.', $summary, 'The raised z-index theme is reported.');
    $this->assertStringContainsString('Solo Dynamic CSS: 2 line(s) renamed.', $summary, 'The renamed Dynamic CSS lines are reported.');
    $this->assertNull($steps->takeInstallSummary(), 'The summary is handed over once.');
  }

}
