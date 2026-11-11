<?php

/**
 * @file
 * PHPUnit tests for recognizing and gating core's oEmbed iframe.
 */

namespace Drupal\Tests\penn_onetrust\Unit\Embed;

use Drupal\penn_onetrust\Embed\ConsentPlaceholder;
use Drupal\penn_onetrust\Embed\OEmbedIframe;
use PHPUnit\Framework\TestCase;

/**
 * Covers the render-element helpers behind oEmbed consent gating.
 *
 * @group penn_onetrust
 */
final class OEmbedIframeTest extends TestCase {

  /**
   * The element core's OEmbedFormatter builds for remote video.
   */
  private function coreElement(): array {
    return [
      '#type' => 'html_tag',
      '#tag' => 'iframe',
      '#attributes' => [
        'src' => 'https://example.edu/media/oembed?url=https%3A//www.youtube.com/watch%3Fv%3Dabc&max_width=0&max_height=0&hash=xyz',
        'scrolling' => FALSE,
        'width' => 200,
        'height' => 113,
        'class' => ['media-oembed-content'],
        'loading' => 'lazy',
        'title' => 'A video',
      ],
    ];
  }

  /**
   * @test
   * Core's oEmbed iframe is recognized.
   */
  public function recognizesCoreIframe(): void {
    self::assertTrue(OEmbedIframe::isUngatedCoreIframe($this->coreElement()));
  }

  /**
   * @test
   * A class string is accepted as well as a class array.
   */
  public function recognizesClassString(): void {
    $element = $this->coreElement();
    $element['#attributes']['class'] = 'foo media-oembed-content';
    self::assertTrue(OEmbedIframe::isUngatedCoreIframe($element));
  }

  /**
   * @test
   * Other html_tag elements are left alone.
   */
  public function ignoresOtherElements(): void {
    $script = ['#tag' => 'script', '#attributes' => ['src' => '/x.js', 'class' => ['media-oembed-content']]];
    self::assertFalse(OEmbedIframe::isUngatedCoreIframe($script));

    $other = $this->coreElement();
    $other['#attributes']['class'] = ['some-other-iframe'];
    self::assertFalse(OEmbedIframe::isUngatedCoreIframe($other));

    $noSrc = $this->coreElement();
    unset($noSrc['#attributes']['src']);
    self::assertFalse(OEmbedIframe::isUngatedCoreIframe($noSrc));

    self::assertFalse(OEmbedIframe::isUngatedCoreIframe(['#tag' => 'iframe']));
  }

  /**
   * @test
   * An iframe that is already gated is not gated twice.
   */
  public function ignoresGatedIframe(): void {
    $element = $this->coreElement();
    $element['#attributes'] = OEmbedIframe::gateAttributes($element['#attributes'], 'C0004');
    self::assertFalse(OEmbedIframe::isUngatedCoreIframe($element));
  }

  /**
   * @test
   * Gating moves src to data-src and adds the OneTrust category class.
   */
  public function gatesAttributes(): void {
    $original = $this->coreElement()['#attributes'];
    $gated = OEmbedIframe::gateAttributes($original, 'C0003');

    self::assertArrayNotHasKey('src', $gated);
    self::assertSame($original['src'], $gated['data-src']);
    self::assertSame(['media-oembed-content', 'optanon-category-C0003'], $gated['class']);
    self::assertSame('lazy', $gated['loading']);
    self::assertSame('A video', $gated['title']);
  }

  /**
   * @test
   * An invalid category falls back to C0004.
   */
  public function invalidCategoryFallsBack(): void {
    $gated = OEmbedIframe::gateAttributes($this->coreElement()['#attributes'], 'targeting');
    self::assertContains('optanon-category-C0004', $gated['class']);
  }

  /**
   * @test
   * Stringable src values (e.g. a Url rendered to a string) are kept.
   */
  public function acceptsStringableSrc(): void {
    $element = $this->coreElement();
    $element['#attributes']['src'] = new class() implements \Stringable {

      public function __toString(): string {
        return 'https://example.edu/media/oembed?url=x';
      }

    };
    self::assertTrue(OEmbedIframe::isUngatedCoreIframe($element));
    $gated = OEmbedIframe::gateAttributes($element['#attributes'], 'C0004');
    self::assertSame('https://example.edu/media/oembed?url=x', $gated['data-src']);
  }

  /**
   * @test
   * The wrapper markup matches what placeholders.js looks for.
   */
  public function wrapperPartsMatchPlaceholderScript(): void {
    $placeholder = new ConsentPlaceholder();
    $open = $placeholder->wrapperOpen('C0004', [
      'consent_placeholder_heading' => 'Video <blocked>',
    ]);

    self::assertStringStartsWith('<div class="penn-onetrust-placeholder" data-penn-onetrust-placeholder="true" data-onetrust-category="C0004">', $open);
    self::assertStringContainsString('data-penn-onetrust-preferences', $open);
    self::assertStringContainsString('Video &lt;blocked&gt;', $open);
    self::assertStringNotContainsString('<blocked>', $open);
    self::assertSame('</div>', $placeholder->wrapperClose());
    // Opening markup leaves exactly one element open for wrapperClose().
    self::assertSame(substr_count($open, '<div') - 1, substr_count($open, '</div>'));
  }

  /**
   * @test
   * An invalid category in the wrapper falls back to C0004.
   */
  public function wrapperInvalidCategoryFallsBack(): void {
    $open = (new ConsentPlaceholder())->wrapperOpen('"><script>');
    self::assertStringContainsString('data-onetrust-category="C0004"', $open);
  }

}
