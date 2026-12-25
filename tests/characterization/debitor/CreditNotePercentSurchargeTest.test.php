<?php
// tests/characterization/debitor/CreditNotePercentSurchargeTest.test.php
//
// With «Varenr. for procenttillæg» set (grupper DIV 3 box13: the default percentage and the surcharge item), an order
// carries a percentage surcharge (ordrer.procenttillag), and bogfor() in includes/ordrefunc.php adds it as a line on
// the surcharge item when the order is invoiced. Kreditér on the invoice (debitor/ordre.php) made the credit note
// without the invoice's surcharge, and the line copy skips the surcharge line (it is added again when the credit note
// is invoiced), so the credit note credited the goods only: an invoice of 1.000,00 + 2 % (20,00) + VAT was credited
// with -1.000,00 and VAT, and the customer still owed 25,00.
//
// Pins: an order made on the order page with a 2 % surcharge, invoiced with Fakturér, then Kreditér and Fakturér on the
// credit note: the credit note keeps the 2 %, and its sum, VAT, surcharge line and open item are the invoice's with the
// opposite sign. Runs the pages through support/run_debitor_order_page.php against the class's own tenant and skips
// cleanly when the database stack is not reachable.
//
// History:
// 20261225 CL/MMR SST-1336 Created.

declare(strict_types=1);

require_once __DIR__ . '/../support/CharacterizationTestCase.php';
require_once __DIR__ . '/../support/PageForm.php';

final class CreditNotePercentSurchargeTest extends CharacterizationTestCase
{
    /** @var list<array{0:string, 1:array}> the statements that put back the settings the test changed */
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

    /** The query of the page a meta refresh hands over to, or null. */
    private static function refreshTo(string $html, string $page): ?string
    {
        if (!preg_match('~content="0;URL=' . preg_quote($page, '~') . '\?([^"]*)"~', $html, $m)) {
            return null;
        }
        return html_entity_decode($m[1]);
    }

    /** An order made on the order page: opened from the customer, the item typed into the new line and saved with Gem. */
    private function orderMadeOnThePage(array $debtor, string $varenr, string $antal): int
    {
        $this->page('debitor/ordre.php', "konto_id={$debtor['id']}");
        $orderId = (int)self::one('SELECT coalesce(max(id), 0) AS id FROM ordrer WHERE konto_id = $1', [$debtor['id']])['id'];
        $this->assertGreaterThan(0, $orderId, 'the order page made an order for the customer');
        $form = PageForm::fields($this->page('debitor/ordre.php', "id=$orderId"), 'ordre');
        $form['vare0'] = $varenr;
        $form['dkan0'] = $antal;
        $form['save'] = 'Gem';
        $this->page('debitor/ordre.php', "id=$orderId", $form);
        return $orderId;
    }

    /** Fakturér on the order page and the pages it hands over to; returns debitor/bogfor.php's refusal, or '' when it posted. */
    private function pressFakturer(int $orderId): string
    {
        $form = PageForm::fields($this->page('debitor/ordre.php', "id=$orderId"), 'ordre');
        $form['doInvoice'] = 'Fakturér';
        $html = $this->page('debitor/ordre.php', "id=$orderId", $form);
        $levering = self::refreshTo($html, 'levering.php');
        if ($levering !== null) {
            $html = $this->page('debitor/levering.php', $levering);
        }
        $bogfor = self::refreshTo($html, 'bogfor.php');
        $this->assertNotNull($bogfor, 'Fakturér hands the order over to debitor/bogfor.php');
        $html = $this->page('debitor/bogfor.php', $bogfor);
        return preg_match('~Svar (.*?)<br>~s', $html, $m) ? html_entity_decode($m[1], ENT_QUOTES, 'UTF-8') : '';
    }

    /** @return array{procenttillag: string, sum: string, moms: string, surcharge: ?array, open item: ?string} */
    private static function invoiced(int $orderId, string $surchargeItem): array
    {
        $order = self::one('SELECT procenttillag, sum, moms FROM ordrer WHERE id = $1', [$orderId]);
        $line = self::one('SELECT antal, pris FROM ordrelinjer WHERE ordre_id = $1 AND varenr = $2', [$orderId, $surchargeItem]);
        $open = self::one('SELECT amount FROM openpost WHERE refnr = $1', [$orderId]);
        return [
            'procenttillag' => $order['procenttillag'], 'sum' => $order['sum'], 'moms' => $order['moms'],
            'surcharge' => $line === null ? null : ['sum' => number_format((float)$line['antal'] * (float)$line['pris'], 2, '.', '')],
            'open item' => $open === null ? null : number_format((float)$open['amount'], 2, '.', ''),
        ];
    }

    public function testACreditNoteCreditsTheInvoicesPercentSurcharge(): void
    {
        // «Varenr. for procenttillæg»: 2 % on new orders, on the surcharge item
        $surcharge = self::$fx->item(['salgspris' => 0, 'kostpris' => 0, 'beholdning' => 0]);
        self::rows("UPDATE varer SET beskrivelse = 'Tillæg \$procenttillæg; %' WHERE id = $1", [$surcharge['id']]);
        $div = self::one("SELECT id, box13 FROM grupper WHERE art = 'DIV' AND kodenr = '3'");
        $this->assertNotNull($div, 'the tenant has the order settings row');
        $this->restore[] = ['UPDATE grupper SET box13 = $1 WHERE id = $2', [$div['box13'], $div['id']]];
        self::rows("UPDATE grupper SET box13 = $1 WHERE id = $2", ["2\t" . $surcharge['varenr'], $div['id']]);

        $item = self::$fx->item(['salgspris' => 1000, 'kostpris' => 500, 'beholdning' => 100]);
        $orderId = $this->orderMadeOnThePage(self::$fx->debtor(), $item['varenr'], '1');
        $this->assertSame('', $this->pressFakturer($orderId), 'precondition: the invoice is posted');
        $this->assertSame(
            ['procenttillag' => '2.000', 'sum' => '1020.000', 'moms' => '255.000', 'surcharge' => ['sum' => '20.00'], 'open item' => '1275.00'],
            self::invoiced($orderId, $surcharge['varenr']),
            'precondition: 1.000,00 + 2 % surcharge 20,00 + VAT 255,00'
        );

        $form = PageForm::fields($this->page('debitor/ordre.php', "id=$orderId"), 'ordre');
        $form['credit'] = 'Kreditér';
        $this->page('debitor/ordre.php', "id=$orderId", $form);
        $note = self::one('SELECT id FROM ordrer WHERE kred_ord_id = $1', [$orderId]);
        $this->assertNotNull($note, 'Kreditér made a credit note');
        $this->assertSame('', $this->pressFakturer((int)$note['id']), 'the credit note is posted');

        // one comparison, so a failing run shows the credit note's surcharge, sum, VAT, surcharge line and open item together
        $this->assertSame(
            ['procenttillag' => '2.000', 'sum' => '-1020.000', 'moms' => '-255.000', 'surcharge' => ['sum' => '-20.00'], 'open item' => '-1275.00'],
            self::invoiced((int)$note['id'], $surcharge['varenr']),
            'the credit note credits the goods and the 2 % surcharge (it credited -1.000,00 and -250,00 VAT)'
        );
    }
}
