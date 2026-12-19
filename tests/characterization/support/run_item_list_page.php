<?php
// tests/characterization/support/run_item_list_page.php
//
// Child-process runner for the item list pages under Lager > Varer: lager/lister/vareliste.php
// (Vareliste) and lager/lister/styklister.php (Styklister). Both are legacy page scripts: they
// start a session, include connect/online/std_func at top level and print as they go, so they
// cannot be included inside the PHPUnit process. This runner fills $_GET from the query string
// the way the browser's GET does and includes the page with the fabricated session
// CharacterizationEnv seeded in the `online` table. The page's HTML goes to stdout. A fatal error
// ends the process with exit code 255 and its message on stderr (display_errors is off,
// log_errors on), which CharacterizationTestCase::runChild() reports as a crash. Warnings,
// notices and deprecations go to stderr too.
//
// argv: 1 = session id (must match the seeded online row)
//       2 = the page, from the repository root: lager/lister/vareliste.php or
//           lager/lister/styklister.php
//       3 = query string (may be empty)
//
// History:
// 20261219 CL/MMR SST-1182 Created for ItemListVatPriceColumnTest.
// 20261219 CL/MMR SST-1182 (Codex r1) No blanket error handler: diagnostics go to stderr for the test to check.

if ($argc < 4) {
    fwrite(STDERR, "usage: php run_item_list_page.php <session_id> <page> <query string>\n");
    exit(2);
}
$chartestSessionId = $argv[1];
$chartestPage = $argv[2];
$chartestQuery = $argv[3];
if (!in_array($chartestPage, ['lager/lister/vareliste.php', 'lager/lister/styklister.php'], true)) {
    fwrite(STDERR, "unknown page $chartestPage\n");
    exit(2);
}

// Every diagnostic goes to stderr, not stdout (display_errors off, log_errors on, as runChild()
// starts the child), so the HTML stays clean and the test can read the page's warnings.
error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');
ini_set('error_log', '');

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

chdir(dirname(__DIR__, 3) . '/lager/lister'); // the pages use ../../includes/... relative includes

include __DIR__ . '/../../../' . $chartestPage;
