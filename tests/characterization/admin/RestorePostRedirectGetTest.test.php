<?php
// tests/characterization/admin/RestorePostRedirectGetTest.test.php
//
// SST-1098: Indlæs sikkerhedskopi (admin/restore.php) follows Post/Redirect/Get.
//
// Before: every POST (upload, Gendan, Afbryd, the MySQL migration) was handled
// after the page head and menu had been sent, and the answer to the POST was the
// rendered page (HTTP 200), so a reload could send the POST again.
//
// Pins:
// 1. A POST is answered with 303 and no page; its message is shown once by the
//    GET that follows (an expired form, Afbryd).
// 2. The confirmation of a pending upload is shown on the GET with pending=1,
//    also after a reload; a confirmation refused for the missing checkbox comes
//    back there with its message and the reason typed in the admin panel. The
//    GET without pending=1 shows the upload form, as before.
// 3. The MySQL migration answers with 303 too: without the ledger's own backup it is
//    refused with a message on the GET (it ended in die() before), as is a wrong password;
//    a DROP DATABASE PostgreSQL refuses stops it with the ledger as it was.
// 4. The result a restore that ran left in the session is shown on
//    restore.php?restore_result=<key> without a login (the restore logged the
//    ledger out), again on a reload; an unknown or expired key gets 303.
//
// The page runs as a child process (support/run_admin_page.php) through the
// admin panel's path (?db=<class tenant>), with a session seeded in the master
// database's `online` table. The session's data between requests is PHP's own
// session file in sys_get_temp_dir(), the runner's save path; the pending
// upload and the kept result are put there by a small PHP child. No restore is
// run and no database is dropped.
//
// Requires the docker-compose stack (or SALDI_CHAR_* for a host install) -
// skips cleanly otherwise.
//
// History:
// 20261220 CL/MMR Created (SST-1098).

require_once __DIR__ . '/../support/CharacterizationTestCase.php';
require_once __DIR__ . '/../../TestCredentials.php';

final class RestorePostRedirectGetTest extends CharacterizationTestCase
{
    private const EXPIRED_TEXT = 'Formularen er udløbet. Hent siden igen, og prøv igen.';
    private const CANCELLED_TEXT = 'Gendannelsen er afbrudt. Intet er ændret.';
    private const CHECKBOX_TEXT = 'Sæt flueben for at bekræfte, at regnskabet må overskrives.';

    private string $sessionId = '';
    private string $user = '';
    private ?int $userId = null;
    /** @var list<string> pending work folders made by the test */
    private array $dirs = [];

    protected function setUp(): void
    {
        $hex = bin2hex(random_bytes(11));
        $this->sessionId = 'sst1098' . $hex;
        $this->user = 'sst1098_' . $hex;
        $master = CharacterizationEnv::connect(CharacterizationEnv::masterDb());
        try {
            $this->userId = (int) CharacterizationEnv::one(
                $master,
                "INSERT INTO brugere (brugernavn, kode, rettigheder) VALUES ($1, $2, 'on,on,on,*') RETURNING id",
                [$this->user, md5(TestCredentials::password('restore_prg'))]
            )['id'];
            CharacterizationEnv::rows(
                $master,
                'INSERT INTO online (session_id, brugernavn, db, dbuser, rettigheder, regnskabsaar, logtime, language_id)
                 VALUES ($1, $2, $3, $4, $5, 0, $6, 1)',
                [$this->sessionId, $this->user, CharacterizationEnv::masterDb(), CharacterizationEnv::pgUser(), '', (string) time()]
            );
        } finally {
            pg_close($master);
        }
    }

    protected function tearDown(): void
    {
        $master = CharacterizationEnv::connect(CharacterizationEnv::masterDb());
        try {
            CharacterizationEnv::rows($master, 'DELETE FROM online WHERE session_id = $1', [$this->sessionId]);
            if ($this->userId !== null) {
                CharacterizationEnv::rows($master, 'DELETE FROM brugere WHERE id = $1 AND brugernavn = $2', [$this->userId, $this->user]);
            }
        } finally {
            pg_close($master);
        }
        foreach ($this->dirs as $dir) {
            self::removeIfThere(["$dir/temp/upload.sql"], ["$dir/temp", $dir]); // Afbryd may have removed the folder already
        }
        self::removeIfThere([sys_get_temp_dir() . '/sess_' . $this->sessionId], []);
    }

    /**
     * Removes the test's files, then its folders, that are still there; a removal that fails is reported, not hidden.
     *
     * @param list<string> $files
     * @param list<string> $dirs innermost first
     */
    private static function removeIfThere(array $files, array $dirs): void
    {
        clearstatcache();
        foreach ($files as $f) {
            if (is_file($f) || is_link($f)) {
                unlink($f);
            }
        }
        foreach ($dirs as $d) {
            if (is_dir($d)) {
                rmdir($d);
            }
        }
    }

    /**
     * One request to restore.php. A 303 (restore_redirect()) and a refusal close every output buffer, the runner's too;
     * what they print comes before the runner's JSON line and is put in front of the buffered html here.
     *
     * @return array{status:int, html:string, warnings:list<string>}
     */
    private function page(string $query, string $body = ''): array
    {
        $res = self::runChild('run_admin_page.php', ['restore.php', $query, $body, $this->sessionId]);
        $out = rtrim($res['stdout']);
        $cut = strrpos($out, "\n");
        $json = json_decode($cut === false ? $out : substr($out, $cut + 1), true);
        $this->assertIsArray($json, "run_admin_page.php must emit JSON on its last stdout line.\nstdout: {$res['stdout']}\nstderr: {$res['stderr']}");
        $json['html'] = ($cut === false ? '' : substr($out, 0, $cut)) . $json['html'];
        $this->assertSame([], $json['warnings'], 'restore.php raised no PHP warning');
        return $json;
    }

    private function dbQuery(string $extra = ''): string
    {
        return 'db=' . rawurlencode(CharacterizationEnv::testDb()) . $extra;
    }

    /** Opens the page once and returns the CSRF token it put in the session. */
    private function csrf(): string
    {
        $res = $this->page($this->dbQuery());
        $this->assertSame(200, $res['status']);
        $this->assertSame(1, preg_match("/name=[\"']csrf_token[\"'] value=[\"']([0-9a-f]{64})[\"']/", $res['html'], $m), 'the page has its CSRF token');
        return $m[1];
    }

    /**
     * Merges $values into the session's data, as PHP stores it between the runner's requests.
     *
     * @param array<string, mixed> $values
     */
    private function sessionMerge(array $values): void
    {
        $code = 'ini_set("session.save_path", sys_get_temp_dir()); ini_set("session.use_cookies", "0"); session_id($argv[1]); session_start();'
            . ' $_SESSION = array_replace_recursive($_SESSION, json_decode($argv[2], true)); session_write_close();';
        $proc = proc_open([PHP_BINARY, '-r', $code, $this->sessionId, json_encode($values)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($proc);
        $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $this->assertSame(0, proc_close($proc), "the session could be written: $out");
    }

    /**
     * A pending upload of the class tenant, as restore_handle_upload() keeps it: a work folder in the system temp folder
     * and the session entry with its single-use token.
     *
     * @return array{token:string, dir:string}
     */
    private function plantPending(): array
    {
        $db = CharacterizationEnv::testDb();
        $dir = realpath(sys_get_temp_dir()) . '/saldi_restore_' . preg_replace('/[^A-Za-z0-9_]/', '', $db) . '_' . bin2hex(random_bytes(16));
        $this->assertTrue(mkdir("$dir/temp", 0700, true));
        chmod($dir, 0700);
        $this->dirs[] = $dir;
        $file = "$dir/temp/upload.sql";
        file_put_contents($file, "-- not run\n");
        $token = bin2hex(random_bytes(16));
        $this->sessionMerge(['restore_pending' => [$db => [
            'token' => $token, 'dir' => $dir, 'file' => $file, 'encode' => 'UTF8', 'dbtype' => 'postgresql', 'kind' => 'postgresql',
            'info' => true, 'backupnavn' => 'Testfirma SST1098', 'backupdate' => '20261220-1200', 'backupver' => '5.1.1',
            'backupdb' => $db, 'name' => 'test.sdat', 'size' => 1024, 'created' => time(), 'user' => 'admin:' . $this->user,
        ]]]);
        return ['token' => $token, 'dir' => $dir];
    }

    public function test_an_expired_form_is_answered_with_303_and_its_message_shows_once_on_the_get(): void
    {
        $this->csrf();
        $post = $this->page($this->dbQuery(), 'restore_upload=1&csrf_token=' . str_repeat('0', 64));
        $this->assertSame(303, $post['status'], 'the POST is answered with a redirect, not the page');
        $this->assertStringNotContainsString(self::EXPIRED_TEXT, $post['html'], 'the POST sends no page');

        $get = $this->page($this->dbQuery());
        $this->assertSame(200, $get['status']);
        $this->assertStringContainsString(self::EXPIRED_TEXT, $get['html'], 'the GET after the POST shows its message');
        $this->assertStringContainsString('NAME="uploadedfile"', $get['html'], 'with the upload form, as before');

        $reload = $this->page($this->dbQuery());
        $this->assertStringNotContainsString(self::EXPIRED_TEXT, $reload['html'], 'a reload shows the message no more');
    }

    public function test_cancel_is_answered_with_303_and_the_get_says_nothing_was_changed(): void
    {
        $csrf = $this->csrf();
        $post = $this->page($this->dbQuery(), 'restore_cancel=1&csrf_token=' . $csrf);
        $this->assertSame(303, $post['status']);
        $get = $this->page($this->dbQuery());
        $this->assertStringContainsString(self::CANCELLED_TEXT, $get['html']);
    }

    public function test_a_pending_upload_is_confirmed_on_the_get_with_pending_1_and_a_refused_confirmation_comes_back_there(): void
    {
        $csrf = $this->csrf();
        $pending = $this->plantPending();

        $plain = $this->page($this->dbQuery());
        $this->assertStringNotContainsString('restore-confirm', $plain['html'], 'the page without pending=1 shows the upload form, as before');
        $this->assertStringContainsString('NAME="uploadedfile"', $plain['html']);

        foreach (['0', '2', 'no'] as $other) {
            $this->assertStringNotContainsString('restore-confirm', $this->page($this->dbQuery('&pending=' . $other))['html'], "pending=$other is not the GET after an upload");
        }

        $confirm = $this->page($this->dbQuery('&pending=1'));
        $this->assertSame(200, $confirm['status']);
        $this->assertStringContainsString('restore-confirm', $confirm['html'], 'the GET after an upload shows the confirmation');
        $this->assertStringContainsString($pending['token'], $confirm['html'], 'with the pending upload\'s token');
        $this->assertStringContainsString('Testfirma SST1098', $confirm['html'], 'and the backup\'s company');

        $refused = $this->page($this->dbQuery(), 'restore_confirm=1&restore_token=' . $pending['token'] . '&restore_reason=' . rawurlencode('Kundens ønske SST1098') . '&csrf_token=' . $csrf);
        $this->assertSame(303, $refused['status'], 'Gendan without the checkbox is answered with a redirect');
        $this->assertDirectoryExists($pending['dir'], 'nothing is restored and the upload stays');

        $back = $this->page($this->dbQuery('&pending=1'));
        $this->assertStringContainsString(self::CHECKBOX_TEXT, $back['html'], 'the refusal\'s message');
        $this->assertStringContainsString('restore-confirm', $back['html'], 'on the confirmation');
        $this->assertStringContainsString('Kundens ønske SST1098', $back['html'], 'with the reason that was typed');

        $reload = $this->page($this->dbQuery('&pending=1'));
        $this->assertStringContainsString('restore-confirm', $reload['html'], 'a reload shows the confirmation again');
        $this->assertStringNotContainsString(self::CHECKBOX_TEXT, $reload['html'], 'without the message');

        $cancel = $this->page($this->dbQuery(), 'restore_cancel=1&restore_token=' . $pending['token'] . '&csrf_token=' . $csrf);
        $this->assertSame(303, $cancel['status']);
        clearstatcache(); // the folder was stat'ed by this process while it existed
        $this->assertDirectoryDoesNotExist($pending['dir'], 'Afbryd removes the pending upload');
        $after = $this->page($this->dbQuery('&pending=1'));
        $this->assertStringNotContainsString('restore-confirm', $after['html'], 'no confirmation once the upload is gone');
        $this->assertStringContainsString(self::CANCELLED_TEXT, $after['html']);
    }

    public function test_a_kept_restore_result_is_shown_without_a_login_and_an_unknown_or_expired_key_is_redirected(): void
    {
        $key = bin2hex(random_bytes(16));
        $old = bin2hex(random_bytes(16));
        $this->sessionMerge(['restore_result' => [
            $key => ['html' => "<tr><td>SST1098 restore result</td></tr></tbody></table>", 'charset' => 'UTF-8', 'title' => 'Indlæs sikkerhedskopi', 'created' => time()],
            $old => ['html' => "<tr><td>SST1098 old result</td></tr></tbody></table>", 'charset' => 'UTF-8', 'title' => 'Indlæs sikkerhedskopi', 'created' => time() - 3600],
        ]]);
        // the restore logged the ledger out: no online row for the session
        $master = CharacterizationEnv::connect(CharacterizationEnv::masterDb());
        try {
            CharacterizationEnv::rows($master, 'DELETE FROM online WHERE session_id = $1', [$this->sessionId]);
        } finally {
            pg_close($master);
        }

        $shown = $this->page('restore_result=' . $key);
        $this->assertSame(200, $shown['status']);
        $this->assertStringContainsString('SST1098 restore result', $shown['html'], 'the kept result is shown without a login');
        $again = $this->page('restore_result=' . $key);
        $this->assertStringContainsString('SST1098 restore result', $again['html'], 'a reload shows it again');

        $expired = $this->page('restore_result=' . $old);
        $this->assertSame(303, $expired['status'], 'an expired result is not shown');
        $this->assertStringNotContainsString('SST1098 old result', $expired['html']);
        $unknown = $this->page('restore_result=' . bin2hex(random_bytes(16)));
        $this->assertSame(303, $unknown['status'], 'an unknown key goes back to the page');
        $bad = $this->page('restore_result[]=x');
        $this->assertSame(303, $bad['status'], 'a key that is not a string too, without a warning');
    }
    public function test_a_migration_without_the_ledgers_backup_is_refused_with_303_and_nothing_changes(): void
    {
        $csrf = $this->csrf();
        $this->assertDirectoryDoesNotExist(dirname(__DIR__, 3) . '/temp/backup/' . CharacterizationEnv::testDb(), 'the class tenant has no backup');
        $body = http_build_query([
            'migrate' => '1', 'csrf_token' => $csrf, 'confirm_restore' => '1', 'password' => TestCredentials::password('restore_prg'),
            'mysql_db' => 'sst1098', 'mysql_user' => 'sst1098', 'mysql_pass' => 'x',
        ]);
        $post = $this->page($this->dbQuery(), $body);
        $this->assertSame(303, $post['status'], 'the migration POST is answered with a redirect, not a page that ends in die()');
        $this->assertStringNotContainsString('DEBUG', $post['html']);

        $get = $this->page($this->dbQuery());
        $this->assertStringContainsString('Tag først en sikkerhedskopi af regnskabet. Intet er ændret.', $get['html']);
        $reload = $this->page($this->dbQuery());
        $this->assertStringNotContainsString('Tag først en sikkerhedskopi af regnskabet. Intet er ændret.', $reload['html'], 'a reload does nothing again');

        $master = CharacterizationEnv::connect(CharacterizationEnv::masterDb());
        try {
            $this->assertNotNull(CharacterizationEnv::one($master, 'SELECT 1 AS x FROM pg_database WHERE datname = $1', [CharacterizationEnv::testDb()]), 'the ledger is untouched');
        } finally {
            pg_close($master);
        }

        $wrong = $this->page($this->dbQuery(), http_build_query(['migrate' => '1', 'csrf_token' => $csrf, 'confirm_restore' => '1', 'password' => 'wrong', 'mysql_db' => 'sst1098', 'mysql_user' => 'sst1098']));
        $this->assertSame(303, $wrong['status']);
        $this->assertStringContainsString('Forkert adgangskode - intet er ændret.', $this->page($this->dbQuery())['html']);
    }
    /**
     * A DROP DATABASE that PostgreSQL refuses stops the MySQL migration with the ledger as it was and $replaced false, so the
     * page does not say the ledger was deleted (Codex r2). Runs migrateMySQLToPostgreSQL() and its two helpers, lifted from admin/restore.php, in
     * a child process with MySQL test doubles (the mysqli extension's functions disabled there), a mysql command that only
     * reads its input, and a maintenance connection made read-only by the doubles, against a database of its own.
     */
    public function test_a_refused_drop_stops_the_migration_with_the_ledger_as_it_was(): void
    {
        $page = (string) file_get_contents(dirname(__DIR__, 3) . '/admin/restore.php');
        $source = '';
        foreach (['restore_pg_command', 'restore_migration_backup', 'migrateMySQLToPostgreSQL'] as $name) {
            $start = strpos($page, "\nfunction $name(");
            $end = $start === false ? false : strpos($page, "\n}\n", $start);
            $this->assertNotFalse($end, "$name() is in admin/restore.php");
            $source .= substr($page, $start, $end + 3 - $start);
        }
        $db = 'sst1098_drop_' . bin2hex(random_bytes(4));
        $root = sys_get_temp_dir() . '/sst1098_' . bin2hex(random_bytes(8));
        mkdir("$root/admin", 0700, true);
        mkdir("$root/bin", 0700);
        mkdir("$root/temp/backup/$db", 0700, true);
        touch("$root/temp/backup/$db/{$db}_20261220.sdat");
        file_put_contents("$root/bin/mysql", "#!/bin/sh\ncat > /dev/null\nexit 0\n");
        chmod("$root/bin/mysql", 0700);
        $child = <<<'PHP'
<?php
function mysqli_connect($h, $u, $p) { return new stdClass(); }
function mysqli_query($c, $q) { return true; }
function mysqli_num_rows($r) { return 1; }
function mysqli_close($c) { putenv('PGOPTIONS=-c default_transaction_read_only=on'); return true; } // the maintenance connection comes next
PHP;
        $child .= "\n" . $source . "\n" . <<<'PHP'
$replaced = null; $error = '';
try {
    migrateMySQLToPostgreSQL($argv[1], $argv[2], (string) getenv('SST1098_PGPASS'), $argv[3], '127.0.0.1', 'u', 'p', 'm', '/dev/null', $replaced);
} catch (Throwable $e) { $error = $e->getMessage(); }
echo json_encode(['replaced' => $replaced, 'error' => $error]);
PHP;
        file_put_contents("$root/child.php", $child);
        $master = CharacterizationEnv::connect(CharacterizationEnv::masterDb());
        try {
            pg_query($master, 'CREATE DATABASE ' . pg_escape_identifier($master, $db));
            pg_close(CharacterizationEnv::connect($db)); // reachable
            $c = CharacterizationEnv::connect($db);
            pg_query($c, 'CREATE TABLE sst1098_kept (x int)');
            pg_close($c);
            $env = getenv();
            $env['PATH'] = "$root/bin:" . (string) getenv('PATH');
            $env['SST1098_PGPASS'] = CharacterizationEnv::pgPass(); // not on the command line
            // where the mysqli extension is loaded, its four functions are disabled in the child only, so the doubles can
            // be declared (PHP 8 drops disabled functions from the function table)
            $proc = proc_open([PHP_BINARY, '-d', 'disable_functions=mysqli_connect,mysqli_query,mysqli_num_rows,mysqli_close', "$root/child.php", CharacterizationEnv::pgHost(), CharacterizationEnv::pgUser(), $db],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, "$root/admin", $env);
            $this->assertIsResource($proc);
            $out = stream_get_contents($pipes[1]);
            $err = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($proc);
            $res = json_decode((string) $out, true);
            $this->assertIsArray($res, "child output: $out $err");
            $this->assertStringContainsString('DROP DATABASE refused', $res['error']);
            $this->assertFalse($res['replaced'], 'the ledger was not replaced');
            $c = CharacterizationEnv::connect($db);
            $this->assertNotNull(CharacterizationEnv::one($c, "SELECT 1 AS x FROM pg_tables WHERE tablename = 'sst1098_kept'"), 'the ledger\'s data is still there');
            pg_close($c);
        } finally {
            pg_query($master, 'DROP DATABASE IF EXISTS ' . pg_escape_identifier($master, $db) . ' WITH (FORCE)');
            pg_close($master);
            self::removeIfThere(
                ["$root/temp/backup/$db/{$db}_20261220.sdat", "$root/bin/mysql", "$root/child.php"],
                ["$root/temp/backup/$db", "$root/temp/backup", "$root/temp", "$root/bin", "$root/admin", $root]
            );
        }
    }
}
