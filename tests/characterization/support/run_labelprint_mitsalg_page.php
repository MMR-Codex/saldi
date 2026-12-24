<?php
// tests/characterization/support/run_labelprint_mitsalg_page.php
//
// Child-process runner for the label print page, lager/labelprint.php, opened
// the way Mit salg opens it: a GET in a print window with the session cookie
// and the «mylabel» cookie ("<account>|<db>") that mysale/mylabel.php sets.
// Without the mylabel cookie it is opened as a logged-in user opens it, with a
// session that has an online row.
//
// With the mylabel cookie the page adds an online row for its session itself
// and removes it again at the end. The page ends with exit() on some branches,
// so the result is printed from a shutdown function.
//
// argv: 1 = query string, e.g. "labelName=Probe&account=2468&condition=new&printIds=7&single=1"
//       2 = session id
//       3 = the mylabel cookie, "<account>|<db>", or '' for none
//
// Prints one JSON line on stdout:
//   html     - what the page printed
//   warnings - every PHP warning and notice the request raised, as "path:line: message"
//              (path from the repository root); deprecations apart
//
// History:
// 20261218 CL/MMR Created for LabelprintMitSalgTest (SST-1165).
// 20261224 CL/MMR Named apart from run_labelprint_page.php, the runner SST-1020 (#1419) adds for its own test.

if ($argc < 3 || $argv[2] === '') {
    fwrite(STDERR, "usage: php run_labelprint_mitsalg_page.php <query string> <session id> [mylabel cookie]\n");
    exit(2);
}
$chartestQuery = $argv[1];
$chartestSessionId = $argv[2];
$chartestMyLabel = $argv[3] ?? '';

error_reporting(E_ALL);
$chartestRoot = dirname(__DIR__, 3) . '/';
$chartestWarnings = [];
set_error_handler(static function (int $errno, string $errstr, string $errfile, int $errline) use (&$chartestWarnings, $chartestRoot): bool {
    if ((error_reporting() & $errno) && !($errno & (E_DEPRECATED | E_USER_DEPRECATED))) {
        $file = str_starts_with($errfile, $chartestRoot) ? substr($errfile, strlen($chartestRoot)) : $errfile;
        $chartestWarnings[] = "$file:$errline: $errstr";
    }
    return true; // reported in the JSON line, not in the page's HTML
});

$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/saldi/lager/labelprint.php?' . $chartestQuery;
$_SERVER['PHP_SELF'] = '/saldi/lager/labelprint.php';
$_SERVER['SCRIPT_NAME'] = '/saldi/lager/labelprint.php';
$_SERVER['SCRIPT_FILENAME'] = dirname(__DIR__, 3) . '/lager/labelprint.php';
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['SERVER_NAME'] = 'localhost';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_USER_AGENT'] = 'chartest';
parse_str($chartestQuery, $_GET);
$_POST = [];
$_REQUEST = $_GET;
ini_set('session.save_path', sys_get_temp_dir());
session_id($chartestSessionId); // the page's own session_start() opens this session
$_COOKIE[session_name()] = $chartestSessionId;
if ($chartestMyLabel !== '') {
    $_COOKIE['mylabel'] = $chartestMyLabel;
}

chdir(dirname(__DIR__, 3) . '/lager'); // the page uses ../includes/... and ../temp/... relative paths

ob_start();
$chartestLevel = ob_get_level();
$chartestReport = static function () use ($chartestLevel, &$chartestWarnings): void {
    while (ob_get_level() > $chartestLevel) {
        ob_end_flush();
    }
    $html = (string) ob_get_clean();
    if (getenv('SALDI_CHAR_DEBUG')) {
        fwrite(STDERR, $html . "\n" . implode("\n", $chartestWarnings) . "\n");
    }
    fwrite(STDOUT, "\n" . json_encode(['html' => $html, 'warnings' => $chartestWarnings], JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
};
// Registered from a shutdown function, so it runs after the ones the page registers (includes/errorReport.php).
register_shutdown_function(static function () use ($chartestReport): void {
    register_shutdown_function($chartestReport);
});
include __DIR__ . '/../../../lager/labelprint.php';
