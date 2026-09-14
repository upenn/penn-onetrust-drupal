<?php

/**
 * @file
 * PHPUnit tests for the YouTube handler.
 */

namespace Drupal\Tests\penn_onetrust\Unit\Embed;

use Drupal\penn_onetrust\Embed\Finding;
use Drupal\penn_onetrust\Embed\YouTubeHandler;
use PHPUnit\Framework\TestCase;

/**
 * Covers YouTube detection and youtube-nocookie.com rewriting.
 *
 * @group penn_onetrust
 */
final class YouTubeHandlerTest extends TestCase {

  private YouTubeHandler $handler;

  protected function setUp(): void {
    $this->handler = new YouTubeHandler();
  }

  /**
   * @test
   * Detects a standard embed iframe and reports it as fixable.
   */
  public function detectsEmbedIframeAsFixable(): void {
    $findings = $this->handler->detect('<iframe src="https://www.youtube.com/embed/abc123" width="560" height="315"></iframe>');
    self::assertCount(1, $findings);
    self::assertSame(Finding::STATUS_FIXABLE, $findings[0]->status);
    self::assertSame('https://www.youtube.com/embed/abc123', $findings[0]->url);
  }

  /**
   * @test
   * Rewrites to youtube-nocookie.com preserving query and fragment.
   */
  public function rewritesPreservingQueryAndFragment(): void {
    $original = '<iframe src="https://www.youtube.com/embed/abc123?rel=0&amp;modestbranding=1#t=5"></iframe>';
    $result = $this->handler->remediateHtml($original);
    self::assertSame(
      '<iframe src="https://www.youtube-nocookie.com/embed/abc123?rel=0&amp;modestbranding=1#t=5"></iframe>',
      $result->getHtml()
    );
    self::assertCount(1, $result->getChanges());
  }

  /**
   * @test
   * Handles www, bare, and m. host forms; http scheme is preserved.
   */
  public function handlesHostAndSchemeVariants(): void {
    self::assertSame(
      'https://www.youtube-nocookie.com/embed/a',
      $this->handler->transformUrl('https://youtube.com/embed/a')
    );
    self::assertSame(
      'https://www.youtube-nocookie.com/embed/a',
      $this->handler->transformUrl('https://m.youtube.com/embed/a')
    );
    self::assertSame(
      'http://www.youtube-nocookie.com/embed/a',
      $this->handler->transformUrl('http://www.youtube.com/embed/a')
    );
  }

  /**
   * @test
   * Rewrites data-src attributes used by lazy-loading themes.
   */
  public function rewritesDataSrc(): void {
    $original = '<iframe data-src="https://www.youtube.com/embed/xyz" src="/placeholder.png"></iframe>';
    $result = $this->handler->remediateHtml($original);
    self::assertStringContainsString('data-src="https://www.youtube-nocookie.com/embed/xyz"', $result->getHtml());
    self::assertStringContainsString('src="/placeholder.png"', $result->getHtml());
  }

  /**
   * @test
   * Embeds already on youtube-nocookie.com are compliant and untouched.
   */
  public function alreadyNocookieIsCompliantAndUntouched(): void {
    $original = '<iframe src="https://www.youtube-nocookie.com/embed/abc123"></iframe>';
    self::assertSame([Finding::STATUS_COMPLIANT], array_map(static fn($f) => $f->status, $this->handler->detect($original)));
    self::assertFalse($this->handler->remediateHtml($original)->hasChanges());
  }

  /**
   * @test
   * /watch framed directly and youtu.be links are flagged manual, never rewritten.
   */
  public function nonEmbedPathsAreManual(): void {
    $html = '<iframe src="https://www.youtube.com/watch?v=abc"></iframe><iframe src="https://youtu.be/abc"></iframe>';
    $findings = $this->handler->detect($html);
    self::assertCount(2, $findings);
    foreach ($findings as $finding) {
      self::assertSame(Finding::STATUS_MANUAL, $finding->status);
    }
    self::assertFalse($this->handler->remediateHtml($html)->hasChanges());
  }

  /**
   * @test
   * The JS iframe API is detected and flagged manual with guidance.
   */
  public function javaScriptApiIsManual(): void {
    $findings = $this->handler->detect('<script src="https://www.youtube.com/iframe_api"></script>');
    self::assertCount(1, $findings);
    self::assertSame(Finding::STATUS_MANUAL, $findings[0]->status);
    self::assertNotSame('', $findings[0]->suggestion);
  }

  /**
   * @test
   * Plain links to YouTube (hrefs) are not flagged — links set no cookies.
   */
  public function plainLinksAreNotFlagged(): void {
    $html = '<p>Watch <a href="https://www.youtube.com/watch?v=abc">our video</a> on YouTube.</p>';
    self::assertSame([], $this->handler->detect($html));
  }

  /**
   * @test
   * Bare URLs in plain text (oEmbed source fields) are reported manual.
   */
  public function bareUrlIsReported(): void {
    $findings = $this->handler->detect('https://www.youtube.com/watch?v=abc');
    self::assertCount(1, $findings);
    self::assertSame(Finding::STATUS_MANUAL, $findings[0]->status);
  }

  /**
   * @test
   * Remediation is idempotent and leaves unrelated markup byte-identical.
   */
  public function isIdempotentAndLeavesOtherMarkupAlone(): void {
    $original = '<div class="wrapper"><blockquote><iframe src="https://www.youtube.com/embed/a"></iframe>'
      . '<iframe src="https://example.com/embed/other"></iframe></blockquote></div>';
    $first = $this->handler->remediateHtml($original);
    $second = $this->handler->remediateHtml($first->getHtml());
    self::assertTrue($first->hasChanges());
    self::assertFalse($second->hasChanges());
    self::assertStringContainsString('https://example.com/embed/other', $first->getHtml());
    self::assertStringContainsString('<div class="wrapper"><blockquote>', $first->getHtml());
  }

}
