<?php

/**
 * @file
 * Decides whether the consent banner is suppressed for the current host.
 */

namespace Drupal\penn_onetrust;

use Drupal\Core\Config\ConfigFactoryInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Suppresses the OneTrust scripts on configured non-production hostnames.
 *
 * Site owners keep one configuration across environments; the host list is
 * what makes the same config behave differently per environment. Suppression
 * means the scripts are never injected: no banner, no auto-blocking, and the
 * placeholder JavaScript loads remediated embeds unconditionally so testing
 * still works.
 */
class BannerSuppressor {

  public function __construct(
    protected readonly ConfigFactoryInterface $configFactory,
    protected readonly RequestStack $requestStack,
  ) {}

  /**
   * Whether the OneTrust scripts must not be attached for this request.
   */
  public function isSuppressed(): bool {
    $config = $this->configFactory->get('penn_onetrust.settings');
    if (!$config->get('suppress_banner')) {
      return FALSE;
    }
    $request = $this->requestStack->getMainRequest();
    if ($request === NULL) {
      return FALSE;
    }
    return self::hostMatches($request->getHost(), (string) $config->get('suppress_banner_hosts'));
  }

  /**
   * Splits a host-pattern list into cleaned, lowercased patterns.
   *
   * @return string[]
   *   Non-empty lines with comments removed and leading-dot forms
   *   normalized to the equivalent "*." wildcard.
   */
  public static function parsePatterns(string $patterns): array {
    $parsed = [];
    foreach (preg_split('/\R/', $patterns) ?: [] as $line) {
      $line = strtolower(trim($line));
      if ($line === '' || str_starts_with($line, '#')) {
        continue;
      }
      if (str_starts_with($line, '.') && !str_starts_with($line, '*.')) {
        $line = '*' . $line;
      }
      $parsed[] = $line;
    }
    return $parsed;
  }

  /**
   * Whether a host matches a newline-separated list of host patterns.
   *
   * A bare pattern matches only that exact host; "*.example.com" matches any
   * subdomain of example.com but not example.com itself, so a production
   * domain is never suppressed by a wildcard intended for its dev sites.
   */
  public static function hostMatches(string $host, string $patterns): bool {
    $host = strtolower(trim($host));
    if ($host === '') {
      return FALSE;
    }
    foreach (self::parsePatterns($patterns) as $pattern) {
      if (str_starts_with($pattern, '*.')) {
        if (str_ends_with($host, substr($pattern, 1))) {
          return TRUE;
        }
      }
      elseif ($host === $pattern) {
        return TRUE;
      }
    }
    return FALSE;
  }

}
