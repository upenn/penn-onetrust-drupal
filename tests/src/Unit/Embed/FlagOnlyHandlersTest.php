<?php

/**
 * @file
 * PHPUnit tests for the flag-only handlers: Google Maps, Wistia, Box.
 */

namespace Drupal\Tests\penn_onetrust\Unit\Embed;

use Drupal\penn_onetrust\Embed\BoxHandler;
use Drupal\penn_onetrust\Embed\Finding;
use Drupal\penn_onetrust\Embed\GoogleMapsHandler;
use Drupal\penn_onetrust\Embed\WistiaHandler;
use PHPUnit\Framework\TestCase;

/**
 * Covers detect-only embed types: everything is manual, nothing is rewritten.
 *
 * @group penn_onetrust
 */
final class FlagOnlyHandlersTest extends TestCase {

  /**
   * @test
   * Google Maps iframes and the JS API are flagged manual.
   */
  public function googleMapsDetection(): void {
    $handler = new GoogleMapsHandler();
    $html = '<iframe src="https://www.google.com/maps/embed?pb=xyz"></iframe>'
      . '<iframe src="https://maps.google.com/maps?q=penn"></iframe>'
      . '<script src="https://maps.googleapis.com/maps/api/js?key=x"></script>';
    $findings = $handler->detect($html);
    self::assertCount(3, $findings);
    foreach ($findings as $finding) {
      self::assertSame(Finding::STATUS_MANUAL, $finding->status);
      self::assertNotSame('', $finding->suggestion);
    }
    // Nothing is ever rewritten.
    self::assertFalse($handler->remediateHtml($html)->hasChanges());
    self::assertFalse($handler->supportsAutoFix());
  }

  /**
   * @test
   * google.com URLs that are not maps are ignored.
   */
  public function googleNonMapsUrlsAreIgnored(): void {
    $handler = new GoogleMapsHandler();
    self::assertSame([], $handler->detect('<a href="https://www.google.com/search?q=penn">Search</a>'));
  }

  /**
   * @test
   * Wistia iframes and the E-v1 player script are flagged manual.
   */
  public function wistiaDetection(): void {
    $handler = new WistiaHandler();
    $html = '<iframe src="https://fast.wistia.com/embed/iframe/abc123"></iframe>'
      . '<script src="https://fast.wistia.com/assets/external/E-v1.js" async></script>';
    $findings = $handler->detect($html);
    self::assertCount(2, $findings);
    self::assertSame(Finding::STATUS_MANUAL, $findings[0]->status);
    self::assertSame(Finding::STATUS_MANUAL, $findings[1]->status);
    self::assertFalse($handler->remediateHtml($html)->hasChanges());
  }

  /**
   * @test
   * Box embed iframes are flagged; plain box.com share links are not.
   */
  public function boxDetection(): void {
    $handler = new BoxHandler();
    $embeds = $handler->detect('<iframe src="https://app.box.com/embed/s/abc123?viewColumnsOnly=false"></iframe>');
    self::assertCount(1, $embeds);
    self::assertSame(Finding::STATUS_MANUAL, $embeds[0]->status);

    $links = $handler->detect('<a href="https://app.box.com/s/abc123">Open the folder</a>');
    self::assertSame([], $links);
  }

  /**
   * @test
   * Each handler reports residual findings through remediateHtml().
   */
  public function remediationCarriesFindingsWithoutChanges(): void {
    $handler = new GoogleMapsHandler();
    $result = $handler->remediateHtml('<iframe src="https://www.google.com/maps/embed?pb=x"></iframe>');
    self::assertFalse($result->hasChanges());
    self::assertCount(1, $result->getFindings());
  }

  /**
   * @test
   * Already gated iframes are compliant.
   */
  public function consentGatedIframeIsCompliant(): void {
    $handler = new GoogleMapsHandler();
    $findings = $handler->detect('<iframe class="optanon-category-C0004" data-src="https://www.google.com/maps/embed?pb=x"></iframe>');
    self::assertCount(1, $findings);
    self::assertSame(Finding::STATUS_COMPLIANT, $findings[0]->status);
    self::assertSame('', $findings[0]->severity);
  }

}
