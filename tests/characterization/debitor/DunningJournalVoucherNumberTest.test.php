<?php
// tests/characterization/debitor/DunningJournalVoucherNumberTest.test.php
//
// «Dan rykkere» (debitor/ny_rykker.php) leaves out an open post that is the fee of a reminder that is not paid yet:
// such a post has the reminder's id in refnr. A post from a posted journal (kassekladde) has its voucher number in
// refnr, so an invoice whose voucher number happened to be the id of an unpaid reminder (any customer's) was never
// dunned. Only a post of the same customer that is not from a journal is a reminder's fee.
//
// Requires the docker-compose stack - skips cleanly otherwise.
//
// History:
// 20261225 CL/MMR SST-1312 Created.

require_once __DIR__ . '/../support/CharacterizationTestCase.php';
require_once __DIR__ . '/../support/AppTimezone.php';

final class DunningJournalVoucherNumberTest extends CharacterizationTestCase
{
    use AppTimezone;

    private const FFDAGE1 = 8;
    private const FFDAGE2 = 10;
    private const FFDAGE3 = 14;

    private static int $faktnrSeq = 7800;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::useAppTimezone();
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
        self::rows("DELETE FROM openpost");
        self::$fx->dunningConfig(self::FFDAGE1, self::FFDAGE2, self::FFDAGE3);
    }

    /** An unpaid reminder of the debtor (already sent: status 3), as the run leaves it. */
    private function unpaidReminder(array $debtor, int $ordrenr): int
    {
        $row = self::one(
            "INSERT INTO ordrer (ordrenr, konto_id, kontonr, firmanavn, art, ordredate, fakturadate, status, betalt, valuta, valutakurs, fakturanr)
             VALUES ($1, $2, $3, 'Rykker', 'R1', CURRENT_DATE, CURRENT_DATE, 3, '-', 'DKK', 100, $4) RETURNING id",
            [$ordrenr, $debtor['id'], $debtor['kontonr'], $ordrenr . '-1']
        );
        return (int)$row['id'];
    }

    /** Post an overdue invoice to the debtor from a journal with the given voucher number; returns the open post id. */
    private function journalInvoice(array $debtor, int $bilag, float $amount): int
    {
        [$sales] = self::$fx->plainAccounts(1);
        $faktura = (string)(++self::$faktnrSeq);
        $kladdeId = self::$fx->kladde([
            [
                'bilag' => $bilag,
                'transdate' => date('Y-m-d', strtotime('-' . (self::FFDAGE1 + 20) . ' days')),
                'd_type' => 'D',
                'debet' => (int)$debtor['kontonr'],
                'k_type' => 'F',
                'kredit' => $sales,
                'amount' => $amount,
                'faktura' => $faktura,
                'forfaldsdate' => date('Y-m-d', strtotime('-' . (self::FFDAGE1 + 5) . ' days')),
                'tekst' => 'faktura ' . $faktura,
            ],
        ], 'invoice ' . $faktura);
        self::runChild('run_bogfor_page.php', ['bogfor', $kladdeId, CharacterizationEnv::sessionId()]);
        $post = self::one('SELECT id, refnr, kladde_id FROM openpost WHERE konto_id = $1 AND faktnr = $2', [$debtor['id'], $faktura]);
        $this->assertNotNull($post, 'precondition: the journal made the open post');
        $this->assertSame((string)$bilag, (string)$post['refnr'], 'precondition: refnr is the voucher number');
        return (int)$post['id'];
    }

    /** @return list<string> the open post ids on the debtor's new dunnings (art R1 made by this run) */
    private function dunnedPosts(array $debtor, array $exceptIds = []): array
    {
        $rows = self::rows(
            "SELECT l.enhed FROM ordrer o JOIN ordrelinjer l ON l.ordre_id = o.id AND l.enhed IS NOT NULL AND l.enhed <> ''
             WHERE o.konto_id = $1 AND o.art = 'R1' ORDER BY l.posnr",
            [$debtor['id']]
        );
        return array_values(array_map(fn($r) => (string)$r['enhed'], $rows));
    }

    public function test_an_invoice_whose_voucher_number_is_another_customers_reminder_id_is_dunned(): void
    {
        $other = self::$fx->debtor();
        $reminderId = $this->unpaidReminder($other, 9801);
        $debtor = self::$fx->debtor();
        $post = $this->journalInvoice($debtor, $reminderId, 450.00);

        $out = self::runChild('run_ny_rykker.php', [CharacterizationEnv::sessionId()])['stdout'];

        $this->assertStringNotContainsString('Uforudset h', $out);
        $this->assertSame([(string)$post], $this->dunnedPosts($debtor), 'the invoice is dunned');
    }

    public function test_an_invoice_whose_voucher_number_is_the_customers_own_reminder_id_is_dunned(): void
    {
        $debtor = self::$fx->debtor();
        $reminderId = $this->unpaidReminder($debtor, 9802);
        $post = $this->journalInvoice($debtor, $reminderId, 380.00);

        $out = self::runChild('run_ny_rykker.php', [CharacterizationEnv::sessionId()])['stdout'];

        $this->assertStringNotContainsString('Uforudset h', $out);
        $new = self::rows("SELECT id FROM ordrer WHERE konto_id = $1 AND art = 'R1' AND id <> $2", [$debtor['id'], $reminderId]);
        $this->assertCount(1, $new, 'a new dunning is made');
        $lines = self::rows("SELECT enhed FROM ordrelinjer WHERE ordre_id = $1 AND enhed IS NOT NULL AND enhed <> ''", [(int)$new[0]['id']]);
        $this->assertSame([(string)$post], array_column($lines, 'enhed'), 'the invoice is dunned');
    }

    public function test_the_fee_of_an_unpaid_reminder_is_still_left_out(): void
    {
        $debtor = self::$fx->debtor();
        $reminderId = $this->unpaidReminder($debtor, 9803);
        $fee = self::$fx->openPost($debtor, 100.00, self::FFDAGE1 + 5, '9803-1');
        self::rows("UPDATE openpost SET refnr = $1, kladde_id = 0 WHERE id = $2", [$reminderId, $fee]);
        $invoice = $this->journalInvoice($debtor, 4711, 300.00);

        $out = self::runChild('run_ny_rykker.php', [CharacterizationEnv::sessionId()])['stdout'];

        $this->assertStringNotContainsString('Uforudset h', $out);
        $new = self::rows("SELECT id FROM ordrer WHERE konto_id = $1 AND art = 'R1' AND id <> $2", [$debtor['id'], $reminderId]);
        $this->assertCount(1, $new, 'a new dunning is made');
        $lines = self::rows("SELECT enhed FROM ordrelinjer WHERE ordre_id = $1 AND enhed IS NOT NULL AND enhed <> ''", [(int)$new[0]['id']]);
        $this->assertSame([(string)$invoice], array_column($lines, 'enhed'), 'only the invoice, not the fee of the unpaid reminder');
    }
}
