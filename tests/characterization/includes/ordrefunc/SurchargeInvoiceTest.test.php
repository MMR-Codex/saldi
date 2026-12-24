<?php
// tests/characterization/includes/ordrefunc/SurchargeInvoiceTest.test.php
//
// Invoicing an order with a percentage surcharge (ordrer.procenttillag, with
// the item in «Varenr. for procenttillæg», grupper DIV/3 box13).
//
// bogfor() (includes/ordrefunc.php) adds the surcharge as a line, marks it for
// delivery and raises the order's sum and VAT. Since 2888b3745 the line was
// marked with an id that was never looked up (where id=''), which Postgres
// refuses: the invoice stopped with «Uforudset hændelse» and nothing was
// posted (SST-1167).
//
// Requires the docker-compose stack - skips cleanly otherwise.
//
// History:
// 20261221 CL/SZ SST-1167 Created.
// 20261221 CL/SZ SST-1167 Review: a credit note, a surcharge of half an øre and an EUR order (door proof).
// 20261221 CL/SZ SST-1167 CodeRabbit: an order of returns becomes a credit note with its surcharge, and an EUR order saved at 750 keeps its surcharge in EUR.
// 20261224 CL/MMR SST-1241 A surcharge item whose text has an apostrophe, on an order and on a till order (art PO): bogfor() escapes the text once.

require_once __DIR__ . '/../../support/CharacterizationTestCase.php';

final class SurchargeInvoiceTest extends CharacterizationTestCase
{
    /** @var list<array{id:string, box13:?string}> the settings rows as they were */
    private array $settings = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->settings = self::rows("SELECT id, box13 FROM grupper WHERE art = 'DIV' AND kodenr = '3'");
        $this->assertNotSame([], $this->settings, 'the template tenant has the order settings row');
    }

    protected function tearDown(): void
    {
        foreach ($this->settings as $row) {
            self::rows('UPDATE grupper SET box13 = $1 WHERE id = $2', [$row['box13'], $row['id']]);
        }
        parent::tearDown();
    }

    /** @return array{id:int, varenr:string} the surcharge item, set in the order settings */
    private function surchargeItem(string $text = 'Allrisk $procenttillæg; %'): array
    {
        $item = self::$fx->item(['beskrivelse' => $text, 'stocked' => false, 'salgspris' => 0, 'kostpris' => 0]);
        self::rows("UPDATE grupper SET box13 = $1 WHERE art = 'DIV' AND kodenr = '3'", ["0\t{$item['varenr']}"]);
        return $item;
    }

    /**
     * An open order with one line, invoiced the way the order page and the APIs invoice it.
     *
     * @return array{order:int, out:array<string, mixed>}
     */
    private function invoice(float $antal, float $pris, string $surcharge, array $overrides = []): array
    {
        $order = self::$fx->order(self::$fx->debtor(), [['item' => self::$fx->item(['stocked' => false]), 'antal' => $antal, 'pris' => $pris]], $overrides);
        self::rows('UPDATE ordrer SET procenttillag = $1 WHERE id = $2', [$surcharge, $order['id']]);
        if (isset($overrides['valutakurs'])) {
            // Fixtures::order() saves every order at 100.
            self::rows('UPDATE ordrer SET valutakurs = $1 WHERE id = $2', [$overrides['valutakurs'], $order['id']]);
        }
        $out = $this->runChildJson('run_order_invoice.php', ['invoice', $order['id'], CharacterizationEnv::testDb()]);
        return ['order' => $order['id'], 'out' => $out];
    }

    /** @return array{debet:float, kredit:float, debtor:float} */
    private function posted(int $orderId): array
    {
        $all = self::one('SELECT coalesce(sum(debet), 0) AS debet, coalesce(sum(kredit), 0) AS kredit FROM transaktioner WHERE ordre_id = $1', [$orderId]);
        $debtor = self::one(
            'SELECT coalesce(sum(debet), 0) - coalesce(sum(kredit), 0) AS saldo FROM transaktioner WHERE ordre_id = $1 AND kontonr = $2',
            [$orderId, self::$fx->debtorCollectiveAccount()]
        );
        return ['debet' => (float)$all['debet'], 'kredit' => (float)$all['kredit'], 'debtor' => (float)$debtor['saldo']];
    }

    public function test_an_order_with_a_surcharge_is_invoiced_with_the_surcharge_line(): void
    {
        $item = $this->surchargeItem();

        $res = $this->invoice(2, 500, '7');

        $this->assertSame('OK', $res['out']['bogfor']);
        $this->assertSame('4', (string)$res['out']['status'], 'invoiced and delivered');
        $line = self::one('SELECT beskrivelse, antal, pris, leveret FROM ordrelinjer WHERE ordre_id = $1 AND vare_id = $2', [$res['order'], $item['id']]);
        $this->assertNotNull($line, 'the invoice has the surcharge line');
        $this->assertSame('Allrisk 7 %', $line['beskrivelse']);
        $this->assertEqualsWithDelta(70.0, (float)$line['pris'], 0.001, '7 % of 1.000,00');
        $this->assertEqualsWithDelta(1.0, (float)$line['leveret'], 0.001, 'the surcharge line is delivered');
        $this->assertEqualsWithDelta(1070.0, (float)$res['out']['sum'], 0.001);
        $this->assertEqualsWithDelta(267.5, (float)$res['out']['moms'], 0.001);
        $posted = $this->posted($res['order']);
        $this->assertEqualsWithDelta($posted['debet'], $posted['kredit'], 0.001, 'the posting balances');
        $this->assertEqualsWithDelta(1337.5, $posted['debtor'], 0.001, 'the customer owes sum + VAT');
    }

    public function test_a_surcharge_with_a_fraction_of_an_oere_is_posted_as_the_invoice_shows_it(): void
    {
        $this->surchargeItem();

        // 2,5 % of 1.250,50 is 31,2625.
        $res = $this->invoice(1, 1250.5, '2.5');

        $this->assertSame('OK', $res['out']['bogfor']);
        $posted = $this->posted($res['order']);
        $this->assertEqualsWithDelta($posted['debet'], $posted['kredit'], 0.001, 'the posting balances');
        $this->assertEqualsWithDelta(
            round((float)$res['out']['sum'] + (float)$res['out']['moms'], 2),
            $posted['debtor'],
            0.001,
            'the customer owes the invoice total'
        );
    }

    public function test_an_order_without_a_surcharge_is_invoiced_as_before(): void
    {
        $item = $this->surchargeItem();

        $res = $this->invoice(2, 500, '0');

        $this->assertSame('OK', $res['out']['bogfor']);
        $this->assertNull(self::one('SELECT id FROM ordrelinjer WHERE ordre_id = $1 AND vare_id = $2', [$res['order'], $item['id']]));
        $this->assertEqualsWithDelta(1250.0, $this->posted($res['order'])['debtor'], 0.001);
    }

    public function test_a_credit_note_with_a_surcharge_credits_the_surcharge_too(): void
    {
        $item = $this->surchargeItem();

        $res = $this->invoice(-2, 500, '7', ['art' => 'DK']);

        $this->assertSame('OK', $res['out']['bogfor']);
        $line = self::one('SELECT antal, pris, leveret FROM ordrelinjer WHERE ordre_id = $1 AND vare_id = $2', [$res['order'], $item['id']]);
        $this->assertNotNull($line, 'the credit note has the surcharge line');
        $this->assertEqualsWithDelta(-70.0, (float)$line['antal'] * (float)$line['pris'], 0.001, '7 % of -1.000,00');
        $this->assertEqualsWithDelta((float)$line['antal'], (float)$line['leveret'], 0.001, 'the surcharge line is delivered');
        $posted = $this->posted($res['order']);
        $this->assertEqualsWithDelta($posted['debet'], $posted['kredit'], 0.001, 'the posting balances');
        $this->assertEqualsWithDelta(-1337.5, $posted['debtor'], 0.001, 'the customer is credited sum + VAT');
    }

    public function test_a_surcharge_of_half_an_oere_is_posted_balanced(): void
    {
        $this->surchargeItem();

        // 2,5 % of 0,20 is 0,005.
        $res = $this->invoice(1, 0.2, '2.5');

        $this->assertSame('OK', $res['out']['bogfor']);
        $posted = $this->posted($res['order']);
        $this->assertEqualsWithDelta($posted['debet'], $posted['kredit'], 0.001, 'the posting balances');
        $this->assertEqualsWithDelta(
            round((float)$res['out']['sum'] + (float)$res['out']['moms'], 2),
            $posted['debtor'],
            0.001,
            'the customer owes the invoice total'
        );
    }

    public function test_a_surcharge_on_a_foreign_currency_order_is_converted_with_the_order(): void
    {
        $this->euroAt750();
        $item = $this->surchargeItem();

        // EUR 1.000,00 + 7 % = EUR 1.070,00 + 25 % VAT = EUR 1.337,50, at 750 = DKK 10.031,25.
        $res = $this->invoice(2, 500, '7', ['valuta' => 'EUR']);

        $this->assertSame('OK', $res['out']['bogfor']);
        $this->assertNotNull(self::one('SELECT id FROM ordrelinjer WHERE ordre_id = $1 AND vare_id = $2 AND leveret = 1', [$res['order'], $item['id']]));
        $posted = $this->posted($res['order']);
        $this->assertEqualsWithDelta($posted['debet'], $posted['kredit'], 0.005, 'the posting balances');
        $this->assertEqualsWithDelta(10031.25, $posted['debtor'], 0.005, 'EUR 1.337,50 at 750');
        $openpost = self::one('SELECT amount, valuta FROM openpost WHERE refnr = $1', [$res['order']]);
        $this->assertSame('EUR', $openpost['valuta']);
        $this->assertEqualsWithDelta(1337.5, (float)$openpost['amount'], 0.005, 'the open item is EUR 1.337,50');
    }

    /** EUR (grupper art 'VK') at 750,00, with the exchange-difference account bogfor() requires. */
    private function euroAt750(): void
    {
        if (self::one("SELECT id FROM grupper WHERE art = 'VK' AND box1 = 'EUR'") !== null) {
            return;
        }
        $difkto = self::one(
            "SELECT kontonr FROM kontoplan WHERE regnskabsaar = $1 AND kontotype = 'D' AND (moms IS NULL OR moms = '') ORDER BY kontonr LIMIT 1",
            [self::$regnaar]
        );
        $vk = self::one("SELECT COALESCE(max(kodenr), 0) + 1 AS kodenr FROM grupper WHERE art = 'VK'");
        self::rows(
            "INSERT INTO grupper (beskrivelse, kode, kodenr, art, box1, box2, box3, fiscal_year) VALUES ('Euro', '', $1, 'VK', 'EUR', '750,00', $2, $3)",
            [(int)$vk['kodenr'], (string)$difkto['kontonr'], self::$regnaar]
        );
        self::rows('INSERT INTO valuta (gruppe, valdate, kurs) VALUES ($1, CURRENT_DATE - 2, 750)', [(int)$vk['kodenr']]);
    }

    public function test_an_order_of_returns_with_a_surcharge_becomes_a_credit_note(): void
    {
        $item = $this->surchargeItem();

        // An order (DO) whose only line is a return is posted as a credit note (DK), with or without a surcharge.
        $res = $this->invoice(-2, 500, '7');

        $this->assertSame('OK', $res['out']['bogfor']);
        $this->assertSame('DK', self::one('SELECT art FROM ordrer WHERE id = $1', [$res['order']])['art']);
        $line = self::one('SELECT antal, pris FROM ordrelinjer WHERE ordre_id = $1 AND vare_id = $2', [$res['order'], $item['id']]);
        $this->assertEqualsWithDelta(-70.0, (float)$line['antal'] * (float)$line['pris'], 0.001, '7 % of -1.000,00');
        $posted = $this->posted($res['order']);
        $this->assertEqualsWithDelta($posted['debet'], $posted['kredit'], 0.001, 'the posting balances');
        $this->assertEqualsWithDelta(-1337.5, $posted['debtor'], 0.001, 'the customer is credited sum + VAT');
    }

    public function test_a_surcharge_on_an_order_saved_at_its_rate_stays_in_the_order_currency(): void
    {
        $this->euroAt750();
        $item = $this->surchargeItem();

        // The order is saved at 750, as the order page saves an EUR order: the surcharge is EUR 70, not EUR 70 / 7,5.
        $res = $this->invoice(2, 500, '7', ['valuta' => 'EUR', 'valutakurs' => 750]);

        $this->assertSame('OK', $res['out']['bogfor']);
        $line = self::one('SELECT pris FROM ordrelinjer WHERE ordre_id = $1 AND vare_id = $2', [$res['order'], $item['id']]);
        $this->assertEqualsWithDelta(70.0, (float)$line['pris'], 0.001, '7 % of EUR 1.000,00');
        $this->assertEqualsWithDelta(1070.0, (float)$res['out']['sum'], 0.001);
        $openpost = self::one('SELECT amount FROM openpost WHERE refnr = $1', [$res['order']]);
        $this->assertEqualsWithDelta(1337.5, (float)$openpost['amount'], 0.005, 'the open item is EUR 1.337,50');
    }

    /** SST-1241: a surcharge item whose text has an apostrophe gets its line, with the text as on the item card. */
    public function test_a_surcharge_item_with_an_apostrophe_in_its_text_gets_its_line(): void
    {
        $item = $this->surchargeItem('Kong\'s $procenttillæg; %');

        $res = $this->invoice(2, 500, '7');

        $this->assertSame('OK', $res['out']['bogfor']);
        $lines = self::rows('SELECT beskrivelse, antal, pris FROM ordrelinjer WHERE ordre_id = $1 AND vare_id = $2', [$res['order'], $item['id']]);
        $this->assertCount(1, $lines, 'the invoice has one surcharge line');
        $this->assertSame("Kong's 7 %", $lines[0]['beskrivelse']);
        $this->assertEqualsWithDelta(70.0, (float)$lines[0]['antal'] * (float)$lines[0]['pris'], 0.001, '7 % of 1.000,00');
        $this->assertEqualsWithDelta(1070.0, (float)$res['out']['sum'], 0.001);
        $posted = $this->posted($res['order']);
        $this->assertEqualsWithDelta($posted['debet'], $posted['kredit'], 0.001, 'the posting balances');
    }

    /**
     * SST-1241: the same on a paid till sale (art PO, register 1, paid in cash), where opret_ordrelinje() looks for an
     * existing line by the surcharge text before it adds one.
     */
    public function test_a_till_sale_with_a_surcharge_item_with_an_apostrophe_gets_its_line(): void
    {
        $pos = self::rows("SELECT * FROM grupper WHERE art = 'POS'");
        try {
            self::rows("DELETE FROM grupper WHERE art = 'POS'");
            self::rows("INSERT INTO grupper (art, kodenr, fiscal_year, box1, box2, box4, box5, box6, box7, box9)
                VALUES ('POS', '1', $1, '1', '58200', '1', 'Dankort', '58050', '1', 'on')", [self::$regnaar]);
            self::rows("INSERT INTO grupper (art, kodenr, fiscal_year, box6, box9) VALUES ('POS', '2', $1, '', '1010')", [self::$regnaar]);
            $item = $this->surchargeItem('Kong\'s $procenttillæg; %');
            $order = self::$fx->order(self::$fx->debtor(), [['item' => self::$fx->item(['stocked' => false]), 'pris' => 100]], ['art' => 'PO']);
            // 100,00 + 7 % = 107,00 + 25 % VAT = 133,75, paid in cash on register 1
            self::rows("UPDATE ordrer SET procenttillag = 7, felt_5 = '1', felt_1 = 'Kontant', felt_2 = '133.75', felt_4 = '0', betalt = 133.75,
                betalingsbet = 'Kontant', konto_id = 0, kontonr = '', status = 2 WHERE id = $1", [$order['id']]);
            self::rows("INSERT INTO pos_betalinger (ordre_id, betalingstype, amount, valuta, valutakurs) VALUES ($1, 'Kontant', 133.75, 'DKK', 100)", [$order['id']]);

            $out = $this->runChildJson('run_order_invoice.php', ['invoice-webservice', $order['id'], CharacterizationEnv::testDb()]);

            $this->assertSame('OK', $out['bogfor']);
            $lines = self::rows('SELECT beskrivelse, antal, pris FROM ordrelinjer WHERE ordre_id = $1 AND vare_id = $2', [$order['id'], $item['id']]);
            $this->assertCount(1, $lines, 'the sale has one surcharge line');
            $this->assertSame("Kong's 7 %", $lines[0]['beskrivelse']);
            $this->assertEqualsWithDelta(7.0, (float)$lines[0]['antal'] * (float)$lines[0]['pris'], 0.001, '7 % of 100,00');
        } finally {
            self::rows("DELETE FROM grupper WHERE art = 'POS'");
            foreach ($pos as $row) {
                $cols = array_keys(array_filter($row, static fn($v) => $v !== null));
                $ph = implode(', ', array_map(static fn($i) => '$' . ($i + 1), array_keys($cols)));
                self::rows('INSERT INTO grupper (' . implode(', ', $cols) . ") VALUES ($ph)", array_values(array_map(static fn($c) => $row[$c], $cols)));
            }
        }
    }
}
