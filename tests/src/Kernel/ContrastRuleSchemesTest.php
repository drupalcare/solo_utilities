<?php

declare(strict_types=1);

namespace Drupal\Tests\solo_utilities\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\KernelTests\KernelTestBase;
use Drupal\solo_utilities\Entity\ColorSchemesRule;
use Drupal\solo_utilities\Form\ThemeSettings\SettingsFormValidator;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The settings form checks contrast against the enabled rules' schemes.
 *
 * Uses Solo's real scheme files; the theme only has to be on disk.
 *
 * @group solo_utilities
 *
 * @license SPDX-License-Identifier: GPL-2.0-or-later
 */
#[Group('solo_utilities')]
#[RunTestsInSeparateProcesses]
class ContrastRuleSchemesTest extends KernelTestBase {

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
    'path_alias',
    'solo_utilities',
  ];

  /**
   * Black text warns about the enabled rule's dark scheme and no other.
   */
  public function testOnlyEnabledRulesAreChecked(): void {
    // Both schemes have a black content background.
    foreach (['solo-eclipse-noir' => TRUE, 'solo-nightfall-paris' => FALSE] as $scheme => $status) {
      ColorSchemesRule::create([
        'id' => str_replace('-', '_', $scheme),
        'label' => $scheme,
        'status' => $status,
        'predefined_theme' => $scheme,
        'theme_category' => 'dark',
        // Saving also checks these values against the config schema.
        'conditions' => [
          'request_path' => [
            'id' => 'request_path',
            'negate' => FALSE,
            'pages' => '/node/*',
          ],
        ],
      ])->save();
    }

    $form = [];
    $form_state = new FormState();
    $form_state->setCompleteForm($form);
    $form_state->addBuildInfo('args', ['solo']);
    $form_state->setValues([
      'color_scheme' => ['name' => 'none'],
      'regions' => ['content' => ['colors' => ['text' => '#000000']]],
    ]);
    $this->container->get(SettingsFormValidator::class)->validate($form, $form_state);

    $warnings = array_map('strval', $this->container->get('messenger')->messagesByType('warning'));
    $warnings = array_values(array_filter($warnings, static fn (string $warning): bool => str_contains($warning, 'contrast')));
    $this->assertCount(1, $warnings);
    $this->assertStringContainsString('Eclipse Noir', $warnings[0]);
    $this->assertStringNotContainsString('Nightfall Paris', $warnings[0]);
  }

}
