<?php

declare(strict_types=1);

namespace Drupal\Tests\solo_utilities\Unit;

use Drupal\Component\Serialization\Yaml;
use Drupal\Core\Form\FormState;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\solo_utilities\Form\ThemeSettings\ContrastValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * A contrast warning names only the color scheme the site uses.
 *
 * Issue #3647798: a site with one region color of its own was warned about
 * dozens of schemes it did not use. The form state here holds the two
 * color_scheme values as SettingsFormValidator::storeSchemeName() leaves them
 * before it calls the contrast check.
 *
 * @group solo_utilities
 *
 * @license SPDX-License-Identifier: GPL-2.0-or-later
 */
#[Group('solo_utilities')]
class ContrastValidatorTest extends UnitTestCase {

  /**
   * The directory holding this test's schemes.
   */
  private string $directory;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->directory = sys_get_temp_dir() . '/solo_schemes_' . bin2hex(random_bytes(6));
    mkdir($this->directory);
    foreach (['light' => '#ffffff', 'dark' => '#000000', 'night' => '#050505'] as $name => $background) {
      file_put_contents($this->directory . '/solo-' . $name . '.yml', Yaml::encode([
        'id' => 'solo-' . $name,
        'name' => 'Scheme ' . $name,
        'palette' => ['--sc-main-container-bg' => $background],
      ]));
    }
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    array_map('unlink', glob($this->directory . '/*.yml') ?: []);
    rmdir($this->directory);
    parent::tearDown();
  }

  /**
   * The chosen scheme, and the schemes a warning about black text may not name.
   *
   * @return array<string, array{string, string, list<string>}>
   *   The stored category, the stored name and the unused schemes.
   */
  public static function unusedSchemes(): array {
    return [
      'chosen scheme passes' => ['white', 'solo-light', ['Scheme dark', 'Scheme night']],
      'chosen scheme fails, another fails too' => ['dark', 'solo-dark', ['Scheme night']],
      // None keeps the stored name, and no scheme is loaded.
      'no scheme' => ['none', 'solo-dark', ['Scheme dark', 'Scheme night']],
    ];
  }

  /**
   * No warning names a scheme the site does not use.
   *
   * @param string $category
   *   The stored scheme category.
   * @param string $name
   *   The stored scheme name.
   * @param list<string> $unused
   *   The scheme names no warning may hold.
   */
  #[DataProvider('unusedSchemes')]
  public function testWarningNamesNoUnusedScheme(string $category, string $name, array $unused): void {
    $warnings = implode("\n", $this->warnings($category, $name, ['text' => '#000000']));
    foreach ($unused as $scheme) {
      $this->assertStringNotContainsString($scheme, $warnings, sprintf('The warning names "%s", which this site does not use.', $scheme));
    }
  }

  /**
   * A failing scheme that an enabled Color Schemes Rule loads is named too.
   */
  public function testWarningNamesFailingRuleScheme(): void {
    foreach (['white', 'none'] as $category) {
      $warnings = $this->check($this->formState($category, 'solo-light', ['text' => '#000000']), ['solo-dark']);
      $this->assertCount(1, $warnings);
      $this->assertStringContainsString('Scheme dark', $warnings[0]);
      $this->assertStringNotContainsString('Scheme night', $warnings[0]);
    }
  }

  /**
   * Control: a chosen scheme that fails is still named.
   */
  public function testWarningNamesFailingChosenScheme(): void {
    $warnings = $this->warnings('dark', 'solo-dark', ['text' => '#000000']);
    $this->assertCount(1, $warnings);
    $this->assertStringContainsString('Scheme dark', $warnings[0]);
  }

  /**
   * Control: two colors set by the user are still an error.
   */
  public function testTwoFailingColorsAreAnError(): void {
    $form_state = $this->formState('white', 'solo-light', ['text' => '#000000', 'background' => '#111111']);
    $this->check($form_state);
    $this->assertArrayHasKey('regions][content][colors][text', $form_state->getErrors());
  }

  /**
   * Runs the check and returns its warnings.
   *
   * @param string $category
   *   The stored scheme category.
   * @param string $name
   *   The stored scheme name.
   * @param array<string, string> $colors
   *   The colors of the content region.
   *
   * @return list<string>
   *   The warnings.
   */
  private function warnings(string $category, string $name, array $colors): array {
    return $this->check($this->formState($category, $name, $colors));
  }

  /**
   * Builds a submitted form state.
   *
   * @param string $category
   *   The stored scheme category.
   * @param string $name
   *   The stored scheme name.
   * @param array<string, string> $colors
   *   The colors of the content region.
   */
  private function formState(string $category, string $name, array $colors): FormState {
    $form_state = new FormState();
    $complete_form = [];
    $form_state->setCompleteForm($complete_form);
    $form_state->setValues([
      'color_scheme' => ['category' => $category, 'name' => $name],
      'regions' => ['content' => ['colors' => $colors]],
    ]);
    return $form_state;
  }

  /**
   * Runs the check on a form state.
   *
   * @param \Drupal\Core\Form\FormState $form_state
   *   The form state.
   * @param list<string> $rule_schemes
   *   The schemes of the enabled Color Schemes Rules.
   *
   * @return list<string>
   *   The warnings.
   */
  private function check(FormState $form_state, array $rule_schemes = []): array {
    $warnings = [];
    $messenger = $this->createStub(MessengerInterface::class);
    $messenger->method('addWarning')->willReturnCallback(static function ($message) use (&$warnings, $messenger) {
      $warnings[] = (string) $message;
      return $messenger;
    });
    $validator = new ContrastValidator();
    $validator->setStringTranslation($this->getStringTranslationStub());
    $validator->validateForm($form_state, $messenger, $this->directory, $rule_schemes);
    return $warnings;
  }

}
