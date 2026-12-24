<?php
// tests/characterization/includes/ordrefunc/StoredItemNumberCharsetTest.test.php
//
// SST-1238: opret_ordrelinje() copies the item's number and unit from the item card to the order line. It escaped them
// with db_escape_string(), which on a LATIN9 installation converts text that is also valid UTF-8 to Windows-1252, as
// for input from the browser (MB-135). A value read from the database is already in the connection's charset, so an
// item number such as LATÃž9 (LATIN9 bytes 4C 41 54 C3 B8 39, where C3 B8 is "ø" in UTF-8) reached the line as LATø9.
// Now both are escaped with db_escape_string(..., false) and the line keeps the item card's bytes. A plain Danish item
// number (RØD42, bytes 52 D8 44 34 32, not valid UTF-8) and UTF8 installations were never converted and still are not.
//
// SST-1241: the item card's text (varer.beskrivelse, or varetekster.tekst in the order's form language) is copied the same way and
// is now also escaped with db_escape_string(..., false). The till (art PO) adds a repeated scan of an item to the line
// it finds by that text; it escaped the already escaped text a second time, so an apostrophe was doubled twice and a
// second scan of such an item made a new line. The lookup now uses the escaped text as it is, so the lookup and the
// stored line agree on every installation, and a second scan gives quantity 2.
//
// Requires the docker-compose stack (or a local PostgreSQL through SALDI_CHAR_*) - skips cleanly otherwise.
//
// History:
// 20261224 CL/MMR SST-1238 Created.
// 20261224 CL/MMR SST-1241 The item card's text, the text in the order language, the till's own text and a second scan at the till.

require_once __DIR__ . '/../../support/CharacterizationTestCase.php';

use PHPUnit\Framework\Attributes\DataProvider;

final class StoredItemNumberCharsetTest extends CharacterizationTestCase
{
    /** @var list<int> varer.id of the items a test made; removed again, so the next test's number is unique */
    private array $items = [];

    /** The form language a test made (grupper art VSPR) */
    private const LANGUAGE = 'Tegnsaetsprog';

    protected function tearDown(): void
    {
        if ($this->items !== []) {
            $ids = '{' . implode(',', $this->items) . '}';
            self::rows('DELETE FROM ordrelinjer WHERE vare_id = ANY($1::int[])', [$ids]);
            self::rows('DELETE FROM varetekster WHERE vare_id = ANY($1::int[])', [$ids]);
            self::rows('DELETE FROM varer WHERE id = ANY($1::int[])', [$ids]);
            $this->items = [];
        }
        self::rows("DELETE FROM grupper WHERE art = 'VSPR' AND box1 = $1", [self::LANGUAGE]);
        parent::tearDown();
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}> [installation charset, item number, unit], as UTF-8
     *         text in the test stack's UTF8 database. LATÃž9 and Ãžk are, in LATIN9, the bytes of UTF-8 "LATø9" and "øk".
     */
    public static function itemsAndCharsets(): array
    {
        return [
            'LATIN9, number and unit with C3 B8' => ['LATIN9', 'LATÃž9', 'Ãžk'],
            'LATIN9, unit with C3 B8 only' => ['LATIN9', 'ENH38', 'Ãžk'],
            'LATIN9, plain Danish letters' => ['LATIN9', 'RØD42', 'stk'],
            'UTF8, number and unit with Ãž' => ['UTF8', 'LATÃž9', 'Ãžk'],
            'UTF8, plain Danish letters' => ['UTF8', 'RØD42', 'stk'],
        ];
    }

    /**
     * Adds a line to a new order through the runner.
     *
     * @param string $charset The installation's charset.
     * @param int $itemId The item to add, or 0 to look it up by $typed.
     * @param string $typed The typed item number (UTF-8; the runner converts it as the browser posts it).
     * @param string $art DO (the order page) or PO (the till).
     * @param int $count How many times the line is added (2: the item is scanned again).
     * @param string $text The text typed in the till's text field (UTF-8), or '' for the item card's text.
     * @param string $language The order's form language, or '' for none.
     * @return array{0: array<string, mixed>, 1: list<array{vare_id: string, varenr: string, enhed: string, beskrivelse: string, antal: string, pris: string}>}
     *         [runner answer, the order's item lines]
     */
    private function addLine(
        string $charset,
        int $itemId,
        string $typed = '',
        string $art = 'DO',
        int $count = 1,
        string $text = '',
        string $language = ''
    ): array {
        $order = self::$fx->order(self::$fx->debtor(), []);
        $out = $this->runChildJson(
            'run_order_line_charset.php',
            [CharacterizationEnv::testDb(), (string)$order['id'], (string)$itemId, $typed, $charset, $art, (string)$count, $text, $language]
        );
        $lines = self::rows(
            'SELECT vare_id, varenr, enhed, beskrivelse, antal::float8 AS antal, pris::float8 AS pris
               FROM ordrelinjer WHERE ordre_id = $1 AND vare_id > 0 ORDER BY id',
            [$order['id']]
        );
        return [$out, $lines];
    }

    /** @return array{id: int, varenr: string} an item with this text, 40,00 ex VAT */
    private function itemWithText(string $text): array
    {
        $item = self::$fx->item(['beskrivelse' => $text, 'salgspris' => 40.00]);
        $this->items[] = $item['id'];
        return $item;
    }

    /**
     * @return array<string, array{0: string, 1: string}> [installation charset, item text], as UTF-8 text in the test
     *         stack's UTF8 database. BrÃžd is, in LATIN9, the bytes of UTF-8 "Brød".
     */
    public static function textsAndCharsets(): array
    {
        return [
            'LATIN9, text with C3 B8' => ['LATIN9', 'BrÃžd'],
            'LATIN9, text with C3 B8 and an apostrophe' => ['LATIN9', "Kong's BrÃžd"],
            'LATIN9, plain Danish letters' => ['LATIN9', 'Rødt brød'],
            'UTF8, text with Ãž' => ['UTF8', 'BrÃžd'],
            'UTF8, apostrophe' => ['UTF8', "Kong's brød"],
        ];
    }

    /** The line added for an item found by its id has the item card's text, byte for byte. */
    #[DataProvider('textsAndCharsets')]
    public function test_the_line_keeps_the_item_cards_text(string $charset, string $text): void
    {
        $item = $this->itemWithText($text);

        [$out, $lines] = $this->addLine($charset, $item['id']);

        $this->assertEqualsWithDelta(40.0, (float)$out['opret_ordrelinje'], 0.0001, 'opret_ordrelinje() answers the line sum, no message');
        $this->assertCount(1, $lines, 'one item line on the order');
        $this->assertSame(bin2hex($text), bin2hex($lines[0]['beskrivelse']), "the line's text is the item card's ($text)");
    }

    /** The same item scanned twice at the till is one line with quantity 2 and the item card's text. */
    #[DataProvider('textsAndCharsets')]
    public function test_a_second_scan_at_the_till_adds_to_the_line(string $charset, string $text): void
    {
        $item = $this->itemWithText($text);

        [$out, $lines] = $this->addLine($charset, $item['id'], '', 'PO', 2);

        $this->assertCount(1, $lines, 'the second scan adds to the first line instead of making a new one');
        $this->assertEqualsWithDelta(2.0, (float)$lines[0]['antal'], 0.0001, 'quantity 2');
        $this->assertSame(bin2hex($text), bin2hex($lines[0]['beskrivelse']), "the line's text is the item card's ($text)");
        $this->assertEqualsWithDelta(40.0, (float)$lines[0]['pris'], 0.0001);
        $this->assertEqualsWithDelta(80.0, (float)$out['opret_ordrelinje'], 0.0001, 'the second call answers the sum of quantity 2');
    }

    /** A text typed in the till's text field is kept, and the same item scanned again with it adds to that line. */
    #[DataProvider('charsets')]
    public function test_the_tills_own_text_is_kept_and_a_second_scan_adds_to_it(string $charset): void
    {
        $item = $this->itemWithText('Tegnsaet vare');

        [, $lines] = $this->addLine($charset, $item['id'], '', 'PO', 2, "Kong's brød");

        $this->assertCount(1, $lines, 'the second scan adds to the first line instead of making a new one');
        $this->assertEqualsWithDelta(2.0, (float)$lines[0]['antal'], 0.0001, 'quantity 2');
        $this->assertSame(bin2hex("Kong's brød"), bin2hex($lines[0]['beskrivelse']), "the line's text is the typed text");
    }

    /** With a form language on the order, the line has the item's text in that language, byte for byte. */
    #[DataProvider('charsets')]
    public function test_the_line_keeps_the_items_text_in_the_order_language(string $charset): void
    {
        $item = $this->itemWithText('Tegnsaet vare');
        self::rows(
            "INSERT INTO grupper (beskrivelse, kodenr, art, box1) VALUES ($1, '97', 'VSPR', $1)",
            [self::LANGUAGE]
        );
        self::rows("INSERT INTO varetekster (sprog_id, vare_id, tekst) VALUES (97, $1, $2)", [$item['id'], "Kong's BrÃžd (en)"]);

        [$out, $lines] = $this->addLine($charset, $item['id'], '', 'DO', 1, '', self::LANGUAGE);

        $this->assertEqualsWithDelta(40.0, (float)$out['opret_ordrelinje'], 0.0001, 'opret_ordrelinje() answers the line sum, no message');
        $this->assertCount(1, $lines, 'one item line on the order');
        $this->assertSame(bin2hex("Kong's BrÃžd (en)"), bin2hex($lines[0]['beskrivelse']), "the line's text is the item's text in the order language");
    }

    /** @return array{id: int, varenr: string} an item with this number and unit, 40,00 ex VAT */
    private function item(string $varenr, string $unit): array
    {
        $item = self::$fx->item(['varenr' => $varenr, 'beskrivelse' => 'Tegnsaet vare', 'salgspris' => 40.00]);
        $this->items[] = $item['id'];
        self::rows('UPDATE varer SET enhed = $1 WHERE id = $2', [$unit, $item['id']]);
        return $item;
    }

    /** The line added for an item found by its id has the item card's number and unit, byte for byte. */
    #[DataProvider('itemsAndCharsets')]
    public function test_the_line_keeps_the_stored_item_number_and_unit(string $charset, string $varenr, string $unit): void
    {
        $item = $this->item($varenr, $unit);

        [$out, $lines] = $this->addLine($charset, $item['id']);

        $this->assertEqualsWithDelta(40.0, (float)$out['opret_ordrelinje'], 0.0001, 'opret_ordrelinje() answers the line sum, no message');
        $this->assertCount(1, $lines, 'one item line on the order');
        $this->assertSame($item['id'], (int)$lines[0]['vare_id']);
        $this->assertSame(bin2hex($varenr), bin2hex($lines[0]['varenr']), "the line's item number is the item card's ($varenr)");
        $this->assertSame(bin2hex($unit), bin2hex($lines[0]['enhed']), "the line's unit is the item card's ($unit)");
        $this->assertEqualsWithDelta(1.0, (float)$lines[0]['antal'], 0.0001);
        $this->assertEqualsWithDelta(40.0, (float)$lines[0]['pris'], 0.0001);
    }

    /** @return array<string, array{0: string}> installation charset */
    public static function charsets(): array
    {
        return ['LATIN9' => ['LATIN9'], 'UTF8' => ['UTF8']];
    }

    /** A plain Danish item number typed on the order (as the browser posts it on the installation) still finds the item. */
    #[DataProvider('charsets')]
    public function test_a_typed_plain_danish_item_number_is_found_and_kept(string $charset): void
    {
        $item = $this->item('RØD42', 'stk');

        [$out, $lines] = $this->addLine($charset, 0, 'RØD42');

        $this->assertEqualsWithDelta(40.0, (float)$out['opret_ordrelinje'], 0.0001, 'opret_ordrelinje() answers the line sum, no message');
        $this->assertCount(1, $lines, 'one item line on the order');
        $this->assertSame($item['id'], (int)$lines[0]['vare_id'], 'the typed number found the item');
        $this->assertSame(bin2hex('RØD42'), bin2hex($lines[0]['varenr']), "the line's item number is RØD42");
        $this->assertSame('stk', $lines[0]['enhed']);
    }
}
