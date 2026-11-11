<?php

/**
 * @file
 * Gates oEmbed media iframes behind OneTrust consent at render time.
 */

namespace Drupal\penn_onetrust;

use Drupal\Component\Render\MarkupInterface;
use Drupal\Component\Utility\Xss;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Config\Config;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Render\Markup;
use Drupal\Core\Security\TrustedCallbackInterface;
use Drupal\penn_onetrust\Cache\AdminRouteCacheContext;
use Drupal\penn_onetrust\Embed\ConsentPlaceholder;
use Drupal\penn_onetrust\Embed\OEmbedIframe;

/**
 * Wraps core's oEmbed iframe in a OneTrust consent placeholder.
 *
 * Remote video media store only a URL; core's oEmbed formatter builds the
 * iframe at render time, so there is nothing in stored content to fix. This
 * runs as a #pre_render callback on every html_tag element (see
 * penn_onetrust_element_info_alter()) and acts only on core's oEmbed iframe,
 * so it covers entity displays, Views, Layout Builder and <drupal-media>
 * embeds in text alike.
 *
 * The gated markup is the same as the body-field placeholders: src moves to
 * data-src, the iframe gets an optanon-category-CXXXX class, and the
 * placeholders library loads it once the category is consented (or straight
 * away on suppressed, non-production hosts).
 */
final class OEmbedGate implements TrustedCallbackInterface {

  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
    private readonly AdminRouteCacheContext $adminRouteContext,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function trustedCallbacks() {
    return ['preRender'];
  }

  /**
   * #pre_render callback for html_tag elements.
   */
  public static function preRender(array $element): array {
    if (!OEmbedIframe::isUngatedCoreIframe($element)) {
      return $element;
    }
    return \Drupal::service('penn_onetrust.oembed_gate')->gate($element);
  }

  /**
   * Whether oEmbed media should be gated under this configuration.
   *
   * Requires auto-fix mode and the gate_oembed setting. Also requires that
   * OneTrust will actually load: in module injection mode with no domain
   * script, nothing would ever grant consent and every video would stay
   * hidden.
   */
  public static function isEnabled(Config $config): bool {
    if ($config->get('mode') !== 'auto_fix' || !$config->get('gate_oembed')) {
      return FALSE;
    }
    return $config->get('script_injection') !== 'module'
      || trim((string) $config->get('domain_script')) !== '';
  }

  /**
   * Gates one core oEmbed iframe element.
   */
  public function gate(array $element): array {
    $config = $this->configFactory->get('penn_onetrust.settings');
    $cache = CacheableMetadata::createFromRenderArray($element)->addCacheableDependency($config);

    if (!self::isEnabled($config)) {
      $cache->applyTo($element);
      return $element;
    }

    // Editors see the real media in admin pages and the CKEditor preview.
    $cache->addCacheContexts([AdminRouteCacheContext::ID]);
    if ($this->adminRouteContext->isEditorRoute()) {
      $cache->applyTo($element);
      return $element;
    }

    $category = ConsentPlaceholder::normalizeCategory((string) $config->get('consent_placeholder_category'));
    $element['#attributes'] = OEmbedIframe::gateAttributes($element['#attributes'], $category);

    // Empty settings fall back to the placeholder's built-in defaults.
    $options = array_filter([
      'consent_placeholder_heading' => (string) $config->get('consent_placeholder_heading'),
      'consent_placeholder_message' => (string) $config->get('consent_placeholder_message'),
      'consent_placeholder_button_label' => (string) $config->get('consent_placeholder_button_label'),
    ], 'strlen');
    $placeholder = new ConsentPlaceholder();
    // The wrapper's button is not in the admin XSS allow-list, so the prefix
    // is passed as Markup; its text is escaped by ConsentPlaceholder.
    $element['#prefix'] = Markup::create($placeholder->wrapperOpen($category, $options) . self::safeString($element['#prefix'] ?? ''));
    $element['#suffix'] = Markup::create(self::safeString($element['#suffix'] ?? '') . $placeholder->wrapperClose());
    $element['#attached']['library'][] = 'penn_onetrust/placeholders';

    $cache->applyTo($element);
    return $element;
  }

  /**
   * An existing #prefix/#suffix as a string, filtered as the renderer would.
   */
  private static function safeString(mixed $value): string {
    if ($value instanceof MarkupInterface) {
      return (string) $value;
    }
    return Xss::filterAdmin((string) $value);
  }

}
