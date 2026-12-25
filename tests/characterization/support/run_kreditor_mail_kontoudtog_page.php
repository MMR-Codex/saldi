<?php
// tests/characterization/support/run_kreditor_mail_kontoudtog_page.php
//
// Child-process runner for kreditor/mail_kontoudtog.php, the supplier
// statement page that Kreditor -> Rapporter and a creditor's Kontokort open
// (Mail kontoudtog).
//
// The page is a legacy page script: it starts a session, includes
// connect/online/std_func at top level and prints HTML, so it cannot be
// included inside the PHPUnit process. This runner opens it the way the
// account list does, a GET with kontoliste/kontoantal and the date range,
// with a fabricated session that CharacterizationEnv has seeded in `online`.
//
// argv: 1 = session id (must match the seeded online row)
//       2 = query string, e.g. "kontoliste=12&kontoantal=1&dato_til=31-12-2026"
//
// The page's output goes to stdout, followed by CHARTEST_PAGE_DONE if the
// include ran to completion.
//
// History:
// 20261225 CL/MMR SST-1278 Created for CreditorStatementMailTest.

if ($argc < 3) {
    fwrite(STDERR, "usage: php run_kreditor_mail_kontoudtog_page.php <session_id> <query string>\n");
    exit(2);
}
$sessionId = $argv[1];

error_reporting(E_ALL); // warnings stay visible (doc/ai/convention_testing_error_visibility.md)

$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/saldi/kreditor/mail_kontoudtog.php?' . $argv[2];
$_SERVER['PHP_SELF'] = '/saldi/kreditor/mail_kontoudtog.php';
$_SERVER['QUERY_STRING'] = $argv[2];
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_USER_AGENT'] = 'chartest';

parse_str($argv[2], $_GET);
$_POST = array();
$_REQUEST = $_GET;

ini_set('session.save_path', sys_get_temp_dir());
session_id($sessionId); // the page's @session_start() picks this id up -> online row matches

chdir(dirname(__DIR__, 3) . '/kreditor'); // the page uses ../includes/... relative includes

ob_start();
include __DIR__ . '/../../../kreditor/mail_kontoudtog.php';
$pageOutput = ob_get_clean();
fwrite(STDOUT, $pageOutput . "\n");

fwrite(STDOUT, "CHARTEST_PAGE_DONE\n");
