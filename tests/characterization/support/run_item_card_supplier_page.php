<?php
// tests/characterization/support/run_item_card_supplier_page.php
//
// Child-process runner for lager/varekort.php, the item card, as PurchaseProposalSetItemTest
// opens it: a GET of the card (?id=...), the link a supplier lookup row follows
// (?id=...&konto_id=...), and a POST of the card's form (Gem, Leverandøropslag).
//
// varekort.php is a legacy page script that starts a session, includes connect/online at top
// level and prints as it goes, so it runs in its own process with the fabricated session
// CharacterizationEnv seeded in the `online` table. The page's HTML goes to stdout.
//
// argv: 1 = session id (must match the seeded online row)
//       2 = query string, e.g. "id=12"
//       3 = post string (optional)
//
// History:
// 20261221 CL/MMR SST-861 Created for PurchaseProposalSetItemTest.

if ($argc < 3) {
    fwrite(STDERR, "usage: php run_item_card_supplier_page.php <session_id> <query string> [post string]\n");
    exit(2);
}
$sessionId = $argv[1];
$post = $argv[3] ?? null;

// Errors and warnings go to stderr, which the test keeps apart from the page's HTML on stdout.
ini_set('display_errors', 'stderr');

$_SERVER['REQUEST_METHOD'] = $post === null ? 'GET' : 'POST';
$_SERVER['REQUEST_URI'] = '/saldi/lager/varekort.php' . ($argv[2] === '' ? '' : '?' . $argv[2]);
$_SERVER['PHP_SELF'] = '/saldi/lager/varekort.php';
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

chdir(dirname(__DIR__, 3) . '/lager'); // the page uses ../includes/... relative paths

include __DIR__ . '/../../../lager/varekort.php';
