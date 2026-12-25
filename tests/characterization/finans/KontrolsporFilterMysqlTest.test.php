<?php
// tests/characterization/finans/KontrolsporFilterMysqlTest.test.php
//
// Finans > Kontrolspor's filters on a MySQL/MariaDB installation. udvaelg() (includes/udvaelg.php) built a text search
// («Søgetekst», «Fakturanr.») with ilike and a single number, date or time («Bilag» 5, «Dato», «Tid») with ::text, which
// are PostgreSQL only, so on MySQL/MariaDB the search stopped with a database error.
//
// Pins: for db_type mysqli the filters use neither ilike nor ::; on PostgreSQL each filter keeps the same entries as
// before; on a MySQL/MariaDB server each filter keeps the same entries as on PostgreSQL. The filters are built by the
// real udvaelg() with the field and type kontrolspor.php passes (support/run_kontrolspor_filters.php).
// The MySQL/MariaDB run needs a server: CI has none, so that test is on the skip allowlist in tools/ci/check-skips.php
// and runs where SALDI_TEST_MYSQL_SOCKET points at one.
//
// History:
// 20261225 CL/MMR SST-1320 Created.

declare(strict_types=1);

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

final class KontrolsporFilterMysqlTest extends CharacterizationTestCase
{
    /** The entries each filter keeps, by the label of the case in the runner. */
    private const EXPECTED = [
        'Søgetekst husleje' => [1],
        'Søgetekst HUS*' => [1],
        "Søgetekst o'brien" => [3],
        'Søgetekst varekøb' => [2],
        'Fakturanr. 1001' => [1],
        'Fakturanr. f-7*' => [3],
        'Bilag 5' => [1, 3],
        'Bilag 5:6' => [1, 2],
        'Konto 1000' => [1, 3],
        'Dato 01-12-2026' => [1],
        'Tid 10.15' => [1],
    ];

    /** @return array<string, array{filter: string, kept?: list<int>|string}> */
    private function filters(string ...$args): array
    {
        $child = self::runChild('run_kontrolspor_filters.php', $args);
        preg_match_all('/^(?:PHP )?(?:Warning|Notice|Deprecated|Fatal error|Parse error):.*$/m', $child['stderr'], $diagnostics);
        $this->assertSame([], $diagnostics[0], 'no PHP diagnostics while the filters are built and run');
        return $this->runChildJson('run_kontrolspor_filters.php', $args);
    }

    /** @param array<string, array{filter: string, kept?: list<int>|string}> $got */
    private static function kept(array $got): array
    {
        return array_map(static fn(array $case) => $case['kept'] ?? null, $got);
    }

    public function test_the_filters_for_mysql_use_no_postgresql_only_syntax(): void
    {
        $got = $this->filters('sql', 'mysqli');
        $this->assertSame(array_keys(self::EXPECTED), array_keys($got));
        $postgresqlOnly = array_filter(array_map(static fn(array $case) => $case['filter'], $got), static fn(string $filter) => preg_match('/\bilike\b|::/i', $filter) === 1);
        $this->assertSame([], $postgresqlOnly, 'no filter for MySQL/MariaDB uses ilike or ::');
    }

    public function test_on_postgresql_each_filter_keeps_its_entries(): void
    {
        $this->assertSame(self::EXPECTED, self::kept($this->filters('pgsql', CharacterizationEnv::testDb())));
    }

    public function test_on_mysql_each_filter_keeps_the_same_entries(): void
    {
        $socket = getenv('SALDI_TEST_MYSQL_SOCKET');
        if (!extension_loaded('mysqli') || $socket === false || $socket === '') {
            self::markTestSkipped('needs the mysqli extension and SALDI_TEST_MYSQL_SOCKET (a MySQL/MariaDB test server)');
        }
        $this->assertSame(self::EXPECTED, self::kept($this->filters('mysql', $socket)), 'each filter runs on MySQL/MariaDB and keeps the same entries');
    }
}
