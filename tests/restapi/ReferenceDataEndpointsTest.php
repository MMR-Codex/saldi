<?php
// tests/restapi/ReferenceDataEndpointsTest.php
//
// Integration tests for the read-mostly reference endpoints under
// /restapi/endpoints/v1/ (currencies, vat, vat-codes, accountingYear,
// debitor/groups, products/groups, inventory/warehouses, dashboard/stats.php)
// against the local docker stack's self-provisioned tenant: every one of them
// demands a bearer token, answers with the JSON envelope and the documented
// shape, and the read-only ones refuse writes with 405.
//
// History:
// 20260904 CL/NTR created.
// 20261008 CL/LH products/groups list for the current fiscal year, codeNo lookup, non-group ids are 404.
// 20261008 CL/LH inventory/warehouses lists the real warehouses with their names, numbers and stock.
// 20261023 CL/LH warehouses: follow SST-829 (#769) - no fiscal_year filter, one row per warehouse number.
// 20261105 CL/LH products/groups stores the five boolean options as 'on' or '' on POST and PUT, and reads them back.
// 20261105 CL/LH products/groups reads buyOutsideEuAccount from box13, not box2 (Lagertræk), and a PUT keeps it.
// 20261105 CL/LH vat-codes lists the current fiscal year's SM/KM/EM/YM rows with the rate from box2, not an empty list.
// 20261111 CDX/NTR Use a fresh database and cover year-independent and other-year warehouses.
// 20261125 CL/ASR Today is compared in php.ini's zone, which the API runs in; an earlier test in the process could have set Europe/Copenhagen.
// 20261224 CL/MMR SST-1229 products/groups: a PUT keeps an account slot it did not send, also one whose account is not in the chart of accounts.
//                 A sent account outside the group's fiscal year is refused with 400 on PUT and POST, and nothing is written.
//                 A PUT leaves SQL NULL and another connection's change in columns it did not send; descriptions with an apostrophe are saved.
//                 A fiscalYear that is not a whole number within the integer column is refused with 400.
// 20261224 CL/MMR SST-1229 products/groups: GET shows the accounts of the group's own fiscal year, and a stored number that year lacks.
//                 A save checks sent accounts in the fiscal year of the row as it is when locked, also while another transaction holds it.
//                 POST and PUT answer with the stored row, as a fresh GET does, also when a delete is queued behind the PUT.

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/RestApiEnv.php';

final class ReferenceDataEndpointsTest extends TestCase
{
    private const V1 = '/restapi/endpoints/v1/';

    public static function setUpBeforeClass(): void
    {
        $reason = RestApiEnv::unavailableReason();
        if ($reason !== null) {
            self::markTestSkipped($reason);
        }
        RestApiEnv::bootstrapTenant(static::class);
    }

    public static function tearDownAfterClass(): void
    {
        RestApiEnv::teardownTenant();
    }

    private function get(string $path): array
    {
        return RestApiEnv::http('GET', self::V1 . $path, null, RestApiEnv::authHeaders());
    }

    /** @return array<string, array{string}> */
    public static function protectedPaths(): array
    {
        return [
            'currencies' => ['currencies/'],
            'vat' => ['vat/'],
            'vat-codes' => ['vat-codes/'],
            'accountingYear' => ['accountingYear/'],
            'debitor/groups' => ['debitor/groups/'],
            'products/groups' => ['products/groups/'],
            'dashboard/stats' => ['dashboard/stats.php'],
        ];
    }

    #[DataProvider('protectedPaths')]
    public function test_reference_endpoints_require_a_bearer_token(string $path): void
    {
        $res = RestApiEnv::http('GET', self::V1 . $path);

        $this->assertSame(401, $res['status'], $res['body']);
        $this->assertIsArray($res['json'], 'refusal is a JSON envelope');
        $this->assertFalse($res['json']['success']);
    }

    /** @return array<string, array{string}> */
    public static function readOnlyPaths(): array
    {
        return [
            'currencies' => ['currencies/'],
            'vat' => ['vat/'],
            'vat-codes' => ['vat-codes/'],
            'accountingYear' => ['accountingYear/'],
            'debitor/groups' => ['debitor/groups/'],
            'dashboard/stats' => ['dashboard/stats.php'],
        ];
    }

    #[DataProvider('readOnlyPaths')]
    public function test_read_only_endpoints_refuse_post_405(string $path): void
    {
        $res = RestApiEnv::http('POST', self::V1 . $path, ['anything' => 1], RestApiEnv::authHeaders());

        $this->assertSame(405, $res['status'], $res['body']);
        $this->assertFalse($res['json']['success']);
    }

    public function test_currency_list_is_an_array_and_unknown_code_is_404(): void
    {
        $list = $this->get('currencies/');
        $this->assertSame(200, $list['status'], $list['body']);
        $this->assertTrue($list['json']['success']);
        $this->assertIsArray($list['json']['data']);
        foreach ($list['json']['data'] as $currency) {
            $this->assertArrayHasKey('currencyCode', $currency);
            $this->assertArrayHasKey('exchangeRate', $currency);
        }

        $missing = $this->get('currencies/?currencyCode=ZZZ');
        $this->assertSame(404, $missing['status'], $missing['body']);
        $this->assertFalse($missing['json']['success']);
    }

    public function test_vat_list_exposes_english_keys_and_single_item_lookup(): void
    {
        $list = $this->get('vat/');
        $this->assertSame(200, $list['status'], $list['body']);
        $this->assertNotEmpty($list['json']['data'], 'template tenant has VAT codes for the current fiscal year');
        $first = $list['json']['data'][0];
        foreach (['id', 'description', 'vatCode', 'number', 'fiscalYear', 'account', 'rate'] as $key) {
            $this->assertArrayHasKey($key, $first);
        }

        $single = $this->get('vat/?id=' . (int)$first['id']);
        $this->assertSame(200, $single['status'], $single['body']);
        $this->assertSame($first['vatCode'], $single['json']['data']['vatCode']);
        $this->assertSame($first['description'], $single['json']['data']['description']);

        $byCode = $this->get('vat/?field=vatCode&value=' . urlencode($first['vatCode']));
        $this->assertSame(200, $byCode['status'], $byCode['body']);
        $this->assertNotEmpty($byCode['json']['data']);
        foreach ($byCode['json']['data'] as $vat) {
            $this->assertSame($first['vatCode'], $vat['vatCode']);
        }

        $missing = $this->get('vat/?id=99999999');
        $this->assertSame(404, $missing['status'], $missing['body']);
    }

    public function test_vat_codes_lists_the_current_fiscal_years_vat_codes(): void
    {
        $tenant = RestApiEnv::connect(RestApiEnv::testDb());
        $year = $this->currentFiscalYear($tenant);
        // A VAT code of another fiscal year must not be listed.
        $otherYear = (int)RestApiEnv::rows($tenant, "INSERT INTO grupper (art, kode, kodenr, beskrivelse, box1, box2, fiscal_year) VALUES ('SM', 'S', 97, 'REST vat-codes other year', '66100', '12.5', $1) RETURNING id", [$year + 100])[0]['id'];
        try {
            $expected = array_map(
                fn($r) => ['code' => (int)$r['kodenr'], 'rate' => (float)$r['box2'], 'description' => $r['beskrivelse']],
                RestApiEnv::rows($tenant, "SELECT kodenr, box2, beskrivelse FROM grupper WHERE art IN ('SM', 'KM', 'EM', 'YM') AND fiscal_year = $1 ORDER BY kode, kodenr", [$year])
            );
            $this->assertNotEmpty($expected, 'template tenant has VAT codes in the current fiscal year');

            $res = $this->get('vat-codes/');

            $this->assertSame(200, $res['status'], $res['body']);
            $this->assertIsArray($res['json'], 'response is JSON, not a PHP error page');
            $this->assertTrue($res['json']['success']);
            foreach ($res['json']['data'] as $code) {
                $this->assertIsInt($code['code']);
                // JSON drops a whole rate's fraction (25.0 is sent as 25).
                $this->assertIsNumeric($code['rate']);
            }
            $actual = array_map(fn($c) => ['code' => $c['code'], 'rate' => (float)$c['rate'], 'description' => $c['description']], $res['json']['data']);
            $this->assertSame($expected, $actual, 'the SM/KM/EM/YM rows of the current fiscal year, rate from box2 and description from beskrivelse');
        } finally {
            RestApiEnv::rows($tenant, 'DELETE FROM grupper WHERE id = $1', [$otherYear]);
            pg_close($tenant);
        }
    }

    public function test_accounting_year_reports_the_fiscal_year_covering_today(): void
    {
        $res = $this->get('accountingYear/');

        $this->assertSame(200, $res['status'], $res['body']);
        $this->assertTrue($res['json']['success']);
        $data = $res['json']['data'];
        // The API dates in php.ini's zone; an earlier test in this process may have set another (includes/settings.php)
        $today = new DateTimeImmutable('now', new DateTimeZone(ini_get('date.timezone') ?: 'UTC'));
        $this->assertSame($today->format('Y-m-d'), $data['current_date']);
        $this->assertSame($today->format('m'), $data['current_month']);
        $this->assertSame($today->format('Y'), $data['current_year']);
        $this->assertMatchesRegularExpression('/^\d{4}$/', (string)$data['fiscal_year']);
        $this->assertMatchesRegularExpression('/^\d{1,2}$/', (string)$data['fiscal_year_start']);
        $this->assertMatchesRegularExpression('/^\d{1,2}$/', (string)$data['fiscal_year_end']);

        $tenant = RestApiEnv::connect(RestApiEnv::testDb());
        $rows = RestApiEnv::rows(
            $tenant,
            "SELECT box2 FROM grupper WHERE art = 'RA' AND box1 = $1 AND box2 = $2 AND box3 = $3",
            [$data['fiscal_year_start'], $data['fiscal_year'], $data['fiscal_year_end']]
        );
        pg_close($tenant);
        $this->assertCount(1, $rows, 'reported fiscal year matches a grupper RA row');
    }

    public function test_debtor_groups_list_current_year_groups(): void
    {
        $res = $this->get('debitor/groups/');

        $this->assertSame(200, $res['status'], $res['body']);
        $this->assertTrue($res['json']['success']);
        $this->assertIsArray($res['json']['data']);
        foreach ($res['json']['data'] as $group) {
            $this->assertIsInt($group['number']);
            $this->assertArrayHasKey('description', $group);
            $this->assertIsBool($group['b2b']);
            $this->assertIsInt($group['fiscalYear']);
        }
    }

    public function test_product_group_single_lookup_matches_the_database_row(): void
    {
        $tenant = RestApiEnv::connect(RestApiEnv::testDb());
        $rows = RestApiEnv::rows($tenant, "SELECT id, kodenr, beskrivelse FROM grupper WHERE art = 'VG' ORDER BY id LIMIT 1");
        pg_close($tenant);
        $this->assertNotEmpty($rows, 'template tenant has at least one product group');

        $res = $this->get('products/groups/?id=' . (int)$rows[0]['id']);

        $this->assertSame(200, $res['status'], $res['body']);
        $group = $res['json']['data'];
        $this->assertSame((int)$rows[0]['id'], (int)$group['id']);
        $this->assertSame((int)$rows[0]['kodenr'], (int)$group['codeNo']);
        $this->assertSame($rows[0]['beskrivelse'], $group['description']);
        $this->assertArrayHasKey('accounts', $group);

        $missing = $this->get('products/groups/?id=99999999');
        $this->assertSame(404, $missing['status'], $missing['body']);

        $del = RestApiEnv::http('DELETE', self::V1 . 'products/groups/?id=' . (int)$rows[0]['id'], null, RestApiEnv::authHeaders());
        $this->assertSame(405, $del['status'], $del['body']);
    }

    /** kodenr of the tenant's fiscal year (grupper art RA) covering today. */
    private function currentFiscalYear($tenant): int
    {
        $year = null;
        $now = (int)date('Y') * 12 + (int)date('n');
        foreach (RestApiEnv::rows($tenant, "SELECT kodenr, box1, box2, box3, box4 FROM grupper WHERE art = 'RA' AND (box10 IS NULL OR box10 <> 'on')") as $ra) {
            if ((int)$ra['box2'] * 12 + (int)$ra['box1'] <= $now && $now <= (int)$ra['box4'] * 12 + (int)$ra['box3']) {
                $year = (int)$ra['kodenr'];
            }
        }
        $this->assertNotNull($year, 'template tenant has a fiscal year covering today');
        return $year;
    }

    public function test_product_group_list_holds_the_current_fiscal_years_groups(): void
    {
        $tenant = RestApiEnv::connect(RestApiEnv::testDb());
        $year = $this->currentFiscalYear($tenant);
        $expected = array_map('intval', array_column(RestApiEnv::rows($tenant, "SELECT id FROM grupper WHERE art = 'VG' AND fiscal_year = $1 ORDER BY id", [$year]), 'id'));
        $other = RestApiEnv::rows($tenant, "SELECT id FROM grupper WHERE art <> 'VG' ORDER BY id LIMIT 1");
        pg_close($tenant);
        $this->assertNotEmpty($expected, 'template tenant has product groups in the current fiscal year');

        $res = $this->get('products/groups/');

        $this->assertSame(200, $res['status'], $res['body']);
        $ids = array_map(fn($g) => (int)$g['id'], $res['json']['data']);
        sort($ids);
        $this->assertSame($expected, $ids);
        foreach ($res['json']['data'] as $group) {
            $this->assertSame($year, (int)$group['fiscalYear']);
        }

        $first = $res['json']['data'][0];
        foreach (['codeNo', 'kodenr'] as $field) {
            $byCode = $this->get("products/groups/?field=$field&value=" . (int)$first['codeNo']);
            $this->assertSame(200, $byCode['status'], $byCode['body']);
            $this->assertSame([(int)$first['id']], array_map(fn($g) => (int)$g['id'], $byCode['json']['data']), "field=$field");
        }

        $this->assertNotEmpty($other);
        $notAGroup = $this->get('products/groups/?id=' . (int)$other[0]['id']);
        $this->assertSame(404, $notAGroup['status'], 'a grupper row that is not a product group is not served as one');
    }

    /** box6..box10 of a product group as SALDI's own settings page stores them, ticked = 'on'. */
    private function groupOptionBoxes($tenant, int $id): array
    {
        return RestApiEnv::rows($tenant, 'SELECT box6, box7, box8, box9, box10 FROM grupper WHERE id = $1', [$id])[0];
    }

    public function test_product_group_options_are_stored_as_on_and_read_back(): void
    {
        $options = ['reversePayment' => true, 'taxFree' => false, 'inventory' => true, 'batch' => true, 'operation' => false];
        $post = RestApiEnv::http('POST', self::V1 . 'products/groups/', ['codeNo' => 9701, 'description' => 'REST options test'] + $options, RestApiEnv::authHeaders());
        $this->assertSame(201, $post['status'], $post['body']);
        $id = (int)$post['json']['data']['id'];

        $tenant = RestApiEnv::connect(RestApiEnv::testDb());
        try {
            $this->assertSame(['box6' => 'on', 'box7' => '', 'box8' => 'on', 'box9' => 'on', 'box10' => ''], $this->groupOptionBoxes($tenant, $id), 'inventory true is Lager ført (box8 = on), not 1');
            $get = $this->get("products/groups/?id=$id");
            $this->assertSame(200, $get['status'], $get['body']);
            $this->assertSame($options, array_intersect_key($get['json']['data'], $options));

            $options = ['reversePayment' => false, 'taxFree' => true, 'inventory' => false, 'batch' => false, 'operation' => true];
            $put = RestApiEnv::http('PUT', self::V1 . "products/groups/?id=$id", $options, RestApiEnv::authHeaders());
            $this->assertSame(200, $put['status'], $put['body']);
            $this->assertSame(['box6' => '', 'box7' => 'on', 'box8' => '', 'box9' => '', 'box10' => 'on'], $this->groupOptionBoxes($tenant, $id));
            $get = $this->get("products/groups/?id=$id");
            $this->assertSame($options, array_intersect_key($get['json']['data'], $options));
        } finally {
            RestApiEnv::rows($tenant, 'DELETE FROM grupper WHERE id = $1', [$id]);
            pg_close($tenant);
        }
    }

    /** The six account slots of a product group, as GET answers them: kontonr or null. */
    private function groupAccountNumbers(array $group): array
    {
        return array_map(fn($account) => is_array($account) ? (int)$account['kontonr'] : null, $group['accounts']);
    }

    public function test_product_group_buy_outside_eu_account_is_box13_and_survives_a_put(): void
    {
        $tenant = RestApiEnv::connect(RestApiEnv::testDb());
        $year = $this->currentFiscalYear($tenant);
        $numbers = array_map('intval', array_column(RestApiEnv::rows($tenant, "SELECT DISTINCT kontonr FROM kontoplan WHERE regnskabsaar = $1 AND kontotype IN ('D', 'S') ORDER BY kontonr LIMIT 7", [$year]), 'kontonr'));
        $this->assertCount(7, $numbers, 'template tenant has seven accounts in the current fiscal year');
        $stockOut = array_pop($numbers);
        $accounts = array_combine(['buyAccount', 'sellAccount', 'buyEuAccount', 'sellEuAccount', 'buyOutsideEuAccount', 'sellOutsideEuAccount'], $numbers);

        $post = RestApiEnv::http('POST', self::V1 . 'products/groups/', ['codeNo' => 9702, 'description' => 'REST accounts test'] + $accounts, RestApiEnv::authHeaders());
        $this->assertSame(201, $post['status'], $post['body']);
        $id = (int)$post['json']['data']['id'];
        $boxes = fn() => RestApiEnv::rows($tenant, 'SELECT box2, box3, box4, box11, box12, box13, box14 FROM grupper WHERE id = $1', [$id])[0];
        try {
            $stored = array_map('strval', array_combine(['box3', 'box4', 'box11', 'box12', 'box13', 'box14'], $numbers));
            $this->assertSame(['box2' => null] + $stored, $boxes(), 'buyOutsideEuAccount is stored in box13');

            // Lagertræk, as SALDI's settings page stores it, must not show up as the outside-EU purchase account.
            RestApiEnv::rows($tenant, 'UPDATE grupper SET box2 = $1 WHERE id = $2', [(string)$stockOut, $id]);
            $get = $this->get("products/groups/?id=$id");
            $this->assertSame(200, $get['status'], $get['body']);
            $this->assertSame($accounts, $this->groupAccountNumbers($get['json']['data']), 'GET reads buyOutsideEuAccount from box13, not box2');

            $put = RestApiEnv::http('PUT', self::V1 . "products/groups/?id=$id", ['description' => 'REST accounts test renamed'], RestApiEnv::authHeaders());
            $this->assertSame(200, $put['status'], $put['body']);
            $this->assertSame(['box2' => (string)$stockOut] + $stored, $boxes(), 'a PUT without the accounts keeps every slot');
            $this->assertSame($accounts, $this->groupAccountNumbers($this->get("products/groups/?id=$id")['json']['data']));
        } finally {
            RestApiEnv::rows($tenant, 'DELETE FROM grupper WHERE id = $1', [$id]);
            pg_close($tenant);
        }
    }

    /** Account numbers no chart of accounts in the tenant holds, lowest first. */
    private function unknownAccountNumbers($tenant, int $count): array
    {
        $max = (int)RestApiEnv::rows($tenant, 'SELECT COALESCE(max(kontonr), 0) AS n FROM kontoplan')[0]['n'];
        return range($max + 101, $max + 100 + $count);
    }

    public function test_product_group_put_keeps_an_unknown_account_it_was_not_sent(): void
    {
        $tenant = RestApiEnv::connect(RestApiEnv::testDb());
        $year = $this->currentFiscalYear($tenant);
        $known = array_map('intval', array_column(RestApiEnv::rows($tenant, "SELECT DISTINCT kontonr FROM kontoplan WHERE regnskabsaar = $1 AND kontotype IN ('D', 'S') ORDER BY kontonr LIMIT 2", [$year]), 'kontonr'));
        $this->assertCount(2, $known, 'template tenant has two accounts in the current fiscal year');
        [$unknown] = $this->unknownAccountNumbers($tenant, 1);

        $post = RestApiEnv::http('POST', self::V1 . 'products/groups/', ['codeNo' => 9703, 'description' => 'REST unknown account test', 'sellAccount' => $known[0]], RestApiEnv::authHeaders());
        $this->assertSame(201, $post['status'], $post['body']);
        $id = (int)$post['json']['data']['id'];
        $row = fn() => RestApiEnv::rows($tenant, 'SELECT beskrivelse, box3, box4, box11, box12, box13, box14 FROM grupper WHERE id = $1', [$id])[0];
        try {
            // An account the chart of accounts no longer holds, as an older setup or a deleted account leaves it, and a slot never filled (NULL).
            RestApiEnv::rows($tenant, 'UPDATE grupper SET box14 = $1, box11 = NULL WHERE id = $2', [(string)$unknown, $id]);
            $before = $row();
            $this->assertNull($before['box11']);

            $put = RestApiEnv::http('PUT', self::V1 . "products/groups/?id=$id", ['description' => 'REST unknown account renamed'], RestApiEnv::authHeaders());
            $this->assertSame(200, $put['status'], $put['body']);
            $this->assertSame(['beskrivelse' => 'REST unknown account renamed'] + $before, $row(), 'a PUT with only description keeps box14 and every other account slot');

            $put = RestApiEnv::http('PUT', self::V1 . "products/groups/?id=$id", ['buyAccount' => $known[1]], RestApiEnv::authHeaders());
            $this->assertSame(200, $put['status'], $put['body']);
            $after = $row();
            $this->assertSame((string)$known[1], $after['box3'], 'the sent account is stored');
            $this->assertSame((string)$unknown, $after['box14'], 'a PUT of another account keeps box14');
            $this->assertSame((string)$known[0], $after['box4']);

            $put = RestApiEnv::http('PUT', self::V1 . "products/groups/?id=$id", ['sellOutsideEuAccount' => ''], RestApiEnv::authHeaders());
            $this->assertSame(200, $put['status'], $put['body']);
            $this->assertSame('', $row()['box14'], 'an empty account empties the slot');
            $this->assertSame((string)$known[1], $row()['box3']);
        } finally {
            RestApiEnv::rows($tenant, 'DELETE FROM grupper WHERE id = $1', [$id]);
            pg_close($tenant);
        }
    }

    public function test_product_group_refuses_a_sent_account_outside_the_chart_of_accounts(): void
    {
        $tenant = RestApiEnv::connect(RestApiEnv::testDb());
        $year = $this->currentFiscalYear($tenant);
        [$known] = array_map('intval', array_column(RestApiEnv::rows($tenant, "SELECT DISTINCT kontonr FROM kontoplan WHERE regnskabsaar = $1 AND kontotype IN ('D', 'S') ORDER BY kontonr LIMIT 1", [$year]), 'kontonr'));
        [$stored, $sent] = $this->unknownAccountNumbers($tenant, 2);

        $post = RestApiEnv::http('POST', self::V1 . 'products/groups/', ['codeNo' => 9704, 'description' => 'REST refused account test', 'sellAccount' => $known], RestApiEnv::authHeaders());
        $this->assertSame(201, $post['status'], $post['body']);
        $id = (int)$post['json']['data']['id'];
        $row = fn() => RestApiEnv::rows($tenant, 'SELECT beskrivelse, box3, box4, box11, box12, box13, box14 FROM grupper WHERE id = $1', [$id])[0];
        try {
            RestApiEnv::rows($tenant, 'UPDATE grupper SET box14 = $1 WHERE id = $2', [(string)$stored, $id]);
            $before = $row();
            foreach ([$sent, (string)$sent, "$known\n", 'abc', true] as $value) {
                $put = RestApiEnv::http('PUT', self::V1 . "products/groups/?id=$id", ['description' => 'not saved', 'sellOutsideEuAccount' => $value], RestApiEnv::authHeaders());
                $this->assertSame(400, $put['status'], json_encode($value) . ': ' . $put['body']);
                $this->assertStringContainsString('sellOutsideEuAccount', (string)$put['json']['message']);
                $this->assertSame($before, $row(), json_encode($value) . ' is refused and nothing is written');
            }

            $groups = fn() => (int)RestApiEnv::rows($tenant, "SELECT count(*) AS n FROM grupper WHERE art = 'VG'")[0]['n'];
            $count = $groups();
            foreach ([$sent, "$known\n"] as $value) {
                $refused = RestApiEnv::http('POST', self::V1 . 'products/groups/', ['codeNo' => 9705, 'description' => 'REST refused create', 'sellAccount' => $value], RestApiEnv::authHeaders());
                $this->assertSame(400, $refused['status'], json_encode($value) . ': ' . $refused['body']);
                $this->assertStringContainsString('sellAccount', (string)$refused['json']['message']);
                $this->assertSame($count, $groups(), json_encode($value) . ': a refused POST creates no group');
            }

            $yearOf = fn() => RestApiEnv::rows($tenant, 'SELECT fiscal_year FROM grupper WHERE id = $1', [$id])[0]['fiscal_year'];
            $storedYear = $yearOf();
            // fiscal_year is a 32-bit integer column: larger numbers are refused before they reach SQL.
            foreach (['abc', 2147483648, '2147483648', '9999999999999999999999'] as $value) {
                $put = RestApiEnv::http('PUT', self::V1 . "products/groups/?id=$id", ['description' => 'not saved', 'fiscalYear' => $value], RestApiEnv::authHeaders());
                $this->assertSame(400, $put['status'], json_encode($value) . ': ' . $put['body']);
                $this->assertStringContainsString('fiscalYear', (string)$put['json']['message']);
                $this->assertSame($before, $row(), json_encode($value) . ': a refused fiscalYear writes nothing');
                $this->assertSame($storedYear, $yearOf());
            }
            $put = RestApiEnv::http('PUT', self::V1 . "products/groups/?id=$id", ['fiscalYear' => 2147483647], RestApiEnv::authHeaders());
            $this->assertSame(200, $put['status'], $put['body']);
            $this->assertSame('2147483647', $yearOf(), 'the largest fiscal_year the column holds is stored');
        } finally {
            RestApiEnv::rows($tenant, 'DELETE FROM grupper WHERE id = $1', [$id]);
            pg_close($tenant);
        }
    }

    public function test_product_group_description_with_an_apostrophe_is_saved_on_post_and_put(): void
    {
        $post = RestApiEnv::http('POST', self::V1 . 'products/groups/', ['codeNo' => 9707, 'description' => "Winter's group"], RestApiEnv::authHeaders());
        $this->assertSame(201, $post['status'], $post['body']);
        $id = (int)$post['json']['data']['id'];
        $tenant = RestApiEnv::connect(RestApiEnv::testDb());
        try {
            $this->assertSame("Winter's group", RestApiEnv::rows($tenant, 'SELECT beskrivelse FROM grupper WHERE id = $1', [$id])[0]['beskrivelse']);

            $put = RestApiEnv::http('PUT', self::V1 . "products/groups/?id=$id", ['description' => "O'Brien's 'tools'"], RestApiEnv::authHeaders());
            $this->assertSame(200, $put['status'], $put['body']);
            $this->assertSame("O'Brien's 'tools'", RestApiEnv::rows($tenant, 'SELECT beskrivelse FROM grupper WHERE id = $1', [$id])[0]['beskrivelse']);
            $this->assertSame("O'Brien's 'tools'", $this->get("products/groups/?id=$id")['json']['data']['description']);
        } finally {
            RestApiEnv::rows($tenant, 'DELETE FROM grupper WHERE id = $1', [$id]);
            pg_close($tenant);
        }
    }

    /**
     * Run support/run_product_group_save.php: load the group, let another connection commit $columns, then call the
     * setters of $setters and save.
     *
     * @return array{saved: bool|string, group: array|null}
     */
    private function saveAfterAnotherConnectionsWrite(int $id, array $columns, array $setters): array
    {
        $runner = __DIR__ . '/support/run_product_group_save.php';
        // PHP errors are displayed on stdout, so a warning or notice fails the comparison below. Deprecations are the
        // legacy floor (AccountModel's parameter order) and stay out; stderr (error_log lines) is only shown on failure.
        $process = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stdout', '-d', 'log_errors=0', '-d', 'error_reporting=' . (E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED),
                $runner, RestApiEnv::testDb(), (string)$id, json_encode((object)$columns), json_encode((object)$setters)],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        $this->assertIsResource($process);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);
        $this->assertSame(0, $exit, $stdout . $stderr);
        $result = json_decode(trim($stdout), true);
        $this->assertIsArray($result, 'the runner prints only its JSON line, no PHP warning: ' . $stdout . '; stderr: ' . $stderr);
        return $result;
    }

    public function test_product_group_save_keeps_an_account_another_connection_changed_after_the_load(): void
    {
        $tenant = RestApiEnv::connect(RestApiEnv::testDb());
        $year = $this->currentFiscalYear($tenant);
        $known = array_map('intval', array_column(RestApiEnv::rows($tenant, "SELECT DISTINCT kontonr FROM kontoplan WHERE regnskabsaar = $1 AND kontotype IN ('D', 'S') ORDER BY kontonr LIMIT 2", [$year]), 'kontonr'));
        $this->assertCount(2, $known, 'template tenant has two accounts in the current fiscal year');
        $id = (int)RestApiEnv::rows($tenant, "INSERT INTO grupper (art, kodenr, beskrivelse, fiscal_year, box14) VALUES ('VG', '9708', 'Interleaved save', $1, $2) RETURNING id", [$year, (string)$known[0]])[0]['id'];
        try {
            $result = $this->saveAfterAnotherConnectionsWrite($id, ['box14' => (string)$known[1]], ['description' => 'Interleaved save renamed']);
            $this->assertTrue($result['saved']);

            $row = RestApiEnv::rows($tenant, 'SELECT beskrivelse, box14 FROM grupper WHERE id = $1', [$id])[0];
            $this->assertSame('Interleaved save renamed', $row['beskrivelse']);
            $this->assertSame((string)$known[1], $row['box14'], 'the save writes only the description, not the box14 it loaded');

            $this->assertSame($known[1], $result['group']['accounts']['sellOutsideEuAccount']['kontonr'], 'the saved model shows the stored box14, not the one it loaded');
            $get = $this->get("products/groups/?id=$id");
            $this->assertSame(200, $get['status'], $get['body']);
            $this->assertSame($get['json']['data'], $result['group'], 'the saved model answers as a fresh GET');
        } finally {
            RestApiEnv::rows($tenant, 'DELETE FROM grupper WHERE id = $1', [$id]);
            pg_close($tenant);
        }
    }

    public function test_product_group_save_checks_accounts_in_a_fiscal_year_another_connection_changed_after_the_load(): void
    {
        $tenant = RestApiEnv::connect(RestApiEnv::testDb());
        $year = $this->currentFiscalYear($tenant);
        $otherYear = $year + 100;
        $known = array_map('intval', array_column(RestApiEnv::rows($tenant, "SELECT DISTINCT kontonr FROM kontoplan WHERE regnskabsaar = $1 AND kontotype IN ('D', 'S') ORDER BY kontonr LIMIT 2", [$year]), 'kontonr'));
        $this->assertCount(2, $known, 'template tenant has two accounts in the current fiscal year');
        $this->assertSame([], RestApiEnv::rows($tenant, 'SELECT id FROM kontoplan WHERE regnskabsaar = $1', [$otherYear]), 'the other fiscal year has no chart of accounts');
        $id = (int)RestApiEnv::rows($tenant, "INSERT INTO grupper (art, kodenr, beskrivelse, fiscal_year, box14) VALUES ('VG', '9709', 'Year moved', $1, $2) RETURNING id", [$year, (string)$known[0]])[0]['id'];
        $row = fn() => RestApiEnv::rows($tenant, 'SELECT beskrivelse, fiscal_year, box14 FROM grupper WHERE id = $1', [$id])[0];
        try {
            // Through the model: the other connection has committed the new year before the save.
            $result = $this->saveAfterAnotherConnectionsWrite($id, ['fiscal_year' => (string)$otherYear], ['description' => 'not saved', 'sellOutsideEuAccount' => $known[1]]);
            $this->assertIsString($result['saved'], 'an account the stored fiscal year does not hold is refused');
            $this->assertStringContainsString('sellOutsideEuAccount', $result['saved']);
            $this->assertSame(['beskrivelse' => 'Year moved', 'fiscal_year' => (string)$otherYear, 'box14' => (string)$known[0]], $row(), 'nothing is written');

            // Through HTTP: the other connection holds the row while the PUT runs and commits the new year after it waits.
            RestApiEnv::rows($tenant, 'UPDATE grupper SET fiscal_year = $1 WHERE id = $2', [$year, $id]);
            $put = $this->putWhileAnotherTransactionHoldsTheGroup($tenant, $id, ['description' => 'not saved', 'sellOutsideEuAccount' => $known[1]], 'UPDATE grupper SET fiscal_year = $1 WHERE id = $2', [$otherYear, $id]);
            $this->assertSame(400, $put['status'], $put['body']);
            $this->assertStringContainsString('sellOutsideEuAccount', (string)$put['json']['message']);
            $this->assertSame(['beskrivelse' => 'Year moved', 'fiscal_year' => (string)$otherYear, 'box14' => (string)$known[0]], $row(), 'nothing is written');

            // The same wait with another account change: the PUT response is the stored row.
            $put = $this->putWhileAnotherTransactionHoldsTheGroup($tenant, $id, ['description' => 'Waited rename'], 'UPDATE grupper SET fiscal_year = $1, box14 = $2 WHERE id = $3', [$year, (string)$known[1], $id]);
            $this->assertSame(200, $put['status'], $put['body']);
            $this->assertSame(['beskrivelse' => 'Waited rename', 'fiscal_year' => (string)$year, 'box14' => (string)$known[1]], $row());
            $this->assertSame($year, $put['json']['data']['fiscalYear']);
            $this->assertSame($known[1], $put['json']['data']['accounts']['sellOutsideEuAccount']['kontonr'], 'the PUT response shows the box14 the other transaction committed');
            $this->assertSame($this->get("products/groups/?id=$id")['json']['data'], $put['json']['data'], 'the PUT response matches a fresh GET');
        } finally {
            RestApiEnv::rows($tenant, 'DELETE FROM grupper WHERE id = $1', [$id]);
            pg_close($tenant);
        }
    }

    public function test_product_group_put_answers_with_the_version_it_saved_when_a_delete_follows(): void
    {
        $tenant = RestApiEnv::connect(RestApiEnv::testDb());
        $year = $this->currentFiscalYear($tenant);
        $known = array_map('intval', array_column(RestApiEnv::rows($tenant, "SELECT DISTINCT kontonr FROM kontoplan WHERE regnskabsaar = $1 AND kontotype IN ('D', 'S') ORDER BY kontonr LIMIT 2", [$year]), 'kontonr'));
        $this->assertCount(2, $known, 'template tenant has two accounts in the current fiscal year');
        $id = (int)RestApiEnv::rows($tenant, "INSERT INTO grupper (art, kodenr, beskrivelse, fiscal_year, box14) VALUES ('VG', '9710', 'Queued delete', $1, $2) RETURNING id", [$year, (string)$known[0]])[0]['id'];
        $deleter = RestApiEnv::connect(RestApiEnv::testDb());
        // The delete is visible as soon as it commits (no wait for the WAL flush), so it lands right after the PUT's commit.
        pg_query($deleter, 'SET synchronous_commit TO off');
        try {
            // A third connection queues a delete behind the held row while the PUT waits; what it deletes is the version
            // that was committed last. When the PUT got the row first, its response must be that version.
            $put = $this->putWhileAnotherTransactionHoldsTheGroup($tenant, $id, ['description' => 'Changed'], 'UPDATE grupper SET box14 = $1 WHERE id = $2', [(string)$known[1], $id],
                function (int $blockerPid) use ($tenant, $deleter, $id) {
                    $this->assertTrue(pg_send_query_params($deleter, 'DELETE FROM grupper WHERE id = $1 RETURNING beskrivelse, box14', [$id]));
                    $deadline = microtime(true) + 10;
                    do {
                        usleep(20000);
                        $queued = (int)RestApiEnv::rows($tenant, "SELECT count(*) AS n FROM pg_stat_activity WHERE datname = current_database() AND wait_event_type = 'Lock' AND query LIKE 'DELETE FROM grupper%'")[0]['n'];
                    } while ($queued === 0 && microtime(true) < $deadline);
                    $this->assertSame(1, $queued, 'the delete is queued behind the held row');
                });
            $deleted = pg_fetch_all(pg_get_result($deleter)) ?: [];
            $this->assertCount(1, $deleted, 'the queued delete removed the group');
            if ($put['status'] === 200) {
                $this->assertSame('Changed', $deleted[0]['beskrivelse'], 'the PUT saved before the delete');
                $this->assertSame('Changed', $put['json']['data']['description']);
                $this->assertSame((int)$deleted[0]['box14'], $put['json']['data']['accounts']['sellOutsideEuAccount']['kontonr'], 'the PUT response is the version it saved');
                $this->assertSame($known[1], $put['json']['data']['accounts']['sellOutsideEuAccount']['kontonr']);
            } else {
                $this->assertSame(400, $put['status'], $put['body']);
                $this->assertSame('Queued delete', $deleted[0]['beskrivelse'], 'a PUT that found the row gone wrote nothing');
            }
            $this->assertSame(404, $this->get("products/groups/?id=$id")['status']);
        } finally {
            pg_close($deleter);
            RestApiEnv::rows($tenant, 'DELETE FROM grupper WHERE id = $1', [$id]);
            pg_close($tenant);
        }
    }

    /**
     * PUT a product group while another transaction has updated its row: the PUT is started, the test waits until the
     * API's statement waits for the row lock, runs $whileWaiting (given the other transaction's backend pid), then the
     * other transaction commits and the PUT finishes.
     *
     * @return array{status: int, json: array|null, body: string}
     */
    private function putWhileAnotherTransactionHoldsTheGroup($tenant, int $id, array $body, string $sql, array $params, ?callable $whileWaiting = null): array
    {
        $blocker = RestApiEnv::connect(RestApiEnv::testDb());
        pg_query($blocker, 'BEGIN');
        pg_query_params($blocker, $sql, $params);
        $blockerPid = (int)pg_fetch_result(pg_query($blocker, 'SELECT pg_backend_pid()'), 0, 0);

        $ch = curl_init(RestApiEnv::baseUrl() . self::V1 . "products/groups/?id=$id");
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => 'PUT',
            CURLOPT_TIMEOUT => 30,
            CURLOPT_POSTFIELDS => json_encode($body),
            CURLOPT_HTTPHEADER => array_merge(['Accept: application/json', 'Content-Type: application/json'], RestApiEnv::authHeaders()),
        ]);
        $multi = curl_multi_init();
        curl_multi_add_handle($multi, $ch);
        $waited = false;
        $deadline = microtime(true) + 15;
        do {
            curl_multi_exec($multi, $running);
            $waiting = RestApiEnv::rows($tenant, "SELECT count(*) AS n FROM pg_stat_activity WHERE datname = current_database() AND wait_event_type = 'Lock' AND $1 = ANY(pg_blocking_pids(pid))", [$blockerPid]);
            if ((int)$waiting[0]['n'] > 0) {
                $waited = true;
                break;
            }
            curl_multi_select($multi, 0.05);
        } while ($running && microtime(true) < $deadline);
        if ($waited && $whileWaiting !== null) {
            $whileWaiting($blockerPid);
        }
        pg_query($blocker, 'COMMIT');
        pg_close($blocker);
        do {
            curl_multi_exec($multi, $running);
            if ($running) {
                curl_multi_select($multi, 0.1);
            }
        } while ($running);
        $raw = (string)curl_multi_getcontent($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_multi_remove_handle($multi, $ch);
        curl_multi_close($multi);
        $this->assertTrue($waited, 'the PUT waited for the other transaction: ' . $raw);
        $json = json_decode($raw, true);
        return ['status' => $status, 'json' => is_array($json) ? $json : null, 'body' => $raw];
    }

    public function test_product_group_accounts_are_checked_in_the_groups_own_fiscal_year(): void
    {
        $tenant = RestApiEnv::connect(RestApiEnv::testDb());
        $year = $this->currentFiscalYear($tenant);
        $otherYear = $year + 100;
        [$currentOnly] = array_map('intval', array_column(RestApiEnv::rows($tenant, "SELECT DISTINCT kontonr FROM kontoplan WHERE regnskabsaar = $1 AND kontotype IN ('D', 'S') ORDER BY kontonr LIMIT 1", [$year]), 'kontonr'));
        [$otherOnly] = $this->unknownAccountNumbers($tenant, 1);
        $accountId = (int)RestApiEnv::rows($tenant, "INSERT INTO kontoplan (kontonr, beskrivelse, kontotype, regnskabsaar) VALUES ($1, 'Other year account', 'D', $2) RETURNING id", [$otherOnly, $otherYear])[0]['id'];
        $id = (int)RestApiEnv::rows($tenant, "INSERT INTO grupper (art, kodenr, beskrivelse, fiscal_year, box3, box4) VALUES ('VG', '9706', 'Other year group', $1, '', '') RETURNING id", [$otherYear])[0]['id'];
        try {
            $put = RestApiEnv::http('PUT', self::V1 . "products/groups/?id=$id", ['sellAccount' => $otherOnly], RestApiEnv::authHeaders());
            $this->assertSame(200, $put['status'], $put['body']);
            $this->assertSame((string)$otherOnly, RestApiEnv::rows($tenant, 'SELECT box4 FROM grupper WHERE id = $1', [$id])[0]['box4'], "an account of the group's own fiscal year is accepted");

            $put = RestApiEnv::http('PUT', self::V1 . "products/groups/?id=$id", ['buyAccount' => $currentOnly], RestApiEnv::authHeaders());
            $this->assertSame(400, $put['status'], $put['body']);
            $this->assertSame('', RestApiEnv::rows($tenant, 'SELECT box3 FROM grupper WHERE id = $1', [$id])[0]['box3'], "an account only another fiscal year has is refused");
        } finally {
            RestApiEnv::rows($tenant, 'DELETE FROM grupper WHERE id = $1', [$id]);
            RestApiEnv::rows($tenant, 'DELETE FROM kontoplan WHERE id = $1', [$accountId]);
            pg_close($tenant);
        }
    }

    /** An account slot as GET answers it for a stored number the group's fiscal year does not hold: kontonr set, every other key null. */
    private function assertUnknownAccount(array $known, $account, int $number, string $message): void
    {
        $this->assertIsArray($account, $message);
        $this->assertSame(array_keys($known), array_keys($account), "$message: same keys as an account");
        $this->assertSame($number, $account['kontonr'], "$message: the stored number is shown");
        unset($account['kontonr']);
        $this->assertSame(array_fill_keys(array_keys($account), null), $account, "$message: nothing else is shown");
    }

    public function test_product_group_get_shows_a_stored_account_outside_the_chart_of_accounts(): void
    {
        $tenant = RestApiEnv::connect(RestApiEnv::testDb());
        $year = $this->currentFiscalYear($tenant);
        [$known] = array_map('intval', array_column(RestApiEnv::rows($tenant, "SELECT DISTINCT kontonr FROM kontoplan WHERE regnskabsaar = $1 AND kontotype IN ('D', 'S') ORDER BY kontonr LIMIT 1", [$year]), 'kontonr'));
        [$unknown] = $this->unknownAccountNumbers($tenant, 1);

        // A POST stores the current fiscal year whatever fiscalYear says, and answers with what it stored.
        $post = RestApiEnv::http('POST', self::V1 . 'products/groups/', ['codeNo' => 9707, 'description' => 'REST unknown account GET test', 'fiscalYear' => $year + 100, 'sellAccount' => $known], RestApiEnv::authHeaders());
        $this->assertSame(201, $post['status'], $post['body']);
        $id = (int)$post['json']['data']['id'];
        try {
            $this->assertSame((string)$year, RestApiEnv::rows($tenant, 'SELECT fiscal_year FROM grupper WHERE id = $1', [$id])[0]['fiscal_year']);
            $this->assertSame($year, $post['json']['data']['fiscalYear'], 'the POST response shows the stored fiscal year');
            $this->assertSame($this->get("products/groups/?id=$id")['json']['data'], $post['json']['data'], 'the POST response matches a fresh GET');
            RestApiEnv::rows($tenant, 'UPDATE grupper SET box14 = $1 WHERE id = $2', [(string)$unknown, $id]);

            $get = $this->get("products/groups/?id=$id");
            $this->assertSame(200, $get['status'], $get['body']);
            $accounts = $get['json']['data']['accounts'];
            $this->assertSame($known, $accounts['sellAccount']['kontonr']);
            $this->assertNotNull($accounts['sellAccount']['id'], 'a known account is shown in full');
            $this->assertUnknownAccount($accounts['sellAccount'], $accounts['sellOutsideEuAccount'], $unknown, 'GET by id');
            $this->assertNull($accounts['buyAccount'], 'an empty slot is null');

            $list = $this->get('products/groups/?field=codeNo&value=9707');
            $this->assertSame(200, $list['status'], $list['body']);
            $this->assertCount(1, $list['json']['data']);
            $this->assertUnknownAccount($accounts['sellAccount'], $list['json']['data'][0]['accounts']['sellOutsideEuAccount'], $unknown, 'GET list');

            $put = RestApiEnv::http('PUT', self::V1 . "products/groups/?id=$id", ['description' => 'REST unknown account GET renamed'], RestApiEnv::authHeaders());
            $this->assertSame(200, $put['status'], $put['body']);
            $this->assertUnknownAccount($accounts['sellAccount'], $put['json']['data']['accounts']['sellOutsideEuAccount'], $unknown, 'PUT response');
            $this->assertSame($known, $put['json']['data']['accounts']['sellAccount']['kontonr']);
        } finally {
            RestApiEnv::rows($tenant, 'DELETE FROM grupper WHERE id = $1', [$id]);
            pg_close($tenant);
        }
    }

    public function test_product_group_get_shows_the_accounts_of_the_groups_own_fiscal_year(): void
    {
        $tenant = RestApiEnv::connect(RestApiEnv::testDb());
        $year = $this->currentFiscalYear($tenant);
        $otherYear = $year + 100;
        [$currentOnly] = array_map('intval', array_column(RestApiEnv::rows($tenant, "SELECT DISTINCT kontonr FROM kontoplan WHERE regnskabsaar = $1 AND kontotype IN ('D', 'S') ORDER BY kontonr LIMIT 1", [$year]), 'kontonr'));
        [$otherOnly, $both] = $this->unknownAccountNumbers($tenant, 2);
        $accountIds = [];
        foreach ([[$otherOnly, 'Other year only account', $otherYear], [$both, 'Both years, other year', $otherYear], [$both, 'Both years, current year', $year]] as [$number, $name, $accountYear]) {
            $accountIds[] = (int)RestApiEnv::rows($tenant, "INSERT INTO kontoplan (kontonr, beskrivelse, kontotype, regnskabsaar) VALUES ($1, $2, 'D', $3) RETURNING id", [$number, $name, $accountYear])[0]['id'];
        }
        $id = (int)RestApiEnv::rows($tenant, "INSERT INTO grupper (art, kodenr, beskrivelse, fiscal_year, box3, box4, box11) VALUES ('VG', '9708', 'Other year GET group', $1, $2, $3, $4) RETURNING id", [$otherYear, (string)$currentOnly, (string)$otherOnly, (string)$both])[0]['id'];
        try {
            $get = $this->get("products/groups/?id=$id");
            $this->assertSame(200, $get['status'], $get['body']);
            $accounts = $get['json']['data']['accounts'];
            $this->assertSame($accountIds[0], (int)$accounts['sellAccount']['id'], "an account only the group's fiscal year has is shown");
            $this->assertSame('Other year only account', $accounts['sellAccount']['beskrivelse']);
            $this->assertSame($accountIds[1], (int)$accounts['buyEuAccount']['id'], "the group's own year's account, not the current year's");
            $this->assertSame('Both years, other year', $accounts['buyEuAccount']['beskrivelse']);
            $this->assertUnknownAccount($accounts['sellAccount'], $accounts['buyAccount'], $currentOnly, "an account only the current year has is not in the group's year");

            $put = RestApiEnv::http('PUT', self::V1 . "products/groups/?id=$id", ['sellEuAccount' => $both], RestApiEnv::authHeaders());
            $this->assertSame(200, $put['status'], $put['body']);
            $this->assertSame($accountIds[1], (int)$put['json']['data']['accounts']['sellEuAccount']['id'], "the PUT response shows the sent account of the group's year");
            $this->assertSame($accountIds[0], (int)$put['json']['data']['accounts']['sellAccount']['id']);
        } finally {
            RestApiEnv::rows($tenant, 'DELETE FROM grupper WHERE id = $1', [$id]);
            foreach ($accountIds as $accountId) {
                RestApiEnv::rows($tenant, 'DELETE FROM kontoplan WHERE id = $1', [$accountId]);
            }
            pg_close($tenant);
        }
    }

    public function test_warehouse_list_holds_each_warehouse_once_preferring_the_current_year(): void
    {
        $tenant = RestApiEnv::connect(RestApiEnv::testDb());
        $year = $this->currentFiscalYear($tenant);
        $before = $this->get('inventory/warehouses/');
        $this->assertSame(200, $before['status'], $before['body']);
        $seeded = [];
        foreach ([91 => ['Holbæk test', 3, $year], 92 => ['Hillerød test', 7, $year],
            93 => ['Year independent', 2, 0], 94 => ['Other year only', 5, $year + 100]] as $kodenr => [$name, $qty, $fixtureYear]) {
            $id = (int)RestApiEnv::rows($tenant, "INSERT INTO grupper (art, kodenr, beskrivelse, fiscal_year) VALUES ('LG', $1, $2, $3) RETURNING id", [$kodenr, $name, $fixtureYear])[0]['id'];
            $seeded[$id] = ['number' => $kodenr, 'description' => $name, 'qty' => $qty, 'year' => $fixtureYear];
        }
        // SST-829 (#769): the list has no fiscal_year filter, but a warehouse that still has a copy
        // per accounting year is listed once, by its current-year row.
        RestApiEnv::rows($tenant, "INSERT INTO grupper (art, kodenr, beskrivelse, fiscal_year) VALUES ('LG', 91, 'Holbæk other year', $1)", [$year + 100]);
        $product = (int)RestApiEnv::rows($tenant, 'SELECT id FROM varer ORDER BY id LIMIT 1')[0]['id'];
        foreach ($seeded as $w) {
            RestApiEnv::rows($tenant, 'INSERT INTO lagerstatus (lager, vare_id, variant_id, beholdning) VALUES ($1, $2, 0, $3)', [$w['number'], $product, $w['qty']]);
        }
        $existingIds = array_filter(array_map('intval', array_column($before['json']['data'], 'id')), static fn($id) => $id > 0);
        $expected = array_merge($existingIds, array_keys($seeded));
        sort($expected);
        pg_close($tenant);

        $res = $this->get('inventory/warehouses/');
        $this->assertSame(200, $res['status'], $res['body']);
        $ids = array_map(fn($w) => (int)$w['id'], $res['json']['data']);
        sort($ids);
        $this->assertSame($expected, $ids, 'each warehouse once, including year-independent and other-year-only rows');

        $withStock = $this->get("inventory/warehouses/?productId=$product");
        $this->assertSame(200, $withStock['status'], $withStock['body']);
        $byId = array_column($withStock['json']['data'], null, 'id');
        foreach ($seeded as $id => $w) {
            $this->assertSame($w['description'], $byId[$id]['description']);
            $this->assertSame($w['number'], (int)$byId[$id]['number']);
            $this->assertSame($w['year'], (int)$byId[$id]['fiscal_year']);
            $this->assertSame($w['number'], (int)$byId[$id]['inventory']['inventory'], 'stock of this warehouse, not of warehouse 1');
            $this->assertEquals($w['qty'], $byId[$id]['inventory']['quantity']);
        }

        $one = $this->get('inventory/warehouses/?id=' . array_key_first($seeded));
        $this->assertSame(200, $one['status'], $one['body']);
        $this->assertSame('Holbæk test', $one['json']['data']['description']);
    }

    public function test_dashboard_stats_answers_with_numeric_totals(): void
    {
        $res = $this->get('dashboard/stats.php');

        $this->assertSame(200, $res['status'], $res['body']);
        $this->assertIsArray($res['json'], 'response is JSON, not a PHP error page');
        $this->assertTrue($res['json']['success']);
        $stats = $res['json']['data'];
        $this->assertIsNumeric($stats['revenue_ytd']);
        $this->assertIsInt($stats['overdue_count']);
        $this->assertIsNumeric($stats['overdue_amount']);
        $this->assertGreaterThanOrEqual(0, $stats['overdue_count']);
    }
}
