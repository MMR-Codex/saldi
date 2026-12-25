<?php
// tests/characterization/debitor/DunningOurRefTest.test.php
//
// A new dunning (debitor/ny_rykker.php) takes «Vor ref.» (ordrer.ref) from the customer's account manager
// (adresser.kontoansvarlig, an id in ansatte), as an order does: the employee's name. The page looked the employee
// up but read the name from the customer row, which has no such column, so every new dunning had an empty «Vor ref.»
// and the next levels copied it.
//
// Requires the docker-compose stack - skips cleanly otherwise.
//
// History:
// 20261225 CL/MMR SST-1295 Created; the dunning is booked with the account manager's department, also with an apostrophe (Codex round 1).

require_once __DIR__ . '/../support/CharacterizationTestCase.php';
require_once __DIR__ . '/../support/AppTimezone.php';

final class DunningOurRefTest extends CharacterizationTestCase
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
        self::$fx->dunningConfig(self::FFDAGE1, self::FFDAGE2, self::FFDAGE3);
    }

    /** An employee of the own company (ansatte), as Indstillinger » Stamkort lists them, in department $afd. */
    private static function employee(string $name, string $initials, int $afd = 0): int
    {
        $own = self::one("SELECT id FROM adresser WHERE art = 'S' ORDER BY id LIMIT 1");
        $row = self::one(
            'INSERT INTO ansatte (konto_id, navn, initialer, afd) VALUES ($1, $2, $3, $4) RETURNING id',
            [$own ? (int)$own['id'] : 0, $name, $initials, $afd]
        );
        return (int)$row['id'];
    }

    /** Book a reminder the way Debitor » Rapporter » Åbne poster » «Bogfør» does (includes/rapportfunc.php). */
    private function book(int $reminderId): void
    {
        self::runChild('run_openpost_report.php', [CharacterizationEnv::sessionId(), json_encode(['get' => [], 'post' => [
            'submit' => 'Bogfør', 'rapportart' => 'openpost', 'dato_fra' => '', 'dato_til' => '',
            'rykkerantal' => '1', 'rykker_id' => ['1' => (string)$reminderId], 'rykkerbox' => ['1' => 'on'],
        ]])]);
    }

    /** A fee item that is not a stock item, so «Bogfør» books the reminder. */
    private static function nonStockFee(): void
    {
        $fee = self::$fx->item(['salgspris' => 100.00, 'kostpris' => 0, 'stocked' => false, 'beskrivelse' => 'chartest rykkergebyr']);
        self::rows("UPDATE formularer SET xb = $1 WHERE beskrivelse = 'GEBYR' AND formular = 6", [$fee['id']]);
    }

    /** @return array{status:int, rows:int, debet:float, kredit:float, afd:list<int>} the reminder and its ledger rows */
    private static function booked(int $reminderId): array
    {
        $order = self::one('SELECT status FROM ordrer WHERE id = $1', [$reminderId]);
        $rows = self::rows('SELECT coalesce(debet, 0) AS debet, coalesce(kredit, 0) AS kredit, afd FROM transaktioner WHERE ordre_id = $1', [$reminderId]);
        return [
            'status' => (int)$order['status'],
            'rows' => count($rows),
            'debet' => array_sum(array_map(static fn(array $r): float => (float)$r['debet'], $rows)),
            'kredit' => array_sum(array_map(static fn(array $r): float => (float)$r['kredit'], $rows)),
            'afd' => array_values(array_unique(array_map(static fn(array $r): int => (int)$r['afd'], $rows))),
        ];
    }

    /** A customer with this account manager and one invoice overdue past the first grace period. */
    private function customerWithOverdueInvoice(?int $accountManager): array
    {
        $debtor = self::$fx->debtor();
        self::rows('UPDATE adresser SET kontoansvarlig = $1 WHERE id = $2', [$accountManager ?? 0, $debtor['id']]);
        self::$fx->openPost($debtor, 640.00, self::FFDAGE1 + 5, (string)(++self::$faktnrSeq));
        return $debtor;
    }

    private function runDunning(): string
    {
        return self::runChild('run_ny_rykker.php', [CharacterizationEnv::sessionId()])['stdout'];
    }

    /** @return list<array<string,string>> */
    private function dunningsFor(array $debtor): array
    {
        return self::rows("SELECT id, art, ref FROM ordrer WHERE konto_id = $1 AND art LIKE 'R%' ORDER BY id", [$debtor['id']]);
    }

    public function test_a_new_dunning_has_the_account_managers_name_as_our_ref(): void
    {
        $debtor = $this->customerWithOverdueInvoice(self::employee('Rykker Testansat', 'RTA'));

        $this->runDunning();

        $dunnings = $this->dunningsFor($debtor);
        $this->assertCount(1, $dunnings);
        $this->assertSame('Rykker Testansat', $dunnings[0]['ref']);
    }

    public function test_the_next_level_keeps_our_ref(): void
    {
        $debtor = $this->customerWithOverdueInvoice(self::employee('Niveau Testansat', 'NTA'));
        $this->runDunning();
        $r1 = $this->dunningsFor($debtor)[0];
        self::rows('UPDATE ordrer SET ordredate = $1 WHERE id = $2', [date('Y-m-d', strtotime('-' . (self::FFDAGE2 + 1) . ' days')), $r1['id']]);

        self::runChild('run_ny_rykker.php', [CharacterizationEnv::sessionId(), (string)$r1['id']]);

        $dunnings = $this->dunningsFor($debtor);
        $this->assertSame(['R1', 'R2'], array_map(static fn(array $d): string => trim($d['art']), $dunnings));
        $this->assertSame('Niveau Testansat', $dunnings[1]['ref']);
    }

    public function test_a_name_with_an_apostrophe_is_kept(): void
    {
        $debtor = $this->customerWithOverdueInvoice(self::employee("Ann O'Rykker", 'AOR'));

        $this->runDunning();

        $dunnings = $this->dunningsFor($debtor);
        $this->assertCount(1, $dunnings, 'the dunning is made');
        $this->assertSame("Ann O'Rykker", $dunnings[0]['ref']);
    }

    public function test_a_customer_without_an_account_manager_gets_an_empty_ref(): void
    {
        $debtor = $this->customerWithOverdueInvoice(null);

        $this->runDunning();

        $dunnings = $this->dunningsFor($debtor);
        $this->assertCount(1, $dunnings);
        $this->assertSame('', (string)$dunnings[0]['ref']);
    }

    /** @return array<string, array{0:?string, 1:int}> the account manager's name (null: an employee that no longer exists) and the department expected on the ledger rows */
    public static function bookedManagers(): array
    {
        return [
            'a plain name' => ['Bogfør Testansat', 3],
            'a name with an apostrophe' => ["Ann O'Bogfør", 3],
            'an employee that no longer exists' => [null, 0],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('bookedManagers')]
    public function test_the_dunning_is_booked_in_the_account_managers_department(?string $name, int $afd): void
    {
        self::nonStockFee();
        $employee = self::employee($name ?? 'Fratrådt Testansat', 'BTA', 3);
        if ($name === null) {
            self::rows('DELETE FROM ansatte WHERE id = $1', [$employee]);
        }
        $debtor = $this->customerWithOverdueInvoice($employee);
        $this->runDunning();
        $r1 = $this->dunningsFor($debtor)[0];
        $this->assertSame((string)($name ?? ''), (string)$r1['ref'], 'precondition: Vor ref.');

        $this->book((int)$r1['id']);

        $booked = self::booked((int)$r1['id']);
        $this->assertGreaterThanOrEqual(3, $booked['status'], 'the dunning is booked');
        $this->assertSame(2, $booked['rows'], 'the fee is booked: one debit and one credit row');
        $this->assertEqualsWithDelta(100.00, $booked['debet'], 0.005);
        $this->assertEqualsWithDelta(100.00, $booked['kredit'], 0.005);
        $this->assertSame([$afd], $booked['afd'], "the account manager's department");
    }
}
