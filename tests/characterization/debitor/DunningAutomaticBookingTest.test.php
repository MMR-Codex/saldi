<?php
// tests/characterization/debitor/DunningAutomaticBookingTest.test.php
//
// The automatic dunning run ("Ryk alle", debitor/ny_rykker.php with
// kontoliste=alle) books every standing level-1 dunning older than ffdage2
// days through bogfor_rykker() in includes/openpost.php before it raises the
// next level. The booking read the dunning's lines with a query that ended in
// ";", which the SQL-injection guard in db_select() (injecttjek) stops: the
// page alerted "SQL injection registreret", the run died, and the dunning was
// left marked as booked (status 3) without its fee posted.
//
// All data is made up. Requires the docker-compose stack - skips cleanly otherwise.
//
// History:
// 20261225 CL/MMR SST-xxxx Created.

require_once __DIR__ . '/../support/CharacterizationTestCase.php';
require_once __DIR__ . '/../support/AppTimezone.php';

final class DunningAutomaticBookingTest extends CharacterizationTestCase
{
    use AppTimezone;

    private const FFDAGE1 = 8;
    private const FFDAGE2 = 10;
    private const FFDAGE3 = 14;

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
        self::rows('DELETE FROM openpost');
        self::$fx->dunningConfig(self::FFDAGE1, self::FFDAGE2, self::FFDAGE3, 100.00);
        // A fee that is not a stock item, as a dunning fee normally is: a stocked fee item stops the booking.
        $fee = self::$fx->item(['salgspris' => 100.00, 'kostpris' => 0, 'stocked' => false, 'beskrivelse' => 'chartest rykkergebyr']);
        self::rows("UPDATE formularer SET xb = $1 WHERE beskrivelse = 'GEBYR'", [$fee['id']]);
    }

    public function test_the_automatic_run_books_a_standing_level_one_dunning(): void
    {
        $debtor = self::$fx->debtor();
        self::$fx->openPost($debtor, 900.00, self::FFDAGE1 + 5, '7601');
        self::runChild('run_ny_rykker.php', [CharacterizationEnv::sessionId()]);
        $r1 = self::one("SELECT id, status FROM ordrer WHERE konto_id = $1 AND art = 'R1'", [$debtor['id']]);
        $this->assertNotNull($r1, 'precondition: a level-1 dunning exists');
        $this->assertLessThan(3, (int)$r1['status'], 'precondition: it is not booked');
        self::rows('UPDATE ordrer SET ordredate = $1 WHERE id = $2', [date('Y-m-d', strtotime('-' . (self::FFDAGE2 + 1) . ' days')), (int)$r1['id']]);

        $out = CharacterizationEnv::runChild(__DIR__ . '/../support/run_ny_rykker.php', [CharacterizationEnv::sessionId()]);

        // The state first: before the fix the R1 was left marked booked and paid (status 3, betalt 'on') without any posting.
        $state = self::one('SELECT status, betalt FROM ordrer WHERE id = $1', [(int)$r1['id']]);
        $posted = self::one('SELECT amount FROM openpost WHERE refnr = $1 AND konto_id = $2', [(int)$r1['id'], $debtor['id']]);
        $ledger = (int)self::one('SELECT count(*) AS n FROM transaktioner WHERE ordre_id = $1', [(int)$r1['id']])['n'];
        $seen = 'R1 status ' . $state['status'] . ', betalt ' . $state['betalt'] . ', ' . ($posted ? 'open post ' . $posted['amount'] : 'no open post') . ", $ledger ledger rows";
        $this->assertGreaterThanOrEqual(3, (int)$state['status'], "the R1 is booked ($seen)");
        $this->assertNotNull($posted, "the fee is posted to the debtor ($seen)");
        $this->assertEqualsWithDelta(100.00, (float)$posted['amount'], 0.005);
        $this->assertGreaterThan(0, $ledger, "the fee is posted in the ledger ($seen)");
        $this->assertSame('on', (string)$state['betalt'], 'the run marks the escalated R1 as done (betalt)');
        $this->assertNotNull(self::one("SELECT id FROM ordrer WHERE konto_id = $1 AND art = 'R2'", [$debtor['id']]), 'the R2 is raised');
        $balance = self::one('SELECT COALESCE(sum(debet), 0) - COALESCE(sum(kredit), 0) AS diff FROM transaktioner WHERE ordre_id = $1', [(int)$r1['id']]);
        $this->assertEqualsWithDelta(0.0, (float)$balance['diff'], 0.005, 'debit and credit balance for the reminder');
        $this->assertStringNotContainsString('SQL injection', $out['stdout'], 'the booking is not taken for an injection');
        $this->assertStringContainsString('CHARTEST_PAGE_DONE', $out['stdout'], 'the run completes');
    }

    /** The booking's line query carries no trailing ";" that the injection guard stops. */
    public function test_the_booking_query_has_no_trailing_semicolon(): void
    {
        $src = (string)file_get_contents(__DIR__ . '/../../../includes/openpost.php');
        $this->assertSame(0, substr_count($src, 'where ordre_id=$id;"'));
    }
}
