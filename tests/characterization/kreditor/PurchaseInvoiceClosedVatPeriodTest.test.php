<?php
// tests/characterization/kreditor/PurchaseInvoiceClosedVatPeriodTest.test.php
//
// Purchase order > «Bogfør» (kreditor/bogfor.php) with immediate posting of purchases on: an invoice dated in a month
// that is closed for VAT (moms_periode_luk) is refused with the lock's message, and the order stays open, as a sales
// invoice is (includes/ordrefunc.php). The page had no such check, so the posting failed on the database trigger and
// showed «Uforudset hændelse».
// Without immediate posting the invoice is refused the same way. An invoice in an open month is still invoiced and posted,
// also on a database without the lock table, with no warning from the table lookup.
//
// The page runs in a child process with the test tenant's session (support/run_kreditor_bogfor_page.php). The lock
// table and trigger are made as moms_periode_luk_ensure_schema() makes them.
//
// Requires the docker-compose stack - skips cleanly otherwise.
//
// History:
// 20261225 CL/MMR SST-1307 Created.
// 20261225 CL/MMR SST-1307 Codex round 1: a database without the lock table posts with no warning from the table lookup.

declare(strict_types=1);

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

final class PurchaseInvoiceClosedVatPeriodTest extends CharacterizationTestCase
{
    /** @var list<array{id:string, box5:?string}> grupper DIV/3 before the test; restored in tearDown(). */
    private array $orderSettings = [];

    protected function setUp(): void
    {
        $this->orderSettings = self::rows("SELECT id, box5 FROM grupper WHERE art = 'DIV' AND kodenr = '3'");
        if ($this->orderSettings === []) {
            self::rows("INSERT INTO grupper (beskrivelse, kodenr, kode, art, box5) VALUES ('Div', '3', '', 'DIV', ';on')");
        } else {
            self::rows("UPDATE grupper SET box5 = ';on' WHERE art = 'DIV' AND kodenr = '3'"); // immediate posting of purchases
        }
        self::rows("CREATE TABLE IF NOT EXISTS moms_periode_luk (id SERIAL PRIMARY KEY, kalender_aar INTEGER NOT NULL,
            kalender_maaned INTEGER NOT NULL, status VARCHAR(6) NOT NULL DEFAULT 'open', lukket_af VARCHAR(100), lukket_dato TIMESTAMP,
            aabnet_af VARCHAR(100), aabnet_dato TIMESTAMP, UNIQUE (kalender_aar, kalender_maaned))");
        self::rows("CREATE OR REPLACE FUNCTION check_moms_periode_luk() RETURNS TRIGGER AS \$\$ BEGIN
            IF EXISTS (SELECT 1 FROM moms_periode_luk WHERE kalender_aar = EXTRACT(YEAR FROM NEW.transdate)
                AND kalender_maaned = EXTRACT(MONTH FROM NEW.transdate) AND status = 'closed') THEN
                RAISE EXCEPTION 'Perioden % er lukket for bogfoering - kontakt bogholder for at genaabne.', TO_CHAR(NEW.transdate, 'MM-YYYY');
            END IF; RETURN NEW; END; \$\$ LANGUAGE plpgsql");
        self::rows('DROP TRIGGER IF EXISTS tr_check_moms_periode_luk ON transaktioner');
        self::rows("CREATE TRIGGER tr_check_moms_periode_luk BEFORE INSERT OR UPDATE ON transaktioner
            FOR EACH ROW EXECUTE FUNCTION check_moms_periode_luk()");
    }

    protected function tearDown(): void
    {
        self::rows('DROP TRIGGER IF EXISTS tr_check_moms_periode_luk ON transaktioner');
        self::rows('DROP FUNCTION IF EXISTS check_moms_periode_luk()');
        self::rows('DROP TABLE IF EXISTS moms_periode_luk');
        if ($this->orderSettings === []) {
            self::rows("DELETE FROM grupper WHERE art = 'DIV' AND kodenr = '3'");
        }
        foreach ($this->orderSettings as $row) {
            self::rows('UPDATE grupper SET box5 = $1 WHERE id = $2', [$row['box5'], $row['id']]);
        }
    }

    /** @return string a day in the first month of the active fiscal year that is not the current month */
    private function dayInTheYear(int $monthOffset): string
    {
        $start = self::one("SELECT box1, box2 FROM grupper WHERE art = 'RA' AND kodenr = '" . self::$regnaar . "'");
        $month = (int) $start['box1'] + $monthOffset;
        return sprintf('%04d-%02d-15', (int) $start['box2'], $month);
    }

    /** @return int a received purchase order of 100 kr dated $date, ready for «Bogfør» */
    private function purchaseOrder(string $date): int
    {
        $creditor = self::$fx->creditor();
        $item = self::$fx->item(['kostpris' => 100]);
        $order = self::$fx->creditorOrder($creditor, [['item' => $item, 'antal' => 1, 'pris' => 100]], ['ordredate' => $date]);
        self::rows("UPDATE ordrer SET levdate = $1, fakturanr = $2, status = 2 WHERE id = $3", [$date, 'LF-' . $order['id'], $order['id']]);
        // The purchase account the order page puts on a line (bogf_konto), with no project
        self::rows("UPDATE ordrelinjer SET bogf_konto = $1, projekt = '' WHERE ordre_id = $2", [self::$fx->plainAccounts(1)[0], $order['id']]);
        return $order['id'];
    }

    /** @return array{status:int|false, html:string, warnings:list<string>} */
    private function bogfor(int $orderId): array
    {
        return $this->runChildJson('run_kreditor_bogfor_page.php', ["id=$orderId", CharacterizationEnv::sessionId()]);
    }

    public function testAnInvoiceInAClosedVatPeriodIsRefusedWithTheLocksMessage(): void
    {
        $date = $this->dayInTheYear(1);
        self::rows("INSERT INTO moms_periode_luk (kalender_aar, kalender_maaned, status) VALUES ($1, $2, 'closed')",
            [(int) substr($date, 0, 4), (int) substr($date, 5, 2)]);
        $orderId = $this->purchaseOrder($date);

        $res = $this->bogfor($orderId);

        $this->assertStringNotContainsString('Uforudset', $res['html'], 'no unexpected error');
        $this->assertStringNotContainsString('Noget gik galt', $res['html'], 'nor the error box a browser session gets');
        $this->assertStringContainsString('er lukket for bogfoering', $res['html'], 'the lock\'s message is shown');
        $this->assertSame(2, (int) self::one('SELECT status FROM ordrer WHERE id = $1', [$orderId])['status'], 'the order is not invoiced');
        $this->assertSame(0, (int) self::one("SELECT count(*) AS n FROM transaktioner WHERE ordre_id = $1", [$orderId])['n'], 'nothing is posted');
    }

    public function testAnInvoiceInAnOpenMonthIsStillInvoicedAndPosted(): void
    {
        $date = $this->dayInTheYear(1);
        self::rows("INSERT INTO moms_periode_luk (kalender_aar, kalender_maaned, status) VALUES ($1, $2, 'closed')",
            [(int) substr($date, 0, 4), (int) substr($date, 5, 2) + 1]); // the month after is closed, not this one
        $orderId = $this->purchaseOrder($date);

        $res = $this->bogfor($orderId);

        $this->assertStringNotContainsString('Uforudset', $res['html']);
        $this->assertStringNotContainsString('er lukket for bogfoering', $res['html']);
        $this->assertSame(4, (int) self::one('SELECT status FROM ordrer WHERE id = $1', [$orderId])['status'], 'the order is invoiced and posted');
        $this->assertGreaterThan(0, (int) self::one("SELECT count(*) AS n FROM transaktioner WHERE ordre_id = $1", [$orderId])['n'], 'the posting is in the ledger');
    }

    public function testWithoutImmediatePostingAnInvoiceInAClosedVatPeriodIsAlsoRefused(): void
    {
        // As a sales invoice: the invoice date itself is in the closed month, whether it is posted now or later
        self::rows("UPDATE grupper SET box5 = '' WHERE art = 'DIV' AND kodenr = '3'");
        $date = $this->dayInTheYear(1);
        self::rows("INSERT INTO moms_periode_luk (kalender_aar, kalender_maaned, status) VALUES ($1, $2, 'closed')",
            [(int) substr($date, 0, 4), (int) substr($date, 5, 2)]);
        $orderId = $this->purchaseOrder($date);

        $res = $this->bogfor($orderId);

        $this->assertStringContainsString('er lukket for bogfoering', $res['html']);
        $this->assertSame(2, (int) self::one('SELECT status FROM ordrer WHERE id = $1', [$orderId])['status'], 'the order is not invoiced');
    }

    public function testWithoutTheLockTableTheCheckRaisesNoWarning(): void
    {
        // A database where the lock table was never made: the check finds no lock and reads nothing from the empty
        // result of the table lookup (tbl_exists())
        self::rows('DROP TRIGGER IF EXISTS tr_check_moms_periode_luk ON transaktioner');
        self::rows('DROP FUNCTION IF EXISTS check_moms_periode_luk()');
        self::rows('DROP TABLE IF EXISTS moms_periode_luk');
        $orderId = $this->purchaseOrder($this->dayInTheYear(1));

        $res = $this->bogfor($orderId);

        $this->assertSame(4, (int) self::one('SELECT status FROM ordrer WHERE id = $1', [$orderId])['status'], 'the order is invoiced and posted');
        $tableCheck = array_values(array_filter($res['warnings'], static fn(string $w): bool => str_starts_with($w, 'includes/db_query.php:')));
        $this->assertSame([], $tableCheck, 'no warning from the table lookup');

        // and without immediate posting: invoiced, not posted, no warning
        self::rows("UPDATE grupper SET box5 = '' WHERE art = 'DIV' AND kodenr = '3'");
        $deferredId = $this->purchaseOrder($this->dayInTheYear(1));
        $res = $this->bogfor($deferredId);
        $this->assertSame(3, (int) self::one('SELECT status FROM ordrer WHERE id = $1', [$deferredId])['status'], 'the order is invoiced');
        $tableCheck = array_values(array_filter($res['warnings'], static fn(string $w): bool => str_starts_with($w, 'includes/db_query.php:')));
        $this->assertSame([], $tableCheck, 'no warning from the table lookup without immediate posting');
    }
}
