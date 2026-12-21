<?php
// tests/characterization/includes/ordrefunc/TextLookupEditPencilTest.test.php
//
// SST-1067: in the text lookup on a customer order (tekstopslag() in includes/ordrefunc.php) every text row has
// an edit link to debitor/ret_tekst_ordre.php. It used to hold only an empty <span class="checkmark">, a class the
// lookup page does not style, inside mis-nested HTML (<span><a>...</span></span></a>), so the link measured 0x0 px
// and could not be clicked. The row's edit cell now shows the 16x16 pencil ikoner/rename.png inside the link.
//
// The page needs a session and a database, so the edit cell's print statements are read out of the function and
// run with a fixed row, as OrderTextReviewTest does for the text cell.
//
// History:
// 20261221 CL/MMR SST-1067 Created.

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class TextLookupEditPencilTest extends TestCase
{
	/** The HTML of one row's edit cell (order 7, text 9). */
	private static function editCell(): string
	{
		$source = (string) file_get_contents(__DIR__ . '/../../../../includes/ordrefunc.php');
		$start = strpos($source, "\nfunction tekstopslag(");
		self::assertNotFalse($start, 'tekstopslag() is in includes/ordrefunc.php');
		$end = strpos($source, "\nfunction ", $start + 1);
		$function = substr($source, $start, $end === false ? null : $end - $start);
		self::assertSame(1, preg_match('/^\s*print "<td title=\\\\"Ret tekst\\\\"[^\n]*\n(.*?)^\s*print "<\/td>\\\\n";/ms', $function, $match), 'the edit cell is printed in tekstopslag()');
		$id = 7;
		$r = ['id' => 9];
		ob_start();
		try {
			eval($match[0]);
		} finally {
			$html = (string) ob_get_clean();
		}
		return $html;
	}

	public function testEditLinkShowsThePencilImage(): void
	{
		$html = self::editCell();
		self::assertMatchesRegularExpression('#<a href="ret_tekst_ordre\.php\?id=7&amp;tekst_id=9"><img src="\.\./ikoner/rename\.png" alt="Ret tekst"[^>]*></a>#', $html);
		self::assertFileExists(__DIR__ . '/../../../../ikoner/rename.png');
		self::assertStringNotContainsString('checkmark', $html);
	}

	public function testEditCellNestsItsTags(): void
	{
		$html = self::editCell();
		$stack = [];
		preg_match_all('#<(/?)(td|a|span)\b[^>]*>#i', $html, $tags, PREG_SET_ORDER);
		foreach ($tags as $tag) {
			$name = strtolower($tag[2]);
			if ($tag[1] === '') {
				$stack[] = $name;
			} else {
				self::assertSame($name, array_pop($stack), 'closing </' . $name . '> matches the last open tag in: ' . $html);
			}
		}
		self::assertSame([], $stack, 'every tag in the edit cell is closed: ' . $html);
	}
}
