<?php

declare(strict_types=1);

namespace Drupal\farm_rothamsted_dashboard\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Dashboard hook implementations for farm_rothamsted_dashboard.
 */
class DashboardHooks {

  /**
   * Constructs an DashboardHooks object.
   *
   * @param \Drupal\Core\Session\AccountProxyInterface $currentUser
   *   The current user.
   */
  public function __construct(
    protected AccountProxyInterface $currentUser,
  ) {}

  /**
   * Implements hook_farm_dashboard_groups().
   */
  #[Hook('farm_dashboard_groups')]
  public function farmDashboardGroups(): array {
    if (!$this->isOperator()) {
      $dash_groups = [
        'top' => [
          'rothamsted_user_studies' => [
            '#type' => 'details',
            '#open' => TRUE,
            '#title' => new TranslatableMarkup('My Studies'),
            '#weight' => 105,
            '#attributes' => [
              'class' => ['dashboard-pane'],
            ],
          ],
          'rothamsted_user_proposals' => [
            '#type' => 'details',
            '#open' => TRUE,
            '#title' => new TranslatableMarkup('My Proposals'),
            '#weight' => 110,
            '#attributes' => [
              'class' => ['dashboard-pane'],
            ],
          ],
        ],
      ];
    }
    else {
      $dash_groups = [
        'top' => [
          'rothamsted_all_active_studies' => [
            '#type' => 'details',
            '#open' => TRUE,
            '#title' => new TranslatableMarkup('All Active Studies'),
            '#weight' => 100,
            '#attributes' => [
              'class' => ['dashboard-pane'],
            ],
          ],
        ],
      ];
    }
    return $dash_groups;
  }

  /**
   * Implements hook_farm_dashboard_panes().
   */
  #[Hook('farm_dashboard_panes')]
  public function farmDashboardPanes(): array {
    if (!$this->isOperator()) {
      $dash_blocks = [
        'rothamsted_search' => [
          'block' => 'rothamsted_search',
          'title' => new TranslatableMarkup('Search'),
          'region' => 'top',
          'weight' => 100,
        ],
        'rothamsted_user_proposals' => [
          'block' => 'rothamsted_user_proposals',
          'region' => 'top',
          'group' => 'rothamsted_user_proposals',
        ],
        'rothamsted_user_studies' => [
          'block' => 'rothamsted_user_studies',
          'region' => 'top',
          'group' => 'rothamsted_user_studies',
        ],
      ];
    }
    else {
      $dash_blocks = [
        'rothamsted_search' => [
          'block' => 'rothamsted_search',
          'title' => new TranslatableMarkup('Search'),
          'region' => 'top',
          'weight' => 100,
        ],
        'rothamsted_all_active_studies' => [
          'block' => 'rothamsted_all_active_studies',
          'region' => 'top',
          'group' => 'rothamsted_all_active_studies',
        ],
      ];
    }
    return $dash_blocks;
  }

  /**
   * Implements hook_farm_dashboard_panes_alter().
   */
  #[Hook('farm_dashboard_panes_alter')]
  public function farmDashboardPanesAlter(array &$panes): void {
    $allowed_panes = [
      'rothamsted_search',
      'rothamsted_user_proposals',
      'rothamsted_user_studies',
      'rothamsted_all_active_studies',
      'dashboard_map',
    ];
    foreach (array_keys($panes) as $pane) {
      if (!in_array($pane, $allowed_panes)) {
        unset($panes[$pane]);
      }
    }
  }

  /**
   * Private function to check if user is an operator/farm manager.
   */
  private function isOperator(): bool {
    $operator_roles = [
      'rothamsted_operator_basic',
      'rothamsted_operator_advanced',
      'rothamsted_farm_manager',
      'rothamsted_data_admin',
    ];
    $user_roles = $this->currentUser->getRoles();
    return !empty(array_intersect($user_roles, $operator_roles));
  }

}
