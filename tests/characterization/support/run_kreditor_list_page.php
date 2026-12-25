<?php
// tests/characterization/support/run_kreditor_list_page.php
//
// Child-process runner for the supplier list: kreditor/kreditor.php, the page behind Kreditorer.
//
// It is a legacy page script: it starts a session, includes connect/online/std_func at top level and prints as it
// goes, so it cannot be included inside the PHPUnit process. This runner fills $_GET from the query string the way
// the browser's GET does and includes the page with the fabricated session CharacterizationEnv seeded in the
// `online` table. The page's HTML goes to stdout. A fatal error ends the process with exit code 255 and its
// message on stderr, which CharacterizationTestCase::runChild() reports as a crash.
//
// argv: 1 = session id (must match the seeded online row)
//       2 = the page, from the repository root: kreditor/kreditor.php
//       3 = query string, e.g. "search[kreditor_list][firmanavn]=abc"
//
// History:
// 20261225 CL/MMR Created from run_debitor_list_page.php for the supplier list's search.

if ($argc < 4) {
    fwrite(STDERR, "usage: php run_kreditor_list_page.php <session_id> <page> <query string>\n");
    exit(2);
}
$chartestSessionId = $argv[1];
$chartestPage = $argv[2];
$chartestQuery = $argv[3];
if (!in_array($chartestPage, ['kreditor/kreditor.php'], true)) {
    fwrite(STDERR, "unknown page $chartestPage\n");
    exit(2);
}

error_reporting(E_ALL); // warnings stay visible (doc/ai/convention_testing_error_visibility.md)

$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = "/saldi/$chartestPage" . ($chartestQuery === '' ? '' : '?' . $chartestQuery);
$_SERVER['PHP_SELF'] = "/saldi/$chartestPage";
$_SERVER['SCRIPT_NAME'] = "/saldi/$chartestPage";
$_SERVER['SCRIPT_FILENAME'] = dirname(__DIR__, 3) . "/$chartestPage";
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['SERVER_NAME'] = 'localhost';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_USER_AGENT'] = 'chartest';
parse_str($chartestQuery, $_GET);
$_POST = [];
$_REQUEST = $_GET;

ini_set('session.save_path', sys_get_temp_dir());
session_id($chartestSessionId); // the page's @session_start() picks this id up -> online row matches

chdir(dirname(__DIR__, 3) . '/kreditor'); // the pages use ../includes/... relative includes

include __DIR__ . '/../../../' . $chartestPage;
