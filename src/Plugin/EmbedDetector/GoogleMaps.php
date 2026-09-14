<?php

/**
 * @file
 * Google Maps embed detector plugin.
 */

namespace Drupal\penn_onetrust\Plugin\EmbedDetector;

use Drupal\penn_onetrust\EmbedDetector\EmbedDetectorBase;

/**
 * Flags Google Maps embeds for consent gating.
 *
 * @EmbedDetector(
 *   id = "google_maps",
 *   label = @Translation("Google Maps"),
 *   handler = "Drupal\penn_onetrust\Embed\GoogleMapsHandler"
 * )
 */
final class GoogleMaps extends EmbedDetectorBase {
}
