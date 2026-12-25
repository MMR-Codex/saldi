<?php
// tests/characterization/support/run_ret_valutadiff_page.php
//
// Child-process runner for RetValutadiffApostropheTest: opens Kontokort > «Reguler valutadiff» (includes/ret_valutadiff.php)
// for one open item, as the confirmation's OK (a POST with godkend) or as the confirmation page itself (a GET).
//
// The page is a legacy page script (session, top-level includes, prints as it goes), so it runs here, not in the PHPUnit
// process, with the fabricated session CharacterizationEnv seeded in the `online` table. The page's HTML goes to stdout,
// PHP diagnostics to stderr as «chartest-diagnostic: ...».
//
// argv: 1 = session id (must match the seeded online row)
//       2 = query string, e.g. "post_id=5&valuta=EUR&diff=50&retur=../includes/kontokort.php"
//       3 = "ok" for the confirmation's OK (POST godkend), "show" for the confirmation page (GET)
//
// History:
// 20261225 CL/MMR SST-1334 Created.

if ($argc < 4) {
    fwrite(STDERR, "usage: php run_ret_valutadiff_page.php <session_id> <query string> <ok|show>\n");
    exit(2);
}
$chartestSessionId = $argv[1];
$chartestQuery = $argv[2];
$chartestOk = $argv[3] === 'ok';
$chartestPage = 'includes/ret_valutadiff.php';

error_reporting(E_ALL);
set_error_handler(static function (int $errno, string $errstr, string $errfile, int $errline): bool {
    fwrite(STDERR, "chartest-diagnostic: $errstr in " . basename($errfile) . ":$errline\n");
    return true;
});

$_SERVER['REQUEST_METHOD'] = $chartestOk ? 'POST' : 'GET';
$_SERVER['REQUEST_URI'] = "/saldi/$chartestPage?" . $chartestQuery;
$_SERVER['PHP_SELF'] = "/saldi/$chartestPage";
$_SERVER['SCRIPT_NAME'] = "/saldi/$chartestPage";
$_SERVER['SCRIPT_FILENAME'] = dirname(__DIR__, 3) . "/$chartestPage";
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['SERVER_NAME'] = 'localhost';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_USER_AGENT'] = 'chartest';
parse_str($chartestQuery, $_GET);
$_POST = $chartestOk ? ['godkend' => 'OK'] : [];
$_REQUEST = array_merge($_GET, $_POST);
$_COOKIE = [];

ini_set('session.save_path', sys_get_temp_dir());
session_id($chartestSessionId); // the page's @session_start() picks this id up -> online row matches

chdir(dirname(__DIR__, 3) . '/includes'); // the page uses ../includes/... relative includes

include __DIR__ . '/../../../' . $chartestPage;
