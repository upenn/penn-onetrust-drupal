<?php

/**
 * @file
 * Box embed detector plugin.
 */

namespace Drupal\penn_onetrust\Plugin\EmbedDetector;

use Drupal\penn_onetrust\EmbedDetector\EmbedDetectorBase;

/**
 * Flags Box file/document embeds for consent gating.
 *
 * @EmbedDetector(
 *   id = "box",
 *   label = @Translation("Box"),
 *   handler = "Drupal\penn_onetrust\Embed\BoxHandler"
 * )
 */
final class Box extends EmbedDetectorBase {
}
