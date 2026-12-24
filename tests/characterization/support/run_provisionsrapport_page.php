<?php
// tests/characterization/support/run_provisionsrapport_page.php
//
// Child-process runner for finans/provisionsrapport.php, the page behind
// Finans -> Rapporter -> Provisionsrapport.
//
// provisionsrapport.php is a legacy page script: it starts a session, includes
// connect/online/std_func at top level, prints as it goes and may exit(), so it
// cannot be included inside the PHPUnit process. This runner fills $_GET from
// the query string, and $_POST from the post string when there is one (the
// page's own Periode form is a POST), and includes the page with the
// fabricated session CharacterizationEnv seeded in the `online` table. The
// page's HTML goes to stdout, PHP's warnings and errors to stderr.
//
// argv: 1 = session id (must match the seeded online row)
//       2 = query string, e.g. "inframe=1"
//       3 = post string (optional), e.g. "submit=Periode&periode=01-11-2026+%3A+30-11-2026"
//
// History:
// 20261224 CL/MMR Created for ProvisionsrapportPageTest (SST-1228).

if ($argc < 3) {
    fwrite(STDERR, "usage: php run_provisionsrapport_page.php <session_id> <query string> [post string]\n");
    exit(2);
}
$sessionId = $argv[1];
$post = $argv[3] ?? null;

// Every diagnostic goes to stderr, so the page's HTML on stdout stays parseable and new warnings stay visible.
error_reporting(E_ALL);
ini_set('display_errors', 'stderr');

$_SERVER['REQUEST_METHOD'] = $post === null ? 'GET' : 'POST';
$_SERVER['REQUEST_URI'] = '/saldi/finans/provisionsrapport.php' . ($argv[2] === '' ? '' : '?' . $argv[2]);
$_SERVER['PHP_SELF'] = '/saldi/finans/provisionsrapport.php';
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

chdir(dirname(__DIR__, 3) . '/finans'); // the page uses ../includes/... relative paths

include __DIR__ . '/../../../finans/provisionsrapport.php';
