<?php
// tests/characterization/support/run_purchase_proposal_page.php
//
// Child-process runner for lager/lister/indkøb.php, the purchase proposal (Lager > Indkøb).
//
// The page is a legacy page script: it starts a session, includes connect/online/std_func at
// top level and prints the grid as it goes, so it cannot be included inside the PHPUnit
// process. This runner fills $_GET from the query string (the grid's search is
// search[indkøb][<field>]=<term>) and includes the page with the fabricated session
// CharacterizationEnv seeded in the `online` table. The page's HTML goes to stdout.
//
// argv: 1 = session id (must match the seeded online row)
//       2 = query string
//
// History:
// 20261221 CL/MMR SST-861 Created for PurchaseProposalSetItemTest.

if ($argc < 3) {
    fwrite(STDERR, "usage: php run_purchase_proposal_page.php <session_id> <query string>\n");
    exit(2);
}
$sessionId = $argv[1];

// Errors and warnings go to stderr, which the test keeps apart from the page's HTML on stdout.
ini_set('display_errors', 'stderr');

$page = 'indk' . "\u{00f8}" . 'b.php';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/saldi/lager/lister/' . rawurlencode($page) . ($argv[2] === '' ? '' : '?' . $argv[2]);
$_SERVER['PHP_SELF'] = '/saldi/lager/lister/' . $page;
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_USER_AGENT'] = 'chartest';

parse_str($argv[2], $_GET);
$_POST = array();
$_REQUEST = $_GET;

ini_set('session.save_path', sys_get_temp_dir());
session_id($sessionId); // the page's @session_start() picks this id up -> online row matches

chdir(dirname(__DIR__, 3) . '/lager/lister'); // the page uses ../../includes/... relative paths

include __DIR__ . '/../../../lager/lister/' . $page;
