<?php

/**
 * @file
 * PHPUnit tests for the default domain script ID and "-test" detection.
 */

namespace Drupal\Tests\penn_onetrust\Unit;

use Drupal\penn_onetrust\ScriptInserter;
use PHPUnit\Framework\TestCase;

/**
 * Sites must get the university-wide ID out of the box, and test mode must be
 * recognized so the UI can warn before launch.
 *
 * @group penn_onetrust
 */
final class ScriptInserterTest extends TestCase {

  /**
   * @test
   * The install config pre-fills the university-wide ID.
   */
  public function installConfigUsesUniversityWideId(): void {
    $yaml = file_get_contents(dirname(__DIR__, 3) . '/config/install/penn_onetrust.settings.yml');
    self::assertMatchesRegularExpression(
      "/^domain_script: '" . preg_quote(ScriptInserter::DEFAULT_DOMAIN_SCRIPT, '/') . "'$/m",
      $yaml
    );
  }

  /**
   * @test
   * Only a trailing "-test" switches OneTrust to its test script.
   */
  public function detectsTestSuffix(): void {
    $production = ScriptInserter::DEFAULT_DOMAIN_SCRIPT;
    self::assertFalse(ScriptInserter::isTestId($production));
    self::assertFalse(ScriptInserter::isTestId(''));
    self::assertTrue(ScriptInserter::isTestId($production . '-test'));
    self::assertTrue(ScriptInserter::isTestId($production . '-test '));
    self::assertFalse(ScriptInserter::isTestId($production . '-TEST'));
    self::assertFalse(ScriptInserter::isTestId($production . '_test'));
  }

}
