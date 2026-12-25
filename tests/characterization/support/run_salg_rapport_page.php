<?php
// tests/characterization/support/run_salg_rapport_page.php
//
// Child-process runner for lager/salg_rapport.php, the report «Salg pr. postnummer» (Rapporter » Varer).
//
// The page is a legacy page script: it starts a session and includes connect/online/std_func at top level, so it
// runs as a child process with the fabricated session CharacterizationEnv seeded in `online`. The runner fills $_GET
// from the query string the way the browser opens the page and prints the page's HTML on stdout; PHP diagnostics go
// to stderr.
//
// argv: 1 = session id (must match the seeded online row)
//       2 = query string (may be empty), e.g. "search[salg_rapport][postnr]=8000"
//
// History:
// 20261225 CL/MMR SST-1273 Created for SalesByPostcodeCurrencyTest.

if ($argc < 3) {
    fwrite(STDERR, "usage: php run_salg_rapport_page.php <session_id> <query string>\n");
    exit(2);
}
error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');
ini_set('error_log', 'php://stderr');

$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/saldi/lager/salg_rapport.php' . ($argv[2] === '' ? '' : '?' . $argv[2]);
$_SERVER['PHP_SELF'] = '/saldi/lager/salg_rapport.php';
$_SERVER['QUERY_STRING'] = $argv[2];
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_USER_AGENT'] = 'chartest';
parse_str($argv[2], $_GET);
$_POST = array();
$_REQUEST = $_GET;

ini_set('session.save_path', sys_get_temp_dir());
session_id($argv[1]); // the page's @session_start() picks this id up -> online row matches

chdir(dirname(__DIR__, 3) . '/lager'); // the page uses ../includes/... relative paths
include __DIR__ . '/../../../lager/salg_rapport.php';
