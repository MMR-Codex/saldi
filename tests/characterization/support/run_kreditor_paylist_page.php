<?php
// tests/characterization/support/run_kreditor_paylist_page.php
//
// Child-process runner for the supplier payment list (kreditor/betalinger.php), driven the way the browser
// does it: GET liste_id plus an optional POST body (for instance find=unpaid, the «Ubetalte» choice).
// The page starts a session, includes connect/online/std_func at top level and prints HTML, so it cannot run
// inside the PHPUnit process. The page's output goes to stdout, followed by CHARTEST_PAGE_DONE when the
// include ran to completion.
//
// argv: 1 = session id (must match the seeded online row)
//       2 = query string, e.g. liste_id=5
//       3 = optional POST body, e.g. find=unpaid
//
// History:
// 20261225 CL/MMR Created for the payment dates of «Ubetalte» on a supplier payment list.

if ($argc < 3) {
    fwrite(STDERR, "usage: php run_kreditor_paylist_page.php <session_id> <query string> [post string]\n");
    exit(2);
}
$sessionId = $argv[1];
$post = $argv[3] ?? null;

error_reporting(E_ALL); // warnings stay visible (doc/ai/convention_testing_error_visibility.md); the assertions read the database

$_SERVER['REQUEST_METHOD'] = $post === null ? 'GET' : 'POST';
$_SERVER['REQUEST_URI'] = '/saldi/kreditor/betalinger.php' . ($argv[2] === '' ? '' : '?' . $argv[2]);
$_SERVER['PHP_SELF'] = '/saldi/kreditor/betalinger.php';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_USER_AGENT'] = 'chartest';

parse_str($argv[2], $_GET);
$_POST = array();
if ($post !== null) {
    parse_str($post, $_POST);
}
$_REQUEST = array_merge($_GET, $_POST);

ini_set('session.save_path', sys_get_temp_dir());
session_id($sessionId); // the page's @session_start() picks this id up -> online row matches

chdir(dirname(__DIR__, 3) . '/kreditor'); // the page uses ../includes/... relative includes

ob_start();
include __DIR__ . '/../../../kreditor/betalinger.php';
$pageOutput = ob_get_clean();
fwrite(STDOUT, $pageOutput . "\n");

fwrite(STDOUT, "CHARTEST_PAGE_DONE\n");
