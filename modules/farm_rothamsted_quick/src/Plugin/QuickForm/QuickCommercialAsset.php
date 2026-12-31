<?php

declare(strict_types=1);

namespace Drupal\farm_rothamsted_quick\Plugin\QuickForm;

use Drupal\Component\Utility\NestedArray;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\asset\Entity\AssetInterface;
use Drupal\farm_quick\Attribute\QuickForm;
use Drupal\farm_quick\Plugin\QuickForm\QuickFormBase;
use Drupal\farm_quick\Traits\QuickAssetTrait;
use Drupal\farm_quick\Traits\QuickLogTrait;
use Drupal\farm_rothamsted\Traits\QuickFileTrait;
use Drupal\farm_rothamsted_quick\Traits\QuickTaxonomyOptionsTrait;
use Drupal\taxonomy\TermInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Commercial asset quick form.
 */
#[QuickForm(
  id: 'commercial_asset',
  label: new TranslatableMarkup('Commercial Plant Assets'),
  description: new TranslatableMarkup('Create commercial plant assets.'),
  helpText: new TranslatableMarkup('Use this form to create commercial plant assets.'),
  permissions: [
    'create plant asset',
  ],
)]
class QuickCommercialAsset extends QuickFormBase {

  use QuickAssetTrait;
  use QuickFileTrait;
  use QuickLogTrait;
  use QuickTaxonomyOptionsTrait;

  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected AccountInterface $currentUser,
    protected RequestStack $requestStack,
  ) {
    parent::__construct(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $entityTypeManager,
      $currentUser,
    );
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state) {

    // Field/location.
    $form['location'] = [
      '#type' => 'entity_autocomplete',
      '#title' => new TranslatableMarkup('Field/Location'),
      '#description' => new TranslatableMarkup('The field in which the asset is planted. If the area is not present in the list, it can be added as a new land asset.'),
      '#target_type' => 'asset',
      '#selection_handler' => 'views',
      '#selection_settings' => [
        'view' => [
          'view_name' => 'rothamsted_quick_location_reference',
          'display_name' => 'entity_reference',
          'arguments' => [],
        ],
        'match_operator' => 'CONTAINS',
      ],
      '#tags' => TRUE,
      '#required' => TRUE,
    ];

    // Drilling year.
    $drilling_options = $this->getChildTermOptionsByName('season', 'Drilling year');
    $tags_identifier = 'drilling_year';
    $form['drilling_year'] = [
      '#type' => 'select_tagify',
      '#title' => new TranslatableMarkup('Drilling year'),
      '#description' => new TranslatableMarkup('The season in which the assets is planted. This can be expanded by adding child terms to the "Drilling year" term in the Seasons Taxonomy'),
      '#placeholder' => new TranslatableMarkup('Start typing to search available options...'),
      '#options' => $drilling_options,
      '#required' => TRUE,
      '#mode' => 'select',
      '#identifier' => $tags_identifier,
      '#attributes' => [
        'class' => [$tags_identifier],
      ],
    ];

    // Harvest year.
    $harvest_options = $this->getChildTermOptionsByName('season', 'Harvest year');
    $tags_identifier = 'harvest_year';
    $form['harvest_year'] = [
      '#type' => 'select_tagify',
      '#title' => new TranslatableMarkup('Harvest year'),
      '#description' => new TranslatableMarkup('The year in which the asset will be harvested. This can be expanded by adding child terms to the "Harvest year" term in the Seasons Taxonomy.'),
      '#placeholder' => new TranslatableMarkup('Start typing to search available options...'),
      '#options' => $harvest_options,
      '#required' => TRUE,
      '#mode' => 'select',
      '#identifier' => $tags_identifier,
      '#attributes' => [
        'class' => [$tags_identifier],
      ],
    ];

    // Crop type.
    $form['crop'] = $this->buildInlineWrapper();
    $crop_type_options = $this->getTermTreeOptions('plant_type', 0, 1);
    $tags_identifier = 'crop';
    $form['crop']['crop'] = [
      '#type' => 'select_tagify',
      '#title' => new TranslatableMarkup('Crop(s)'),
      '#description' => new TranslatableMarkup('The crop(s) being drilled. This can be expanded in the Plant Types taxonomy.'),
      '#placeholder' => new TranslatableMarkup('Start typing to search available options...'),
      '#options' => $crop_type_options,
      '#required' => TRUE,
      '#ajax' => [
        'callback' => [$this, 'cropVarietyCallback'],
        'event' => 'change',
        'wrapper' => 'crop-variety-wrapper',
      ],
      '#mode' => 'select',
      '#identifier' => $tags_identifier,
      '#attributes' => [
        'class' => [$tags_identifier],
      ],
    ];

    // Crop variety.
    $crop_variety_options = NestedArray::getValue($form_state->getStorage(), ['plant_type']) ?? [];
    if ($crop_id = $form_state->getValue('crop')) {
      $crop_variety_options = $this->getTermTreeOptions('plant_type', (int) $crop_id);
      NestedArray::setValue($form_state->getStorage(), ['plant_type'], $crop_variety_options);
    }
    $tags_identifier = 'plant_type';
    $form['crop']['plant_type'] = [
      '#type' => 'select_tagify',
      '#title' => new TranslatableMarkup('Variety(s)'),
      '#description' => new TranslatableMarkup('The variety(s) being planted. To select more than one option on a desktop PC hold down the CTRL button on and select multiple.'),
      '#placeholder' => new TranslatableMarkup('Start typing to search available options...'),
      '#options' => $crop_variety_options,
      '#multiple' => TRUE,
      '#default_value' => [],
      '#mode' => '',
      '#identifier' => $tags_identifier,
      '#attributes' => [
        'class' => [$tags_identifier],
      ],
      '#prefix' => '<div id="crop-variety-wrapper">',
      '#suffix' => '</div>',
    ];

    // Plant asset name.
    // Provide a checkbox to allow customizing this. Otherwise it will be
    // automatically generated on submission.
    $form['custom_name'] = [
      '#type' => 'checkbox',
      '#title' => new TranslatableMarkup('Customize plant asset name'),
      '#description' => new TranslatableMarkup('The name of the commercial crop asset. Defaults to: "[Harvest year] [Location]: [Crop] ([Variety])"'),
      '#default_value' => FALSE,
      '#ajax' => [
        'callback' => [$this, 'plantNameCallback'],
        'wrapper' => 'plant-name',
      ],
    ];
    $form['name_wrapper'] = [
      '#type' => 'container',
      '#attributes' => ['id' => 'plant-name'],
    ];
    if ($form_state->getValue('custom_name', FALSE)) {
      $form['name_wrapper']['name'] = [
        '#type' => 'textfield',
        '#title' => new TranslatableMarkup('Plant asset name'),
        '#maxlength' => 255,
        '#default_value' => $this->generatePlantName($form_state),
        '#required' => TRUE,
      ];
    }

    // Associated files.
    $form['file'] = [
      '#type' => 'managed_file',
      '#title' => new TranslatableMarkup('Associated files'),
      '#description' => new TranslatableMarkup('The option to upload one or more files relating to this plant asset.'),
      '#upload_location' => $this->getFileUploadLocation('asset', 'plant', 'file'),
      '#upload_validators' => [
        'FileExtension' => [
          'extensions' => self::$validFileExtensions,
        ],
      ],
      '#multiple' => TRUE,
      '#extended' => TRUE,
    ];

    // Asset notes.
    $form['notes'] = [
      '#type' => 'text_format',
      '#title' => new TranslatableMarkup('Notes'),
      '#description' => new TranslatableMarkup('Any additional notes, not captured above.'),
      '#format' => 'default',
    ];

    return $form;
  }

  /**
   * Ajax callback for plant name field.
   */
  public function plantNameCallback(array $form, FormStateInterface $form_state) {
    return $form['name_wrapper'];
  }

  /**
   * Ajax callback for the crop variety field.
   */
  public function cropVarietyCallback(array $form, FormStateInterface $form_state) {
    return $form['crop']['plant_type'];
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {

    // If a custom plant name was provided, use that. Otherwise generate one.
    $plant_name = $this->generatePlantName($form_state);
    if (!empty($form_state->getValue('custom_name', FALSE)) && $form_state->hasValue('name')) {
      $plant_name = $form_state->getValue('name');
    }

    // For the plant_type use the crop unless the variety is specified.
    $plant_type = [$form_state->getValue('crop')];
    if ($variety = $form_state->getValue('plant_type')) {
      $plant_type = array_merge($plant_type, $variety);
    }

    // Start an array of asset data.
    $asset_data = [
      'type' => 'plant',
      'name' => $plant_name,
      'plant_type' => $plant_type,
      'season' => [$form_state->getValue('drilling_year'), $form_state->getValue('harvest_year')],
      'file' => $form_state->getValue('file', []),
      'notes' => $form_state->getValue('notes'),
    ];

    // If multiple files are uploaded than use the 'fids' key.
    $fids = $form_state->getValue('file');
    if (!empty($fids) && is_array($fids)) {
      $fids = $fids['fids'];
    }
    $asset_data['file'] = $fids;

    // Create the asset.
    $asset = $this->createAsset($asset_data);
    $asset->save();

    // Get the location name.
    $location_names = [];
    if ($location_ids = array_column($form_state->getValue('location', []), 'target_id')) {
      if ($locations = $this->entityTypeManager->getStorage('asset')->loadMultiple($location_ids)) {
        $location_names = array_map(function (AssetInterface $location) {
          return $location->label();
        }, $locations);
      }
    }

    // Assign the asset's location.
    $locations = $form_state->getValue('location');
    $log = $this->createLog([
      'type' => 'activity',
      'name' => new TranslatableMarkup('Move @asset to @location', ['@asset' => $asset->label(), '@location' => implode(', ', $location_names)]),
      'asset' => $asset,
      'location' => $locations,
      'is_movement' => TRUE,
      'status' => 'done',
    ]);
    $log->save();

    // Handle redirect to asset view page while preserving original destination.
    // @phpstan-ignore if.alwaysTrue
    if ($asset) {

      // Build URL to the quick form.
      $quick_id = $this->getQuickId();
      $quick_form_url = Url::fromRoute("farm.quick.$quick_id")->setAbsolute()->toString();

      // If there is a destination in the request add a message with a link to
      // go back. This would happen when creating a log from the plots view.
      $request = $this->requestStack->getCurrentRequest();
      if ($destination = $request->query->get('destination')) {
        // Include both links: quick form and previous page.
        $this->messenger()->addStatus(new TranslatableMarkup('Return to <a href="@quick_form">quick form</a> or <a href="@destination">previous page</a>.', [
          '@quick_form' => $quick_form_url,
          '@destination' => $destination,
        ]));

        // Remove destination from request to allow our redirect to work.
        $request->query->remove('destination');
      }

      // Just include link to quick form.
      else {
        $this->messenger()->addStatus(new TranslatableMarkup('Return to <a href="@quick_form">quick form</a>.', [
          '@quick_form' => $quick_form_url,
        ]));
      }

      // Set redirect to the log view.
      $form_state->setRedirectUrl($asset->toUrl());
    }
  }

  /**
   * Generate plant asset name.
   *
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state object.
   *
   * @return string
   *   Returns a plant asset name string.
   */
  protected function generatePlantName(FormStateInterface $form_state) {

    // Get the harvest year name. This is a season taxonomy term.
    $season_name = '';
    if ($season = $form_state->getValue('harvest_year')) {
      $season_term = $this->entityTypeManager->getStorage('taxonomy_term')->load($season);
      $season_label = $season_term->label();

      // Remove "Harvest year:" prefix.
      $parts = explode(':', $season_label);
      $season_name = $season_label;
      if (count($parts) == 2) {
        $season_name = trim($parts[1]);
      }
    }

    // Get the crop/variety names.
    $crop_name = '';
    if ($crop_id = $form_state->getValue('crop')) {
      if ($crop = $this->entityTypeManager->getStorage('taxonomy_term')->load($crop_id)) {
        $crop_name = $crop->label();
      }
    }

    // Get the variety names.
    $variety_names = [];
    if ($variety_ids = $form_state->getValue('plant_type')) {
      if ($varieties = $this->entityTypeManager->getStorage('taxonomy_term')->loadMultiple($variety_ids)) {
        $variety_names = array_map(function (TermInterface $variety) {
          return $variety->label();
        }, $varieties);
      }
    }

    // Get the location name.
    $location_names = [];
    if ($location_ids = array_column($form_state->getValue('location') ?? [], 'target_id')) {
      if ($locations = $this->entityTypeManager->getStorage('asset')->loadMultiple($location_ids)) {
        $location_names = array_map(function (AssetInterface $location) {
          return $location->label();
        }, $locations);
      }
    }

    // Generate the plant name.
    $name_parts = [
      'season' => $season_name,
      'location' => implode(' ', $location_names) . ':',
      'crop' => $crop_name,
      // If no variety is selected don't include parenthesis.
      'variety' => empty($variety_names) ? '' : '(' . implode(', ', $variety_names) . ')',
    ];
    $priority_keys = ['season', 'location', 'crop', 'variety'];
    return $this->prioritizedString($name_parts, $priority_keys, 255, '...)');
  }

  /**
   * Helper function to build an inline wrapper container.
   *
   * @return array
   *   An inline wrapper render array.
   */
  protected function buildInlineWrapper(): array {
    return [
      '#type' => 'container',
      '#attributes' => [
        'style' => ['display: flex; flex-wrap: wrap; column-gap: 2em;'],
      ],
    ];
  }

}
