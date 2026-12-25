<?php
// tests/characterization/debitor/DunningNextLevelSumTest.test.php
//
// "Ny rykker" (and the automatic run's escalation of standing R1/R2) raises
// the next dunning level as a new order. Its total (ordrer.sum) is the fee
// and interest on that new level. It used to be written to the reminder that
// was escalated instead: the R1 got the R2's total and the R2 was left with
// no total at all. With several reminders in one run, the totals also added
// up from one account to the next.
//
// Requires the docker-compose stack - skips cleanly otherwise.
//
// History:
// 20261225 CL/MMR Created (SST-1285).

require_once __DIR__ . '/../support/CharacterizationTestCase.php';
require_once __DIR__ . '/../support/AppTimezone.php';

final class DunningNextLevelSumTest extends CharacterizationTestCase
{
    use AppTimezone;

    private const FFDAGE1 = 8;
    private const FFDAGE2 = 10;
    private const FFDAGE3 = 14;

    private static int $faktnrSeq = 7400;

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
    }

    private function runDunning(): void
    {
        self::runChild('run_ny_rykker.php', [CharacterizationEnv::sessionId()]);
    }

    private function newReminder(string $reminderIds): void
    {
        self::runChild('run_ny_rykker.php', [CharacterizationEnv::sessionId(), $reminderIds]);
    }

    /** @return array<string,array<string,string>> the debtor's dunnings keyed by level */
    private function dunningsFor(array $debtor): array
    {
        $out = array();
        foreach (self::rows(
            "SELECT id, art, sum FROM ordrer WHERE konto_id = $1 AND art LIKE 'R%' ORDER BY id",
            [$debtor['id']]
        ) as $row) {
            $out[trim((string)$row['art'])] = $row;
        }
        return $out;
    }

    /** A debtor with an overdue invoice and its R1, aged past ffdage2. */
    private function debtorWithAgedLevelOne(): array
    {
        $debtor = self::$fx->debtor();
        self::$fx->openPost($debtor, 900.00, self::FFDAGE1 + 5, (string)(++self::$faktnrSeq));
        $this->runDunning();
        $dunnings = $this->dunningsFor($debtor);
        $this->assertSame(['R1'], array_keys($dunnings), 'precondition: a level-1 dunning exists');
        self::rows('UPDATE ordrer SET ordredate = $1 WHERE id = $2',
            [date('Y-m-d', strtotime('-' . (self::FFDAGE2 + 1) . ' days')), (int)$dunnings['R1']['id']]);
        return [$debtor, $dunnings['R1']];
    }

    /** Ny rykker on an R1: the R1 keeps its own total, the R2 gets its fee as total. */
    public function test_a_new_reminder_writes_its_total_on_the_new_level(): void
    {
        self::$fx->dunningConfig(self::FFDAGE1, self::FFDAGE2, self::FFDAGE3, 100.00);
        [$debtor, $r1] = $this->debtorWithAgedLevelOne();
        $this->assertEqualsWithDelta(100.00, (float)$r1['sum'], 0.005, 'precondition: the R1 total is its fee');

        // A higher fee for level 2 shows which order receives which total.
        $fee2 = self::$fx->item(['salgspris' => 175.00, 'kostpris' => 0, 'beskrivelse' => 'chartest rykkergebyr 2']);
        self::rows("UPDATE formularer SET xb = $1 WHERE beskrivelse = 'GEBYR' AND formular = 7", [$fee2['id']]);

        $this->newReminder((string)$r1['id']);

        $dunnings = $this->dunningsFor($debtor);
        $this->assertSame(['R1', 'R2'], array_keys($dunnings), 'an R2 is raised');
        $this->assertEqualsWithDelta(100.00, (float)$dunnings['R1']['sum'], 0.005, 'the R1 keeps its own total');
        $this->assertNotNull($dunnings['R2']['sum'], 'the R2 has a total');
        $this->assertEqualsWithDelta(175.00, (float)$dunnings['R2']['sum'], 0.005, 'the R2 total is the level-2 fee');
    }

    /** Ny rykker on two R1s at once: each R2 gets its own fee, not a running total. */
    public function test_two_new_reminders_in_one_run_do_not_add_up(): void
    {
        self::$fx->dunningConfig(self::FFDAGE1, self::FFDAGE2, self::FFDAGE3, 100.00);
        [$debtorA, $r1A] = $this->debtorWithAgedLevelOneKeepingOthers();
        [$debtorB, $r1B] = $this->debtorWithAgedLevelOneKeepingOthers();

        $this->newReminder($r1A['id'] . ';' . $r1B['id']);

        $a = $this->dunningsFor($debtorA);
        $b = $this->dunningsFor($debtorB);
        $this->assertSame(['R1', 'R2'], array_keys($a));
        $this->assertSame(['R1', 'R2'], array_keys($b));
        $this->assertEqualsWithDelta(100.00, (float)$a['R2']['sum'], 0.005, 'first R2: its fee');
        $this->assertEqualsWithDelta(100.00, (float)$b['R2']['sum'], 0.005, 'second R2: its fee, not both fees');
        $this->assertEqualsWithDelta(100.00, (float)$a['R1']['sum'], 0.005, 'first R1 untouched');
        $this->assertEqualsWithDelta(100.00, (float)$b['R1']['sum'], 0.005, 'second R1 untouched');
    }

    /** Like debtorWithAgedLevelOne(), but the automatic run must not touch earlier debtors' R1s. */
    private function debtorWithAgedLevelOneKeepingOthers(): array
    {
        // Keep earlier R1s out of the automatic run: it escalates standing R1s past ffdage2.
        self::rows("UPDATE ordrer SET ordredate = CURRENT_DATE WHERE art = 'R1'");
        $aged = self::rows("SELECT id FROM ordrer WHERE art = 'R1'");
        [$debtor, $r1] = $this->debtorWithAgedLevelOne();
        foreach ($aged as $row) {
            self::rows('UPDATE ordrer SET ordredate = $1 WHERE id = $2',
                [date('Y-m-d', strtotime('-' . (self::FFDAGE2 + 1) . ' days')), (int)$row['id']]);
        }
        return [$debtor, $r1];
    }

    /**
     * The automatic run escalates a standing R1 through the same code: the R1 keeps its total. The fee item of
     * Fixtures::dunningConfig() is a stock item, so the run's booking of the R1 is refused and it stays unbooked.
     */
    public function test_the_automatic_escalation_keeps_the_level_one_total(): void
    {
        self::$fx->dunningConfig(self::FFDAGE1, self::FFDAGE2, self::FFDAGE3, 100.00);
        [$debtor, $r1] = $this->debtorWithAgedLevelOne();
        $fee2 = self::$fx->item(['salgspris' => 175.00, 'kostpris' => 0, 'beskrivelse' => 'chartest rykkergebyr 2']);
        self::rows("UPDATE formularer SET xb = $1 WHERE beskrivelse = 'GEBYR' AND formular = 7", [$fee2['id']]);

        $this->runDunning();

        $dunnings = $this->dunningsFor($debtor);
        $this->assertSame(['R1', 'R2'], array_keys($dunnings), 'the run raises the R2');
        $this->assertEqualsWithDelta(100.00, (float)$dunnings['R1']['sum'], 0.005, 'the R1 keeps its total');
        $this->assertEqualsWithDelta(175.00, (float)$dunnings['R2']['sum'], 0.005, 'the R2 total is the level-2 fee');
    }
}
