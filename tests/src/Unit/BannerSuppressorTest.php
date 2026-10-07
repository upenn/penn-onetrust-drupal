<?php

/**
 * @file
 * PHPUnit tests for the non-production host matching behind banner suppression.
 */

namespace Drupal\Tests\penn_onetrust\Unit;

use Drupal\penn_onetrust\BannerSuppressor;
use PHPUnit\Framework\TestCase;

/**
 * Wildcard semantics matter here: a pattern must never suppress production.
 *
 * @group penn_onetrust
 */
final class BannerSuppressorTest extends TestCase {

  /**
   * @test
   * Bare patterns match only the exact host.
   */
  public function exactHostMatches(): void {
    self::assertTrue(BannerSuppressor::hostMatches('dev.example.com', "dev.example.com"));
    self::assertFalse(BannerSuppressor::hostMatches('dev.example.com', "prod.example.com"));
    self::assertFalse(BannerSuppressor::hostMatches('example.com', "dev.example.com"));
  }

  /**
   * @test
   * Wildcards match subdomains but never the bare domain.
   */
  public function wildcardsMatchSubdomainsOnly(): void {
    $patterns = "*.pantheonsite.io";
    self::assertTrue(BannerSuppressor::hostMatches('dev-my-site.pantheonsite.io', $patterns));
    self::assertTrue(BannerSuppressor::hostMatches('test-my-site.pantheonsite.io', $patterns));
    self::assertFalse(BannerSuppressor::hostMatches('pantheonsite.io', $patterns));
  }

  /**
   * @test
   * A suffix match must respect the label boundary, not just the string end.
   */
  public function suffixMatchRespectsLabelBoundaries(): void {
    self::assertFalse(BannerSuppressor::hostMatches('notdev.site', "*.dev.site"));
    self::assertFalse(BannerSuppressor::hostMatches('evil-example.com', "*.example.com"));
  }

  /**
   * @test
   * Hosts and patterns are case-insensitive; whitespace and CRLF tolerated.
   */
  public function inputIsNormalized(): void {
    self::assertTrue(BannerSuppressor::hostMatches('DEV.Example.COM', "dev.example.com"));
    self::assertTrue(BannerSuppressor::hostMatches('dev.example.com', "  Dev.Example.Com  "));
    self::assertTrue(BannerSuppressor::hostMatches('x.lndo.site', "*.LNDO.site\r\n"));
  }

  /**
   * @test
   * Leading-dot patterns behave like the explicit wildcard form.
   */
  public function leadingDotBehavesLikeWildcard(): void {
    self::assertTrue(BannerSuppressor::hostMatches('a.example.com', ".example.com"));
    self::assertFalse(BannerSuppressor::hostMatches('example.com', ".example.com"));
  }

  /**
   * @test
   * Blank lines and # comments are ignored.
   */
  public function commentsAndBlankLinesAreIgnored(): void {
    $patterns = "# local development\n\nlocalhost\n  # staging\n*.staging.example.com\n";
    self::assertSame(['localhost', '*.staging.example.com'], BannerSuppressor::parsePatterns($patterns));
    self::assertTrue(BannerSuppressor::hostMatches('localhost', $patterns));
    self::assertTrue(BannerSuppressor::hostMatches('v2.staging.example.com', $patterns));
    self::assertFalse(BannerSuppressor::hostMatches('example.com', $patterns));
  }

  /**
   * @test
   * Empty hosts and empty pattern lists never suppress.
   */
  public function emptyInputsNeverMatch(): void {
    self::assertFalse(BannerSuppressor::hostMatches('', "localhost"));
    self::assertFalse(BannerSuppressor::hostMatches('localhost', ''));
    self::assertFalse(BannerSuppressor::hostMatches('localhost', "   \n# only a comment\n"));
    self::assertSame([], BannerSuppressor::parsePatterns(''));
  }

}
