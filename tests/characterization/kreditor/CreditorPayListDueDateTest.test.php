<?php
// tests/characterization/kreditor/CreditorPayListDueDateTest.test.php
//
// The payment date that «Ubetalte» (find=unpaid) on a supplier payment list (kreditor/betalinger.php) gives each
// unpaid supplier invoice. The date goes into the bank file as the day the bank pays.
//
// An invoice posted from a purchase order has no due date of its own (includes/purchaseInvoicePosting.php writes
// openpost without forfaldsdate): its payment date is the invoice date plus the supplier's payment terms.
// An invoice posted from a journal with a due date (Forfaldsdato) keeps that date.
// The page had the two cases the wrong way round: the purchase-order invoice got no date, which the list shows
// and saves as tomorrow, and the journal invoice's own due date was replaced by the supplier's terms.
// debitor/betalinger.php has the same choice the right way round.
//
// Requires the docker-compose stack (or a local PostgreSQL through SALDI_CHAR_*) - skips cleanly otherwise.
//
// History:
// 20261225 CL/MMR Created.

require_once __DIR__ . '/../support/CharacterizationTestCase.php';
require_once __DIR__ . '/../support/AppTimezone.php';

final class CreditorPayListDueDateTest extends CharacterizationTestCase
{
    use AppTimezone;

    private const TERMS_DAYS = 30;

    private static int $purchaseAccount;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::useAppTimezone();
        [self::$purchaseAccount] = self::$fx->vatPurchaseAccount();
        // A supplier group whose VAT code matches the purchase account, as in PurchaseInvoicePostingCharacterizationTest
        $collective = CharacterizationEnv::one(self::$tenant, "SELECT box2 FROM grupper WHERE art = 'KG' AND fiscal_year = $1 ORDER BY kodenr LIMIT 1", [self::$regnaar]);
        self::rows("INSERT INTO grupper (art, kodenr, fiscal_year, box1, box2) VALUES ('KG', 9102, $1, 'K1', $2)", [self::$regnaar, $collective['box2']]);
        // The page fills «Fra konto» from the own company's bank details
        self::rows("UPDATE adresser SET bank_reg = '1234', bank_konto = '1234567' WHERE art = 'S'");
    }

    public static function tearDownAfterClass(): void
    {
        self::restoreTimezone();
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        self::rows('DELETE FROM betalinger');
        self::rows('DELETE FROM betalingsliste');
        self::rows('DELETE FROM openpost');
    }

    /** A supplier with Netto 30 days and a bank account. */
    private function supplier(): array
    {
        $supplier = self::$fx->creditor();
        self::rows(
            "UPDATE adresser SET gruppe = 9102, betalingsbet = 'Netto', betalingsdage = $1, bank_reg = '4321', bank_konto = '7654321' WHERE id = $2",
            [self::TERMS_DAYS, $supplier['id']]
        );
        return $supplier;
    }

    /** An open payment list, as «Ny liste» makes it. */
    private function payList(): int
    {
        $row = self::rows(
            "INSERT INTO betalingsliste (listedate, listenote, oprettet_af, hvem, tidspkt, bogfort)
             VALUES (CURRENT_DATE, '', 'chartest', 'chartest', '1', '-') RETURNING id"
        );
        return (int)$row[0]['id'];
    }

    /** «Ubetalte» on the list: the page fetches every unpaid supplier invoice into it. */
    private function fetchUnpaid(int $listId): string
    {
        $res = self::runChild('run_kreditor_paylist_page.php', [CharacterizationEnv::sessionId(), "liste_id=$listId", 'find=unpaid']);
        $this->assertStringContainsString('CHARTEST_PAGE_DONE', $res['stdout'], 'the page ran to the end');
        return $res['stdout'];
    }

    /** @return array<string,string> payment date (ddmmyyyy) by egen_ref */
    private function paymentDates(int $listId): array
    {
        $dates = array();
        foreach (self::rows('SELECT egen_ref, betalingsdato FROM betalinger WHERE liste_id = $1', [$listId]) as $row) {
            $dates[$row['egen_ref']] = (string)$row['betalingsdato'];
        }
        return $dates;
    }

    /** A purchase order invoiced through the supplier posting engine, as «Bogfør» on the order does it. */
    private function postedPurchaseInvoice(array $supplier, string $invoiceDate, string $fakturanr): void
    {
        $order = self::rows(
            "INSERT INTO ordrer (art, konto_id, kontonr, firmanavn, ref, ordredate, levdate, fakturadate, fakturanr, modtagelse,
                                 sum, moms, momssats, valuta, valutakurs, status, projekt, betalingsbet, betalingsdage)
             VALUES ('KO', $1, $2, 'Chartest leverandoer', '', $3, $3, $3, $4, 1, 800, 200, 25, 'DKK', 100, 3, 0, 'Netto', $5)
             RETURNING id",
            [$supplier['id'], $supplier['kontonr'], $invoiceDate, $fakturanr, self::TERMS_DAYS]
        );
        $orderId = (int)$order[0]['id'];
        self::rows(
            'INSERT INTO ordrelinjer (ordre_id, vare_id, antal, pris, rabat, bogf_konto, posnr, projekt) VALUES ($1, 9102, 1, 800, 0, $2, 1, 0)',
            [$orderId, self::$purchaseAccount]
        );
        $res = CharacterizationEnv::runChild(__DIR__ . '/support/run_purchase_posting.php', [$orderId, CharacterizationEnv::testDb(), self::$regnaar]);
        $this->assertSame(0, $res['exit'], $res['stdout'] . $res['stderr']);
        $open = self::rows('SELECT forfaldsdate FROM openpost WHERE refnr = $1', [$orderId]);
        $this->assertCount(1, $open, 'precondition: the invoice is an open post: ' . $res['stdout']);
        $this->assertNull($open[0]['forfaldsdate'], 'precondition: a purchase-order invoice has no due date of its own');
    }

    public function test_a_purchase_order_invoice_is_paid_on_its_invoice_date_plus_the_supplier_terms(): void
    {
        $supplier = $this->supplier();
        $invoiceDate = date('Y-m-d', strtotime('-2 days'));
        $this->postedPurchaseInvoice($supplier, $invoiceDate, '7101');
        $listId = $this->payList();

        $this->fetchUnpaid($listId);

        $expected = date('dmY', strtotime($invoiceDate . ' +' . self::TERMS_DAYS . ' days'));
        $this->assertSame([$expected], array_values($this->paymentDates($listId)));
    }

    public function test_a_journal_invoice_keeps_its_own_due_date(): void
    {
        $supplier = $this->supplier();
        $invoiceDate = date('Y-m-d', strtotime('-2 days'));
        $dueDate = date('Y-m-d', strtotime('+10 days'));
        // What finans/bogfor.php openpost() writes for a journal line with a supplier invoice and a Forfaldsdato
        self::rows(
            "INSERT INTO openpost (konto_id, konto_nr, faktnr, amount, refnr, beskrivelse, udlignet, transdate, kladde_id,
                                   forfaldsdate, betal_id, bilag_id, valuta, valutakurs, projekt)
             VALUES ($1, $2, '7102', -500, 1, 'Chartest kladdefaktura', '0', $3, 1, $4, '', 0, 'DKK', 100, '')",
            [$supplier['id'], $supplier['kontonr'], $invoiceDate, $dueDate]
        );
        $listId = $this->payList();

        $this->fetchUnpaid($listId);

        $this->assertSame([date('dmY', strtotime($dueDate))], array_values($this->paymentDates($listId)));
    }
}
