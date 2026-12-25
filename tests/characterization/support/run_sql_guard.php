<?php
// tests/characterization/support/run_sql_guard.php
//
// Child runner for the SQL guard in includes/db_query.php (injecttjek()): a query with a semicolon outside quotes
// is refused, logged, the session is ended and the browser is sent to the login page. A page script runs it from
// its own folder, so this runner logs in with a seeded online row and sends one such query from debitor/.
//
// argv: 1 = session id (an online row in the master database)
// The output is what the page would print. CHARTEST_GUARD_PASSED is printed only if the guard let the query through.
//
// History:
// 20261225 CL/MMR SST-1294 Created for SqlGuardSessionEndTest.

if ($argc !== 2) {
    fwrite(STDERR, "usage: php run_sql_guard.php <session_id>\n");
    exit(2);
}
$sessionId = $argv[1];

$_SERVER['REQUEST_URI'] = '/saldi/debitor/rapport.php';
$_SERVER['PHP_SELF'] = '/saldi/debitor/rapport.php';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['HTTP_USER_AGENT'] = 'chartest';

ini_set('session.save_path', sys_get_temp_dir());
session_id($sessionId);

chdir(dirname(__DIR__, 3) . '/debitor'); // a page script's folder: the guard includes ../includes/connect.php
@session_start(); // as a page script starts
$s_id = session_id();
include __DIR__ . '/../../../includes/connect.php';
include __DIR__ . '/../../../includes/online.php';
include __DIR__ . '/../../../includes/std_func.php';

db_select("select id from adresser where id = 0; select 1", __FILE__ . " linje " . __LINE__);
fwrite(STDOUT, "\nCHARTEST_GUARD_PASSED\n");
