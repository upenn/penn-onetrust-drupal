<?php

/**
 * @file
 * Builds the OneTrust script tags for head injection.
 */

namespace Drupal\penn_onetrust;

use Drupal\Core\Config\ConfigFactoryInterface;

/**
 * Constructs the OneTrust consent scripts and the manual snippet.
 *
 * OneTrust requires OtAutoBlock.js to be the first script in <head>. This
 * class builds the tags; the .module file attaches them with the lowest
 * weight available in the html_head pipeline. See README for the ordering
 * guarantees and their limits.
 */
class ScriptInserter {

  /**
   * Weight lower than any core or contrib html_head tag uses in practice.
   */
  public const AUTOBLOCK_WEIGHT = -1000000;

  /**
   * CDN base for OneTrust scripts.
   */
  private const CDN = 'https://cdn.cookielaw.org';

  /**
   * The university-wide OneTrust property ID (as served on www.upenn.edu).
   *
   * One ID covers every site on the upenn.edu domain, so it is the install
   * default. Change it only if OneTrust has issued a site its own property.
   */
  public const DEFAULT_DOMAIN_SCRIPT = '019efefd-a67f-723b-a8f3-c265c8af6b83';

  /**
   * Suffix that makes OneTrust serve its test script instead of production.
   *
   * The same ID (with the suffix) is used in both the OtAutoBlock.js path and
   * data-domain-script, so appending it to the configured ID is all it takes.
   */
  public const TEST_SUFFIX = '-test';

  public function __construct(
    protected readonly ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * The configured OneTrust domain script ID (GUID), unvalidated.
   */
  public function getDomainScript(): string {
    return trim((string) $this->configFactory->get('penn_onetrust.settings')->get('domain_script'));
  }

  /**
   * Whether an ID loads OneTrust's test script (ends in "-test").
   */
  public static function isTestId(string $guid): bool {
    return str_ends_with(trim($guid), self::TEST_SUFFIX);
  }

  /**
   * Whether the configured ID loads OneTrust's test script.
   */
  public function isTestMode(): bool {
    return self::isTestId($this->getDomainScript());
  }

  /**
   * Whether the module itself should attach the scripts to the page.
   */
  public function isModuleInjection(): bool {
    $config = $this->configFactory->get('penn_onetrust.settings');
    return $config->get('script_injection') === 'module'
      && $this->getDomainScript() !== '';
  }

  /**
   * Builds the html_head attachment items.
   *
   * @return array[]
   *   Items suitable for #attached['html_head']: [tag, key] pairs, in order.
   */
  public function buildAttachments(): array {
    $guid = $this->getDomainScript();
    $config = $this->configFactory->get('penn_onetrust.settings');

    $autoblock = [
      '#tag' => 'script',
      '#attributes' => [
        'type' => 'text/javascript',
        'src' => self::CDN . '/consent/' . $guid . '/OtAutoBlock.js',
      ],
      '#weight' => self::AUTOBLOCK_WEIGHT,
      '#prefix' => "\n<!-- OneTrust Cookies Consent Notice start for this site -->\n",
    ];

    $stub = [
      '#tag' => 'script',
      '#attributes' => [
        'type' => 'text/javascript',
        'src' => self::CDN . '/scripttemplates/otSDKStub.js',
        'data-domain-script' => $guid,
        'charset' => 'UTF-8',
      ],
      '#weight' => self::AUTOBLOCK_WEIGHT + 1,
    ];

    $items = [[$autoblock, 'penn_onetrust_autoblock'], [$stub, 'penn_onetrust_sdk_stub']];

    if ($config->get('optanon_wrapper')) {
      $wrapper = [
        '#tag' => 'script',
        '#attributes' => ['type' => 'text/javascript'],
        '#value' => 'function OptanonWrapper() { }',
        '#weight' => self::AUTOBLOCK_WEIGHT + 2,
        '#suffix' => "\n<!-- OneTrust Cookies Consent Notice end for this site -->\n",
      ];
      $items[] = [$wrapper, 'penn_onetrust_optanon_wrapper'];
    }

    return $items;
  }

  /**
   * The snippet to paste into html.html.twig in manual injection mode.
   *
   * @return string
   *   HTML with a placeholder when no domain script ID is configured yet.
   */
  public function getManualSnippet(): string {
    $guid = $this->getDomainScript() !== '' ? $this->getDomainScript() : 'YOUR-DOMAIN-SCRIPT-ID';
    $snippet = '<!-- OneTrust Cookies Consent Notice start for this site -->' . "\n"
      . '<script type="text/javascript" src="' . self::CDN . '/consent/' . $guid . '/OtAutoBlock.js"></script>' . "\n"
      . '<script src="' . self::CDN . '/scripttemplates/otSDKStub.js" type="text/javascript" charset="UTF-8" data-domain-script="' . $guid . '"></script>' . "\n"
      . '<script type="text/javascript">function OptanonWrapper() { }</script>' . "\n"
      . '<!-- OneTrust Cookies Consent Notice end for this site -->';
    return $snippet;
  }

}
