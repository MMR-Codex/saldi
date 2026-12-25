<?php
// tests/characterization/debitor/SplitRemainderVariantTest.test.php
//
// «Del ordre» on the order page (debitor/ordre.php) and bulk invoicing with Delfakturer (debitor/massefakt.php) move the
// undelivered rest of a line to a new order. They wrote the new line without the line's variant (variant_id) and
// warehouse (lager). levering() in includes/ordrefunc.php refuses a line of an item with variants that has no variant
// («Ingen variantinformation for varenr ...»), so the remainder of a variant line could be neither delivered nor
// invoiced, and a remainder from another warehouse than 1 was drawn from warehouse 1.
//
// Pins: the remainder line keeps the variant and the warehouse on both routes (warehouse 1 for «Del ordre», whose
// remainder is then invoiced; warehouse 2 for bulk invoicing). Runs the pages through support/run_debitor_order_page.php (and the invoice through
// support/run_order_invoice.php, the delivery through support/run_order_lifecycle.php) against the class's own tenant
// and skips cleanly when the database stack is not reachable.
//
// History:
// 20261225 CL/MMR SST-1337 Created.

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
            "SELECT o.id, l.antal, l.variant_id, l.lager FROM ordrer o JOIN ordrelinjer l ON l.ordre_id = o.id AND l.vare_id > 0
             WHERE o.ordrenr = $1 AND o.art = 'DO' ORDER BY o.id",
            [$ordrenr]
        );
    }

    public function testDelOrdreKeepsTheVariantAndWarehouseAndTheRemainderIsInvoiced(): void
    {
        $this->setting('DIV', 3, 'box4', ''); // Hurtigfakturering off: the order page offers Del ordre only without it
        $order = $this->variantOrder(10, 1, 100);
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
        $this->assertSame(['antal' => '6.000', 'variant_id' => (string)$order['variant'], 'lager' => '1'],
            ['antal' => $rest['antal'], 'variant_id' => $rest['variant_id'], 'lager' => $rest['lager']],
            'the remainder keeps the variant and the warehouse (they were empty)');

        // the remainder is invoiced (it was refused: «Ingen variantinformation»)
        $out = $this->runChildJson('run_order_invoice.php', ['invoice', (int)$rest['id'], CharacterizationEnv::testDb()]);
        $this->assertSame('OK', $out['bogfor'] ?? null, 'the remainder is invoiced: ' . json_encode($out, JSON_UNESCAPED_UNICODE));
        $this->assertEqualsWithDelta(1200.0, (float)$out['sum'], 0.005, '6 x 200,00');
    }

    public function testBulkInvoicingWithDelfakturerKeepsTheVariantAndWarehouse(): void
    {
        $this->setting('MFAKT', 1, 'box2', 'on'); // Delfakturer in bulk invoicing
        $this->setting('MFAKT', 1, 'box3', '0');  // no delivery deadline
        $after = (int)self::one('SELECT coalesce(max(id), 0) AS id FROM ordrer')['id'];
        $order = $this->variantOrder(2, 2, 1); // 2 ordered, 1 in stock: the bulk run splits the order

        $this->page('debitor/massefakt.php', "valg=ordrer&ordre_id=$after");

        $lines = self::lines($order['ordrenr']);
        $this->assertCount(2, $lines, 'the bulk run split the order in two');
        $this->assertSame(['antal' => '1.000', 'variant_id' => (string)$order['variant'], 'lager' => '2'],
            ['antal' => $lines[1]['antal'], 'variant_id' => $lines[1]['variant_id'], 'lager' => $lines[1]['lager']],
            'the remainder keeps the variant and the warehouse (they were empty)');
    }
}
