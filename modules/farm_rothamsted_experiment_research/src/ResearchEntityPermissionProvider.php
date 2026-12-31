<?php

declare(strict_types=1);

namespace Drupal\farm_rothamsted_experiment_research;

use Drupal\Core\DependencyInjection\ClassResolverInterface;
use Drupal\Core\Entity\EntityTypeBundleInfoInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\entity\UncacheableEntityPermissionProvider;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Permission provider for research entities.
 */
class ResearchEntityPermissionProvider extends UncacheableEntityPermissionProvider {

  public function __construct(
    EntityTypeBundleInfoInterface $entity_type_bundle_info,
    protected ClassResolverInterface $classResolver,
  ) {
    parent::__construct($entity_type_bundle_info);
  }

  /**
   * {@inheritdoc}
   */
  public static function createInstance(ContainerInterface $container, EntityTypeInterface $entity_type) {
    return new static(
      $container->get('entity_type.bundle.info'),
      $container->get('class_resolver'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function buildEntityTypePermissions(EntityTypeInterface $entity_type) {
    $permissions = parent::buildEntityTypePermissions($entity_type);
    /** @var \Drupal\farm_rothamsted_experiment_research\ResearchPermissionProvider $research_permission_provider */
    $research_permission_provider = $this->classResolver->getInstanceFromDefinition(ResearchPermissionProvider::class);
    $permissions += $research_permission_provider->buildPermissions($entity_type);
    return $permissions;
  }

}
