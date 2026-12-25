<?php
// tests/characterization/support/run_kassespor_cookie_page.php
//
// Child-process runner for KassesporCookieSeparatorTest: opens Debitor > Debitorrapporter > Kassespor (debitor/kassespor.php)
// as a GET with the page's saldi_kassespor cookie, or as the search row's OK (a POST with submit and the filter fields).
//
// The page is a legacy page script (session, top-level includes, prints as it goes), so it runs here, not in the PHPUnit
// process, with the fabricated session CharacterizationEnv seeded in the `online` table. The page's HTML goes to stdout.
// setcookie() sends nothing in the CLI, so the cookie value the page builds on OK ($cookievalue) is printed on stderr
// as one line «chartest-cookie: <value>», base64 encoded. PHP diagnostics go to stderr as «chartest-diagnostic: ...».
//
// argv: 1 = session id (must match the seeded online row)
//       2 = query string, e.g. "nysort=fakturanr&sort=fakturanr"
//       3 = the saldi_kassespor cookie value, or '-' for no cookie
//       4 = optional: the POST fields as JSON (e.g. {"submit":"OK","kasser":"1;3"}); given = the request is a POST
//
// History:
// 20261225 CL/MMR SST-1325 Created.

if ($argc < 4) {
    fwrite(STDERR, "usage: php run_kassespor_cookie_page.php <session_id> <query string> <cookie|-> [post json]\n");
    exit(2);
}
$chartestSessionId = $argv[1];
$chartestQuery = $argv[2];
$chartestCookie = $argv[3];
$chartestPost = isset($argv[4]) ? json_decode($argv[4], true) : null;
$chartestPage = 'debitor/kassespor.php';

error_reporting(E_ALL);
set_error_handler(static function (int $errno, string $errstr, string $errfile, int $errline): bool {
    fwrite(STDERR, "chartest-diagnostic: $errstr in " . basename($errfile) . ":$errline\n");
    return true;
});
register_shutdown_function(static function (): void {
    if (isset($GLOBALS['cookievalue'])) {
        fwrite(STDERR, 'chartest-cookie: ' . base64_encode((string)$GLOBALS['cookievalue']) . "\n");
    }
});

$_SERVER['REQUEST_METHOD'] = is_array($chartestPost) ? 'POST' : 'GET';
$_SERVER['REQUEST_URI'] = "/saldi/$chartestPage" . ($chartestQuery === '' ? '' : '?' . $chartestQuery);
$_SERVER['PHP_SELF'] = "/saldi/$chartestPage";
$_SERVER['SCRIPT_NAME'] = "/saldi/$chartestPage";
$_SERVER['SCRIPT_FILENAME'] = dirname(__DIR__, 3) . "/$chartestPage";
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['SERVER_NAME'] = 'localhost';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_USER_AGENT'] = 'chartest';
parse_str($chartestQuery, $_GET);
$_POST = is_array($chartestPost) ? $chartestPost : [];
$_REQUEST = array_merge($_GET, $_POST);
$_COOKIE = ($chartestCookie === '-') ? [] : ['saldi_kassespor' => $chartestCookie];

ini_set('session.save_path', sys_get_temp_dir());
session_id($chartestSessionId); // the page's @session_start() picks this id up -> online row matches

chdir(dirname(__DIR__, 3) . '/debitor'); // the page uses ../includes/... relative includes

include __DIR__ . '/../../../' . $chartestPage;
