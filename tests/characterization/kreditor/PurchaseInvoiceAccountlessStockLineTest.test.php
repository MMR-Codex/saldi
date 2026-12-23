<?php
// 20261220 CL/MMR SST-1208 A supplier invoice whose posnr < 0 lines lack an account stops instead of deleting them unposted.
// 20261223 CL/MMR SST-1208 The stop is asserted to roll the transaction back itself, not leave it to the closing connection.

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../support/CharacterizationEnv.php';
require_once __DIR__ . '/../support/Fixtures.php';

/**
 * Posting a supplier invoice deletes every posnr < 0 line afterwards. A line without
 * bogf_konto is never posted, so a balanced pair of such lines used to vanish unposted
 * and without a message (the debit/credit check saw no difference).
 */
final class PurchaseInvoiceAccountlessStockLineTest extends TestCase
{
    private static $tenant;
    private static int $year;
    private static int $purchaseAccount;
    private static int $stockAccount;
    private static int $stockOffsetAccount;
    private static int $collectiveAccount;
    private static int $supplierNo = 91200;

    public static function setUpBeforeClass(): void
    {
        $reason = CharacterizationEnv::unavailableReason();
        if ($reason !== null) {
            self::markTestSkipped($reason);
        }
        CharacterizationEnv::bootstrapTenant(static::class);
        self::$tenant = CharacterizationEnv::connect(CharacterizationEnv::testDb());
        $year = CharacterizationEnv::one(self::$tenant, "SELECT max(kodenr) AS year FROM grupper WHERE art='RA'");
        self::$year = (int)$year['year'];
        $fixtures = new Fixtures(self::$tenant, self::$year);
        [self::$purchaseAccount] = $fixtures->vatPurchaseAccount();
        [self::$stockAccount, self::$stockOffsetAccount] = $fixtures->plainAccounts(2);
        $collective = CharacterizationEnv::one(self::$tenant, "SELECT box2 FROM grupper WHERE art='KG' AND fiscal_year=$1 ORDER BY kodenr LIMIT 1", [self::$year]);
        self::$collectiveAccount = (int)$collective['box2'];
        CharacterizationEnv::rows(self::$tenant, "INSERT INTO grupper (art,kodenr,fiscal_year,box1,box2) VALUES ('KG',9201,$1,'K1',$2)", [self::$year, self::$collectiveAccount]);
        CharacterizationEnv::rows(self::$tenant, "INSERT INTO ansatte (id,navn,afd) VALUES (9201,'SST1208 purchaser',0)");
    }

    public static function tearDownAfterClass(): void
    {
        if (isset(self::$tenant)) {
            pg_close(self::$tenant);
            CharacterizationEnv::teardownTenant();
        }
    }

    /**
     * A supplier invoice of 100 net + 25 VAT on one item line, plus the given posnr < 0 lines.
     *
     * @param array<int, array{0: ?int, 1: float}> $stockLines [bogf_konto, pris] per posnr = -1 line
     * @return int Order id
     */
    private function invoiceWithStockLines(array $stockLines): int
    {
        self::$supplierNo++;
        $supplier = CharacterizationEnv::one(self::$tenant, "INSERT INTO adresser (kontonr,firmanavn,art,gruppe) VALUES ($1,'SST1208 Supplier','K',9201) RETURNING id", [self::$supplierNo]);
        $order = CharacterizationEnv::one(
            self::$tenant,
            "INSERT INTO ordrer (art,konto_id,kontonr,firmanavn,ref,ordredate,levdate,fakturadate,fakturanr,modtagelse,sum,moms,momssats,valuta,valutakurs,status,projekt)
             VALUES ('KO',$1,$2,'SST1208 Supplier','SST1208 purchaser',CURRENT_DATE,CURRENT_DATE,CURRENT_DATE,'1208',18,100,25,25,'DKK',100,3,0) RETURNING id",
            [$supplier['id'], self::$supplierNo]
        );
        $orderId = (int)$order['id'];
        CharacterizationEnv::rows(
            self::$tenant,
            "INSERT INTO ordrelinjer (ordre_id,vare_id,antal,pris,rabat,bogf_konto,posnr,projekt) VALUES ($1,9201,1,100,0,$2,1,0)",
            [$orderId, self::$purchaseAccount]
        );
        foreach ($stockLines as [$account, $price]) {
            CharacterizationEnv::rows(
                self::$tenant,
                "INSERT INTO ordrelinjer (ordre_id,antal,pris,rabat,bogf_konto,posnr,projekt,saet) VALUES ($1,1,$2,0,$3,-1,0,0)",
                [$orderId, $price, $account]
            );
        }
        return $orderId;
    }

    /** @return array{exit:int, stdout:string, stderr:string} */
    private function post(int $orderId): array
    {
        return CharacterizationEnv::runChild(__DIR__ . '/support/run_purchase_posting.php', [$orderId, CharacterizationEnv::testDb(), self::$year]);
    }

    public function test_balanced_pair_without_account_stops_and_keeps_the_lines(): void
    {
        $orderId = $this->invoiceWithStockLines([[null, 25.0], [null, -25.0]]);
        $result = $this->post($orderId);
        self::assertSame(0, $result['exit'], $result['stdout'] . $result['stderr']);
        self::assertStringContainsString('alert(', $result['stdout'], 'the user gets a message');
        self::assertStringContainsString("ordre.php?id=$orderId", $result['stdout']);
        self::assertStringContainsString('CHARTEST_EARLY_EXIT transaction=' . PGSQL_TRANSACTION_IDLE, $result['stdout'], 'the stop rolls the transaction back before it exits');

        $header = CharacterizationEnv::one(self::$tenant, 'SELECT status FROM ordrer WHERE id=$1', [$orderId]);
        self::assertSame('3', $header['status'], 'the invoice is not marked as posted');
        $stock = CharacterizationEnv::one(self::$tenant, 'SELECT count(*) AS n FROM ordrelinjer WHERE ordre_id=$1 AND posnr<0', [$orderId]);
        self::assertSame('2', $stock['n'], 'the posnr < 0 lines are not deleted unposted');
        $tx = CharacterizationEnv::one(self::$tenant, 'SELECT count(*) AS n FROM transaktioner WHERE ordre_id=$1', [$orderId]);
        self::assertSame('0', $tx['n'], 'nothing reaches the ledger');
        $open = CharacterizationEnv::one(self::$tenant, 'SELECT count(*) AS n FROM openpost WHERE refnr=$1', [$orderId]);
        self::assertSame('0', $open['n'], 'no open item is left behind');
    }

    public function test_pair_with_accounts_is_posted_and_deleted(): void
    {
        $orderId = $this->invoiceWithStockLines([[self::$stockAccount, 25.0], [self::$stockOffsetAccount, -25.0]]);
        $result = $this->post($orderId);
        self::assertSame(0, $result['exit'], $result['stdout'] . $result['stderr']);
        $out = json_decode(trim($result['stdout']), true);
        self::assertIsArray($out, $result['stdout'] . $result['stderr']);

        $header = CharacterizationEnv::one(self::$tenant, 'SELECT status FROM ordrer WHERE id=$1', [$orderId]);
        self::assertSame('4', $header['status']);
        $stock = CharacterizationEnv::one(self::$tenant, 'SELECT count(*) AS n FROM ordrelinjer WHERE ordre_id=$1 AND posnr<0', [$orderId]);
        self::assertSame('0', $stock['n']);
        $rows = CharacterizationEnv::rows(
            self::$tenant,
            'SELECT kontonr,debet,kredit FROM transaktioner WHERE ordre_id=$1 AND kontonr IN ($2,$3) ORDER BY kontonr',
            [$orderId, self::$stockAccount, self::$stockOffsetAccount]
        );
        $actual = [];
        foreach ($rows as $row) {
            $actual[(int)$row['kontonr']] = [(float)$row['debet'], (float)$row['kredit']];
        }
        self::assertEquals([self::$stockAccount => [25.0, 0.0], self::$stockOffsetAccount => [0.0, 25.0]], $actual);
    }

    public function test_zero_amount_line_without_account_does_not_block_posting(): void
    {
        $orderId = $this->invoiceWithStockLines([[null, 0.0]]);
        $result = $this->post($orderId);
        self::assertSame(0, $result['exit'], $result['stdout'] . $result['stderr']);
        $out = json_decode(trim($result['stdout']), true);
        self::assertIsArray($out, $result['stdout'] . $result['stderr']);

        $header = CharacterizationEnv::one(self::$tenant, 'SELECT status FROM ordrer WHERE id=$1', [$orderId]);
        self::assertSame('4', $header['status']);
        $stock = CharacterizationEnv::one(self::$tenant, 'SELECT count(*) AS n FROM ordrelinjer WHERE ordre_id=$1 AND posnr<0', [$orderId]);
        self::assertSame('0', $stock['n']);
    }
}
