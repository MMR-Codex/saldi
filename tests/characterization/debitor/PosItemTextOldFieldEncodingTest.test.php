<?php
// tests/characterization/debitor/PosItemTextOldFieldEncodingTest.test.php
//
// SST-1249: after a scan the till (debitor/pos_ordre.php) gets the item's text back in the hidden field
// beskrivelse_old, which varescan() (debitor/func/pos_ordre_itemscan.php) prints from the database (the item card,
// a MySale label, or the line's own text on a correction). When the cashier types the quantity, pos_ordre.php
// escapes that field and opret_ordrelinje() stores it as the line's text.
// The field holds text from the database in the connection encoding, but it was escaped with db_escape_string()'s
// input conversion (db_normalize_encoding(), MB-135): on a LATIN9 ledger a text whose bytes also happen to be valid
// UTF-8, such as «BrÃžd» (42 72 c3 b8 64), was converted to «Brød». The field is now escaped without that
// conversion, as other values read from the database are (db_escape_string(..., false)).
//
// Lifts the shipped statement from pos_ordre.php and runs it on a connection in the ledger's encoding (LATIN9 or
// UTF8), then reads the escaped value back through the same connection, as the insert stores it.
// Made-up texts only.
//
// Requires the docker-compose stack - skips cleanly otherwise.
//
// History:
// 20261224 CL/MMR SST-1249 Created.

require_once __DIR__ . '/../support/CharacterizationTestCase.php';
require_once __DIR__ . '/../../../includes/db_query.php';
require_once __DIR__ . '/../../../includes/std_func.php';

final class PosItemTextOldFieldEncodingTest extends CharacterizationTestCase
{
    /** The statement in debitor/pos_ordre.php that reads the hidden field, as shipped. */
    private static function statement(): string
    {
        $source = (string)file_get_contents(__DIR__ . '/../../../debitor/pos_ordre.php');
        $found = preg_match_all('/^\s*(\$beskrivelse_old = db_escape_string\(.*\);)/m', $source, $m);
        self::assertSame(1, $found, 'pos_ordre.php reads beskrivelse_old in one statement');
        return $m[1][0];
    }

    /**
     * The value pos_ordre.php gets from the posted field, escaped by the shipped statement, as the database reads it
     * back through a connection in $encoding.
     */
    private function storedText(string $encoding, string $posted): string
    {
        $conn = CharacterizationEnv::connect(CharacterizationEnv::testDb());
        $this->assertSame(0, pg_set_client_encoding($conn, $encoding), "client encoding $encoding");
        $GLOBALS['connection'] = $conn;
        $GLOBALS['db_type'] = 'postgresql';
        $GLOBALS['db_encode'] = $encoding;
        $_POST = ['beskrivelse_old' => $posted];
        $beskrivelse_old = null;
        eval(self::statement());
        $row = pg_fetch_row(pg_query($conn, "SELECT '$beskrivelse_old'::text"));
        pg_close($conn);
        unset($GLOBALS['connection'], $GLOBALS['db_type'], $GLOBALS['db_encode']);
        $_POST = [];
        return (string)$row[0];
    }

    /** @return array<string, array{string, string}> ledger encoding, item text (UTF-8 here) */
    public static function texts(): array
    {
        return [
            'LATIN9, bytes that are also valid UTF-8' => ['LATIN9', 'BrÃžd'],
            'LATIN9, Danish letters' => ['LATIN9', 'Rødt brød'],
            'LATIN9, apostrophe and euro' => ['LATIN9', "Kong's brød € 5"],
            'UTF8, Danish letters' => ['UTF8', 'Rødt brød'],
            'UTF8, apostrophe and euro' => ['UTF8', "Kong's brød € 5"],
        ];
    }

    /** The browser posts the field back in the page's charset: the ledger's own bytes. */
    #[\PHPUnit\Framework\Attributes\DataProvider('texts')]
    public function test_the_item_text_from_the_hidden_field_is_stored_as_the_item_card_has_it(string $encoding, string $text): void
    {
        $bytes = $encoding === 'LATIN9' ? mb_convert_encoding($text, 'ISO-8859-15', 'UTF-8') : $text;

        $this->assertSame(bin2hex($bytes), bin2hex($this->storedText($encoding, $bytes)), 'the line gets the item card\'s text byte for byte');
    }
}
