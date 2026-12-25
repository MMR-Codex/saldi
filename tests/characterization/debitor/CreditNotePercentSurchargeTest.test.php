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
// opposite sign. The surcharge line the credit note shows raises no warnings. With the surcharge item changed or
// removed after the invoice, the invoice's surcharge line is copied and the credit note gets no percentage, so the
// surcharge is credited once; with another percentage the credit note keeps the invoice's. A part credit credits the
// surcharge of the credited line. Runs the pages through support/run_debitor_order_page.php against the class's own
// tenant and skips cleanly when the database stack is not reachable.
//
// History:
// 20261225 CL/MMR SST-1336 Created.
//                 Codex round 1: changed surcharge item, removed item, changed percentage, a part credit, and the credit note page's warnings.
//                 Codex round 2: the invoice's goods item becomes the surcharge item.
//                 Codex round 3: the surcharge line is recognised to within 0,01, at two amounts and both directions.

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

    /** The surcharge item and «Procenttillæg» 2 % on it (DIV 3 box13), until tearDown(); returns the item. */
    private function surchargeSetting(): array
    {
        $surcharge = self::$fx->item(['salgspris' => 0, 'kostpris' => 0, 'beholdning' => 0]);
        self::rows("UPDATE varer SET beskrivelse = 'Tillæg \$procenttillæg; %' WHERE id = $1", [$surcharge['id']]);
        $div = self::one("SELECT id, box13 FROM grupper WHERE art = 'DIV' AND kodenr = '3'");
        $this->assertNotNull($div, 'the tenant has the order settings row');
        $this->restore[] = ['UPDATE grupper SET box13 = $1 WHERE id = $2', [$div['box13'], $div['id']]];
        $this->setSurcharge("2\t" . $surcharge['varenr']);
        return $surcharge;
    }

    private function setSurcharge(string $box13): void
    {
        self::rows("UPDATE grupper SET box13 = $1 WHERE art = 'DIV' AND kodenr = '3'", [$box13]);
    }

    /**
     * An order of $units of an item at $price made on the order page and invoiced with Fakturér.
     *
     * @return array{0: int, 1: array} the order's id and the item
     */
    private function invoicedOrder(int $units, float $price = 1000): array
    {
        $item = self::$fx->item(['salgspris' => $price, 'kostpris' => $price / 2, 'beholdning' => 100]);
        $orderId = $this->orderMadeOnThePage(self::$fx->debtor(), $item['varenr'], (string)$units);
        $this->assertSame('', $this->pressFakturer($orderId), 'precondition: the invoice is posted');
        return [$orderId, $item];
    }

    /**
     * Kreditér on the invoice; returns the credit note's id and the PHP warnings and deprecations its page raised in the
     * surcharge line it shows (debitor/ordre.php, the lines after `$tillag = $sum * $procenttillag / 100;`, and var2str()).
     *
     * @return array{0: int, 1: list<string>}
     */
    private function pressKrediter(int $orderId): array
    {
        $form = PageForm::fields($this->page('debitor/ordre.php', "id=$orderId"), 'ordre');
        $form['credit'] = 'Kreditér';
        $this->page('debitor/ordre.php', "id=$orderId", $form);
        $note = self::one('SELECT id FROM ordrer WHERE kred_ord_id = $1', [$orderId]);
        $this->assertNotNull($note, 'Kreditér made a credit note');
        $res = $this->runChildJson('run_debitor_order_page.php', ["id={$note['id']}", CharacterizationEnv::sessionId(), '', 'debitor/ordre.php']);
        $src = file(CharacterizationEnv::repoRoot() . '/debitor/ordre.php');
        $from = 0;
        foreach ($src as $i => $line) {
            if (str_contains($line, '$tillag = $sum * $procenttillag / 100;')) {
                $from = $i + 1;
            }
        }
        $own = array_values(array_filter(array_merge($res['warnings'] ?? [], $res['deprecations'] ?? []), static function (string $w) use ($from): bool {
            if (str_starts_with($w, 'includes/var2str.php:')) {
                return true;
            }
            return preg_match('~^debitor/ordre\.php:(\d+):~', $w, $m) === 1 && (int)$m[1] >= $from && (int)$m[1] <= $from + 8;
        }));
        return [(int)$note['id'], $own];
    }

    public function testACreditNoteCreditsTheInvoicesPercentSurcharge(): void
    {
        $surcharge = $this->surchargeSetting();
        [$orderId] = $this->invoicedOrder(1);
        $this->assertSame(
            ['procenttillag' => '2.000', 'sum' => '1020.000', 'moms' => '255.000', 'surcharge' => ['sum' => '20.00'], 'open item' => '1275.00'],
            self::invoiced($orderId, $surcharge['varenr']),
            'precondition: 1.000,00 + 2 % surcharge 20,00 + VAT 255,00'
        );

        [$noteId, $warnings] = $this->pressKrediter($orderId);
        $this->assertSame('', $this->pressFakturer($noteId), 'the credit note is posted');

        // one comparison, so a failing run shows the credit note's surcharge, sum, VAT, surcharge line, open item and page warnings together
        $this->assertSame(
            ['procenttillag' => '2.000', 'sum' => '-1020.000', 'moms' => '-255.000', 'surcharge' => ['sum' => '-20.00'], 'open item' => '-1275.00', 'warnings' => []],
            self::invoiced($noteId, $surcharge['varenr']) + ['warnings' => $warnings],
            'the credit note credits the goods and the 2 % surcharge (it credited -1.000,00 and -250,00 VAT)'
        );
    }

    /** @return array<string, array{0: string}> what is done to «Procenttillæg» / «Varenr. for procenttillæg» between the invoice and Kreditér */
    public static function settingChanges(): array
    {
        return [
            'another surcharge item' => ['item'],
            'no surcharge item' => ['none'],
            'another percentage' => ['rate'],
            'the goods item becomes the surcharge item' => ['goods'],
        ];
    }

    /**
     * The settings changed after the invoice: the credit note still credits exactly the invoice. With another or no
     * surcharge item the line copy keeps the invoice's surcharge line, so the credit note gets no percentage; with
     * another percentage it keeps the invoice's 2 %. When the invoice's goods item (2 x 500,00) becomes the surcharge
     * item, the goods line is still credited as goods and the surcharge line once.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('settingChanges')]
    public function testACreditNoteAfterChangedSettingsCreditsTheInvoiceOnce(string $change): void
    {
        $surcharge = $this->surchargeSetting();
        [$orderId, $goods] = $change === 'goods' ? $this->invoicedOrder(2, 500) : $this->invoicedOrder(1);
        if ($change === 'goods') {
            $this->setSurcharge("2\t" . $goods['varenr']);
        } elseif ($change === 'item') {
            $other = self::$fx->item(['salgspris' => 0, 'kostpris' => 0, 'beholdning' => 0]);
            $this->setSurcharge("2\t" . $other['varenr']);
        } elseif ($change === 'none') {
            $this->setSurcharge('');
        } else {
            $this->setSurcharge("3\t" . $surcharge['varenr']);
        }

        [$noteId, $warnings] = $this->pressKrediter($orderId);
        $this->assertSame('', $this->pressFakturer($noteId), 'the credit note is posted');

        $lines = self::rows("SELECT varenr, antal, pris FROM ordrelinjer WHERE ordre_id = $1 AND vare_id > 0 ORDER BY posnr, id", [$noteId]);
        $goodsLine = self::one("SELECT antal, pris FROM ordrelinjer WHERE ordre_id = $1 AND varenr = $2", [$noteId, $goods['varenr']]);
        $actual = self::invoiced($noteId, $surcharge['varenr']);
        $this->assertSame(
            ['procenttillag' => $change === 'rate' ? '2.000' : '0.000', 'sum' => '-1020.000', 'moms' => '-255.000', 'surcharge' => ['sum' => '-20.00'],
             'open item' => '-1275.00', 'item lines' => 2, 'goods' => $change === 'goods' ? ['antal' => '-2.000', 'pris' => '500.000'] : ['antal' => '-1.000', 'pris' => '1000.000'],
             'warnings' => []],
            ['procenttillag' => number_format((float)$actual['procenttillag'], 3, '.', '')] + $actual + ['item lines' => count($lines), 'goods' => $goodsLine, 'warnings' => $warnings],
            'the credit note credits 1.000,00 and the invoice\'s surcharge of 20,00 once: ' . json_encode($lines)
        );
    }

    public function testAPartCreditCreditsThePercentSurchargeOfTheCreditedLines(): void
    {
        $surcharge = $this->surchargeSetting();
        [$orderId] = $this->invoicedOrder(2); // 2.000,00 + 40,00 + VAT 510,00
        [$noteId] = $this->pressKrediter($orderId);
        // credit one of the two units: the credit note's line as the page shows it, with the quantity changed
        $form = PageForm::fields($this->page('debitor/ordre.php', "id=$noteId"), 'ordre');
        $field = null;
        foreach ($form as $name => $value) {
            if (preg_match('/^dkan[1-9]\d*$/', (string)$name) && in_array(trim((string)$value), ['-2', '2', '-2,00', '2,00'], true)) {
                $field = $name;
            }
        }
        $this->assertNotNull($field, 'the credit note shows the credited line: ' . json_encode(array_filter($form, static fn($k) => str_starts_with((string)$k, 'dkan'), ARRAY_FILTER_USE_KEY)));
        $form[$field] = str_starts_with(trim((string)$form[$field]), '-') ? '-1' : '1';
        $form['save'] = 'Gem';
        $this->page('debitor/ordre.php', "id=$noteId", $form);
        $this->assertSame('', $this->pressFakturer($noteId), 'the credit note is posted');

        $this->assertSame(
            ['procenttillag' => '2.000', 'sum' => '-1020.000', 'moms' => '-255.000', 'surcharge' => ['sum' => '-20.00'], 'open item' => '-1275.00'],
            self::invoiced($noteId, $surcharge['varenr']),
            'one unit is credited with its 2 % surcharge'
        );
    }

    /** @return array<string, array{0: float, 1: float, 2: bool}> the item price, the change of the invoice's surcharge price, and whether it is still taken as the surcharge line */
    public static function surchargeAmounts(): array
    {
        $cases = [];
        foreach ([1000.0, 500.0] as $price) {
            foreach ([[0.009, true], [0.010, true], [0.011, false]] as [$delta, $taken]) {
                foreach ([1, -1] as $sign) {
                    $cases[sprintf('%s, %+.3f', number_format($price, 0, ',', '.'), $sign * $delta)] = [$price, $sign * $delta, $taken];
                }
            }
        }
        return $cases;
    }

    /**
     * The invoice's surcharge line is recognised to within 0,01 of 2 % of the goods, the same at every amount: a credit note
     * gets the percentage (and leaves the line out) when the line's amount is within 0,010 of it, and copies the line with no
     * percentage when it is 0,011 off.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('surchargeAmounts')]
    public function testTheSurchargeLineIsRecognisedToWithinOneOere(float $price, float $delta, bool $taken): void
    {
        $surcharge = $this->surchargeSetting();
        [$orderId] = $this->invoicedOrder(1, $price);
        $fee = self::one('SELECT id, pris FROM ordrelinjer WHERE ordre_id = $1 AND varenr = $2', [$orderId, $surcharge['varenr']]);
        $this->assertNotNull($fee, 'precondition: the invoice has its surcharge line');
        self::rows('UPDATE ordrelinjer SET pris = $1 WHERE id = $2', [number_format((float)$fee['pris'] + $delta, 3, '.', ''), $fee['id']]);

        [$noteId] = $this->pressKrediter($orderId);

        $note = self::one('SELECT procenttillag FROM ordrer WHERE id = $1', [$noteId]);
        $copied = self::one('SELECT count(*) AS n FROM ordrelinjer WHERE ordre_id = $1 AND varenr = $2', [$noteId, $surcharge['varenr']]);
        $this->assertSame(
            ['percentage' => $taken ? 2.0 : 0.0, 'surcharge line copied' => $taken ? 0 : 1],
            ['percentage' => (float)$note['procenttillag'], 'surcharge line copied' => (int)$copied['n']],
            'the surcharge line is ' . ($taken ? '' : 'not ') . 'taken as the invoice\'s surcharge line'
        );
    }
}
