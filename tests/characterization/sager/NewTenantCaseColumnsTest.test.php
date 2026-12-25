<?php
// tests/characterization/sager/NewTenantCaseColumnsTest.test.php
//
// A new account made by includes/opretfunc.php (admin/opret.php and the sign-up API) had a case table (sager)
// without the columns kontonr and kunde_ref_nr. sager/sager.php writes both: the customer number when a case is
// made for a customer (ret_sag(), vis_sag()) and when the case's customer is changed (ny_kunde(), vis_sag()), and the
// customer's reference number when the case is saved (ret_sag()). On a new account each of these stopped with a
// database error, so no case could be made.
//
// Pins: the test's own tenant, made by opret_build_tenant() (support/database/installTenant.php), has both columns
// as text, like the other text columns of sager, and takes the values the page writes. The page itself is not run
// here; sager/sager.php names the columns literally in those statements.
//
// Requires the docker-compose stack - skips cleanly otherwise.
//
// History:
// 20261225 CL/MMR SST-1327 Created.

declare(strict_types=1);

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

final class NewTenantCaseColumnsTest extends CharacterizationTestCase
{
    public function testANewTenantHasTheCaseColumnsTheCasePageWrites(): void
    {
        $rows = self::rows(
            "SELECT column_name, data_type FROM information_schema.columns
             WHERE table_schema = current_schema() AND table_name = 'sager' AND column_name IN ('kontonr', 'kunde_ref_nr')
             ORDER BY column_name"
        );
        $this->assertSame([
            ['column_name' => 'kontonr', 'data_type' => 'text'],
            ['column_name' => 'kunde_ref_nr', 'data_type' => 'text'],
        ], $rows, 'sager.kontonr and sager.kunde_ref_nr exist on a new tenant');
    }

    public function testACaseKeepsTheCustomerNumberAndReference(): void
    {
        if (count(self::rows("SELECT 1 FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = 'sager' AND column_name IN ('kontonr', 'kunde_ref_nr')")) !== 2) {
            $this->fail('the new tenant has no sager.kontonr or no sager.kunde_ref_nr, so the case page stops with a database error');
        }
        // the shapes sager/sager.php writes: a customer number with leading zeros, and a free-text reference
        $sag = self::one("INSERT INTO sager (kontonr, firmanavn, status, kunde_ref_nr) VALUES ('0038001', 'Kunde Test', '0', 'PO 38/12-A') RETURNING id");
        try {
            self::rows("UPDATE sager SET kontonr = '0038002', kunde_ref_nr = 'Kims ref' WHERE id = $1", [(int)$sag['id']]);
            $this->assertSame(['kontonr' => '0038002', 'kunde_ref_nr' => 'Kims ref'],
                self::one("SELECT kontonr, kunde_ref_nr FROM sager WHERE id = $1", [(int)$sag['id']]), 'the case keeps the customer number and reference as written');
        } finally {
            self::rows("DELETE FROM sager WHERE id = $1", [(int)$sag['id']]);
        }
    }
}
