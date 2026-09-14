<?php

/**
 * @file
 * YouTube embed detector plugin.
 */

namespace Drupal\penn_onetrust\Plugin\EmbedDetector;

use Drupal\penn_onetrust\EmbedDetector\EmbedDetectorBase;

/**
 * Detects YouTube embeds and rewrites them to youtube-nocookie.com.
 *
 * @EmbedDetector(
 *   id = "youtube",
 *   label = @Translation("YouTube"),
 *   handler = "Drupal\penn_onetrust\Embed\YouTubeHandler"
 * )
 */
final class YouTube extends EmbedDetectorBase {
}
