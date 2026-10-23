<?php

/**
 * @file
 * PHPUnit tests for the provider catalog and its detector.
 */

namespace Drupal\Tests\penn_onetrust\Unit\Embed;

use Drupal\penn_onetrust\Embed\CatalogHandler;
use Drupal\penn_onetrust\Embed\Finding;
use Drupal\penn_onetrust\Embed\ProviderCatalog;
use PHPUnit\Framework\TestCase;

/**
 * Covers Kara-bucket triage: provider catalog, severity, analytics silence.
 *
 * @group penn_onetrust
 */
final class CatalogHandlerTest extends TestCase {

  private CatalogHandler $handler;

  protected function setUp(): void {
    $this->handler = new CatalogHandler();
  }

  /**
   * @test
   * Video providers from the catalog are flagged as breaking content.
   */
  public function videoProvidersBreakContent(): void {
    $html = '<iframe src="https://upenn.hosted.panopto.com/Panopto/Pages/Embed.aspx?id=xyz"></iframe>'
      . '<iframe src="https://players.brightcove.net/123/default_default/index.html?videoId=1"></iframe>'
      . '<iframe src="https://embed.ted.com/talks/abc"></iframe>';
    $findings = $this->handler->detect($html);
    self::assertCount(3, $findings);
    foreach ($findings as $finding) {
      self::assertSame(Finding::SEVERITY_BREAKS_CONTENT, $finding->severity);
      self::assertSame(Finding::STATUS_MANUAL, $finding->status);
    }
    self::assertSame(['panopto', 'brightcove', 'ted'], array_map(static fn($f) => $f->embedType, $findings));
  }

  /**
   * @test
   * Podcast players are catalogued, so they can get consent placeholders.
   */
  public function podcastProvidersBreakContent(): void {
    $html = '<iframe src="https://play.libsyn.com/embed/episode/id/36397035/height/392/theme/modern"></iframe>'
      . '<iframe src="https://www.buzzsprout.com/123/456?client_source=small_player"></iframe>'
      . '<iframe src="https://embed.podcasts.apple.com/us/podcast/abc/id123"></iframe>';
    $findings = $this->handler->detect($html);
    self::assertSame(['libsyn', 'buzzsprout', 'apple_podcasts'], array_map(static fn($f) => $f->embedType, $findings));
    foreach ($findings as $finding) {
      self::assertSame(Finding::SEVERITY_BREAKS_CONTENT, $finding->severity);
    }
  }

  /**
   * @test
   * reCAPTCHA iframes and its script are flagged as workflow breakers.
   */
  public function recaptchaMayBreakWorkflows(): void {
    $html = '<iframe src="https://www.google.com/recaptcha/api2/anchor?k=x" title="recaptcha"></iframe>'
      . '<script src="https://www.google.com/recaptcha/api.js"></script>';
    $findings = $this->handler->detect($html);
    self::assertCount(2, $findings);
    foreach ($findings as $finding) {
      self::assertSame('recaptcha', $finding->embedType);
      self::assertSame(Finding::SEVERITY_MAY_BREAK_WORKFLOW, $finding->severity);
    }
    self::assertStringContainsString('cannot be submitted', $findings[0]->suggestion);
  }

  /**
   * @test
   * Pure analytics frames stay silent by design.
   */
  public function analyticsStaysSilent(): void {
    $html = '<noscript><iframe src="https://www.googletagmanager.com/ns.html?id=GTM-XYZ" height="0" width="0"></iframe></noscript>'
      . '<iframe src="https://script.crazyegg.com/pages/scripts/0001/0002.js"></iframe>'
      . '<iframe src="https://tpc.googlesyndication.com/safeframe/1-0-40/html/container.html"></iframe>';
    self::assertSame([], $this->handler->detect($html));
  }

  /**
   * @test
   * Frames with no usable source are flagged for review.
   */
  public function utilityFramesNeedReview(): void {
    $html = '<iframe src="about:blank" name="helper"></iframe>'
      . '<iframe id="dynamic" style="display:none"></iframe>'
      . '<iframe src="/local/app/frame"></iframe>';
    $findings = $this->handler->detect($html);
    self::assertCount(3, $findings);
    foreach ($findings as $finding) {
      self::assertSame('utility_frame', $finding->embedType);
      self::assertSame(Finding::SEVERITY_NEEDS_REVIEW, $finding->severity);
    }
  }

  /**
   * @test
   * Unrecognized external frames land in the review bucket.
   */
  public function unknownExternalNeedsReview(): void {
    $findings = $this->handler->detect('<iframe src="https://widgets.example.org/charts/9"></iframe>');
    self::assertCount(1, $findings);
    self::assertSame('other_external', $findings[0]->embedType);
    self::assertSame(Finding::SEVERITY_NEEDS_REVIEW, $findings[0]->severity);
  }

  /**
   * @test
   * Embeds with dedicated handlers are never double-flagged by the catalog.
   */
  public function noDuplicatesWithDedicatedHandlers(): void {
    $html = '<iframe src="https://www.youtube.com/embed/a"></iframe>'
      . '<iframe src="https://player.vimeo.com/video/1"></iframe>'
      . '<iframe src="https://www.google.com/maps/embed?pb=x"></iframe>'
      . '<iframe src="https://maps.googleapis.com/maps?q=penn"></iframe>'
      . '<iframe src="https://fast.wistia.com/embed/iframe/a"></iframe>'
      . '<iframe src="https://app.box.com/embed/s/z"></iframe>';
    self::assertSame([], $this->handler->detect($html));
  }

  /**
   * @test
   * Google host routing: Maps goes to its handler, Forms to the catalog.
   */
  public function googleHostRouting(): void {
    // Maps path: silent here (owned by the maps handler).
    self::assertSame([], $this->handler->detect('<iframe src="https://www.google.com/maps/embed?pb=x"></iframe>'));
    // Forms path: catalog entry, workflow severity.
    $findings = $this->handler->detect('<iframe src="https://docs.google.com/forms/d/e/xyz/viewform?embedded=true"></iframe>');
    self::assertCount(1, $findings);
    self::assertSame('google_forms', $findings[0]->embedType);
    self::assertSame(Finding::SEVERITY_MAY_BREAK_WORKFLOW, $findings[0]->severity);
    // Docs (non-forms) path: content severity.
    $docs = $this->handler->detect('<iframe src="https://docs.google.com/document/d/xyz/preview"></iframe>');
    self::assertSame('google_docs', $docs[0]->embedType);
    self::assertSame(Finding::SEVERITY_BREAKS_CONTENT, $docs[0]->severity);
  }

  /**
   * @test
   * UserWay gets accessibility-specific guidance: exempt, do not gate.
   */
  public function userWayGuidanceRecommendsExemption(): void {
    $findings = $this->handler->detect('<iframe src="https://cdn.userway.org/widget"></iframe>');
    self::assertCount(1, $findings);
    self::assertSame('userway', $findings[0]->embedType);
    self::assertStringContainsString('EXEMPT', $findings[0]->suggestion);
  }

  /**
   * @test
   * Already gated catalog embeds are compliant.
   */
  public function consentGatedCatalogEmbedIsCompliant(): void {
    $findings = $this->handler->detect('<iframe class="optanon-category-C0004" data-src="https://docs.google.com/document/d/xyz/preview"></iframe>');
    self::assertCount(1, $findings);
    self::assertSame('google_docs', $findings[0]->embedType);
    self::assertSame(Finding::STATUS_COMPLIANT, $findings[0]->status);
    self::assertSame('', $findings[0]->severity);
  }

  /**
   * @test
   * Catalog matching prefers path-aware entries and ignores analytics hosts.
   */
  public function catalogMatching(): void {
    self::assertSame('google_forms', ProviderCatalog::match('https://docs.google.com/forms/d/e/x/viewform')['id']);
    self::assertSame('google_docs', ProviderCatalog::match('https://docs.google.com/document/d/x/preview')['id']);
    self::assertSame('stripe_checkout', ProviderCatalog::match('https://checkout.stripe.com/c/pay/cs_x')['id']);
    self::assertNull(ProviderCatalog::match('https://example.com/nope'));
    self::assertTrue(ProviderCatalog::isIgnoredHost('script.crazyegg.com'));
    self::assertTrue(ProviderCatalog::isIgnoredHost('www.googletagmanager.com'));
    self::assertFalse(ProviderCatalog::isIgnoredHost('widgets.example.org'));
  }

  /**
   * @test
   * The handler never rewrites anything, even for catalog providers.
   */
  public function neverRewrites(): void {
    $html = '<iframe src="https://upenn.hosted.panopto.com/Panopto/Pages/Embed.aspx?id=x"></iframe>';
    self::assertFalse($this->handler->supportsAutoFix());
    self::assertFalse($this->handler->remediateHtml($html)->hasChanges());
  }

}
