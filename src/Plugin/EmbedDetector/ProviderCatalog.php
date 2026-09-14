<?php

/**
 * @file
 * Provider catalog detector plugin.
 */

namespace Drupal\penn_onetrust\Plugin\EmbedDetector;

use Drupal\penn_onetrust\EmbedDetector\EmbedDetectorBase;

/**
 * Flags embeds from the wider provider catalog, grouped by visitor impact.
 *
 * @EmbedDetector(
 *   id = "provider_catalog",
 *   label = @Translation("Other providers"),
 *   handler = "Drupal\penn_onetrust\Embed\CatalogHandler"
 * )
 */
final class ProviderCatalog extends EmbedDetectorBase {
}
