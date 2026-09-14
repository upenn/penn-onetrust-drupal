<?php

/**
 * @file
 * Wistia embed detector plugin.
 */

namespace Drupal\penn_onetrust\Plugin\EmbedDetector;

use Drupal\penn_onetrust\EmbedDetector\EmbedDetectorBase;

/**
 * Flags Wistia video embeds for privacy mode and consent gating.
 *
 * @EmbedDetector(
 *   id = "wistia",
 *   label = @Translation("Wistia"),
 *   handler = "Drupal\penn_onetrust\Embed\WistiaHandler"
 * )
 */
final class Wistia extends EmbedDetectorBase {
}
