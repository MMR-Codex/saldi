<?php
// tests/characterization/support/run_ret_varenr_page.php
//
// Child-process runner for lager/ret_varenr.php, «Ret varenummer» on the item card (rename an item number, or merge
// the item into another item or a variant with «=<item number or variant barcode>»).
//
// The page is a legacy page script: it starts a session and includes connect/online/std_func at top level, so it
// runs as a child process with the fabricated session CharacterizationEnv seeded in `online`. The runner posts the
// form body the way the browser does and prints the page's HTML on stdout; PHP diagnostics go to stderr.
//
// argv: 1 = session id (must match the seeded online row)
//       2 = form-urlencoded body, e.g. "id=12&varenr=A1&stregkode=&nyt_varenr=%3DV1&submit=Ret"
//
// History:
// 20261225 CL/MMR SST-1287 Created for ItemMergeIntoVariantTest.

if ($argc < 3) {
    fwrite(STDERR, "usage: php run_ret_varenr_page.php <session_id> <body>\n");
    exit(2);
}
error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');
ini_set('error_log', 'php://stderr');

$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['REQUEST_URI'] = '/saldi/lager/ret_varenr.php';
$_SERVER['PHP_SELF'] = '/saldi/lager/ret_varenr.php';
$_SERVER['QUERY_STRING'] = '';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_USER_AGENT'] = 'chartest';
$_GET = array();
parse_str($argv[2], $_POST);
$_REQUEST = $_POST;

ini_set('session.save_path', sys_get_temp_dir());
session_id($argv[1]); // the page's @session_start() picks this id up -> online row matches

chdir(dirname(__DIR__, 3) . '/lager'); // the page uses ../includes/... relative paths
include __DIR__ . '/../../../lager/ret_varenr.php';
