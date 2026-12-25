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
// 20261225 CL/MMR SST-1295 Created.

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

    /** An employee of the own company (ansatte), as Indstillinger » Stamkort lists them. */
    private static function employee(string $name, string $initials): int
    {
        $own = self::one("SELECT id FROM adresser WHERE art = 'S' ORDER BY id LIMIT 1");
        $row = self::one(
            'INSERT INTO ansatte (konto_id, navn, initialer) VALUES ($1, $2, $3) RETURNING id',
            [$own ? (int)$own['id'] : 0, $name, $initials]
        );
        return (int)$row['id'];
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
}
