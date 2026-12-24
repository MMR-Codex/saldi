<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * audit_log() (includes/permissions.php) inside the caller's PostgreSQL transaction.
 *
 * The activity log writes its entry on the request's own connection, also in the middle of a posting or an import
 * (includes/dataAudit.php through db_modify()). A value wider than its column (brugernavn VARCHAR(80), handling
 * VARCHAR(60), objekt_type VARCHAR(30), objekt_id VARCHAR(60), kilde VARCHAR(30)) made the insert fail, and a failed
 * statement aborts the whole transaction. Every value is now cut to its column's width in characters, counted as they are
 * stored: text that is not UTF-8 is converted first, as db_escape_string() converts it for a UTF8 connection, and on a
 * LATIN9 connection, or a UTF8 connection to a SQL_ASCII database, which store each byte as a character, bytes are counted.
 *
 * Runs on a real Postgres with search_path set to pg_temp: audit_log is a TEMP table of this session, and nothing in the
 * shared SQL fixture database (TestDatabase::sqlFixture()) is read or changed.
 *
 * History:
 * 20261124 CL/ASR Created.
 * 20261224 CL/MMR SST-1215 A UTF8 connection to a SQL_ASCII database: the cut counts bytes, so a long object id with æøå and · is written.
 */
#[RunTestsInSeparateProcesses]
final class AuditLogColumnWidthTest extends TestCase
{
    /** @var \PgSql\Connection|null */
    private static $conn = null;

    protected function setUp(): void
    {
        if (!extension_loaded('pgsql')) {
            self::markTestSkipped('the pgsql extension is required to write the activity log to PostgreSQL.');
        }
        require_once __DIR__ . '/../support/database/TestDatabase.php';
        $reason = TestDatabase::unavailableReason();
        if ($reason !== null) {
            self::markTestSkipped($reason);
        }
        self::$conn = TestDatabase::connect(TestDatabase::sqlFixture(static::class)->name());
        $GLOBALS['__alw_conn'] = self::$conn;
        $GLOBALS['db_type'] = 'postgresql';
        // The database layer of includes/db_query.php on this connection; a failed statement fails the test.
        eval('
            function db_select($q, $where = "", $global = false) {
                $r = @pg_query($GLOBALS["__alw_conn"], $q);
                if ($r === false) {
                    throw new \RuntimeException(pg_last_error($GLOBALS["__alw_conn"]) . " in: " . $q);
                }
                return $r;
            }
            function db_modify($q, $where = "", $global = false) { return db_select($q, $where); }
            function db_fetch_array($r) { return pg_fetch_array($r); }
            function db_escape_string($s) {
                // As includes/db_query.php: for a UTF8 connection, text that is not UTF-8 is read as Windows-1252 before it is escaped.
                $s = str_replace("\0", "", (string) $s);
                $utf8 = !isset($GLOBALS["db_encode"]) || $GLOBALS["db_encode"] === "UTF8";
                if ($utf8 && !mb_check_encoding($s, "UTF-8")) $s = mb_convert_encoding($s, "UTF-8", "Windows-1252");
                return pg_escape_string($GLOBALS["__alw_conn"], $s);
            }
            function tbl_exists($table) {
                return (bool) pg_fetch_array(db_select("SELECT 1 FROM information_schema.tables WHERE table_name = \'" . $table . "\'"));
            }
        ');
        require_once dirname(__DIR__, 3) . '/includes/permissions.php';

        self::exec("SET search_path TO pg_temp");
        // As includes/betweenUpdates.php creates it on PostgreSQL.
        self::exec("CREATE TEMP TABLE audit_log (id serial PRIMARY KEY, tidspunkt timestamp DEFAULT now(), bruger_id integer,
            brugernavn varchar(80), handling varchar(60) NOT NULL, objekt_type varchar(30), objekt_id varchar(60), detaljer text,
            ip varchar(45), kilde varchar(30))");
        self::assertStringStartsWith('pg_temp', (string) pg_fetch_result(pg_query(self::$conn, "SELECT current_schema()"), 0, 0));
    }

    private static function exec(string $sql): void
    {
        if (@pg_query(self::$conn, $sql) === false) {
            throw new \RuntimeException(pg_last_error(self::$conn) . ' in: ' . $sql);
        }
    }

    public function testValuesWiderThanTheirColumnsAreCutAndTheTransactionGoesOn(): void
    {
        $GLOBALS['bruger_id'] = 7;
        $GLOBALS['brugernavn_raw'] = str_repeat('Ø', 85);
        self::exec('BEGIN');
        audit_log('data.' . str_repeat('æ', 70), 'Navn: Fjordlys Design A/S', str_repeat('Leverandør ', 4), str_repeat('500 · Fjordlys ', 6), 'lager/' . str_repeat('å', 40));
        self::assertSame(PGSQL_TRANSACTION_INTRANS, pg_transaction_status(self::$conn), 'the entry aborted the caller\'s transaction');
        self::exec('COMMIT');

        $row = pg_fetch_assoc(pg_query(self::$conn, "SELECT brugernavn, handling, objekt_type, objekt_id, kilde, detaljer FROM audit_log"));
        self::assertSame(str_repeat('Ø', 80), $row['brugernavn']);
        self::assertSame(60, mb_strlen($row['handling']));
        self::assertSame(30, mb_strlen($row['objekt_type']));
        self::assertSame(60, mb_strlen($row['objekt_id']));
        self::assertSame(30, mb_strlen($row['kilde']));
        self::assertTrue(mb_check_encoding($row['objekt_id'], 'UTF-8') && str_starts_with($row['objekt_id'], '500 · Fjordlys'), 'cut between characters, not inside one');
        self::assertSame('Navn: Fjordlys Design A/S', $row['detaljer']);
    }

    public function testTextThatIsNotUtf8IsCutAsTheCharactersItBecomes(): void
    {
        // ISO-8859-15 bytes (æ is 0xE6): db_escape_string() turns each into a character of its own.
        $GLOBALS['bruger_id'] = 8;
        $GLOBALS['brugernavn_raw'] = str_repeat("\xe6", 79) . "\xe6more";
        self::exec('BEGIN');
        audit_log('data.' . str_repeat("\xe6", 61), 'detaljer', str_repeat("\xe6", 31), str_repeat("\xe6", 61), str_repeat("\xe6", 31));
        self::assertSame(PGSQL_TRANSACTION_INTRANS, pg_transaction_status(self::$conn), 'the entry aborted the caller\'s transaction');
        self::exec('COMMIT');

        $row = pg_fetch_assoc(pg_query(self::$conn, "SELECT brugernavn, handling, objekt_type, objekt_id, kilde FROM audit_log"));
        self::assertSame(str_repeat('æ', 80), $row['brugernavn']);
        self::assertSame('data.' . str_repeat('æ', 55), $row['handling']);
        self::assertSame(str_repeat('æ', 30), $row['objekt_type']);
        self::assertSame(str_repeat('æ', 60), $row['objekt_id']);
        self::assertSame(str_repeat('æ', 30), $row['kilde']);
    }

    public function testOnALatin9ConnectionTheCutCountsBytes(): void
    {
        // A LATIN9 connection stores every byte it is sent as a character: UTF-8 æ (two bytes) takes two places in the column.
        $GLOBALS['db_encode'] = 'LATIN9';
        pg_set_client_encoding(self::$conn, 'LATIN9');
        $GLOBALS['bruger_id'] = 9;
        $GLOBALS['brugernavn_raw'] = str_repeat('Ø', 50);
        self::exec('BEGIN');
        audit_log('data.created', 'detaljer', 'Leverandør', str_repeat('æ', 40), str_repeat("\xe6", 40));
        self::assertSame(PGSQL_TRANSACTION_INTRANS, pg_transaction_status(self::$conn), 'the entry aborted the caller\'s transaction');
        self::exec('COMMIT');

        $row = pg_fetch_assoc(pg_query(self::$conn, "SELECT char_length(brugernavn) AS navn, char_length(objekt_id) AS id, char_length(kilde) AS kilde FROM audit_log"));
        self::assertSame(['navn' => '80', 'id' => '60', 'kilde' => '30'], $row);
    }

    public function testOnASqlAsciiDatabaseTheCutCountsBytes(): void
    {
        // SST-1215: a database created with ENCODING 'SQL_ASCII' stores every byte as a character, also from a UTF8
        // connection, so varchar(60) holds 60 bytes. The varekort's object id «varenr · beskrivelse» cut to 60 characters
        // was 63 bytes there, the insert failed and the entry was left out.
        $admin = TestDatabase::connect(TestDatabase::masterDb());
        $name = 't' . bin2hex(random_bytes(11)) . '_a';
        TestDatabase::query($admin, 'CREATE DATABASE ' . pg_escape_identifier($admin, $name) . " TEMPLATE template0 ENCODING 'SQL_ASCII' LC_COLLATE 'C' LC_CTYPE 'C'");
        try {
            $conn = TestDatabase::connect($name);
            try {
                pg_set_client_encoding($conn, 'UTF8');
                self::assertSame('SQL_ASCII', pg_parameter_status($conn, 'server_encoding'));
                self::$conn = $conn;
                $GLOBALS['__alw_conn'] = $conn;
                $GLOBALS['connection'] = $conn;
                $GLOBALS['db_encode'] = 'UTF8';
                self::exec("CREATE TABLE audit_log (id serial PRIMARY KEY, tidspunkt timestamp DEFAULT now(), bruger_id integer,
                    brugernavn varchar(80), handling varchar(60) NOT NULL, objekt_type varchar(30), objekt_id varchar(60), detaljer text,
                    ip varchar(45), kilde varchar(30))");
                $GLOBALS['bruger_id'] = 10;
                $GLOBALS['brugernavn_raw'] = str_repeat('Ø', 50);
                $objektId = mb_substr('123 · Vær venlig at betale senest 29/12 2026 (årets sidste bankdag)', 0, 60);
                self::exec('BEGIN');
                audit_log('data.updated', 'Beskrivelse: Kort tekst → Vær venlig', 'Vare', $objektId, str_repeat("\xe6", 31));
                self::assertSame(PGSQL_TRANSACTION_INTRANS, pg_transaction_status($conn), 'the entry aborted the caller\'s transaction');
                self::exec('COMMIT');

                $row = pg_fetch_assoc(pg_query($conn, "SELECT brugernavn, objekt_id, kilde, octet_length(objekt_id) AS bytes FROM audit_log"));
                self::assertSame(str_repeat('Ø', 40), $row['brugernavn']);
                self::assertSame('123 · Vær venlig at betale senest 29/12 2026 (årets sidst', $row['objekt_id']);
                self::assertSame('60', $row['bytes']);
                self::assertSame(str_repeat('æ', 15), $row['kilde']);
                self::assertTrue(mb_check_encoding($row['brugernavn'] . $row['objekt_id'] . $row['kilde'], 'UTF-8'), 'cut between characters, not inside one');
            } finally {
                pg_close($conn);
            }
        } finally {
            TestDatabase::query($admin, 'DROP DATABASE IF EXISTS ' . pg_escape_identifier($admin, $name));
            pg_close($admin);
        }
    }

    public function testShortValuesAreWrittenAsGiven(): void
    {
        $GLOBALS['bruger_id'] = 3;
        $GLOBALS['brugernavn_raw'] = "O'Brien";
        audit_log('data.updated', 'Navn: Før → Efter', 'Leverandør', '400 · Efter', 'lager/varekort.php');
        $row = pg_fetch_assoc(pg_query(self::$conn, "SELECT bruger_id, brugernavn, handling, objekt_type, objekt_id, kilde FROM audit_log"));
        self::assertSame(['3', "O'Brien", 'data.updated', 'Leverandør', '400 · Efter', 'lager/varekort.php'], array_values($row));
    }
}
