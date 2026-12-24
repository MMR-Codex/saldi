<?php
// tests/characterization/support/run_exporter_variantvarer_page.php
//
// Child-process runner for Indstillinger > Import & eksport > Eksporter variantvarer, systemdata/exporter_variantvarer.php.
//
// The page starts a session and includes connect/online at top level, so it runs as a child process with a fabricated
// session that CharacterizationEnv seeded in `online`. It writes the export to ../temp/variantvarer.csv (temp/ in the
// repository root) and prints the settings page around it.
//
// The page may end with exit() (includes/online.php after the session is gone, or the error box after a failed
// write), so the result is printed from a shutdown function.
//
// argv: 1 = query string, e.g. "" or "start=1001"
//       2 = form-urlencoded body to POST, or "" for a GET
//       3 = session id (must match the seeded online row)
//
// Prints one JSON line on stdout:
//   status   - the HTTP status the page set
//   html     - what the page printed
//   warnings - every PHP warning, notice and deprecation the request raised, as "path:line: message" (path from the
//              repository root). @-suppressed calls are left out. With SALDI_CHAR_DEBUG set they go to stderr as well.
//
// History:
// 20261225 CL/MMR SST-1253 Created for VariantExportTest, from run_diverse_page.php.

if ($argc < 4) {
    fwrite(STDERR, "usage: php run_exporter_variantvarer_page.php <query string> <body or \"\"> <session_id>\n");
    exit(2);
}
$chartestQuery = $argv[1];
$chartestBody = $argv[2];
$chartestSessionId = $argv[3];

error_reporting(E_ALL);
$chartestRoot = dirname(__DIR__, 3) . '/';
$chartestWarnings = [];
set_error_handler(static function (int $errno, string $errstr, string $errfile, int $errline) use (&$chartestWarnings, $chartestRoot): bool {
    // @-suppressed calls arrive with error_reporting() masked.
    if (error_reporting() & $errno) {
        $file = str_starts_with($errfile, $chartestRoot) ? substr($errfile, strlen($chartestRoot)) : $errfile;
        $chartestWarnings[] = "$file:$errline: $errstr";
    }
    return true; // reported in the JSON line, not in the page's HTML
});

$_SERVER['REQUEST_METHOD'] = $chartestBody === '' ? 'GET' : 'POST';
$_SERVER['REQUEST_URI'] = '/saldi/systemdata/exporter_variantvarer.php?' . $chartestQuery;
$_SERVER['PHP_SELF'] = '/saldi/systemdata/exporter_variantvarer.php';
$_SERVER['SCRIPT_NAME'] = '/saldi/systemdata/exporter_variantvarer.php';
$_SERVER['SCRIPT_FILENAME'] = dirname(__DIR__, 3) . '/systemdata/exporter_variantvarer.php';
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['SERVER_NAME'] = 'localhost';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_USER_AGENT'] = 'chartest';
parse_str($chartestQuery, $_GET);
$_POST = [];
if ($chartestBody !== '') {
    parse_str($chartestBody, $_POST);
}
$_REQUEST = $_GET + $_POST;

ini_set('session.save_path', sys_get_temp_dir());
session_id($chartestSessionId);

chdir(dirname(__DIR__, 3) . '/systemdata'); // the page uses ../includes/... relative includes

ob_start();
$chartestLevel = ob_get_level();
$chartestReport = static function () use ($chartestLevel, &$chartestWarnings): void {
    // The page's own buffer (the CSRF filter) is still open when it simply ends; closing it runs its output handler.
    while (ob_get_level() > $chartestLevel) {
        ob_end_flush();
    }
    $html = (string) ob_get_clean();
    if (getenv('SALDI_CHAR_DEBUG')) {
        fwrite(STDERR, $html . "\n" . implode("\n", $chartestWarnings) . "\n");
    }
    fwrite(STDOUT, "\n" . json_encode(['status' => http_response_code(), 'html' => $html, 'warnings' => $chartestWarnings], JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
};
// Registered from a shutdown function, so it runs after the ones the page registers (includes/errorReport.php).
register_shutdown_function(static function () use ($chartestReport): void {
    register_shutdown_function($chartestReport);
});
include __DIR__ . '/../../../systemdata/exporter_variantvarer.php';
