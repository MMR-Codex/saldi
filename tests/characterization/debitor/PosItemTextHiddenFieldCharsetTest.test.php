<?php
// 20261224 CL/MMR SST-1244 The till's hidden field beskrivelse_old must give the item text back unchanged on a LATIN9 ledger.
//                 varescan() (debitor/func/pos_ordre_itemscan.php) writes the scanned item's text in the hidden field beskrivelse_old.
//                 When the quantity is entered, debitor/pos_ordre.php stores that field as the line text.
//                 htmlentities() without a charset assumed UTF-8, so the ISO-8859-15 bytes for æ, ø and å became the replacement character and the line was stored as «Rï¿?dt brï¿?d».
//
// varescan() is a page function with dozens of globals, so the one print statement is lifted from the shipped
// source, together with boks_charset() from includes/std_func.php, which gives the page's charset.
// The browser side is simulated: it decodes the attribute's entities and sends the value back in the page's charset.

namespace Saldi\Tests\PosItemTextHiddenFieldCharset;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function Saldi\Tests\PosCallSites\liftBetween;
use function Saldi\Tests\PosCallSites\liftBlock;
use function Saldi\Tests\PosCallSites\shipped;

final class PosItemTextHiddenFieldCharsetTest extends TestCase
{
    protected function setUp(): void
    {
        require_once __DIR__ . '/support/pos_call_sites_database.php';
        self::liftFragment();
        $GLOBALS['charset'] = null;
        $GLOBALS['db_encode'] = null;
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['charset'], $GLOBALS['db_encode']);
    }

    private static function liftFragment(): void
    {
        static $lifted = false;
        if ($lifted) {
            return;
        }
        $print = liftBetween(
            shipped('debitor/func/pos_ordre_itemscan.php'),
            "print \"<input type='hidden' name = 'beskrivelse_old'",
            '\\n";'
        );
        $boksCharset = liftBlock(shipped('includes/std_func.php'), 'function boks_charset()');
        eval('namespace ' . __NAMESPACE__ . '; '
            . $boksCharset . "\n"
            . 'function hidden_text_field(array $beskrivelse): string { ob_start(); ' . $print . ' return ob_get_clean(); }');
        $lifted = true;
    }

    /**
     * The value the browser sends back for the hidden field: the attribute's entities decoded, in the page's charset.
     */
    private static function postedBack(string $html, string $pageCharset): string
    {
        self::assertSame(1, preg_match('/^<input type=\'hidden\' name = \'beskrivelse_old\' value="([^"]*)">\n$/', $html, $m),
            'the field is one well-formed input: ' . $html);
        return html_entity_decode($m[1], ENT_QUOTES | ENT_HTML401, $pageCharset);
    }

    /** @return array<string, array{string}> */
    public static function latin9Texts(): array
    {
        return [
            'æøå' => ["R\xF8dt br\xF8d"],
            'apostrophe' => ["Kong's br\xF8d"],
            'capitals and euro' => ["\xC6BLE \xD8L \xC5L \xA4 5"],
            'double quote and angle brackets' => ["Gr\xF8n \"te\" <stor>"],
        ];
    }

    #[DataProvider('latin9Texts')]
    public function testALatin9TextComesBackUnchanged(string $text): void
    {
        $GLOBALS['db_encode'] = 'LATIN9';
        $GLOBALS['charset'] = 'ISO-8859-1';

        $html = hidden_text_field([$text]);

        self::assertStringNotContainsString("\xEF\xBF\xBD", $html, 'a LATIN9 letter became the replacement character');
        self::assertStringNotContainsString('&#65533;', $html);
        self::assertSame($text, self::postedBack($html, 'ISO-8859-1'));
    }

    public function testWithoutCharsetTheLedgerEncodingDecides(): void
    {
        $GLOBALS['db_encode'] = 'LATIN9';

        self::assertSame("R\xF8dt br\xF8d", self::postedBack(hidden_text_field(["R\xF8dt br\xF8d"]), 'ISO-8859-1'));
    }

    /** @return array<string, array{string}> */
    public static function utf8Texts(): array
    {
        return [
            'æøå' => ['Rødt brød'],
            'apostrophe' => ["Kong's brød"],
            'capitals and euro' => ['ÆBLE ØL ÅL € 5'],
            'double quote and angle brackets' => ['Grøn "te" <stor>'],
        ];
    }

    #[DataProvider('utf8Texts')]
    public function testAUtf8TextComesBackUnchanged(string $text): void
    {
        $GLOBALS['db_encode'] = 'UTF8';
        $GLOBALS['charset'] = 'UTF-8';

        self::assertSame($text, self::postedBack(hidden_text_field([$text]), 'UTF-8'));
    }
}
