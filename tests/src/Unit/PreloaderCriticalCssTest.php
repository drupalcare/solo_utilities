<?php

declare(strict_types=1);

namespace Drupal\Tests\solo_utilities\Unit;

use Drupal\solo_utilities\Asset\AssetAttacher;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * The critical CSS of the preloader leaves its exit transition alone.
 *
 * It is outside the cascade layers, so it wins over Solo's stylesheet.
 *
 * @license SPDX-License-Identifier: GPL-2.0-or-later
 *
 * @group solo_utilities
 */
#[Group('solo_utilities')]
class PreloaderCriticalCssTest extends UnitTestCase {

  /**
   * Opacity and visibility are set only while the overlay is not leaving.
   */
  public function testHiddenOverlayIsNotForcedVisible(): void {
    $css = (new \ReflectionClass(AssetAttacher::class))->getConstant('PRELOADER_CRITICAL_CSS');
    $this->assertIsString($css);
    preg_match_all('/#solo-preloader(\S*?)\{([^}]*)\}/', $css, $rules, PREG_SET_ORDER);
    $setting = array_filter($rules, static fn(array $rule): bool => (bool) preg_match('/(^|;)(opacity|visibility):/', $rule[2]));
    $this->assertSame([':not(.solo-preloader--hidden)'], array_column($setting, 1));
  }

}
