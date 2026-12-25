<?php
// tests/characterization/debitor/SplitRemainderVariantTest.test.php
//
// «Del ordre» on the order page (debitor/ordre.php) moves the undelivered rest of a partly delivered line to a new
// order. It wrote the new line without the line's variant (variant_id) and warehouse (lager). levering() in
// includes/ordrefunc.php refuses a line of an item with variants that has no variant («Ingen variantinformation for
// varenr ...»), so the remainder of a variant line could be neither delivered nor invoiced, and a remainder from
// another warehouse than 1 was drawn from warehouse 1. (Bulk invoicing with Delfakturer, debitor/massefakt.php, writes
// its remainder the same way; it is not changed here, see SST-1337.)
//
// Pins: the remainder line keeps the variant, the warehouse, and a description, unit and supplier item number with
// apostrophes and quotes, and the remainder is invoiced. Runs the page through support/run_debitor_order_page.php (the
// delivery through support/run_order_lifecycle.php, the invoice through support/run_order_invoice.php) against the
// class's own tenant and skips cleanly when the database stack is not reachable.
//
// History:
// 20261225 CL/MMR SST-1337 Created.
//                 Codex round 1: bulk invoicing left out (its remainder is invoiced in the same run without a stock check); texts with apostrophes and quotes.

declare(strict_types=1);

require_once __DIR__ . '/../support/CharacterizationTestCase.php';
require_once __DIR__ . '/../support/PageForm.php';

final class SplitRemainderVariantTest extends CharacterizationTestCase
{
    /** @var list<array{0:string, 1:array}> the statements that put back the settings a test changed */
    private array $restore = [];

    protected function tearDown(): void
    {
        foreach (array_reverse($this->restore) as [$sql, $params]) {
            self::rows($sql, $params);
        }
        $this->restore = [];
    }

    /** A page, through support/run_debitor_order_page.php: a GET, or a POST of its form. */
    private function page(string $page, string $query, array $post = []): string
    {
        $res = $this->runChildJson(
            'run_debitor_order_page.php',
            [$query, CharacterizationEnv::sessionId(), $post === [] ? '' : http_build_query($post), $page]
        );
        $this->assertStringNotContainsString('Fatal error', $res['html'], "$page?$query crashed");
        return $res['html'];
    }

    /** Sets grupper.$box of the settings row art/kodenr to $value until tearDown(). */
    private function setting(string $art, int $kodenr, string $box, string $value): void
    {
        $row = self::one("SELECT id, $box AS v FROM grupper WHERE art = $1 AND kodenr = $2", [$art, $kodenr]);
        if ($row === null) {
            $row = self::one("INSERT INTO grupper (beskrivelse, kode, kodenr, art) VALUES ('chartest', '', $1, $2) RETURNING id, $box AS v", [$kodenr, $art]);
            $this->restore[] = ['DELETE FROM grupper WHERE id = $1', [$row['id']]];
        } else {
            $this->restore[] = ["UPDATE grupper SET $box = $1 WHERE id = $2", [$row['v'], $row['id']]];
        }
        self::rows("UPDATE grupper SET $box = $1 WHERE id = $2", [$value, $row['id']]);
    }

    /**
     * An open order (status 1) of $antal of an item with one variant, the line on that variant and on warehouse $lager,
     * with $stock of the item in stock.
     *
     * @return array{id:int, ordrenr:int, variant:int}
     */
    private function variantOrder(float $antal, int $lager, float $stock): array
    {
        $item = self::$fx->item(['salgspris' => 200, 'kostpris' => 80, 'beholdning' => $stock]);
        $variant = self::one(
            "INSERT INTO variant_varer (vare_id, variant_type, variant_beholdning, variant_stregkode, lager, variant_salgspris, variant_kostpris)
             VALUES ($1, 0, $2, $3, 0, 0, 0) RETURNING id",
            [$item['id'], $stock, 'SF38-' . $item['varenr']]
        );
        $order = self::$fx->order(self::$fx->debtor(), [['item' => $item, 'antal' => $antal]]);
        self::rows("UPDATE ordrelinjer SET variant_id = $1, lager = $2, kostpris = 80 WHERE ordre_id = $3 AND vare_id = $4",
            [$variant['id'], $lager, $order['id'], $item['id']]);
        return ['id' => $order['id'], 'ordrenr' => $order['ordrenr'], 'variant' => (int)$variant['id']];
    }

    /** The item lines of the orders with the order number, oldest order first. */
    private static function lines(int $ordrenr): array
    {
        return self::rows(
            "SELECT o.id, l.antal, l.variant_id, l.lager, l.beskrivelse, l.enhed, l.lev_varenr FROM ordrer o JOIN ordrelinjer l ON l.ordre_id = o.id AND l.vare_id > 0
             WHERE o.ordrenr = $1 AND o.art = 'DO' ORDER BY o.id",
            [$ordrenr]
        );
    }

    public function testDelOrdreKeepsTheVariantAndWarehouseAndTheRemainderIsInvoiced(): void
    {
        $this->setting('DIV', 3, 'box4', ''); // Hurtigfakturering off: the order page offers Del ordre only without it
        $order = $this->variantOrder(10, 1, 100);
        self::rows("UPDATE ordrelinjer SET beskrivelse = $1, enhed = $2, lev_varenr = $3 WHERE ordre_id = $4", ['Kim\'s 24" skærm', 'stk\'', "L'7", $order['id']]);
        $out = $this->runChildJson('run_order_lifecycle.php', ['deliver', $order['id'], 4, CharacterizationEnv::testDb()]);
        $this->assertSame('OK', $out['levering'], 'precondition: 4 of 10 delivered');
        $html = $this->page('debitor/ordre.php', "id={$order['id']}");
        $this->assertStringContainsString('value="Del ordre"', $html, 'precondition: the page offers Del ordre');
        $form = PageForm::fields($html, 'ordre');
        $form['b_submit'] = 'Del ordre';
        $this->page('debitor/ordre.php', "id={$order['id']}", $form);

        $lines = self::lines($order['ordrenr']);
        $this->assertCount(2, $lines, 'Del ordre made the remainder order');
        $rest = $lines[1];
        $this->assertSame(['antal' => '6.000', 'variant_id' => (string)$order['variant'], 'lager' => '1', 'beskrivelse' => 'Kim\'s 24" skærm', 'enhed' => 'stk\'', 'lev_varenr' => "L'7"],
            ['antal' => $rest['antal'], 'variant_id' => $rest['variant_id'], 'lager' => $rest['lager'], 'beskrivelse' => $rest['beskrivelse'], 'enhed' => $rest['enhed'], 'lev_varenr' => $rest['lev_varenr']],
            'the remainder keeps the variant, the warehouse and the texts (variant and warehouse were empty)');

        // the remainder is invoiced (it was refused: «Ingen variantinformation»)
        $out = $this->runChildJson('run_order_invoice.php', ['invoice', (int)$rest['id'], CharacterizationEnv::testDb()]);
        $this->assertSame('OK', $out['bogfor'] ?? null, 'the remainder is invoiced: ' . json_encode($out, JSON_UNESCAPED_UNICODE));
        $this->assertEqualsWithDelta(1200.0, (float)$out['sum'], 0.005, '6 x 200,00');
    }
}
