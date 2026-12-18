<?php

declare(strict_types=1);

namespace Drupal\solo_utilities\Upgrade;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\layout_builder\InlineBlockUsageInterface;
use Drupal\solo_utilities\Migration\SoloClassMap;
use Drupal\solo_utilities\Migration\StoredClassMigrator;
use Drupal\solo_utilities\Theme\SoloThemeDetectionInterface;
use Psr\Log\LoggerInterface;

/**
 * The stored-settings steps that follow the Solo 1 to 2 settings migration.
 *
 * Two callers share them: their own post-updates, on a site that already had
 * this module, and hook_modules_installed, on a site where Solo's post-update
 * installs it (core marks a new module's post-updates as already run). Both
 * steps are idempotent, so running them twice changes nothing the second time.
 *
 * @internal
 */
final class PostMigrationSteps {

  /**
   * The lowest popup login z-index above the sidebar menu layer (5001).
   */
  public const POPUP_LOGIN_Z_INDEX_FLOOR = 5002;

  /**
   * The value a stored z-index below the floor is raised to.
   */
  public const POPUP_LOGIN_Z_INDEX_DEFAULT = 10000;

  /**
   * What hook_modules_installed did, kept for Solo's post-update to report.
   *
   * Held in memory for the one request that runs the install; nothing is
   * stored. NULL when the module was not installed in this request.
   */
  private ?string $installSummary = NULL;

  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly EntityFieldManagerInterface $entityFieldManager,
    private readonly SoloThemeDetectionInterface $detection,
    private readonly Connection $database,
    private readonly TimeInterface $time,
    private readonly FileSystemInterface $fileSystem,
    private readonly LoggerInterface $logger,
    private readonly ?InlineBlockUsageInterface $inlineBlockUsage = NULL,
  ) {}

  /**
   * The published list of Solo 1 to 2 renamed classes and ids.
   */
  public const CLASS_LIST_URL = 'https://git.drupalcode.org/project/solo/-/blob/2.0.x/docs/CLASS-MIGRATION.md';

  /**
   * Finds the Solo themes whose Dynamic JS the update leaves for a person.
   *
   * @return array<string, int>
   *   Solo 1 names found, keyed by theme.
   *
   * @throws \RuntimeException
   *   When the class map cannot be read.
   */
  public function checkDynamicJs(): array {
    // Not rewritten: a selector in a script can be built from strings, so a
    // rename could break it.
    $found = $this->storedClassMigrator()->dynamicJsFindings();
    if ($found !== []) {
      $this->logger->warning('@message', ['@message' => self::describeDynamicJs($found)]);
    }
    return $found;
  }

  /**
   * Describes the result of checkDynamicJs() in one sentence.
   *
   * @param array<string, int> $found
   *   The result of checkDynamicJs().
   */
  public static function describeDynamicJs(array $found): string {
    if ($found === []) {
      return 'Solo Dynamic JS: none.';
    }
    $themes = [];
    foreach ($found as $theme => $count) {
      $themes[] = $theme . ' (' . $count . ' Solo 1 name(s) found)';
    }
    return 'Solo Dynamic JS is not changed by the update. Check it for renamed classes and ids in: ' . implode(', ', $themes) . '. Renamed names: ' . self::CLASS_LIST_URL . ' . To list the lines: drush solo:migrate-classes THEME --stored.';
  }

  /**
   * The files Solo 1 wrote its Dynamic CSS and JS to, keyed by the setting.
   *
   * Solo 2 reads neither; it writes its own files under public://solo/<theme>/.
   */
  public const SOLO1_DYNAMIC_FILES = [
    'custom_code.css_file' => 'public://solo/css/solo-css-dynamic.css',
    'custom_code.js_file' => 'public://solo/js/solo-js-dynamic.js',
  ];

  /**
   * Deletes the Solo 1 Dynamic CSS and JS files that Solo 2 no longer reads.
   *
   * @return array{deleted: list<string>, kept: list<string>}
   *   The URIs deleted, and the URIs kept because no setting holds the code.
   */
  public function deleteSoloOneDynamicFiles(): array {
    $result = ['deleted' => [], 'kept' => []];
    // Deleted only while a theme setting holds its code; otherwise the file
    // is the only copy.
    foreach (self::SOLO1_DYNAMIC_FILES as $key => $uri) {
      if (!file_exists($uri)) {
        continue;
      }
      if (!$this->anyThemeHolds($key, (string) file_get_contents($uri))) {
        $result['kept'][] = $uri;
        continue;
      }
      $this->fileSystem->delete($uri);
      $result['deleted'][] = $uri;
    }
    return $result;
  }

  /**
   * Describes the result of deleteSoloOneDynamicFiles() in one sentence.
   *
   * @param array{deleted: list<string>, kept: list<string>} $result
   *   The result of deleteSoloOneDynamicFiles().
   */
  public static function describeSoloOneFiles(array $result): string {
    $message = 'Solo 1 Dynamic CSS/JS files deleted: ' . ($result['deleted'] === [] ? 'none' : implode(', ', $result['deleted'])) . '.';
    if ($result['kept'] !== []) {
      $message .= ' Kept, because no Solo theme setting holds the same code: ' . implode(', ', $result['kept']) . '. Paste that code into Global site > Custom code, then delete the file.';
    }
    return $message;
  }

  /**
   * Tells whether a Solo theme on disk holds this code in a setting.
   *
   * Only an exact match proves the file is not the only copy; run this before
   * any rename changes the setting.
   *
   * @param string $key
   *   The setting key.
   * @param string $code
   *   The file's content.
   */
  private function anyThemeHolds(string $key, string $code): bool {
    if (trim($code) === '') {
      return TRUE;
    }
    foreach ($this->detection->chainOnDisk() as $theme) {
      $value = $this->configFactory->get($theme . '.settings')->get($key);
      if (is_string($value) && trim($value) === trim($code)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Renames Solo 1 classes in the inline CSS setting of Solo and sub-themes.
   *
   * Reads custom_code.inline_css, so it must run after the settings
   * migration. Only this theme-owned setting changes; theme files, Block
   * Class, Views, text formats and content change only through
   * drush solo:migrate-classes, which reports before it writes.
   *
   * @return array{renamed: int, review: int}
   *   Lines renamed, and items left for a person to check.
   *
   * @throws \RuntimeException
   *   When the class map cannot be read; nothing was changed.
   */
  public function renameInlineCssClasses(): array {
    return self::countRows($this->storedClassMigrator()->inlineCss(TRUE));
  }

  /**
   * Renames Solo 1 classes and ids in the Dynamic CSS setting.
   *
   * Reads custom_code.css_file, so it must run after the settings migration.
   *
   * @return array{renamed: int, review: int}
   *   Lines renamed, and items left for a person to check.
   *
   * @throws \RuntimeException
   *   When the class map cannot be read; nothing was changed.
   */
  public function renameDynamicCssClasses(): array {
    return self::countRows($this->storedClassMigrator()->dynamicCss(TRUE));
  }

  /**
   * Builds the stored-settings migrator with a freshly read class map.
   *
   * @throws \RuntimeException
   *   When the class map cannot be read.
   */
  private function storedClassMigrator(): StoredClassMigrator {
    // The class map is a data file read on each call, as the drush command
    // does; a broken map file throws here, before any write.
    return new StoredClassMigrator(
      SoloClassMap::migrator(),
      $this->configFactory,
      $this->entityTypeManager,
      $this->entityFieldManager,
      $this->detection,
      $this->database,
      $this->time,
      $this->inlineBlockUsage,
    );
  }

  /**
   * Counts renamed lines and review notes in migrator rows.
   *
   * @param list<array{note: string}> $rows
   *   The rows a StoredClassMigrator method returned.
   *
   * @return array{renamed: int, review: int}
   *   Lines renamed, and items left for a person to check.
   */
  private static function countRows(array $rows): array {
    $renamed = count(array_filter($rows, static fn (array $row): bool => $row['note'] === ''));
    return ['renamed' => $renamed, 'review' => count($rows) - $renamed];
  }

  /**
   * Raises a stored popup login z-index that is below the sidebar menu layer.
   *
   * A value below the floor is set to the install default. A value at or
   * above the floor, a missing value and a non-numeric value are left alone.
   *
   * @return list<string>
   *   One "theme old-value" entry per theme changed.
   */
  public function raisePopupLoginZindex(): array {
    $changed = [];
    foreach (array_keys($this->detection->installedThemes()) as $theme) {
      $config = $this->configFactory->getEditable($theme . '.settings');
      if ($config->isNew()) {
        continue;
      }
      $value = $config->get('popup_login.z_index');
      if (is_numeric($value) && (int) $value < self::POPUP_LOGIN_Z_INDEX_FLOOR) {
        $config->set('popup_login.z_index', self::POPUP_LOGIN_Z_INDEX_DEFAULT)->save();
        $changed[] = $theme . ' ' . (int) $value;
      }
    }
    return $changed;
  }

  /**
   * Describes the result of a rename step in one sentence.
   *
   * @param array{renamed: int, review: int} $result
   *   The result of renameInlineCssClasses() or renameDynamicCssClasses().
   * @param string $setting
   *   The setting's name as the site owner sees it in the report.
   */
  public static function describeRename(array $result, string $setting = 'inline CSS'): string {
    $message = 'Solo ' . $setting . ': ' . $result['renamed'] . ' line(s) renamed.';
    if ($result['review'] > 0) {
      $message .= ' ' . $result['review'] . ' item(s) to check by hand: run drush solo:migrate-classes THEME --stored to list them.';
    }
    return $message;
  }

  /**
   * Describes the result of raisePopupLoginZindex() in one sentence.
   *
   * @param list<string> $changed
   *   The result of raisePopupLoginZindex().
   */
  public static function describeZindex(array $changed): string {
    return 'Solo popup login z-index raised to ' . self::POPUP_LOGIN_Z_INDEX_DEFAULT . ' where it was below ' . self::POPUP_LOGIN_Z_INDEX_FLOOR . ': ' . ($changed === [] ? 'none' : implode(', ', $changed)) . '.';
  }

  /**
   * Keeps the install-path summary for the update that triggered the install.
   *
   * @param string $summary
   *   The text Solo's post-update returns.
   */
  public function rememberInstallSummary(string $summary): void {
    $this->installSummary = $summary;
  }

  /**
   * Returns the install-path summary once, or NULL when there is none.
   */
  public function takeInstallSummary(): ?string {
    $summary = $this->installSummary;
    $this->installSummary = NULL;
    return $summary;
  }

}
