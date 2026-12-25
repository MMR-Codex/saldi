<?php
// tests/characterization/support/run_sql_guard.php
//
// Child runner for the SQL guard in includes/db_query.php (injecttjek()): a query with a semicolon outside quotes
// is refused, logged, the session is ended and the browser is sent to the login page. A page script runs it from
// its own folder, so this runner logs in with a seeded online row and sends one such query from the given folder.
//
// argv: 1 = session id (an online row in the master database)
//       2 = the page's folder below the installation, e.g. "debitor" or "debitor/pos_ordre_includes"
// The output is what the page would print. CHARTEST_GUARD_PASSED is printed only if the guard let the query through.
//
// History:
// 20261225 CL/MMR SST-1294 Created for SqlGuardSessionEndTest.

if ($argc !== 3 || !preg_match('#^[a-z_]+(/[a-z_]+)*$#', $argv[2])) {
    fwrite(STDERR, "usage: php run_sql_guard.php <session_id> <folder>\n");
    exit(2);
}
$sessionId = $argv[1];
$folder = $argv[2];

$_SERVER['REQUEST_URI'] = "/saldi/$folder/page.php";
$_SERVER['PHP_SELF'] = "/saldi/$folder/page.php";
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['HTTP_USER_AGENT'] = 'chartest';

ini_set('session.save_path', sys_get_temp_dir());
session_id($sessionId);

chdir(dirname(__DIR__, 3) . '/' . $folder); // the page's folder: connect.php checks its relative includes from here
if (!session_start()) { // as a page script starts
    fwrite(STDERR, "session_start failed\n");
    exit(3);
}
$s_id = session_id();
include __DIR__ . '/../../../includes/connect.php';
include __DIR__ . '/../../../includes/online.php';
include __DIR__ . '/../../../includes/std_func.php';

db_select("select id from adresser where id = 0; select 1", __FILE__ . " linje " . __LINE__);
fwrite(STDOUT, "\nCHARTEST_GUARD_PASSED\n");
