<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * SST-1062 review (PR #1417): the helpers that turn findtekst() output into UTF-8 for JSON or JavaScript read a LATIN9
 * installation's text as Windows-1252, as findtekst() stores it since SST-1062 (and the browser posts it). They read
 * ISO-8859-1 (or ISO-8859-15), so – € Š came out as the control characters U+0096, U+0080, U+008A (and ½ as œ in
 * jsString()). tutorial_utf8() also left a text whose Windows-1252 bytes are valid UTF-8 (ÅŠ is C5 8A) unconverted.
 *
 * The helpers run as they stand in the page files: tutorial_utf8() and jsString() from their include files,
 * topbar_utf8() and the dashboard's $u8 closure cut out of index/mainIncludes/topbar.php and index/dashboard.php
 * (those files print the page when included). UTF8 installations are unchanged.
 *
 * History:
 * 20261220 CL/MMR Created (SST-1062 review, PR #1417).
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class Latin9TextDecodersTest extends TestCase
{
	private const ROOT = __DIR__ . '/../../..';

	/** «den – f.eks. € Š ½» and ÅŠ in Windows-1252, as findtekst() stores it on a LATIN9 installation. */
	private const STORED = "den \x96 f.eks. \x80 \x8A \xBD \xC5\x8A";

	private const UTF8 = 'den – f.eks. € Š ½ ÅŠ';

	/** The source of one function or closure, from its first line to the first line that is just its closing brace. */
	private static function cut(string $file, string $start, string $end): string
	{
		$src = (string) file_get_contents(self::ROOT . '/' . $file);
		$from = strpos($src, $start);
		self::assertNotFalse($from, "$start is missing from $file");
		$to = strpos($src, $end, $from);
		self::assertNotFalse($to, "the end of $start is missing from $file");
		return substr($src, $from, $to - $from + strlen($end));
	}

	private static function loadTutorial(): void
	{
		$level = ob_get_level();
		require_once self::ROOT . '/includes/tutorial.php'; // opens an output buffer of its own (ob_start())
		while (ob_get_level() > $level) {
			ob_end_clean();
		}
	}

	public function testTheTourReadsALatin9TextAsWindows1252(): void
	{
		$GLOBALS['db_encode'] = 'LATIN9';
		self::loadTutorial();
		self::assertSame(self::UTF8, tutorial_utf8(self::STORED));
		self::assertSame('ÅŠ', tutorial_utf8("\xC5\x8A"), 'bytes that are also valid UTF-8 are converted too');
		self::assertSame('{"c":"den \u2013 f.eks."}', json_encode(array('c' => tutorial_utf8("den \x96 f.eks."))));
	}

	public function testTheTourLeavesAUtf8InstallationsTextAsItIs(): void
	{
		$GLOBALS['db_encode'] = 'UTF8';
		self::loadTutorial();
		self::assertSame(self::UTF8, tutorial_utf8(self::UTF8));
	}

	public function testTheTourWithoutADatabaseEncodingConvertsOnlyTextThatIsNotUtf8(): void
	{
		unset($GLOBALS['db_encode']);
		self::loadTutorial();
		self::assertSame(self::UTF8, tutorial_utf8(self::UTF8));
		self::assertSame('den – f.eks.', tutorial_utf8("den \x96 f.eks."));
	}

	public function testTheHelpPanelReadsALatin9TextAsWindows1252(): void
	{
		eval(self::cut('index/mainIncludes/topbar.php', 'function topbar_utf8(', "\n}\n"));
		$GLOBALS['db_encode'] = 'LATIN9';
		self::assertSame(self::UTF8, topbar_utf8(self::STORED));
		self::assertSame('hverdage 9–16', topbar_utf8("hverdage 9\x9616"));
		$GLOBALS['db_encode'] = 'UTF8';
		self::assertSame(self::UTF8, topbar_utf8(self::UTF8));
	}

	public function testTheDashboardLabelsReadALatin9TextAsWindows1252(): void
	{
		$charset = 'ISO-8859-1';
		$u8 = null;
		eval(self::cut('index/dashboard.php', '$u8 = function', "\n};\n"));
		self::assertSame(self::UTF8, $u8(self::STORED));
		self::assertSame('Forfalden 1–15 dage', $u8("Forfalden 1\x9615 dage"));
		$charset = 'UTF-8';
		eval(self::cut('index/dashboard.php', '$u8 = function', "\n};\n"));
		self::assertSame(self::UTF8, $u8(self::UTF8));
	}

	public function testJsStringReadsALatin9TextAsWindows1252(): void
	{
		require_once self::ROOT . '/includes/stdFunc/jsString.php';
		$GLOBALS['db_encode'] = 'LATIN9';
		self::assertSame(json_encode(self::UTF8, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT), jsString(array(self::STORED)));
		self::assertSame('"\u00bd \u20ac"', jsString(array("\xBD", ' ', "\x80")), '½ and € as the browser posted them');
		$GLOBALS['db_encode'] = 'UTF8';
		self::assertSame(json_encode(self::UTF8, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT), jsString(array(self::UTF8)));
	}
}
