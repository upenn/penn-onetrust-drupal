<?php

/**
 * @file
 * Defines the EmbedDetector annotation object.
 */

namespace Drupal\penn_onetrust\EmbedDetector;

use Drupal\Component\Annotation\Plugin;

/**
 * Declares an embed detector plugin.
 *
 * Plugin namespace: Plugin\EmbedDetector
 *
 * @Annotation
 */
final class EmbedDetector extends Plugin {

  /**
   * The plugin ID.
   */
  public string $id;

  /**
   * The human-readable plugin label.
   *
   * @var \Drupal\Core\Annotation\Translation
   */
  public $label;

  /**
   * The pure-PHP handler class this plugin exposes.
   */
  public string $handler;

}
