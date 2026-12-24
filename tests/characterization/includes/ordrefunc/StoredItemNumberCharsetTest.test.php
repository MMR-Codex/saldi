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
// Requires the docker-compose stack (or a local PostgreSQL through SALDI_CHAR_*) - skips cleanly otherwise.
//
// History:
// 20261224 CL/MMR SST-1238 Created.

require_once __DIR__ . '/../../support/CharacterizationTestCase.php';

use PHPUnit\Framework\Attributes\DataProvider;

final class StoredItemNumberCharsetTest extends CharacterizationTestCase
{
    /** @var list<int> varer.id of the items a test made; removed again, so the next test's number is unique */
    private array $items = [];

    protected function tearDown(): void
    {
        if ($this->items !== []) {
            $ids = '{' . implode(',', $this->items) . '}';
            self::rows('DELETE FROM ordrelinjer WHERE vare_id = ANY($1::int[])', [$ids]);
            self::rows('DELETE FROM varer WHERE id = ANY($1::int[])', [$ids]);
            $this->items = [];
        }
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
     * @return array{0: array<string, mixed>, 1: list<array{vare_id: string, varenr: string, enhed: string, antal: string, pris: string}>}
     *         [runner answer, the order's item lines]
     */
    private function addLine(string $charset, int $itemId, string $typed = ''): array
    {
        $order = self::$fx->order(self::$fx->debtor(), []);
        $out = $this->runChildJson(
            'run_order_line_charset.php',
            [CharacterizationEnv::testDb(), (string)$order['id'], (string)$itemId, $typed, $charset]
        );
        $lines = self::rows(
            'SELECT vare_id, varenr, enhed, antal::float8 AS antal, pris::float8 AS pris
               FROM ordrelinjer WHERE ordre_id = $1 AND vare_id > 0 ORDER BY id',
            [$order['id']]
        );
        return [$out, $lines];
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
