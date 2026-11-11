<?php

/**
 * @file
 * Recognizes and gates the iframe Drupal core renders for oEmbed media.
 */

namespace Drupal\penn_onetrust\Embed;

/**
 * Pure helpers for core's oEmbed formatter iframe render element.
 *
 * Core's oEmbed formatter renders remote video and rich media (YouTube,
 * Vimeo, ...) as an html_tag iframe with the class "media-oembed-content"
 * whose src is core's own /media/oembed endpoint. The provider iframe lives
 * inside that document, out of reach of OneTrust on the parent page. Gating
 * the outer iframe keeps the endpoint, and with it the provider, from
 * loading until consent.
 */
final class OEmbedIframe {

  /**
   * The class core's OEmbedFormatter puts on the iframe.
   */
  public const CORE_CLASS = 'media-oembed-content';

  /**
   * Whether a render element is an ungated core oEmbed iframe.
   */
  public static function isUngatedCoreIframe(array $element): bool {
    if (strtolower((string) ($element['#tag'] ?? '')) !== 'iframe') {
      return FALSE;
    }
    $attributes = $element['#attributes'] ?? NULL;
    if (!is_array($attributes)) {
      return FALSE;
    }
    if (!in_array(self::CORE_CLASS, self::classes($attributes), TRUE)) {
      return FALSE;
    }
    return self::stringValue($attributes['src'] ?? NULL) !== ''
      && !isset($attributes['data-src']);
  }

  /**
   * Moves src to data-src and adds the OneTrust category class.
   *
   * This is OneTrust's documented pattern for consent-gated iframes.
   */
  public static function gateAttributes(array $attributes, string $category): array {
    $category = ConsentPlaceholder::normalizeCategory($category);
    $attributes['data-src'] = self::stringValue($attributes['src'] ?? NULL);
    unset($attributes['src']);

    $classes = self::classes($attributes);
    $classes[] = 'optanon-category-' . $category;
    $attributes['class'] = array_values(array_unique($classes));
    return $attributes;
  }

  /**
   * Normalized class list from a render attributes array.
   *
   * @return string[]
   */
  private static function classes(array $attributes): array {
    $classes = $attributes['class'] ?? [];
    if (is_string($classes)) {
      $classes = preg_split('/\s+/', trim($classes)) ?: [];
    }
    if (!is_array($classes)) {
      return [];
    }
    return array_values(array_filter(array_map('strval', $classes), 'strlen'));
  }

  /**
   * Attribute value as a string; objects such as Url must be stringable.
   */
  private static function stringValue(mixed $value): string {
    if (is_string($value)) {
      return $value;
    }
    if ($value instanceof \Stringable) {
      return (string) $value;
    }
    return '';
  }

}
