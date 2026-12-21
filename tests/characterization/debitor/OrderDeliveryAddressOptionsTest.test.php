<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// 20261221 CL/MMR SST-1220 Created. The delivery address dropdown on the editable order header (debitor/ordre.php).
//                 delivery_addresses.is_primary is a boolean: PostgreSQL returns 't'/'f', MySQL/MariaDB 1/0 (or '1'/'0').
//                 'f' is truthy in PHP, so the page took every saved address as primary: ★ on all of them, the first
//                 address autofilled even when none was primary, and every option selected, so the browser showed the last one.
//                 The helpers in debitor/orderIncludes/deliveryAddressOptions.php are pinned with the values both drivers return,
//                 and against a real PostgreSQL boolean when the test database is configured (SALDI_CHAR_PGPASS).
final class OrderDeliveryAddressOptionsTest extends TestCase
{
    private const HELPER = __DIR__ . '/../../../debitor/orderIncludes/deliveryAddressOptions.php';
    private const ORDER_PAGE = __DIR__ . '/../../../debitor/ordre.php';

    public static function setUpBeforeClass(): void
    {
        require_once self::HELPER;
    }

    /**
     * Two made-up addresses in the page's query order (is_primary DESC, sort_order, id).
     *
     * @param mixed $primary is_primary of «Butik Nord» as the driver returns it.
     * @param mixed $notPrimary is_primary of «Butik Syd» as the driver returns it.
     * @return list<array<string, mixed>>
     */
    private static function addresses($primary, $notPrimary): array
    {
        return [
            ['id' => '11', 'is_primary' => $primary, 'description' => 'Butik Nord', 'company_name' => 'Testfirma Nord', 'city' => 'Nordby'],
            ['id' => '12', 'is_primary' => $notPrimary, 'description' => 'Butik Syd', 'company_name' => 'Testfirma Syd', 'city' => 'Sydby'],
        ];
    }

    /**
     * @return array<string, array{0: mixed, 1: mixed}> true and false as each driver returns them.
     */
    public static function driverBooleans(): array
    {
        return [
            'PostgreSQL (pg_fetch_array)' => ['t', 'f'],
            'MySQL/MariaDB strings' => ['1', '0'],
            'MySQL/MariaDB native ints' => [1, 0],
            'PHP bools' => [true, false],
        ];
    }

    #[DataProvider('driverBooleans')]
    public function testOnlyThePrimaryAddressIsChosenForAutofill($true, $false): void
    {
        $primary = orderDeliveryAddressPrimary(self::addresses($true, $false));
        self::assertNotNull($primary);
        self::assertSame('11', $primary['id']);

        $rows = self::addresses($false, $true);
        $primary = orderDeliveryAddressPrimary([$rows[0], $rows[1]]);
        self::assertSame('12', $primary['id'] ?? null, 'a non-primary first row is skipped');
    }

    #[DataProvider('driverBooleans')]
    public function testNoAddressIsAutofilledWhenNoneIsPrimary($true, $false): void
    {
        self::assertNull(orderDeliveryAddressPrimary(self::addresses($false, $false)));
        self::assertNull(orderDeliveryAddressPrimary([]));
    }

    #[DataProvider('driverBooleans')]
    public function testOnlyThePrimaryAddressGetsTheStar($true, $false): void
    {
        $html = orderDeliveryAddressOptions(self::addresses($true, $false), null);
        self::assertStringContainsString("<option value='11'>Butik Nord ★</option>", $html);
        self::assertStringContainsString("<option value='12'>Butik Syd</option>", $html);
        self::assertSame(1, substr_count($html, '★'));
        self::assertStringNotContainsString('selected', $html, 'nothing is selected when the order was not autofilled');
    }

    #[DataProvider('driverBooleans')]
    public function testTheAutofilledAddressIsTheOnlySelectedOption($true, $false): void
    {
        $addresses = self::addresses($true, $false);
        $html = orderDeliveryAddressOptions($addresses, orderDeliveryAddressPrimary($addresses));
        self::assertStringContainsString("<option value='11' selected>Butik Nord ★</option>", $html);
        self::assertSame(1, substr_count($html, ' selected'));
    }

    public function testTheLabelFallsBackAndIsEscaped(): void
    {
        $html = orderDeliveryAddressOptions([
            ['id' => '21', 'is_primary' => 'f', 'description' => '', 'company_name' => 'A & B <ApS>', 'city' => 'X'],
            ['id' => '22', 'is_primary' => 'f', 'description' => '', 'company_name' => '', 'city' => 'Sydby'],
        ], null);
        self::assertStringContainsString("<option value='21'>A &amp; B &lt;ApS&gt;</option>", $html);
        self::assertStringContainsString("<option value='22'>Sydby</option>", $html);
    }

    /** The real column type: PostgreSQL hands 'f' to PHP, and it must not count as primary. */
    public function testPostgresqlBooleanColumn(): void
    {
        require_once __DIR__ . '/../support/database/TestDatabase.php';
        $reason = TestDatabase::unavailableReason();
        if ($reason !== null) {
            self::markTestSkipped($reason);
        }
        $pg = TestDatabase::connect(TestDatabase::sqlFixture(static::class)->name());
        try {
            TestDatabase::query($pg, 'CREATE TEMPORARY TABLE delivery_addresses (id serial PRIMARY KEY, is_primary boolean NOT NULL DEFAULT false, sort_order integer, description text, company_name text, city text)');
            TestDatabase::query($pg, "INSERT INTO delivery_addresses (is_primary, sort_order, description, company_name, city) VALUES (true, 0, 'Butik Nord', 'Testfirma Nord', 'Nordby'), (false, 1, 'Butik Syd', 'Testfirma Syd', 'Sydby')");
            $rows = [];
            $result = TestDatabase::query($pg, 'SELECT * FROM delivery_addresses ORDER BY is_primary DESC, sort_order ASC, id ASC');
            while ($row = pg_fetch_array($result)) {
                $rows[] = $row;
            }
            self::assertSame(['t', 'f'], array_column($rows, 'is_primary'), 'pgsql returns booleans as t/f');
            self::assertSame('Butik Nord', orderDeliveryAddressPrimary($rows)['description'] ?? null);
            self::assertSame(1, substr_count(orderDeliveryAddressOptions($rows, null), '★'));

            TestDatabase::query($pg, 'UPDATE delivery_addresses SET is_primary = false');
            $rows = [];
            $result = TestDatabase::query($pg, 'SELECT * FROM delivery_addresses ORDER BY is_primary DESC, sort_order ASC, id ASC');
            while ($row = pg_fetch_array($result)) {
                $rows[] = $row;
            }
            self::assertNull(orderDeliveryAddressPrimary($rows), 'no primary row: nothing is autofilled');
            self::assertStringNotContainsString('★', orderDeliveryAddressOptions($rows, null));
        } finally {
            pg_close($pg);
        }
    }

    /** The editable order header uses the helpers and no longer tests is_primary itself. */
    public function testTheEditableOrderHeaderUsesTheHelpers(): void
    {
        $src = file_get_contents(self::ORDER_PAGE);
        self::assertStringContainsString("include_once(__DIR__ . '/orderIncludes/deliveryAddressOptions.php');", $src);
        $start = strpos($src, '$da_primary = null;');
        self::assertNotFalse($start, 'start of the editable delivery address block not found');
        $end = strpos($src, 'function daFillDelivery(id)', $start);
        self::assertNotFalse($end, 'end of the editable delivery address block not found');
        $block = substr($src, $start, $end - $start);
        self::assertStringContainsString('$da_primary = orderDeliveryAddressPrimary($da_options);', $block);
        self::assertStringContainsString('print orderDeliveryAddressOptions($da_options, $need_autofill ? $da_primary : null);', $block);
        self::assertStringNotContainsString("['is_primary']", $block, 'is_primary is read only through db_bool() in the helper');
    }
}
