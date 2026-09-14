<?php

/**
 * @file
 * Vimeo embed detector plugin.
 */

namespace Drupal\penn_onetrust\Plugin\EmbedDetector;

use Drupal\penn_onetrust\EmbedDetector\EmbedDetectorBase;

/**
 * Detects Vimeo embeds and adds the DNT parameter.
 *
 * @EmbedDetector(
 *   id = "vimeo",
 *   label = @Translation("Vimeo"),
 *   handler = "Drupal\penn_onetrust\Embed\VimeoHandler"
 * )
 */
final class Vimeo extends EmbedDetectorBase {
}
