<?php
// tests/characterization/includes/ordrefunc/OrderLineTextApostropheTest.test.php
//
// SST-1262: a variant's text (variant_typer.beskrivelse) is added to the line text when the variant is
// added to a debtor order by its barcode. With an apostrophe in that text the line was not written
// (SQL error, "Uforudset hændelse").
//
// Requires the docker-compose stack - skips cleanly otherwise.
//
// History:
// 20261225 CL/MMR SST-1262 Created.

require_once __DIR__ . '/../../support/CharacterizationTestCase.php';

final class OrderLineTextApostropheTest extends CharacterizationTestCase
{
    /**
     * An item with one variant whose variant type has the text $variantText.
     *
     * @return array{id:int, varenr:string, salgspris:float, kostpris:float, gruppe:int, barcode:string}
     */
    private function itemWithVariant(string $variantText): array
    {
        $item = self::$fx->item(['beskrivelse' => 'Trøje']);
        $variant = self::one("INSERT INTO varianter (beskrivelse) VALUES ('Farve') RETURNING id");
        $type = self::one(
            'INSERT INTO variant_typer (variant_id, beskrivelse) VALUES ($1, $2) RETURNING id',
            [$variant['id'], $variantText]
        );
        $barcode = 'APOSV' . $item['id'];
        self::rows(
            'INSERT INTO variant_varer (vare_id, variant_type, variant_beholdning, variant_stregkode, lager, variant_salgspris, variant_kostpris) VALUES ($1, $2, 0, $3, 0, 0, 0)',
            [$item['id'], (string)$type['id'], $barcode]
        );
        return $item + ['barcode' => $barcode];
    }

    /**
     * Scans the variant's barcode into a new line of a debtor order with status $status (0: a quote, 1: an order),
     * as the order page does.
     *
     * @return list<string> the texts of the order's item lines
     */
    private function scanInto(array $item, int $status, string $charset = ''): array
    {
        $order = self::$fx->order(self::$fx->debtor(), [], ['art' => 'DO', 'status' => $status]);
        $out = $this->runChildJson('run_order_line_add.php', [$order['id'], 'DO', $item['barcode'], 1, CharacterizationEnv::testDb(), $charset]);
        $lines = self::rows('SELECT beskrivelse FROM ordrelinjer WHERE ordre_id = $1 AND vare_id > 0 ORDER BY id', [$order['id']]);
        $this->assertCount(1, $lines, 'the line must be written; opret_ordrelinje() said: ' . json_encode($out));
        return array_column($lines, 'beskrivelse');
    }

    public function test_a_variant_text_with_an_apostrophe_is_written_on_an_order_line(): void
    {
        $this->assertSame(["Trøje Lys'blå"], $this->scanInto($this->itemWithVariant("Lys'blå"), 1));
    }

    public function test_a_variant_text_with_an_apostrophe_is_written_on_a_quote_line(): void
    {
        $this->assertSame(["Trøje 2''"], $this->scanInto($this->itemWithVariant("2''"), 0));
    }

    public function test_a_variant_text_with_a_backslash_is_written_unchanged(): void
    {
        $this->assertSame(['Trøje S\\M'], $this->scanInto($this->itemWithVariant('S\\M'), 1));
    }

    /**
     * On a LATIN9 installation the variant text is read in LATIN9 and written back with the same bytes:
     * «BrÃžd» is LATIN9 42 72 c3 b8 64, which is also valid UTF-8, and must not be converted as typed input is.
     */
    public function test_a_variant_text_with_an_apostrophe_keeps_its_characters_on_a_latin9_installation(): void
    {
        $this->assertSame(["Trøje Kong's BrÃžd"], $this->scanInto($this->itemWithVariant("Kong's BrÃžd"), 1, 'LATIN9'));
    }

    public function test_a_variant_text_keeps_its_characters_on_a_latin9_installation(): void
    {
        $this->assertSame(['Trøje BrÃžd'], $this->scanInto($this->itemWithVariant('BrÃžd'), 1, 'LATIN9'));
    }

    public function test_a_variant_text_without_an_apostrophe_is_unchanged(): void
    {
        $this->assertSame(['Trøje Rød'], $this->scanInto($this->itemWithVariant('Rød'), 1));
    }
}
