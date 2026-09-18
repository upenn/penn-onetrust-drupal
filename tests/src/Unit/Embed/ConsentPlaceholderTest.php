<?php

/**
 * @file
 * PHPUnit tests for OneTrust consent placeholder wrapping.
 */

namespace Drupal\Tests\penn_onetrust\Unit\Embed;

use Drupal\penn_onetrust\Embed\ConsentPlaceholder;
use Drupal\penn_onetrust\Embed\Finding;
use PHPUnit\Framework\TestCase;

/**
 * Covers placeholder wrapping for manual iframe findings.
 *
 * @group penn_onetrust
 */
final class ConsentPlaceholderTest extends TestCase {

  /**
   * @test
   * Eligible manual iframe findings are wrapped and gated.
   */
  public function wrapsEligibleIframe(): void {
    $html = '<iframe class="map" src="https://www.google.com/maps/embed?pb=x" width="600" height="450"></iframe>';
    $finding = new Finding(
      'google_maps',
      Finding::STATUS_MANUAL,
      'https://www.google.com/maps/embed?pb=x',
      'Google Maps iframe embed.',
      'Gate behind consent.',
      Finding::SEVERITY_BREAKS_CONTENT
    );
    $result = (new ConsentPlaceholder())->wrap($html, [$finding], [
      'add_consent_placeholders' => TRUE,
      'consent_placeholder_category' => 'C0004',
    ]);

    self::assertTrue($result->hasChanges());
    self::assertStringContainsString('data-penn-onetrust-placeholder="true"', $result->getHtml());
    self::assertStringContainsString('data-onetrust-category="C0004"', $result->getHtml());
    self::assertStringContainsString('class="map optanon-category-C0004"', $result->getHtml());
    self::assertStringContainsString('data-src="https://www.google.com/maps/embed?pb=x"', $result->getHtml());
    self::assertStringNotContainsString(' src="https://www.google.com/maps/embed?pb=x"', $result->getHtml());
  }

  /**
   * @test
   * Wrapping is idempotent.
   */
  public function wrappingIsIdempotent(): void {
    $html = '<iframe src="https://app.box.com/embed/s/abc"></iframe>';
    $finding = new Finding(
      'box',
      Finding::STATUS_MANUAL,
      'https://app.box.com/embed/s/abc',
      'Box file/document embed.',
      'Gate behind consent.',
      Finding::SEVERITY_BREAKS_CONTENT
    );
    $placeholder = new ConsentPlaceholder();
    $first = $placeholder->wrap($html, [$finding], ['add_consent_placeholders' => TRUE]);
    $second = $placeholder->wrap($first->getHtml(), [$finding], ['add_consent_placeholders' => TRUE]);

    self::assertTrue($first->hasChanges());
    self::assertFalse($second->hasChanges());
    self::assertSame($first->getHtml(), $second->getHtml());
  }

  /**
   * @test
   * Needs-review and accessibility-widget findings are not wrapped.
   */
  public function skipsReviewAndUserWayFindings(): void {
    $html = '<iframe src="https://widgets.example.org/x"></iframe>'
      . '<iframe src="https://cdn.userway.org/widget"></iframe>';
    $findings = [
      new Finding('other_external', Finding::STATUS_MANUAL, 'https://widgets.example.org/x', 'Unknown.', NULL, Finding::SEVERITY_NEEDS_REVIEW),
      new Finding('userway', Finding::STATUS_MANUAL, 'https://cdn.userway.org/widget', 'UserWay.', NULL, Finding::SEVERITY_BREAKS_CONTENT),
    ];
    $result = (new ConsentPlaceholder())->wrap($html, $findings, ['add_consent_placeholders' => TRUE]);

    self::assertFalse($result->hasChanges());
    self::assertSame($html, $result->getHtml());
  }

}
