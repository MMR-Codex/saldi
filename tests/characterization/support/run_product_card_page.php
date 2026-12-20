<?php
// tests/characterization/support/run_product_card_page.php
//
// Child-process runner for lager/varekort.php, the item card.
//
// varekort.php is a legacy page script: it starts a session, includes connect/online/std_func at top level and
// prints as it goes, so it cannot be included inside the PHPUnit process. This runner fills $_GET from the query
// string, and $_POST from the post string when there is one, the way the browser does when the card is opened (a
// GET) and saved (a POST). It includes the page with the fabricated session CharacterizationEnv seeded in the
// `online` table. The page's HTML goes to stdout.
//
// argv: 1 = session id (must match the seeded online row)
//       2 = query string, e.g. "id=12"
//       3 = post string (optional), e.g. "id=12&saveItem=Gem&ny_lagerbeh%5B1%5D=4"
//
// History:
// 20261220 CL/MMR SST-1205 Created for ProductCardStockFieldTest.
//                 PHP diagnostics go to stderr, apart from the page's HTML on stdout.

if ($argc < 3) {
    fwrite(STDERR, "usage: php run_product_card_page.php <session_id> <query string> [post string]\n");
    exit(2);
}
$sessionId = $argv[1];
$post = $argv[3] ?? null;

// Every PHP diagnostic goes to stderr, not into the page's HTML, so a test can read the form and still see warnings
error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');
ini_set('error_log', 'php://stderr');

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
