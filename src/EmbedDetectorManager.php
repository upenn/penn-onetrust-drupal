<?php

/**
 * @file
 * Plugin manager for embed detectors.
 */

namespace Drupal\penn_onetrust;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Plugin\DefaultPluginManager;
use Drupal\penn_onetrust\EmbedDetector\EmbedDetector;
use Drupal\penn_onetrust\EmbedDetector\EmbedDetectorInterface;

/**
 * Manages embed detector plugins.
 *
 * Other modules can add detectors by implementing plugins in
 * Plugin\EmbedDetector and altering definitions via
 * hook_penn_onetrust_embed_detector_info_alter().
 */
class EmbedDetectorManager extends DefaultPluginManager {

  public function __construct(\Traversable $namespaces, CacheBackendInterface $cache_backend, ModuleHandlerInterface $module_handler) {
    parent::__construct(
      'Plugin/EmbedDetector',
      $namespaces,
      $module_handler,
      EmbedDetectorInterface::class,
      EmbedDetector::class
    );
    $this->alterInfo('penn_onetrust_embed_detector_info');
    $this->setCacheBackend($cache_backend, 'penn_onetrust_embed_detector');
  }

  /**
   * Returns instantiated detectors keyed by plugin ID.
   *
   * @param string[]|null $ids
   *   Restrict to these plugin IDs, or NULL for all.
   *
   * @return \Drupal\penn_onetrust\EmbedDetector\EmbedDetectorInterface[]
   */
  public function getDetectors(?array $ids = NULL): array {
    $detectors = [];
    foreach ($this->getDefinitions() as $id => $definition) {
      if ($ids !== NULL && !in_array($id, $ids, TRUE)) {
        continue;
      }
      $detectors[$id] = $this->createInstance($id);
    }
    return $detectors;
  }

}
