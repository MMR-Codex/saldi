<?php
// tests/characterization/support/run_orderapi_request.php
//
// Child-process runner for the Bestil endpoint, lager/orderapi.php, as Lager > Indkøb and the product card call it
// with fetch(): a POST with vare_id and antal.
//
// The endpoint starts a session and includes connect/online at top level, so it runs as a child process with a
// fabricated session that CharacterizationEnv seeded in `online`. The body is parsed with parse_str(), the way PHP
// builds $_POST.
//
// No output buffering, as on a server with output_buffering off: the CLI sends its "headers" with the first byte of
// output, so a status set after anything was printed fails with "Cannot set response code - headers already sent",
// as it does there. The output is still recorded, through an output callback that passes every byte on at once.
//
// argv: 1 = form-urlencoded body to POST
//       2 = session id (must match the seeded online row)
//
// Prints one JSON line last on stdout:
//   status   - the HTTP status the endpoint set, or 200 when it set none
//   html     - what the endpoint printed
//   warnings - every PHP warning, notice and deprecation the request raised, as "path:line: message" (path from the
//              repository root). @-suppressed calls are left out, as PHP leaves them out of the log.
//
// History:
// 20261221 CL/MMR SST-1217 Created for OrderApiHttpStatusTest.

if ($argc < 3) {
    fwrite(STDERR, "usage: php run_orderapi_request.php <body> <session_id>\n");
    exit(2);
}
$chartestBody = $argv[1];
$chartestSessionId = $argv[2];

error_reporting(E_ALL);
$chartestRoot = dirname(__DIR__, 3) . '/';
$chartestWarnings = [];
set_error_handler(static function (int $errno, string $errstr, string $errfile, int $errline) use (&$chartestWarnings, $chartestRoot): bool {
    // @-suppressed calls arrive with error_reporting() masked.
    if (error_reporting() & $errno) {
        $file = str_starts_with($errfile, $chartestRoot) ? substr($errfile, strlen($chartestRoot)) : $errfile;
        $chartestWarnings[] = "$file:$errline: $errstr";
    }
    return true;
});

$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['REQUEST_URI'] = '/saldi/lager/orderapi.php';
$_SERVER['PHP_SELF'] = '/saldi/lager/orderapi.php';
$_SERVER['SCRIPT_NAME'] = '/saldi/lager/orderapi.php';
$_SERVER['SCRIPT_FILENAME'] = dirname(__DIR__, 3) . '/lager/orderapi.php';
$_SERVER['CONTENT_TYPE'] = 'application/x-www-form-urlencoded';
$_SERVER['HTTP_ACCEPT'] = '*/*';
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['SERVER_NAME'] = 'localhost';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_USER_AGENT'] = 'chartest';
$_GET = [];
parse_str($chartestBody, $_POST);
$_REQUEST = $_POST;

ini_set('session.save_path', sys_get_temp_dir());
session_id($chartestSessionId);

chdir(dirname(__DIR__, 3) . '/lager'); // as the server runs it, for online.php's own relative includes

$chartestHtml = '';
ob_start(static function (string $chunk) use (&$chartestHtml): string {
    $chartestHtml .= $chunk;
    return $chunk;
}, 1);
$chartestReport = static function () use (&$chartestHtml, &$chartestWarnings): void {
    while (ob_get_level() > 0) {
        ob_end_flush();
    }
    $status = http_response_code();
    fwrite(STDOUT, "\n" . json_encode(['status' => $status === false ? 200 : $status, 'html' => $chartestHtml, 'warnings' => $chartestWarnings], JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
};
// Registered from a shutdown function, so it runs after the ones the endpoint registers (includes/errorReport.php).
register_shutdown_function(static function () use ($chartestReport): void {
    register_shutdown_function($chartestReport);
});
include __DIR__ . '/../../../lager/orderapi.php';
