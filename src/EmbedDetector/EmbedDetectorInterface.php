<?php

/**
 * @file
 * Contract for embed detector plugins.
 */

namespace Drupal\penn_onetrust\EmbedDetector;

use Drupal\penn_onetrust\Embed\EmbedHandlerInterface;
use Drupal\Component\Plugin\PluginInspectionInterface;

/**
 * A detector plugin wraps one pure-PHP embed handler for the plugin system.
 */
interface EmbedDetectorInterface extends PluginInspectionInterface, EmbedHandlerInterface {

  /**
   * The wrapped pure-PHP handler.
   */
  public function getHandler(): EmbedHandlerInterface;

}
