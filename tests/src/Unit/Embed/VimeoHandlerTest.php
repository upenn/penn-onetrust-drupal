<?php

/**
 * @file
 * PHPUnit tests for the Vimeo handler.
 */

namespace Drupal\Tests\penn_onetrust\Unit\Embed;

use Drupal\penn_onetrust\Embed\Finding;
use Drupal\penn_onetrust\Embed\VimeoHandler;
use PHPUnit\Framework\TestCase;

/**
 * Covers Vimeo detection and DNT parameter handling.
 *
 * @group penn_onetrust
 */
final class VimeoHandlerTest extends TestCase {

  private VimeoHandler $handler;

  protected function setUp(): void {
    $this->handler = new VimeoHandler();
  }

  /**
   * @test
   * Detects a player iframe without DNT as fixable.
   */
  public function detectsPlayerIframeAsFixable(): void {
    $findings = $this->handler->detect('<iframe src="https://player.vimeo.com/video/76979871" allowfullscreen></iframe>');
    self::assertCount(1, $findings);
    self::assertSame(Finding::STATUS_FIXABLE, $findings[0]->status);
  }

  /**
   * @test
   * Appends dnt=1 when there is no query string.
   */
  public function appendsDntWithoutExistingQuery(): void {
    self::assertSame(
      'https://player.vimeo.com/video/76979871?dnt=1',
      $this->handler->transformUrl('https://player.vimeo.com/video/76979871')
    );
  }

  /**
   * @test
   * Appends to an existing query string preserving order and encoding.
   */
  public function appendsToExistingQueryRawAndEntityEncoded(): void {
    self::assertSame(
      'https://player.vimeo.com/video/1?title=0&byline=0&dnt=1',
      $this->handler->transformUrl('https://player.vimeo.com/video/1?title=0&byline=0')
    );
    self::assertSame(
      'https://player.vimeo.com/video/1?title=0&amp;byline=0&amp;dnt=1',
      $this->handler->transformUrl('https://player.vimeo.com/video/1?title=0&amp;byline=0')
    );
  }

  /**
   * @test
   * Existing truthy dnt (either documented value form) means compliant.
   */
  public function existingTruthyDntIsCompliant(): void {
    foreach (['dnt=1', 'dnt=true', 'dnt=yes'] as $existing) {
      self::assertNull($this->handler->transformUrl("https://player.vimeo.com/video/1?$existing"));
    }
    $findings = $this->handler->detect('<iframe src="https://player.vimeo.com/video/1?dnt=1"></iframe>');
    self::assertSame(Finding::STATUS_COMPLIANT, $findings[0]->status);
  }

  /**
   * @test
   * An explicit dnt=0 is corrected, and uppercase DNT is recognized.
   */
  public function correctsExplicitOptOutAndMatchesAnyCase(): void {
    self::assertSame(
      'https://player.vimeo.com/video/1?dnt=1',
      $this->handler->transformUrl('https://player.vimeo.com/video/1?dnt=0')
    );
    self::assertNull($this->handler->transformUrl('https://player.vimeo.com/video/1?DNT=true'));
  }

  /**
   * @test
   * The parameter is inserted before a fragment, not appended after it.
   */
  public function insertsBeforeFragment(): void {
    self::assertSame(
      'https://player.vimeo.com/video/1?dnt=1#t=30s',
      $this->handler->transformUrl('https://player.vimeo.com/video/1#t=30s')
    );
    self::assertSame(
      'https://player.vimeo.com/video/1?title=0&dnt=1#t=30s',
      $this->handler->transformUrl('https://player.vimeo.com/video/1?title=0#t=30s')
    );
  }

  /**
   * @test
   * The configurable value (e.g. dnt=true) is honored.
   */
  public function honorsConfiguredDntValue(): void {
    $original = '<iframe src="https://player.vimeo.com/video/1"></iframe>';
    $result = $this->handler->remediateHtml($original, ['vimeo_dnt_value' => 'true']);
    self::assertStringContainsString('https://player.vimeo.com/video/1?dnt=true', $result->getHtml());
  }

  /**
   * @test
   * The JS Player SDK is flagged manual with guidance.
   */
  public function playerSdkIsManual(): void {
    $findings = $this->handler->detect('<script src="https://player.vimeo.com/player.js"></script>');
    self::assertCount(1, $findings);
    self::assertSame(Finding::STATUS_MANUAL, $findings[0]->status);
    self::assertNotSame('', $findings[0]->suggestion);
  }

  /**
   * @test
   * vimeo.com share URLs used directly as embeds also receive DNT.
   */
  public function handlesVimeoDotComEmbedForm(): void {
    self::assertSame(
      'https://vimeo.com/76979871?dnt=1',
      $this->handler->transformUrl('https://vimeo.com/76979871')
    );
  }

  /**
   * @test
   * Full remediation is idempotent across both ampersand encodings.
   */
  public function remediationIsIdempotent(): void {
    foreach ([
      '<iframe src="https://player.vimeo.com/video/1?title=0&byline=0"></iframe>',
      '<iframe src="https://player.vimeo.com/video/1?title=0&amp;byline=0"></iframe>',
      '<iframe data-src="https://player.vimeo.com/video/2"></iframe>',
    ] as $original) {
      $first = $this->handler->remediateHtml($original);
      self::assertTrue($first->hasChanges(), $original);
      $second = $this->handler->remediateHtml($first->getHtml());
      self::assertFalse($second->hasChanges(), $original);
    }
  }

  /**
   * @test
   * data-src lazy-loading attributes are rewritten too.
   */
  public function rewritesDataSrc(): void {
    $result = $this->handler->remediateHtml('<iframe data-src="https://player.vimeo.com/video/9" src="/ph.png"></iframe>');
    self::assertStringContainsString('data-src="https://player.vimeo.com/video/9?dnt=1"', $result->getHtml());
    self::assertStringContainsString('src="/ph.png"', $result->getHtml());
  }

  /**
   * @test
   * Plain links to vimeo.com are not flagged.
   */
  public function plainLinksAreNotFlagged(): void {
    self::assertSame([], $this->handler->detect('<a href="https://vimeo.com/76979871">Watch on Vimeo</a>'));
  }

}
