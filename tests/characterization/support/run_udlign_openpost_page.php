<?php
// tests/characterization/support/run_udlign_openpost_page.php
//
// Child-process runner for includes/udlign_openpost.php, the page behind the
// Udlign link on a debtor's or creditor's open posts.
//
// The page is a legacy page script: it starts a session, includes
// connect/online/std_func at top level, prints HTML and exit()s when a write
// fails, so it cannot be included inside the PHPUnit process. This runner fills
// $_GET/$_POST the way the browser does and includes the page with a fabricated
// session that CharacterizationEnv has seeded in the `online` table.
//
// argv: 1 = session id (must match the seeded online row)
//       2 = JSON object {"get": {...}, "post": {...}}
//       3 = optional: the installation's charset, e.g. "LATIN9", to run the
//           page as on such an installation (support/ConnectEncodingStream.php)
//
// The page's output goes to stdout, followed by CHARTEST_PAGE_DONE if the
// include ran to completion.
//
// History:
// 20261225 CL/MMR SST-1276 Created for OpenpostSplitPaymentTest.
// 20261225 CL/MMR SST-1276 A third argument runs the page as on a LATIN9 installation (Codex round 1).

if ($argc < 3) {
    fwrite(STDERR, "usage: php run_udlign_openpost_page.php <session_id> <request json>\n");
    exit(2);
}
$sessionId = $argv[1];
$request = json_decode($argv[2], true);
if (!is_array($request)) {
    fwrite(STDERR, "the request must be a JSON object\n");
    exit(2);
}

error_reporting(E_ALL); // warnings stay visible (doc/ai/convention_testing_error_visibility.md); the assertions read the database

$_SERVER['REQUEST_METHOD'] = isset($request['post']) && $request['post'] ? 'POST' : 'GET';
$_SERVER['REQUEST_URI'] = '/saldi/includes/udlign_openpost.php';
$_SERVER['PHP_SELF'] = '/saldi/includes/udlign_openpost.php';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_USER_AGENT'] = 'chartest';

$_GET = isset($request['get']) && is_array($request['get']) ? $request['get'] : array();
$_POST = isset($request['post']) && is_array($request['post']) ? $request['post'] : array();
$_REQUEST = array_merge($_GET, $_POST);

if (($argv[3] ?? '') !== '') {
    require_once __DIR__ . '/ConnectEncodingStream.php';
    ConnectEncodingStream::register(dirname(__DIR__, 3) . '/includes/connect.php', $argv[3]);
}

ini_set('session.save_path', sys_get_temp_dir());
session_id($sessionId); // the page's @session_start() picks this id up -> online row matches

chdir(dirname(__DIR__, 3) . '/includes'); // the page uses ../includes/... relative includes

ob_start();
include __DIR__ . '/../../../includes/udlign_openpost.php';
$pageOutput = ob_get_clean();
fwrite(STDOUT, $pageOutput . "\n");

fwrite(STDOUT, "CHARTEST_PAGE_DONE\n");
