<?php

declare(strict_types=1);

namespace Drupal\solo_utilities\Feature;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Session\AccountInterface;

/**
 * Attaches the admin bar offset script only when an admin bar can be there.
 *
 * Core Toolbar and core Navigation draw a fixed bar at the top of the window
 * for users who may use them. The sticky main menu must stick below that bar
 * (#3648184). The script that measures the bar is attached only when one of
 * those modules is enabled and the current user has its permission, so
 * visitors never download it. Gin's toolbar is a skin of these two modules.
 *
 * @internal
 */
final class AdminBarOffset {

  /**
   * The library that measures the bar and publishes --solo-offset-top.
   */
  public const LIBRARY = 'solo/component-admin-offset';

  /**
   * The modules that draw a top admin bar, with the permission that shows it.
   */
  private const BARS = [
    'toolbar' => 'access toolbar',
    'navigation' => 'access navigation',
  ];

  public function __construct(
    private readonly ModuleHandlerInterface $moduleHandler,
    private readonly AccountInterface $currentUser,
  ) {}

  /**
   * Attaches the library when the current user can have a top admin bar.
   *
   * @param array<mixed> $variables
   *   The html template variables.
   */
  public function preprocess(array &$variables): void {
    // The module list is fixed for a built container, so only the
    // permissions vary the answer.
    $cache = CacheableMetadata::createFromRenderArray($variables)->addCacheContexts(['user.permissions']);
    if ($this->hasAdminBar()) {
      $variables['#attached']['library'][] = self::LIBRARY;
    }
    $cache->applyTo($variables);
  }

  /**
   * Whether a module that draws a top admin bar is on and the user may use it.
   */
  public function hasAdminBar(): bool {
    foreach (self::BARS as $module => $permission) {
      if ($this->moduleHandler->moduleExists($module) && $this->currentUser->hasPermission($permission)) {
        return TRUE;
      }
    }
    return FALSE;
  }

}
