<?php

/**
 * @file
 * Verifies the OneTrust SDK stub (otSDKStub.js) is the first script in the rendered <head>.
 */

namespace Drupal\penn_onetrust;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Routing\AdminContext;
use Drupal\Core\State\StateInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\penn_onetrust\BannerSuppressor;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Checks final page HTML and warns when the OneTrust SDK stub is not first.
 *
 * This closes the gap that #weight cannot close: themes that hard-code script
 * tags before the html_head placeholders. The result is also surfaced on the
 * audit report page.
 */
class HeadOrderVerifier implements EventSubscriberInterface {

  /**
   * Minimum seconds between repeated watchdog warnings.
   */
  private const WARN_INTERVAL = 3600;

  public function __construct(
    protected readonly ConfigFactoryInterface $configFactory,
    protected readonly AdminContext $adminContext,
    protected readonly StateInterface $state,
    protected readonly LoggerChannelFactoryInterface $loggerFactory,
    protected readonly BannerSuppressor $bannerSuppressor,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    // Run after BigPipe's final response transform (-10000), so we see the
    // final page HTML rather than an intermediate HtmlResponse shell.
    return [KernelEvents::RESPONSE => ['onResponse', -11000]];
  }

  /**
   * Inspects HTML responses for script ordering problems.
   */
  public function onResponse(ResponseEvent $event): void {
    if (!$event->isMainRequest()) {
      return;
    }
    $config = $this->configFactory->get('penn_onetrust.settings');
    if (!$config->get('verify_head_order') || !$this->shouldCheckCurrentRequest()) {
      return;
    }

    $response = $event->getResponse();
    if (!method_exists($response, 'getContent')) {
      return;
    }
    $contentType = $response->headers->get('Content-Type', '');
    if (!str_contains($contentType, 'text/html')) {
      return;
    }

    $html = (string) $response->getContent();
    $status = $this->inspectHtml($html);
    if (!empty($status['skipped'])) {
      return;
    }
    $this->state->set('penn_onetrust.head_check', $status + [
      'time' => \time(),
      'uri' => $event->getRequest()->getRequestUri(),
      'content_type' => $contentType,
    ]);

    if (!$status['ok']) {
      $this->maybeWarn($status);
    }
  }

  /**
   * Whether the current request is one we should verify.
   */
  protected function shouldCheckCurrentRequest(): bool {
    $config = $this->configFactory->get('penn_onetrust.settings');
    if ($config->get('script_injection') !== 'module') {
      return FALSE;
    }
    if (trim((string) $config->get('domain_script')) === '') {
      return FALSE;
    }
    if ($config->get('skip_admin_paths') && $this->adminContext->isAdminRoute()) {
      return FALSE;
    }
    // On suppressed hosts the scripts are deliberately absent; that is not
    // an ordering problem to report.
    if ($this->bannerSuppressor->isSuppressed()) {
      return FALSE;
    }
    return TRUE;
  }

  /**
   * Analyzes head script order.
   *
   * @return array
   *   Keys: ok (bool), sdk_present (bool), first_script (string|false),
   *   problem (string, when not ok).
   */
  public function inspectHtml(string $html): array {
    $headStart = stripos($html, '<head');
    $headEnd = stripos($html, '</head>');
    $status = ['ok' => FALSE, 'sdk_present' => FALSE, 'first_script' => FALSE, 'problem' => '', 'skipped' => FALSE];

    if ($headStart === FALSE || $headEnd === FALSE) {
      $status['skipped'] = TRUE;
      $status['problem'] = 'No <head> element found in the response.';
      return $status;
    }
    $head = substr($html, $headStart, $headEnd - $headStart);

    if ($this->hasUnresolvedAttachmentPlaceholders($head)) {
      $status['skipped'] = TRUE;
      $status['problem'] = 'Drupal asset placeholders have not been rendered yet.';
      return $status;
    }

    $status['sdk_present'] = str_contains($head, 'otSDKStub.js');

    if (!preg_match('/<script\b[^>]*>/i', $head, $m, PREG_OFFSET_CAPTURE)) {
      $status['ok'] = $status['sdk_present'];
      if (!$status['ok']) {
        $status['problem'] = 'No scripts found in <head>; the OneTrust scripts appear to be missing.';
      }
      return $status;
    }

    $firstTag = $m[0][0];
    $status['first_script'] = $firstTag;
    $ok = stripos($firstTag, 'otSDKStub.js') !== FALSE;
    $status['ok'] = $ok;
    if (!$ok) {
      $status['problem'] = $status['sdk_present']
        ? 'Another script is rendered before otSDKStub.js. Scripts that load before OneTrust can run before the visitor has given consent.'
        : 'otSDKStub.js is not present in <head>. Check that the domain script ID is configured.';
    }
    return $status;
  }

  /**
   * Rate-limits repeated warnings.
   */
  protected function maybeWarn(array $status): void {
    $last = (int) $this->state->get('penn_onetrust.head_check_warned', 0);
    if (\time() - $last < self::WARN_INTERVAL) {
      return;
    }
    $this->state->set('penn_onetrust.head_check_warned', \time());
    $this->loggerFactory->get('penn_onetrust')->warning(
      'OneTrust script order problem on @uri: @problem First script in <head>: @first. Fix: move the snippet before all scripts in html.html.twig (manual injection mode), or remove hard-coded scripts from the theme templates.',
      [
        '@uri' => $status['uri'] ?? '(unknown URI)',
        '@problem' => $status['problem'],
        '@first' => is_string($status['first_script']) ? $status['first_script'] : '(none)',
      ]
    );
  }

  /**
   * Whether Drupal has not rendered the head/script placeholders yet.
   */
  protected function hasUnresolvedAttachmentPlaceholders(string $head): bool {
    return preg_match('/<(head|css|js|js-bottom)-placeholder\b/i', $head) === 1;
  }

}
