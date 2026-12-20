<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * SST-1062 review (PR #1417): the helpers that turn findtekst() output into UTF-8 for JSON read a LATIN9 installation's
 * text as Windows-1252, as findtekst() stores it since SST-1062 (and the browser posts it). They read ISO-8859-1, so
 * – € Š came out as the control characters U+0096, U+0080, U+008A. tutorial_utf8() also left a text whose Windows-1252
 * bytes are valid UTF-8 (ÅŠ is C5 8A) unconverted. The help panel's texts (data-txt) are ASCII JSON, so the browser
 * reads «hverdage 9–16» right whichever charset it picks for the page (a LATIN9 page says ISO-8859-1).
 * jsString() is not changed here: the product lookup hands it ISO-8859-15 text (€ is A4), so it has two encodings.
 *
 * The helpers run as they stand in the page files: tutorial_utf8() from its include file, topbar_utf8(), topbar_h(),
 * topbar_help_host() and the dashboard's $u8 closure cut out of index/mainIncludes/topbar.php and index/dashboard.php
 * (those files print the page when included). UTF8 installations are unchanged.
 *
 * History:
 * 20261220 CL/MMR Created (SST-1062 review, PR #1417).
 *                 Codex round 3: the help panel's data-txt is ASCII JSON; jsString() stays as it is (product lookup).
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

	/**
	 * The help panel's texts reach the page as JSON in an HTML attribute. With JSON_UNESCAPED_UNICODE the UTF-8 bytes of
	 * – stood there as they are, and a page the browser reads as Windows-1252 (a LATIN9 page says ISO-8859-1) showed
	 * «hverdage 9â€“16». ASCII JSON (\u2013) reads the same in any charset.
	 */
	public function testTheHelpPanelTextsAreAsciiJsonThatReadsTheSameInEveryPageCharset(): void
	{
		eval(self::cut('index/mainIncludes/topbar.php', 'function topbar_utf8(', "\n}\n"));
		eval(self::cut('index/mainIncludes/topbar.php', 'function topbar_h(', "\n}\n"));
		eval(self::cut('index/mainIncludes/topbar.php', 'function topbar_help_host(', "\n}\n"));
		eval('function findtekst($id, $sprog) { $p = explode("|", (string) $id, 2); return $p[0] === "8716" ? "hverdage 9\x9616 \x80 \xE6\xF8\xE5" : mb_convert_encoding((string) ($p[1] ?? $p[0]), "Windows-1252", "UTF-8"); }');
		$GLOBALS['db_encode'] = 'LATIN9';
		ob_start();
		topbar_help_host(array('langId' => 1, 'helpSupportSend' => 0, 'helpRecords' => 0), 1);
		$html = (string) ob_get_clean();
		self::assertSame(1, preg_match('/ data-txt="([^"]*)"/', $html, $m), 'the help panel has its texts');
		self::assertSame(1, preg_match('/^[\x20-\x7E]*$/', $m[1]), 'the attribute is ASCII');
		foreach (array('UTF-8', 'Windows-1252') as $pageCharset) {
			// What the browser does: decode the page bytes in its charset, then the entities, then JSON.parse().
			$attribute = html_entity_decode(mb_convert_encoding($m[1], 'UTF-8', $pageCharset), ENT_QUOTES | ENT_HTML5, 'UTF-8');
			$txt = json_decode($attribute, true);
			self::assertSame('hverdage 9–16 € æøå', $txt['8716'], "page read as $pageCharset");
			self::assertSame('Hjælp og Saldi AI', $txt['8700'], "page read as $pageCharset");
		}
	}

	public function testTheGreetingAndSearchTextsAreAsciiJsonToo(): void
	{
		$src = (string) file_get_contents(self::ROOT . '/index/mainIncludes/topbar.php');
		self::assertStringNotContainsString('JSON_UNESCAPED_UNICODE', $src, 'every data-txt in the top bar is ASCII JSON');
	}
}
