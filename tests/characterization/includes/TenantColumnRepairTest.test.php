<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Columns the update chain adds that a company on the current version can still lack are added at login
 * (includes/structure/tenantColumnRepair.php, called at the end of includes/betweenUpdates.php).
 *
 * The error reports of 9-20 Dec 2026 came from companies whose tables lacked columns the application reads: a company made
 * by includes/opretfunc.php (saldi_1119: pool_files without archived, "column archived does not exist" on a duplicate upload)
 * and companies that skipped opdat_4.0.php's steps (brugere.language_id, ordrer.shop_id).
 *
 * Pins, on a real Postgres, with a company as opretfunc.php makes one: the missing columns are added with the types the other
 * companies have, its rows keep their values, and tables it does not have are not made. A second login runs no ALTER. A table
 * another session holds is left to the next login after at most 3 seconds, without the error box, and the session's
 * lock_timeout and db_throw_errors are as before. Inside an open transaction nothing is changed. A column a feature probes for
 * comes after the feature's other columns. pool_files gets its unique index on filename (the pool's ON CONFLICT (filename)
 * needs it), but not when two rows share a filename (no row is deleted) and not a second one beside docPool.php's
 * pool_files_filename_key. The tables go in a schema of the test's own in the shared SQL fixture database
 * (TestDatabase::sqlFixture()), dropped afterwards; nothing else there is read or changed.
 *
 * History:
 * 20261220 CL/ASR Created.
 */
final class TenantColumnRepairTest extends TestCase
{
    private const RUNNER = __DIR__ . '/support/tenant_column_repair_runner.php';

    /** @var \PgSql\Connection|null */
    private $conn = null;
    private string $database = '';
    private string $schema = '';

    protected function setUp(): void
    {
        if (!extension_loaded('pgsql')) {
            self::markTestSkipped('the pgsql extension is required to run the column repair SQL.');
        }
        require_once __DIR__ . '/../support/database/TestDatabase.php';
        $reason = TestDatabase::unavailableReason();
        if ($reason !== null) {
            self::markTestSkipped($reason);
        }
        $this->database = TestDatabase::sqlFixture(static::class)->name();
        $this->conn = TestDatabase::connect($this->database);
        $this->schema = 'col_repair_' . getmypid();
        $this->exec("DROP SCHEMA IF EXISTS {$this->schema} CASCADE");
        $this->exec("CREATE SCHEMA {$this->schema}");
        $s = $this->schema;
        // As includes/opretfunc.php makes them: without the columns opdat_5.0.php adds, and brugere/ordrer as a company
        // that skipped opdat_4.0.php's steps has them.
        $this->exec("CREATE TABLE $s.pool_files (id serial PRIMARY KEY, filename varchar(255), subject text, account varchar(50), "
            . "amount varchar(50), file_date varchar(50), updated timestamp DEFAULT CURRENT_TIMESTAMP, invoice_number varchar(100), "
            . "description text, currency varchar(10), content_sha256 char(64))");
        $this->exec("CREATE TABLE $s.adresser (id serial PRIMARY KEY, firmanavn text, art varchar(2))");
        $this->exec("CREATE TABLE $s.brugere (id serial PRIMARY KEY, brugernavn text, sprog_id integer)");
        $this->exec("CREATE TABLE $s.ordrer (id serial PRIMARY KEY, konto_id integer, firmanavn text)");
        // Has its column already
        $this->exec("CREATE TABLE $s.kontoplan (id serial PRIMARY KEY, kontonr integer, system_account boolean)");
        $this->exec("INSERT INTO $s.pool_files (filename, subject) VALUES ('Jyske_Bank_2026-12-20.pdf', 'Jyske Bank')");
        $this->exec("INSERT INTO $s.adresser (firmanavn, art) VALUES ('Kunde A/S', 'D')");
        $this->exec("INSERT INTO $s.ordrer (konto_id, firmanavn) VALUES (1, 'Kunde A/S')");
    }

    protected function tearDown(): void
    {
        if ($this->conn) {
            @pg_query($this->conn, "ROLLBACK");
            @pg_query($this->conn, "DROP SCHEMA IF EXISTS {$this->schema} CASCADE");
        }
    }

    private function exec(string $sql): void
    {
        if (@pg_query($this->conn, $sql) === false) {
            throw new \RuntimeException(pg_last_error($this->conn) . " in: " . $sql);
        }
    }

    /** @return array{0: int, 1: array<string, mixed>, 2: string, 3: float} exit code, its JSON line, stderr, seconds */
    private function login(string $mode = ''): array
    {
        $pipes = [];
        $args = [PHP_BINARY, self::RUNNER, $this->database, $this->schema];
        if ($mode !== '') {
            $args[] = $mode;
        }
        $start = microtime(true);
        $proc = proc_open($args, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($proc, 'the login could not be started');
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        $code = proc_close($proc);
        $json = json_decode(trim((string) $out), true);
        return [$code, is_array($json) ? $json : [], (string) $err, microtime(true) - $start];
    }

    /** @return array<string, array{type: string, default: string, position: int}> column => its definition */
    private function columns(string $table): array
    {
        $r = pg_query_params($this->conn, "SELECT a.attname, format_type(a.atttypid, a.atttypmod) AS type, "
            . "coalesce(pg_get_expr(d.adbin, d.adrelid), '') AS def, a.attnum FROM pg_attribute a "
            . "JOIN pg_class c ON c.oid = a.attrelid JOIN pg_namespace n ON n.oid = c.relnamespace "
            . "LEFT JOIN pg_attrdef d ON d.adrelid = a.attrelid AND d.adnum = a.attnum "
            . "WHERE n.nspname = $1 AND c.relname = $2 AND a.attnum > 0 AND NOT a.attisdropped", [$this->schema, $table]);
        $columns = [];
        while ($row = pg_fetch_assoc($r)) {
            $columns[$row['attname']] = ['type' => $row['type'], 'default' => $row['def'], 'position' => (int) $row['attnum']];
        }
        return $columns;
    }

    private function tableExists(string $table): bool
    {
        $r = pg_query_params($this->conn, "SELECT 1 FROM information_schema.tables WHERE table_schema = $1 AND table_name = $2", [$this->schema, $table]);
        return pg_num_rows($r) > 0;
    }

    public function test_a_company_made_without_the_columns_gets_them_and_keeps_its_rows(): void
    {
        [$code, $result, $err] = $this->login();

        $this->assertSame(0, $code, "the login ended with an error: $err");
        $pool = $this->columns('pool_files');
        foreach (['archived' => 'timestamp without time zone', 'archived_by' => 'integer', 'capture_raw' => 'text',
            'capture_values' => 'text', 'captured' => 'timestamp without time zone', 'vendor_name' => 'text',
            'vendor_cvr' => 'character varying(20)', 'vendor_iban' => 'character varying(40)', 'vendor_konto_id' => 'integer',
            'vendor_match' => 'character varying(10)', 'vendor_score' => 'numeric(4,3)'] as $column => $type) {
            $this->assertSame($type, $pool[$column]['type'] ?? null, "pool_files.$column");
        }
        $this->assertSame('integer', $this->columns('brugere')['language_id']['type'] ?? null);
        $ordrer = $this->columns('ordrer');
        $this->assertSame('integer', $ordrer['shop_id']['type'] ?? null);
        $this->assertSame('text', $ordrer['lock_token']['type'] ?? null);
        $this->assertSame('numeric(15,0)', $ordrer['scan_id']['type'] ?? null);
        $this->assertSame(['type' => 'boolean', 'default' => 'false'], array_intersect_key($ordrer['gls_label'] ?? [], ['type' => 1, 'default' => 1]));
        $this->assertSame('timestamp without time zone', $this->columns('adresser')['bank_unconfirmed']['type'] ?? null);

        // The document in the pool is not archived, and the rows keep their values.
        $row = pg_fetch_assoc(pg_query($this->conn, "SELECT filename, subject, archived, archived_by FROM {$this->schema}.pool_files"));
        $this->assertSame(['filename' => 'Jyske_Bank_2026-12-20.pdf', 'subject' => 'Jyske Bank', 'archived' => null, 'archived_by' => null], $row);
        $row = pg_fetch_assoc(pg_query($this->conn, "SELECT firmanavn, shop_id, gls_label FROM {$this->schema}.ordrer"));
        $this->assertSame(['firmanavn' => 'Kunde A/S', 'shop_id' => null, 'gls_label' => 'f'], $row);

        // Tables the company does not have are not made, and a column that is there is left alone.
        foreach (['paperflow', 'pbs_ordrer', 'sager', 'corrections', 'pos_betalinger'] as $table) {
            $this->assertFalse($this->tableExists($table), "$table is not made");
        }
        $this->assertNotContains('kontoplan.system_account', $result['added']);
        $this->assertContains('pool_files.archived', $result['added']);
        $this->assertSame(count($result['added']), count($result['alters']), 'one ALTER per column added, one CREATE for the index');
        $this->assertContains('pool_files(filename)', $result['added']);
        $this->assertTrue($this->filenameUnique(), 'pool_files gets its unique index on filename');
        // The pool's own insert now works
        $this->exec("INSERT INTO {$this->schema}.pool_files (filename, subject) VALUES ('Jyske_Bank_2026-12-20.pdf', 'x') ON CONFLICT (filename) DO NOTHING");
    }

    private function filenameUnique(): bool
    {
        $r = pg_query_params($this->conn, "SELECT 1 FROM pg_index i JOIN pg_class t ON t.oid = i.indrelid JOIN pg_namespace n ON n.oid = t.relnamespace "
            . "WHERE n.nspname = $1 AND t.relname = 'pool_files' AND i.indisunique AND i.indnatts = 1 "
            . "AND i.indkey[0] = (SELECT attnum FROM pg_attribute WHERE attrelid = t.oid AND attname = 'filename')", [$this->schema]);
        return pg_num_rows($r) > 0;
    }

    public function test_two_rows_with_one_filename_keep_the_index_out_and_both_rows(): void
    {
        $this->exec("INSERT INTO {$this->schema}.pool_files (filename, subject) VALUES ('Jyske_Bank_2026-12-20.pdf', 'copy')");

        [$code, $result, $err] = $this->login();

        $this->assertSame(0, $code, "the login ended with an error: $err");
        $this->assertNotContains('pool_files(filename)', $result['added']);
        $this->assertFalse($this->filenameUnique());
        $this->assertSame('2', pg_fetch_result(pg_query($this->conn, "SELECT count(*) FROM {$this->schema}.pool_files"), 0, 0), 'no row is deleted');
        $this->assertContains('pool_files.archived', $result['added'], 'the columns are added all the same');
    }

    public function test_a_unique_constraint_of_another_name_is_enough(): void
    {
        $this->exec("ALTER TABLE {$this->schema}.pool_files ADD CONSTRAINT pool_files_filename_key UNIQUE (filename)");

        [$code, $result, $err] = $this->login();

        $this->assertSame(0, $code, "the login ended with an error: $err");
        $this->assertNotContains('pool_files(filename)', $result['added']);
        foreach ($result['alters'] as $sql) {
            $this->assertStringNotContainsString('CREATE UNIQUE INDEX', $sql);
        }
    }

    public function test_a_second_login_runs_no_alter(): void
    {
        [$code, , $err] = $this->login();
        $this->assertSame(0, $code, "the first login ended with an error: $err");

        [$code, $result, $err] = $this->login();

        $this->assertSame(0, $code, "the second login ended with an error: $err");
        $this->assertSame([], $result['added']);
        $this->assertSame([], $result['alters']);
    }

    public function test_a_table_another_session_holds_is_left_to_the_next_login(): void
    {
        // Another session reads ordrer in a transaction that stays open, as a long report does.
        $this->exec("BEGIN");
        $this->exec("LOCK TABLE {$this->schema}.ordrer IN ACCESS SHARE MODE");

        [$code, $result, $err, $seconds] = $this->login();

        $this->assertSame(0, $code, "the login must go on, not stop on the error box: $err");
        $this->assertLessThan(15.0, $seconds, 'the login waits at most lock_timeout for the table');
        $this->assertContains('brugere.language_id', $result['added'], 'tables before ordrer are repaired');
        $this->assertNotContains('ordrer.shop_id', $result['added']);
        $this->assertArrayNotHasKey('shop_id', $this->columns('ordrer'));
        $this->assertArrayNotHasKey('archived', $this->columns('pool_files'), 'the repair ends at the first table it cannot get');
        $this->assertSame('0', $result['lock_timeout_after'], 'the session gets its lock_timeout back');
        $this->assertFalse($result['throw_flag_after'], 'db_throw_errors is as before');

        $this->exec("COMMIT");
        [$code, $result, $err] = $this->login();

        $this->assertSame(0, $code, "the next login ended with an error: $err");
        $this->assertContains('ordrer.shop_id', $result['added']);
        $this->assertContains('pool_files.archived', $result['added']);
        $this->assertNotContains('brugere.language_id', $result['added'], 'what the first login added is not added again');
    }

    public function test_inside_an_open_transaction_nothing_is_changed(): void
    {
        [$code, $result, $err] = $this->login('transaction');

        $this->assertSame(0, $code, "the login ended with an error: $err");
        $this->assertSame([], $result['alters']);
        $this->assertArrayNotHasKey('archived', $this->columns('pool_files'));
    }

    public function test_the_column_a_feature_probes_for_comes_after_its_other_columns(): void
    {
        [$code, , $err] = $this->login();
        $this->assertSame(0, $code, "the login ended with an error: $err");

        $pool = $this->columns('pool_files');
        // includes/docsIncludes/poolArchive.php probes archived_by, poolCapture.php captured, poolVendorMatcher.php vendor_match
        $this->assertGreaterThan($pool['archived']['position'], $pool['archived_by']['position']);
        $this->assertGreaterThan(max($pool['capture_raw']['position'], $pool['capture_values']['position']), $pool['captured']['position']);
        foreach (['vendor_name', 'vendor_cvr', 'vendor_iban', 'vendor_konto_id', 'vendor_score'] as $column) {
            $this->assertGreaterThan($pool[$column]['position'], $pool['vendor_match']['position'], $column);
        }
        // includes/kreditorFromCvr.php probes bank_unconfirmed
        $adresser = $this->columns('adresser');
        $this->assertGreaterThan(max($adresser['auto_created']['position'], $adresser['auto_created_by']['position']), $adresser['bank_unconfirmed']['position']);
    }
}
