<?php

/**
 * @file
 * PHPUnit tests for the EmbedEngine facade over all handlers.
 */

namespace Drupal\Tests\penn_onetrust\Unit\Embed;

use Drupal\penn_onetrust\Embed\EmbedEngine;
use Drupal\penn_onetrust\Embed\Finding;
use PHPUnit\Framework\TestCase;

/**
 * Cross-handler coverage: mixed fields, nesting, JS embeds, idempotence.
 *
 * @group penn_onetrust
 */
final class EmbedEngineTest extends TestCase {

  private EmbedEngine $engine;

  protected function setUp(): void {
    $this->engine = new EmbedEngine();
  }

  /**
   * @test
   * A realistic field containing every embed type is fully audited.
   */
  public function detectsAllEmbedTypesInOneField(): void {
    $html = '<p>Our videos and maps:</p>'
      . '<iframe src="https://www.youtube.com/embed/a"></iframe>'
      . '<iframe src="https://player.vimeo.com/video/1"></iframe>'
      . '<iframe src="https://www.google.com/maps/embed?pb=x"></iframe>'
      . '<script src="https://fast.wistia.com/assets/external/E-v1.js"></script>'
      . '<iframe src="https://app.box.com/embed/s/z"></iframe>';
    $findings = $this->engine->detect($html);
    self::assertCount(5, $findings);
    self::assertSame(
      ['youtube', 'vimeo', 'google_maps', 'wistia', 'box'],
      array_map(static fn(Finding $f) => $f->embedType, $findings)
    );
  }

  /**
   * @test
   * Remediation fixes YouTube and Vimeo only; the rest remain flagged.
   */
  public function remediationFixesOnlyTheSafeOnes(): void {
    $html = '<iframe src="https://www.youtube.com/embed/a"></iframe>'
      . '<iframe src="https://player.vimeo.com/video/1"></iframe>'
      . '<iframe src="https://www.google.com/maps/embed?pb=x"></iframe>';
    $result = $this->engine->remediateHtml($html);

    self::assertCount(2, $result->getChanges());
    self::assertStringContainsString('youtube-nocookie.com/embed/a', $result->getHtml());
    self::assertStringContainsString('player.vimeo.com/video/1?dnt=1', $result->getHtml());
    self::assertStringContainsString('https://www.google.com/maps/embed?pb=x', $result->getHtml());
    // The maps embed is reported as a residual manual finding.
    self::assertCount(1, $result->getFindings());
    self::assertSame('google_maps', $result->getFindings()[0]->embedType);
  }

  /**
   * @test
   * Optional placeholders wrap residual blocked iframe embeds.
   */
  public function remediationCanAddConsentPlaceholders(): void {
    $html = '<iframe src="https://www.youtube.com/embed/a"></iframe>'
      . '<iframe src="https://www.google.com/maps/embed?pb=x"></iframe>'
      . '<iframe src="https://cdn.userway.org/widget"></iframe>';
    $result = $this->engine->remediateHtml($html, [
      'add_consent_placeholders' => TRUE,
      'consent_placeholder_category' => 'C0004',
    ]);

    self::assertCount(2, $result->getChanges());
    self::assertStringContainsString('youtube-nocookie.com/embed/a', $result->getHtml());
    self::assertStringContainsString('data-penn-onetrust-placeholder="true"', $result->getHtml());
    self::assertStringContainsString('data-src="https://www.google.com/maps/embed?pb=x"', $result->getHtml());
    self::assertStringContainsString('optanon-category-C0004', $result->getHtml());
    self::assertStringContainsString('src="https://cdn.userway.org/widget"', $result->getHtml());
    self::assertFalse($this->engine->remediateHtml($result->getHtml(), [
      'add_consent_placeholders' => TRUE,
      'consent_placeholder_category' => 'C0004',
    ])->hasChanges());
  }

  /**
   * @test
   * Embeds nested in wrappers and alongside other iframes are handled.
   */
  public function handlesNestedEmbedsAndUnrelatedIframes(): void {
    $html = '<div class="media"><figure><iframe src="https://www.youtube.com/embed/a?start=30"></iframe></figure></div>'
      . '<iframe src="https://example.com/video"></iframe>';
    $result = $this->engine->remediateHtml($html);
    self::assertCount(1, $result->getChanges());
    self::assertSame(
      '<div class="media"><figure><iframe src="https://www.youtube-nocookie.com/embed/a?start=30"></iframe></figure></div>'
      . '<iframe src="https://example.com/video"></iframe>',
      $result->getHtml()
    );
  }

  /**
   * @test
   * A fully remediated field scans as compliant and re-remediates to no-op.
   */
  public function fullPipelineIsIdempotent(): void {
    $html = '<iframe src="https://www.youtube.com/embed/a?rel=0"></iframe>'
      . '<iframe src="https://player.vimeo.com/video/2?title=0&amp;byline=0"></iframe>';
    $fixed = $this->engine->remediateHtml($html)->getHtml();
    self::assertFalse($this->engine->remediateHtml($fixed)->hasChanges());

    $statuses = array_map(static fn(Finding $f) => $f->status, $this->engine->detect($fixed));
    self::assertSame([Finding::STATUS_COMPLIANT, Finding::STATUS_COMPLIANT], $statuses);
  }

  /**
   * @test
   * Detection can be restricted to specific handler IDs.
   */
  public function restrictedDetection(): void {
    $html = '<iframe src="https://www.youtube.com/embed/a"></iframe><iframe src="https://player.vimeo.com/video/1"></iframe>';
    $findings = $this->engine->detect($html, ['vimeo']);
    self::assertCount(1, $findings);
    self::assertSame('vimeo', $findings[0]->embedType);
  }

  /**
   * @test
   * JS embeds (YouTube API, Vimeo SDK) appear in reports but block nothing.
   */
  public function javaScriptEmbedsAreDetected(): void {
    $html = '<script src="https://www.youtube.com/iframe_api"></script><script src="https://player.vimeo.com/player.js"></script>';
    $findings = $this->engine->detect($html);
    self::assertCount(2, $findings);
    foreach ($findings as $finding) {
      self::assertSame(Finding::STATUS_MANUAL, $finding->status);
    }
  }

}
