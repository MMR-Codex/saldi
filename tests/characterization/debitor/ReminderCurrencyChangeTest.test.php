<?php
// tests/characterization/debitor/ReminderCurrencyChangeTest.test.php
//
// A dunning that is not yet booked can be moved to another currency on its own
// page (debitor/rykker.php): pick the currency under Valuta and press Opdater.
// The page converts the fee lines and stores the new currency and rate. The
// rate lookup for the new currency ended in a stray "<br>", so the change
// stopped with a database error. Once it ran, the update also cleared the
// reminder's inkasso mark, because it wrote a variable that was never set.
//
// Requires the docker-compose stack - skips cleanly otherwise.
//
// History:
// 20261225 CL/MMR SST-1277 Created.
// 20261225 CL/MMR SST-1277 Resubmitted form, booked dunning and a missing rate for an invoice date (Codex round 1).
// 20261225 CL/MMR SST-1277 Inkasso with a refused currency change, and a stored rate of 0 (Codex round 2).

require_once __DIR__ . '/../support/CharacterizationTestCase.php';
require_once __DIR__ . '/../support/AppTimezone.php';
require_once __DIR__ . '/../support/PageForm.php';

final class ReminderCurrencyChangeTest extends CharacterizationTestCase
{
    use AppTimezone;

    private const FFDAGE1 = 8;
    private const FEE = 100.0;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::useAppTimezone();
        self::currency('EUR', [60 => 740.00, 30 => 745.00, 2 => 750.00, -5 => 760.00]);
    }

    public static function tearDownAfterClass(): void
    {
        self::restoreTimezone();
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        self::rows("DELETE FROM ordrelinjer WHERE ordre_id IN (SELECT id FROM ordrer WHERE art LIKE 'R%')");
        self::rows("DELETE FROM ordrer WHERE art LIKE 'R%'");
        self::rows('DELETE FROM openpost');
        self::$fx->dunningConfig(self::FFDAGE1, 10, 14, self::FEE);
    }

    /**
     * A currency (grupper art 'VK') with its rates, given as days back => rate.
     *
     * @param array<int, float> $rates
     */
    private static function currency(string $code, array $rates): void
    {
        $vk = (int)self::one("SELECT COALESCE(max(kodenr), 0) + 1 AS kodenr FROM grupper WHERE art = 'VK'")['kodenr'];
        self::rows("INSERT INTO grupper (beskrivelse, kode, kodenr, art, box1, box2, fiscal_year) VALUES ($1, '', $2, 'VK', $1, '', $3)",
            [$code, $vk, self::$regnaar]);
        foreach ($rates as $daysBack => $rate) {
            self::rows('INSERT INTO valuta (gruppe, valdate, kurs) VALUES ($1, CURRENT_DATE - $2::int, $3)', [$vk, $daysBack, $rate]);
        }
    }

    /** A debtor with one overdue invoice and the DKK level-1 dunning the automatic run raises for it. */
    private static function dunning(): array
    {
        $debtor = self::$fx->debtor();
        self::$fx->openPost($debtor, 810.00, self::FFDAGE1 + 5, '7201');
        self::runChild('run_ny_rykker.php', [CharacterizationEnv::sessionId()]);
        $dunning = self::one("SELECT id, valuta, valutakurs, felt_5 FROM ordrer WHERE konto_id = $1 AND art = 'R1'", [$debtor['id']]);
        self::assertNotNull($dunning, 'precondition: a level-1 dunning exists');
        self::assertSame('DKK', $dunning['valuta'], 'precondition: the dunning is in DKK');
        return $dunning;
    }

    /**
     * Open the dunning and fill its form with $currency under Valuta and Opdater, as the browser does.
     *
     * @return array<string,mixed> the POST body
     */
    private static function currencyForm(int $dunningId, string $currency): array
    {
        $page = self::runChild('run_rykker_page.php', [CharacterizationEnv::sessionId(), json_encode(['get' => ['rykker_id' => (string)$dunningId]])]);
        $fields = PageForm::fields($page['stdout'], 'rykker');
        self::assertArrayHasKey('valuta', $fields, 'the form carries the current currency');
        $fields['ny_valuta'] = $currency;
        $fields['submit'] = 'Opdater';
        parse_str(http_build_query($fields), $post);
        return $post;
    }

    /** @return array{exit:int, stdout:string, stderr:string} */
    private static function submit(int $dunningId, array $post): array
    {
        return self::runChild('run_rykker_page.php', [CharacterizationEnv::sessionId(), json_encode(['get' => ['rykker_id' => (string)$dunningId], 'post' => $post])]);
    }

    /** @return array{exit:int, stdout:string, stderr:string} */
    private static function changeCurrency(int $dunningId, string $currency): array
    {
        return self::submit($dunningId, self::currencyForm($dunningId, $currency));
    }

    private static function feeLinePrice(int $dunningId): float
    {
        $line = self::one("SELECT pris FROM ordrelinjer WHERE ordre_id = $1 AND varenr != '' AND varenr IS NOT NULL", [$dunningId]);
        self::assertNotNull($line, 'the dunning has a fee line');
        return (float)$line['pris'];
    }

    public function test_a_dunning_can_be_moved_to_a_foreign_currency(): void
    {
        $dunning = self::dunning();
        $this->assertEqualsWithDelta(self::FEE, self::feeLinePrice((int)$dunning['id']), 0.001, 'precondition: the fee is in DKK');

        $res = self::changeCurrency((int)$dunning['id'], 'EUR');

        $this->assertStringContainsString('CHARTEST_PAGE_DONE', $res['stdout'], "the page stopped:\n" . substr($res['stdout'], -2000));
        $after = self::one('SELECT valuta, valutakurs FROM ordrer WHERE id = $1', [$dunning['id']]);
        $this->assertSame('EUR', $after['valuta']);
        $this->assertEqualsWithDelta(750.00, (float)$after['valutakurs'], 0.001, 'the newest rate on or before the dunning date');
        $this->assertEqualsWithDelta(self::FEE * 100 / 750, self::feeLinePrice((int)$dunning['id']), 0.001, 'the fee is converted to EUR');
    }

    public function test_moving_a_dunning_to_another_currency_keeps_its_inkasso_mark(): void
    {
        $dunning = self::dunning();
        self::rows("UPDATE ordrer SET felt_5 = 'inkasso' WHERE id = $1", [$dunning['id']]);

        self::changeCurrency((int)$dunning['id'], 'EUR');

        $after = self::one('SELECT valuta, felt_5 FROM ordrer WHERE id = $1', [$dunning['id']]);
        $this->assertSame('EUR', $after['valuta'], 'the currency is changed');
        $this->assertSame('inkasso', $after['felt_5'], 'the inkasso mark is kept');
    }

    public function test_opdater_without_a_currency_change_leaves_the_dunning_in_dkk(): void
    {
        $dunning = self::dunning();

        $res = self::changeCurrency((int)$dunning['id'], 'DKK');

        $this->assertStringContainsString('CHARTEST_PAGE_DONE', $res['stdout']);
        $after = self::one('SELECT valuta, valutakurs FROM ordrer WHERE id = $1', [$dunning['id']]);
        $this->assertSame('DKK', $after['valuta']);
        $this->assertEqualsWithDelta(100.00, (float)$after['valutakurs'], 0.001);
        $this->assertEqualsWithDelta(self::FEE, self::feeLinePrice((int)$dunning['id']), 0.001);
    }

    /** A refreshed or resubmitted form must not convert the fee a second time (Codex round 1). */
    public function test_submitting_the_same_currency_change_twice_converts_once(): void
    {
        $dunning = self::dunning();
        $post = self::currencyForm((int)$dunning['id'], 'EUR');

        self::submit((int)$dunning['id'], $post);
        $res = self::submit((int)$dunning['id'], $post);

        $this->assertStringContainsString('CHARTEST_PAGE_DONE', $res['stdout']);
        $after = self::one('SELECT valuta, valutakurs FROM ordrer WHERE id = $1', [$dunning['id']]);
        $this->assertSame('EUR', $after['valuta']);
        $this->assertEqualsWithDelta(750.00, (float)$after['valutakurs'], 0.001);
        $this->assertEqualsWithDelta(self::FEE * 100 / 750, self::feeLinePrice((int)$dunning['id']), 0.001, 'the fee is converted once');
    }

    /** A booked dunning keeps its currency and amounts (Codex round 1). */
    public function test_a_booked_dunning_does_not_change_currency(): void
    {
        $dunning = self::dunning();
        $post = self::currencyForm((int)$dunning['id'], 'EUR');
        self::rows('UPDATE ordrer SET status = 3 WHERE id = $1', [$dunning['id']]);

        $res = self::submit((int)$dunning['id'], $post);

        $this->assertStringContainsString('En bogført rykker kan ikke skifte valuta', $res['stdout']);
        $after = self::one('SELECT valuta, valutakurs FROM ordrer WHERE id = $1', [$dunning['id']]);
        $this->assertSame('DKK', $after['valuta']);
        $this->assertEqualsWithDelta(self::FEE, self::feeLinePrice((int)$dunning['id']), 0.001);
    }

    /**
     * The page shows each invoice at the rate of its own date, so a currency without a rate for an invoice's date is
     * refused, and the dunning still opens (Codex round 1).
     */
    public function test_a_currency_without_a_rate_for_an_invoice_date_is_refused(): void
    {
        self::currency('NOK', [0 => 800.00]);
        $dunning = self::dunning();

        $res = self::changeCurrency((int)$dunning['id'], 'NOK');

        $this->assertStringContainsString('ingen valutakurs i NOK for faktura 7201', $res['stdout']);
        $after = self::one('SELECT valuta, valutakurs FROM ordrer WHERE id = $1', [$dunning['id']]);
        $this->assertSame('DKK', $after['valuta'], 'nothing is changed');
        $this->assertEqualsWithDelta(self::FEE, self::feeLinePrice((int)$dunning['id']), 0.001);
        $page = self::runChild('run_rykker_page.php', [CharacterizationEnv::sessionId(), json_encode(['get' => ['rykker_id' => (string)$dunning['id']]])]);
        $this->assertStringContainsString('CHARTEST_PAGE_DONE', $page['stdout'], 'the dunning still opens');
    }

    /** A booked EUR dunning moved to DKK with the Inkasso button: refused, and no inkasso mark is recorded (Codex round 2). */
    public function test_inkasso_with_a_refused_currency_change_sets_no_mark(): void
    {
        $dunning = self::dunning();
        self::changeCurrency((int)$dunning['id'], 'EUR');
        $post = self::currencyForm((int)$dunning['id'], 'DKK');
        unset($post['submit']);
        $post['inkasso'] = 'Inkasso';
        self::rows("UPDATE ordrer SET status = 3, felt_5 = '' WHERE id = $1", [$dunning['id']]);

        $res = self::submit((int)$dunning['id'], $post);

        $this->assertStringContainsString('En bogført rykker kan ikke skifte valuta', $res['stdout']);
        $this->assertStringNotContainsString('inkassoprint.php', $res['stdout'], 'no collection print follows');
        $after = self::one('SELECT valuta, felt_5 FROM ordrer WHERE id = $1', [$dunning['id']]);
        $this->assertSame('EUR', $after['valuta']);
        $this->assertSame('', (string)$after['felt_5'], 'no inkasso mark for a refused action');
        $this->assertEqualsWithDelta(self::FEE * 100 / 750, self::feeLinePrice((int)$dunning['id']), 0.001);
    }

    /** The Inkasso button without a currency change still marks the dunning. */
    public function test_inkasso_without_a_currency_change_sets_the_mark(): void
    {
        $dunning = self::dunning();
        $post = self::currencyForm((int)$dunning['id'], 'DKK');
        unset($post['submit']);
        $post['inkasso'] = 'Inkasso';

        self::submit((int)$dunning['id'], $post);

        $after = self::one('SELECT valuta, felt_5 FROM ordrer WHERE id = $1', [$dunning['id']]);
        $this->assertSame('DKK', $after['valuta']);
        $this->assertSame('inkasso', $after['felt_5']);
    }

    /** A stored rate of 0 for an invoice's date counts as missing when the dunning is shown (Codex round 2). */
    public function test_a_stored_zero_rate_for_an_invoice_date_does_not_stop_the_page(): void
    {
        $dunning = self::dunning();
        self::changeCurrency((int)$dunning['id'], 'EUR');
        $vk = (int)self::one("SELECT kodenr FROM grupper WHERE art = 'VK' AND box1 = 'EUR'")['kodenr'];
        self::rows('INSERT INTO valuta (gruppe, valdate, kurs) VALUES ($1, CURRENT_DATE - 20, 0)', [$vk]);

        $page = self::runChild('run_rykker_page.php', [CharacterizationEnv::sessionId(), json_encode(['get' => ['rykker_id' => (string)$dunning['id']]])]);

        $this->assertStringContainsString('CHARTEST_PAGE_DONE', $page['stdout'], 'the dunning opens');
        $this->assertStringContainsString('ingen valutakurs i EUR for faktura 7201', $page['stdout']);
        self::rows('DELETE FROM valuta WHERE gruppe = $1 AND kurs = 0', [$vk]);
    }
}
