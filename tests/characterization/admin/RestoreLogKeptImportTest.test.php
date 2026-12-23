<?php
//
// strict_types is off on purpose: the functions run as on the page.

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * SST-1113: a restore whose backup is older than the activity log keeps the replaced database's log rows in
 * temp/<db>/audit_log_kept_*.json (admin/restore.php restore_log_putback()). Before, nothing read the file back. Now the
 * next login imports it once includes/betweenUpdates.php has made audit_log (includes/restoreLogKept.php
 * restore_log_import_kept(), called from index/login.php).
 *
 * Pins, on a real Postgres (a TEMP audit_log, so nothing in the shared SQL fixture database is read or changed):
 * no table, nothing happens and the file stays; with the table the rows go in with their own ids and the file is renamed
 * *.imported; a second import of the same rows (a stop before the rename) puts nothing in twice; a file that is not a list
 * of rows is renamed *.unreadable; a file another request has locked is left to it; a failed insert leaves the file for the
 * next login and does not end the request.
 *
 * Also: a file with a row that is no activity log row (no action, or a value that is a list) is set aside whole; and a
 * stop half way between two equal entries puts the second in at the next login, not the first twice.
 *
 * Review (Saul 19/12): a LATIN9 «Søren» is kept as «Søren» and goes in as «Søren»; the import never reads a file still
 * being written (.tmp); a failed insert still sets the id sequence past the rows put in; the kept files have their own
 * folder (temp/restore_log/<db>); an imported file is removed after 30 days.
 *
 * History:
 * 20261218 CL/MMR SST-1113 Created.
 * 20261220 CL/MMR SST-1113 Review (Saul 19/12): encoding, .tmp name, sequence after a failed insert, own folder, removal of old imported files.
 * 20261220 CL/MMR SST-1113 Codex r5: MySQL latin1 is Windows-1252 (bytes 80/93/94); a file with text the connection cannot hold stays and goes in unchanged later.
 * 20261222 CL/SZ SST-1113 Review of PR #1506: the db_escape_string() stub converts as the real one does unless told not to; LATIN9 text that is also valid UTF-8, and one login importing at a time.
 */
#[RunTestsInSeparateProcesses]
final class RestoreLogKeptImportTest extends TestCase
{
    /** @var \PgSql\Connection|null */
    private static $conn = null;

    private string $dir = '';

    protected function setUp(): void
    {
        if (!extension_loaded('pgsql')) {
            self::markTestSkipped('the pgsql extension is required to run the activity log SQL.');
        }
        require_once __DIR__ . '/../support/database/TestDatabase.php';
        $reason = TestDatabase::unavailableReason();
        if ($reason !== null) {
            self::markTestSkipped($reason);
        }
        self::$conn = TestDatabase::connect(TestDatabase::sqlFixture(static::class)->name());
        $GLOBALS['__rlk_conn'] = self::$conn;
        $GLOBALS['db_type'] = 'postgresql';
        $GLOBALS['db'] = 'chartest';
        $GLOBALS['db_encode'] = 'UTF8';   // the test database's connection; the LATIN9 test sets its own
        eval('
            // as includes/db_query.php: unless $normalize is false, text is first turned into the connection encoding
            function db_escape_string($s, bool $normalize = true) {
                $s = (string) $s;
                if ($normalize) {
                    if (pg_client_encoding($GLOBALS["__rlk_conn"]) == "UTF8") {
                        if (!mb_check_encoding($s, "UTF-8")) $s = mb_convert_encoding($s, "UTF-8", "Windows-1252");
                    } elseif (preg_match("/[\\x80-\\xFF]/", $s) && mb_check_encoding($s, "UTF-8")) {
                        $s = mb_convert_encoding($s, "Windows-1252", "UTF-8");
                    }
                }
                return pg_escape_string($GLOBALS["__rlk_conn"], $s);
            }
            function db_select($q, $where = "") {
                pg_send_query($GLOBALS["__rlk_conn"], $q);
                $r = pg_get_result($GLOBALS["__rlk_conn"]);
                if (in_array(pg_result_status($r), [PGSQL_BAD_RESPONSE, PGSQL_NONFATAL_ERROR, PGSQL_FATAL_ERROR], true)) {
                    // On the page a failed statement shows the error box and ends the request, unless db_throw_errors is set.
                    if (empty($GLOBALS["db_throw_errors"])) {
                        $GLOBALS["__rlk_request_ended"] = true;
                    }
                    throw new \RuntimeException(pg_result_error($r) . " in: " . $q);
                }
                return $r;
            }
            function db_fetch_array($r) { return pg_fetch_assoc($r); }
            function db_modify($q, $where = "") { db_select($q, $where); return "0"; }
            function saldi_schema_filter() { return " and table_schema = (select nspname from pg_namespace where oid = pg_my_temp_schema())"; }
        ');
        require_once __DIR__ . '/../../../includes/std_func.php';
        require_once __DIR__ . '/../../../includes/restoreLogKept.php';
        self::exec("SET search_path TO pg_temp, public");

        $this->dir = sys_get_temp_dir() . '/sst1113_' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700);
        ini_set('error_log', $this->dir . '/php-error.log');   // the server log lines, read by the tests
    }

    private function serverLog(): string
    {
        $log = $this->dir . '/php-error.log';
        return is_file($log) ? (string) file_get_contents($log) : '';
    }

    protected function tearDown(): void
    {
        if ($this->dir !== '' && is_dir($this->dir)) {
            foreach (glob($this->dir . '/{,.}[!.]*', GLOB_BRACE) ?: [] as $f) {
                unlink($f);
            }
            rmdir($this->dir);
        }
    }

    private static function exec(string $sql): void
    {
        db_select($sql);
    }

    /** audit_log as includes/betweenUpdates.php makes it at the login after the restore: empty. */
    private static function tableMadeByUpdate(): void
    {
        self::exec("CREATE TEMP TABLE audit_log (id serial PRIMARY KEY, tidspunkt timestamp NOT NULL DEFAULT now(), bruger_id integer, "
            . "brugernavn varchar(80), handling varchar(60) NOT NULL, objekt_type varchar(30), objekt_id varchar(60), detaljer text, ip varchar(45), kilde varchar(30))");
    }

    private static function row(int $id, string $time, ?string $handling): array
    {
        return ['id' => (string) $id, 'tidspunkt' => $time, 'bruger_id' => '1', 'brugernavn' => 'kept', 'handling' => $handling,
            'objekt_type' => 'indstilling', 'objekt_id' => 'x', 'detaljer' => '{"a":1}', 'ip' => '10.0.0.1', 'kilde' => 'ui'];
    }

    /** A file as restore_log_putback() writes it. */
    private function keptFile(array $rows, string $stamp = '20261201_100000_0a0b0c0d'): string
    {
        $file = $this->dir . "/audit_log_kept_$stamp.json";
        file_put_contents($file, json_encode($rows));
        return $file;
    }

    /** @return array<int, string> handling by id */
    private static function log(): array
    {
        $out = [];
        $q = pg_query(self::$conn, "SELECT id, handling FROM audit_log ORDER BY id");
        while ($r = pg_fetch_assoc($q)) {
            $out[(int) $r['id']] = $r['handling'];
        }
        return $out;
    }

    public function test_without_the_table_nothing_happens_and_the_file_stays(): void
    {
        $file = $this->keptFile([self::row(1, '2026-11-20 09:00:00', 'kept.1')]);

        self::assertSame(0, restore_log_import_kept($this->dir));
        self::assertFileExists($file);
    }

    public function test_the_kept_rows_go_in_once_the_table_is_there_and_the_file_is_marked(): void
    {
        $file = $this->keptFile([
            self::row(1, '2026-11-20 09:00:00', 'kept.1'),
            self::row(2, '2026-11-20 09:00:01', 'kept.2'),
            self::row(7, '2026-11-20 09:00:02', 'kept.7'),
        ]);
        self::tableMadeByUpdate();

        self::assertSame(3, restore_log_import_kept($this->dir));
        self::assertSame([1 => 'kept.1', 2 => 'kept.2', 7 => 'kept.7'], self::log(), 'every row with its own id');
        self::assertFileDoesNotExist($file);
        self::assertFileExists($file . '.imported');
        $next = (int) pg_fetch_result(pg_query(self::$conn, "SELECT nextval(pg_get_serial_sequence('audit_log', 'id'))"), 0, 0);
        self::assertSame(8, $next, 'the next activity log row comes after the imported ones');

        self::assertStringContainsString('3 of 3 kept activity log rows imported', $this->serverLog());
        self::assertSame(0, restore_log_import_kept($this->dir), 'a marked file is not read again');
        self::assertSame(3, count(self::log()));
    }

    public function test_reading_the_same_rows_again_puts_nothing_in_twice(): void
    {
        // The login wrote a row before the import (id 1), so row 1 of the file needs a new id. Then the request stopped
        // before the file was renamed: the next login reads the same file again.
        self::tableMadeByUpdate();
        self::exec("INSERT INTO audit_log (tidspunkt, brugernavn, handling) VALUES ('2026-12-18 08:00:00', 'login', 'login.ok')");
        $rows = [self::row(1, '2026-11-20 09:00:00', 'kept.1'), self::row(2, '2026-11-20 09:00:01', 'kept.2')];
        $file = $this->keptFile($rows);

        self::assertSame(2, restore_log_import_kept($this->dir));
        rename($file . '.imported', $file);
        self::assertSame(0, restore_log_import_kept($this->dir), 'every row is there already');
        self::assertSame([1 => 'login.ok', 2 => 'kept.2', 3 => 'kept.1'], self::log());
        self::assertFileExists($file . '.imported');
    }

    public function test_a_stop_half_way_between_two_equal_entries_is_made_good_at_the_next_login(): void
    {
        self::tableMadeByUpdate();
        // the login wrote rows 1 and 2 before the import: the file's ids 1 and 2 are taken
        self::exec("INSERT INTO audit_log (tidspunkt, brugernavn, handling) VALUES ('2026-12-18 08:00:00', 'login', 'login.ok'), ('2026-12-18 08:00:01', 'login', 'login.ok')");
        $file = $this->keptFile([self::row(1, '2026-11-20 09:00:00', 'same'), self::row(2, '2026-11-20 09:00:00', 'same')]);
        self::exec("ALTER TABLE audit_log ADD CONSTRAINT stop_at_4 CHECK (id <> 4)");

        self::assertSame(0, restore_log_import_kept($this->dir));
        self::assertFileExists($file, 'the file stays');
        self::assertSame([1 => 'login.ok', 2 => 'login.ok', 3 => 'same'], self::log());

        self::exec("ALTER TABLE audit_log DROP CONSTRAINT stop_at_4");
        self::assertSame(1, restore_log_import_kept($this->dir));
        self::assertSame([1 => 'login.ok', 2 => 'login.ok', 3 => 'same', 4 => 'same'], self::log(), 'both entries, once each');
        rename($file . '.imported', $file);
        self::assertSame(0, restore_log_import_kept($this->dir), 'a third read puts nothing in');
    }

    public function test_values_that_would_run_into_the_next_column_are_another_entry(): void
    {
        // Codex SST-1113 r2: with the content joined with byte 0x1F the kept row read as the one the login table has.
        self::tableMadeByUpdate();
        self::exec("INSERT INTO audit_log (id, tidspunkt, bruger_id, brugernavn, handling, objekt_type, objekt_id, detaljer, ip, kilde) "
            . "VALUES (1, '2026-11-20 09:00:00', 1, 'kept', 'kept.1', 'indstilling', 'x', '{\"a\":1}', E'u\\x1fkilde=vb', 'c')");
        self::exec("SELECT setval(pg_get_serial_sequence('audit_log', 'id'), 1)");
        $row = self::row(1, '2026-11-20 09:00:00', 'kept.1');
        $row['ip'] = 'u';
        $row['kilde'] = "b\x1fkilde=vc";
        $file = $this->keptFile([$row]);

        self::assertSame(1, restore_log_import_kept($this->dir));
        self::assertSame([1 => 'kept.1', 2 => 'kept.1'], self::log(), 'the kept row goes in with a new id');
        rename($file . '.imported', $file);
        self::assertSame(0, restore_log_import_kept($this->dir), 'and once');
    }

    public function test_a_valid_list_still_goes_in(): void
    {
        self::tableMadeByUpdate();
        file_put_contents($this->dir . '/audit_log_kept_20261201_100000_77777777.json', '[{"handling":"only.action"}]');

        self::assertSame(1, restore_log_import_kept($this->dir));
        self::assertSame([2 => 'only.action'], self::log(), 'a row without an id gets one after setval(max or 1)');
    }

    public function test_a_file_that_is_not_a_list_of_rows_is_set_aside(): void
    {
        self::tableMadeByUpdate();
        $file = $this->dir . '/audit_log_kept_20261201_100000_00000000.json';
        file_put_contents($file, '{"broken"');
        $file2 = $this->keptFile(['not a row']);
        $file3 = $this->keptFile([['bogus' => 1]], '20261201_100000_11111111');   // Codex SST-1113 r1: was marked .imported with nothing in
        $file4 = $this->keptFile([self::row(1, '2026-11-20 09:00:00', 'kept.1'), ['handling' => 'x', 'detaljer' => ['a list']]], '20261201_100000_22222222');

        // Codex SST-1113 r2: a JSON object is no list, also when its values are rows or it is empty
        $objects = [
            '{"entry":{"handling":"object.event"}}' => '33333333',
            '{}' => '44444444',
            '{"0":{"handling":"numeric.key"}}' => '55555555',
            '[{"handling":"fine"},["handling"]]' => '66666666',
        ];
        foreach ($objects as $json => $stamp) {
            $f = $this->dir . "/audit_log_kept_20261201_100000_$stamp.json";
            file_put_contents($f, $json);
        }
        self::assertSame(0, restore_log_import_kept($this->dir));
        self::assertFileExists($file . '.unreadable');
        self::assertFileExists($file2 . '.unreadable');
        self::assertFileExists($file3 . '.unreadable');
        self::assertFileExists($file4 . '.unreadable', 'one unusable row: nothing of the file goes in');
        foreach ($objects as $json => $stamp) {
            self::assertFileExists($this->dir . "/audit_log_kept_20261201_100000_$stamp.json.unreadable", $json);
        }
        self::assertSame([], self::log());
        self::assertStringContainsString('is not a list of activity log rows', $this->serverLog());
    }

    public function test_a_file_another_request_reads_is_left_to_it(): void
    {
        self::tableMadeByUpdate();
        $file = $this->keptFile([self::row(1, '2026-11-20 09:00:00', 'kept.1')]);
        $other = fopen($file, 'r');
        self::assertTrue(flock($other, LOCK_EX | LOCK_NB));

        self::assertSame(0, restore_log_import_kept($this->dir));
        self::assertFileExists($file);
        self::assertSame([], self::log());

        flock($other, LOCK_UN);
        fclose($other);
        self::assertSame(1, restore_log_import_kept($this->dir));
    }

    public function test_a_failed_insert_leaves_the_file_for_the_next_login_and_does_not_end_the_request(): void
    {
        self::tableMadeByUpdate();
        // a constraint the second row breaks: its insert fails
        self::exec("ALTER TABLE audit_log ADD CONSTRAINT stop_at_2 CHECK (id <> 2)");
        $file = $this->keptFile([self::row(1, '2026-11-20 09:00:00', 'kept.1'), self::row(2, '2026-11-20 09:00:01', 'kept.2')]);
        $GLOBALS['db_throw_errors'] = null;

        self::assertSame(0, restore_log_import_kept($this->dir));
        self::assertFalse(!empty($GLOBALS['__rlk_request_ended']), 'the failure did not reach the error box that ends the login');
        self::assertNull($GLOBALS['db_throw_errors'], 'db_throw_errors is set back');
        self::assertFileExists($file, 'the file stays and is read again');
        self::assertStringContainsString('it is read again at the next login', $this->serverLog());
        self::assertSame([1 => 'kept.1'], self::log(), 'the row before the failure is in; the next read does not put it in twice');
    }

    public function test_latin9_text_is_kept_in_utf8_and_goes_in_as_it_was(): void
    {
        // Saul 19/12: with a LATIN9 connection «Søren» was kept as «S?ren» (JSON_INVALID_UTF8_SUBSTITUTE).
        pg_set_client_encoding(self::$conn, 'LATIN9');
        $GLOBALS['db_encode'] = 'LATIN9';
        $row = self::row(1, '2026-11-20 09:00:00', 'kept.1');
        $row['brugernavn'] = "S\xF8ren";   // as a LATIN9 connection reads it
        $row['detaljer'] = "\xA4 100";      // the euro sign in LATIN9

        $file = restore_log_keep_file($this->dir, [$row]);
        self::assertNotNull($file);
        $kept = json_decode((string) file_get_contents($file), true);
        self::assertSame('Søren', $kept[0]['brugernavn'], 'the file is UTF-8');
        self::assertSame('€ 100', $kept[0]['detaljer']);

        self::tableMadeByUpdate();
        self::assertSame(1, restore_log_import_kept($this->dir));
        pg_set_client_encoding(self::$conn, 'UTF8');
        $r = pg_fetch_assoc(pg_query(self::$conn, "SELECT brugernavn, detaljer FROM audit_log WHERE id = 1"));
        self::assertSame(['brugernavn' => 'Søren', 'detaljer' => '€ 100'], $r, 'the text goes in as it was');
    }

    public function test_latin9_text_that_is_also_valid_utf8_goes_in_unchanged(): void
    {
        // Review of PR #1506 (CodeRabbit): «Ã©» in LATIN9 is the bytes c3 a9, which are also UTF-8 for «é»; converting it
        // a second time while escaping wrote «é».
        pg_set_client_encoding(self::$conn, 'LATIN9');
        $GLOBALS['db_encode'] = 'LATIN9';
        $row = self::row(1, '2026-11-20 09:00:00', 'kept.1');
        $row['brugernavn'] = 'Ã©';   // the kept file is UTF-8
        $this->keptFile([$row]);

        self::tableMadeByUpdate();
        self::assertSame(1, restore_log_import_kept($this->dir));
        pg_set_client_encoding(self::$conn, 'UTF8');
        self::assertSame('Ã©', pg_fetch_result(pg_query(self::$conn, "SELECT brugernavn FROM audit_log WHERE id = 1"), 0, 0));
    }

    public function test_a_login_that_finds_another_importing_the_ledger_leaves_it_to_that_one(): void
    {
        // Review of PR #1506 (CodeRabbit): the check for a row put in before reads across files, so two logins importing
        // two files with the same row could both put it in. One login imports a ledger's files at a time.
        self::tableMadeByUpdate();
        $file = $this->keptFile([self::row(1, '2026-11-20 09:00:00', 'kept.1')]);
        $other = fopen($this->dir . '/.import.lock', 'c');
        self::assertTrue(flock($other, LOCK_EX | LOCK_NB));

        self::assertSame(0, restore_log_import_kept($this->dir));
        self::assertFileExists($file);
        self::assertSame([], self::log());

        flock($other, LOCK_UN);
        fclose($other);
        self::assertSame(1, restore_log_import_kept($this->dir));
        self::assertSame([1 => 'kept.1'], self::log());
    }

    public function test_a_utf8_connection_keeps_the_text_as_it_is(): void
    {
        $row = self::row(1, '2026-11-20 09:00:00', 'kept.1');
        $row['brugernavn'] = 'Søren';
        $file = restore_log_keep_file($this->dir, [$row]);
        self::assertSame('Søren', json_decode((string) file_get_contents($file), true)[0]['brugernavn']);

        self::tableMadeByUpdate();
        self::assertSame(1, restore_log_import_kept($this->dir));
        self::assertSame('Søren', pg_fetch_result(pg_query(self::$conn, "SELECT brugernavn FROM audit_log WHERE id = 1"), 0, 0));
    }

    public function test_a_kept_file_is_only_there_once_it_is_complete(): void
    {
        $file = restore_log_keep_file($this->dir . '/sub', [self::row(1, '2026-11-20 09:00:00', 'kept.1')]);
        self::assertMatchesRegularExpression('~/sub/audit_log_kept_\d{8}_\d{6}_[0-9a-f]{8}\.json$~', (string) $file, 'the folder is made');
        self::assertSame([], glob($this->dir . '/sub/*.tmp'), 'no .tmp left');
        self::assertSame("Require all denied\n", file_get_contents($this->dir . '/sub/.htaccess'), 'no web access to the rows');
        unlink($file);
        unlink($this->dir . '/sub/.htaccess');
        rmdir($this->dir . '/sub');

        // Saul 19/12: a login that read a half written file renamed it .unreadable. A file still being written has a .tmp
        // name, which the import does not read.
        self::tableMadeByUpdate();
        $half = $this->dir . '/audit_log_kept_20261201_100000_0a0b0c0d.tmp';
        file_put_contents($half, '[{"id":"1","handl');
        self::assertSame(0, restore_log_import_kept($this->dir));
        self::assertFileExists($half, 'left alone');
        self::assertFileDoesNotExist($half . '.unreadable');
        self::assertFileDoesNotExist($this->dir . '/audit_log_kept_20261201_100000_0a0b0c0d.json.unreadable');
    }

    public function test_a_failed_insert_still_moves_the_id_sequence_past_the_rows_put_in(): void
    {
        // CodeRabbit/Saul 19/12: row 1 went in with its id, row 2 failed, and the next entry of the log got id 1: duplicate key.
        self::tableMadeByUpdate();
        $file = $this->keptFile([self::row(1, '2026-11-20 09:00:00', 'kept.1'), self::row(2, '2026-11-20 09:00:01', str_repeat('x', 61))]);

        self::assertSame(0, restore_log_import_kept($this->dir));
        self::assertFileExists($file, 'read again at the next login');
        self::assertSame([1 => 'kept.1'], self::log());
        self::exec("INSERT INTO audit_log (brugernavn, handling) VALUES ('login', 'login.ok')");
        self::assertSame([1 => 'kept.1', 2 => 'login.ok'], self::log(), 'the next entry gets a free id');
    }

    public function test_the_kept_files_have_the_restores_own_folder(): void
    {
        self::assertSame(dirname(__DIR__, 3) . '/temp/restore_log/chartest', restore_log_kept_dir('chartest'));
        self::assertSame(dirname(__DIR__, 3) . '/temp/restore_log/x', restore_log_kept_dir('../x'), 'never outside it');
    }

    public function test_a_file_imported_more_than_30_days_ago_is_removed(): void
    {
        self::tableMadeByUpdate();
        $old = $this->dir . '/audit_log_kept_20261001_100000_0a0b0c0d.json.imported';
        $new = $this->dir . '/audit_log_kept_20261201_100000_0a0b0c0d.json.imported';
        file_put_contents($old, '[]');
        file_put_contents($new, '[]');
        touch($old, time() - 31 * 86400);
        touch($new, time() - 29 * 86400);
        $file = $this->keptFile([self::row(1, '2026-11-20 09:00:00', 'kept.1')], '20261001_090000_11111111');
        touch($file, time() - 40 * 86400);   // written long ago, imported now

        self::assertSame(1, restore_log_import_kept($this->dir));
        self::assertFileDoesNotExist($old);
        self::assertFileExists($new);
        self::assertFileExists($file . '.imported', 'the time of a new .imported file is the import');
        self::assertSame(0, restore_log_import_kept($this->dir));
        self::assertFileExists($file . '.imported');
    }

    public function test_mysql_latin1_is_kept_as_windows_1252(): void
    {
        // Codex r5: MySQL's latin1 sends the euro sign as 0x80 and quotation marks as 0x93/0x94 (Windows-1252, as MySQL
        // turns latin1 into utf8mb4). Read as ISO-8859-1 they became the control characters U+0080, U+0093 and U+0094.
        $GLOBALS['db_encode'] = 'LATIN9';
        foreach (['mysqli', 'mysql'] as $type) {
            $GLOBALS['db_type'] = $type;
            self::assertSame('Windows-1252', restore_log_charset());
            $row = self::row(1, '2026-11-20 09:00:00', 'kept.1');
            $row['detaljer'] = "S\xF8ren \x80 \xE6\xF8\xE5 \x93test\x94";
            $file = restore_log_keep_file($this->dir, [$row]);
            self::assertSame('Søren € æøå “test”', json_decode((string) file_get_contents($file), true)[0]['detaljer'], $type);
            self::assertSame([$row], restore_log_rows_recode(json_decode((string) file_get_contents($file), true), 'UTF-8', 'Windows-1252'), 'and back the same bytes');
            unlink($file);
        }
        $GLOBALS['db_type'] = 'postgresql';
        self::assertSame('ISO-8859-15', restore_log_charset());
    }

    public function test_text_the_connection_cannot_hold_is_not_imported_and_goes_in_unchanged_later(): void
    {
        // Codex r5: kept over UTF-8, imported over LATIN9, «🌱» became «?» and the file was marked .imported.
        $row = self::row(1, '2026-11-20 09:00:00', 'kept.1');
        $row['detaljer'] = 'Søren € 🌱';
        $file = restore_log_keep_file($this->dir, [$row]);
        self::tableMadeByUpdate();

        pg_set_client_encoding(self::$conn, 'LATIN9');
        $GLOBALS['db_encode'] = 'LATIN9';
        self::assertSame(0, restore_log_import_kept($this->dir));
        self::assertFileExists($file, 'the file stays');
        self::assertFileDoesNotExist($file . '.imported');
        self::assertSame([], self::log(), 'nothing went in');
        self::assertStringContainsString('cannot hold; nothing imported', $this->serverLog());
        self::assertStringNotContainsString('Søren', $this->serverLog(), 'the rows are not written to the log');

        pg_set_client_encoding(self::$conn, 'UTF8');
        $GLOBALS['db_encode'] = 'UTF8';
        self::assertSame(1, restore_log_import_kept($this->dir));
        self::assertSame('Søren € 🌱', pg_fetch_result(pg_query(self::$conn, "SELECT detaljer FROM audit_log WHERE id = 1"), 0, 0));
        rename($file . '.imported', $file);
        self::assertSame(0, restore_log_import_kept($this->dir), 'and once');
    }
}
