<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

// 20261225 CL/MMR SST-1338 Created. «Kontokort med u-bogført» with an employee (Medarbejder) chosen stopped with a database error.
// 20261225 CL/MMR SST-1338 Codex round 1: a project name that looks like an employee filter is searched as written; department, employee and project together.

require_once __DIR__ . '/../support/database/TestDatabase.php';

/**
 * Regnskab » Rapporter » «Kontokort med u-bogført» (finans/rapport_includes/kontokort.php) adds the lines of open journals
 * through unpostedJournalEntries() (finans/bogfor_includes/postingRules.php), with the report's department, employee and
 * project filter (dimensionSqlFragment()). The journal keeps the employee as text (kassekladde.ansat), while the filter
 * compares it with a number («and ansat = 5»), as it does for the postings (transaktioner.ansat is a number), so
 * PostgreSQL refused the query (operator does not exist: text = integer) and the report stopped with the database error.
 *
 * Pins: with one employee or a range of employees chosen, the open journal lines of those employees are listed and the
 * others are not; without an employee filter all are listed as before; a project name that looks like an employee
 * filter is searched as written; department, employee and project together keep only the line that matches all three.
 * Runs against this class's own tenant.
 */
final class KontokortUnpostedEmployeeFilterTest extends TestCase
{
    private static ?TestDatabase $database = null;
    private static bool $connected = false;
    private static string $repoRoot;
    private static string $originalCwd;

    public static function setUpBeforeClass(): void
    {
        $reason = TestDatabase::unavailableReason();
        if ($reason !== null) {
            self::markTestSkipped($reason);
        }
        self::$database = TestDatabase::create(static::class);

        // Before the require below: connect.php's top-level assignments must land in the global scope db_connect() reads.
        global $sqhost, $squser, $sqpass, $sqdb, $db_type, $db_encode, $connection, $db, $regnaar, $sprog_id;

        self::$repoRoot = dirname(__DIR__, 3);
        self::$originalCwd = getcwd();
        $_SERVER['REQUEST_URI'] = '/saldi/finans/rapport.php';
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        chdir(self::$repoRoot . '/finans');
        ob_start();
        require_once self::$repoRoot . '/includes/connect.php';
        require_once self::$repoRoot . '/includes/std_func.php';
        require_once self::$repoRoot . '/includes/stdFunc/dimensionSqlFragment.php';
        require_once self::$repoRoot . '/finans/bogfor_includes/postingRules.php';
        ob_end_clean();

        $db = self::$database->name();
        $db_type = 'postgresql';
        $connection = TestDatabase::connect($db);
        self::$connected = true;
        $regnaar = 1;
        $sprog_id = 1;

        self::sql("insert into kontoplan (kontonr, beskrivelse, kontotype, regnskabsaar) values
            (91010, 'Kasse', 'D', 1), (91020, 'Salg', 'D', 1), (91030, 'Bank', 'D', 1)");
        self::sql("insert into kladdeliste (id, kladdenote, bogfort) values (9101, 'Åben kladde', '-')");
        // Three open journal lines in December 2026: by employee 5, by employee 6 and without an employee.
        self::sql("insert into kassekladde (bilag, transdate, beskrivelse, d_type, debet, k_type, kredit, amount, kladde_id, momsfri, ansat, afd, projekt, valuta) values
            (1, '2026-12-10', 'Linje medarbejder 5', 'F', 91010, 'F', 91020, 100, 9101, 'on', '5', 0, '', 0),
            (2, '2026-12-11', 'Linje medarbejder 6', 'F', 91010, 'F', 91020, 200, 9101, 'on', '6', 0, '', 0),
            (3, '2026-12-12', 'Linje uden medarbejder', 'F', 91010, 'F', 91020, 400, 9101, 'on', '0', 0, '', 0)");
        // On account 91030: two projects whose names look like an employee filter, and a line in department 2 on project
        // «demo» by employee 5 next to one in department 2 by employee 6 and one in department 1 by employee 5.
        self::sql("insert into kassekladde (bilag, transdate, beskrivelse, d_type, debet, k_type, kredit, amount, kladde_id, momsfri, ansat, afd, projekt, valuta) values
            (4, '2026-12-10', 'Projekt lig med', 'F', 91030, 'F', 91020, 10, 9101, 'on', '6', 0, 'Design and ansat = 5', 0),
            (5, '2026-12-10', 'Projekt liste', 'F', 91030, 'F', 91020, 20, 9101, 'on', '6', 0, 'Design and ansat in (5,6)', 0),
            (6, '2026-12-10', 'Afd 2 ansat 5 demo', 'F', 91030, 'F', 91020, 30, 9101, 'on', '5', 2, 'demo', 0),
            (7, '2026-12-10', 'Afd 2 ansat 6 demo', 'F', 91030, 'F', 91020, 40, 9101, 'on', '6', 2, 'demo', 0),
            (8, '2026-12-10', 'Afd 1 ansat 5 demo', 'F', 91030, 'F', 91020, 50, 9101, 'on', '5', 1, 'demo', 0)");
    }

    public static function tearDownAfterClass(): void
    {
        if (!self::$connected) {
            return;
        }
        global $connection;
        pg_close($connection);
        $connection = null;
        self::$connected = false;
        self::$database->release();
        self::$database = null;
        chdir(self::$originalCwd);
    }

    private static function sql(string $qtxt): void
    {
        db_modify($qtxt, __FILE__ . ' linje ' . __LINE__);
    }

    /** @return list<string> the texts of the open journal lines the report adds to the account (91010 unless given) */
    private static function listed(string $dim, string $account = '91010'): array
    {
        $preview = unpostedJournalEntries('2026-01-01', '2026-12-31', $dim);
        $texts = [];
        foreach (ifset($preview['entries'], $account, []) as $entry) {
            $texts[] = $entry['beskrivelse'];
        }
        return $texts;
    }

    public function testOneEmployeeListsThatEmployeesLines(): void
    {
        self::assertSame(['Linje medarbejder 5'], self::listed(dimensionSqlFragment('', '5', '', '', '', '')));
    }

    public function testARangeOfEmployeesListsTheirLines(): void
    {
        self::assertSame(['Linje medarbejder 5', 'Linje medarbejder 6'], self::listed(dimensionSqlFragment('', '5', '6', '5,6', '', '')));
    }

    public function testWithoutAnEmployeeEveryLineIsListed(): void
    {
        self::assertSame(['Linje medarbejder 5', 'Linje medarbejder 6', 'Linje uden medarbejder'], self::listed(''));
    }

    public function testAProjectNameThatLooksLikeAnEmployeeFilterIsSearchedAsWritten(): void
    {
        self::assertSame(['Projekt lig med'], self::listed(dimensionSqlFragment('', '', '', '', 'Design and ansat = 5', ''), '91030'));
        self::assertSame(['Projekt liste'], self::listed(dimensionSqlFragment('', '', '', '', 'Design and ansat in (5,6)', ''), '91030'));
    }

    public function testDepartmentEmployeeAndProjectTogether(): void
    {
        self::assertSame(['Afd 2 ansat 5 demo'], self::listed(dimensionSqlFragment('2', '5', '', '', 'demo', ''), '91030'));
    }
}
