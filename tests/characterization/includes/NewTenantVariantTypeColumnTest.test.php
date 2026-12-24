<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

// 20261224 CL/MMR SST-1252 A new ledger created variant_varer.variant_type as integer, while the update chain (opdat_4.0.php, 4.1.0) makes it varchar(100). A variant with two or more variant types could not be saved in a new ledger.

require_once __DIR__ . '/../support/database/TestDatabase.php';

/**
 * variant_varer.variant_type holds the variant_typer ids of one variant item, joined by a tab when the item has more
 * than one variant type (size and colour). lager/varekort.php and systemdata/importer_variantvarer.php write it that
 * way, and the POS, purchase orders, labels and the variant export split it on the tab.
 *
 * Updated ledgers have the column as character varying(100) (includes/opdat_4.0.php, step 4.1.0). A ledger created by
 * create_regnskab() got integer from opret_build_tenant() (includes/opretfunc.php), so "1\t2" was refused: on the item
 * card Gem showed «Noget gik galt», the variant was not saved and the rest of the transaction was aborted.
 *
 * This class's own fresh tenant is built by opret_build_tenant() (TestDatabase, installTenant.php), the schema
 * create_regnskab() builds, and the test writes as lager/varekort.php does.
 */
final class NewTenantVariantTypeColumnTest extends TestCase
{
    private static ?TestDatabase $database = null;
    private static $connection = null;

    public static function setUpBeforeClass(): void
    {
        $reason = TestDatabase::unavailableReason();
        if ($reason !== null) {
            self::markTestSkipped($reason);
        }
        self::$database = TestDatabase::create(static::class);
        self::$connection = TestDatabase::connect(self::$database->name());
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$connection !== null) {
            pg_close(self::$connection);
            self::$connection = null;
        }
        if (self::$database !== null) {
            self::$database->release();
            self::$database = null;
        }
    }

    public function testANewLedgerHasTheColumnTypeOfAnUpdatedLedger(): void
    {
        $column = pg_fetch_assoc(TestDatabase::query(
            self::$connection,
            "SELECT data_type, character_maximum_length FROM information_schema.columns
            WHERE table_schema = current_schema() AND table_name = 'variant_varer' AND column_name = 'variant_type'"
        ));
        self::assertSame(
            array('data_type' => 'character varying', 'character_maximum_length' => '100'),
            $column,
            'includes/opdat_4.0.php (4.1.0) alters variant_type to VARCHAR(100)'
        );
    }

    public function testAVariantWithTwoVariantTypesIsSaved(): void
    {
        $item = (int) pg_fetch_result(TestDatabase::query(
            self::$connection,
            "INSERT INTO varer (varenr, beskrivelse, gruppe) VALUES ('VTYPE-1', 'Variant type test', 1) RETURNING id"
        ), 0, 0);
        $types = "1\t2";
        // lager/varekort.php: the duplicate check, then the insert, with the types joined by chr(9).
        $existing = TestDatabase::query(
            self::$connection,
            'SELECT id FROM variant_varer WHERE vare_id = $1 AND (variant_type = $2 OR variant_stregkode = $3)',
            array($item, $types, 'VTYPE-1-A')
        );
        self::assertSame(0, pg_num_rows($existing));
        TestDatabase::query(
            self::$connection,
            "INSERT INTO variant_varer (vare_id, variant_type, variant_stregkode, variant_beholdning) VALUES ($1, $2, $3, '0')",
            array($item, $types, 'VTYPE-1-A')
        );
        $stored = pg_fetch_result(TestDatabase::query(
            self::$connection,
            'SELECT variant_type FROM variant_varer WHERE vare_id = $1 AND variant_stregkode = $2',
            array($item, 'VTYPE-1-A')
        ), 0, 0);
        self::assertSame($types, $stored);
        self::assertSame(array('1', '2'), explode(chr(9), $stored), 'readers split the ids on the tab');
    }

    public function testAVariantWithOneVariantTypeStillMatchesItsId(): void
    {
        // api/varesync.php and the single-type item card compare variant_type with a quoted id.
        $item = (int) pg_fetch_result(TestDatabase::query(
            self::$connection,
            "INSERT INTO varer (varenr, beskrivelse, gruppe) VALUES ('VTYPE-2', 'Variant type test', 1) RETURNING id"
        ), 0, 0);
        TestDatabase::query(
            self::$connection,
            "INSERT INTO variant_varer (vare_id, variant_type, variant_stregkode, variant_beholdning) VALUES ($1, '7', 'VTYPE-2-A', '0')",
            array($item)
        );
        $found = TestDatabase::query(
            self::$connection,
            "SELECT id FROM variant_varer WHERE vare_id = '$item' AND variant_type = '7'"
        );
        self::assertSame(1, pg_num_rows($found));
    }
}
