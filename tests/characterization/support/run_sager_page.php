<?php
// tests/characterization/support/run_sager_page.php
//
// Child-process runner for a Stillads/Sager page opened the way a browser opens it: a GET with the page's query
// string, with a fabricated session that CharacterizationEnv seeded in `online`. Same output as
// run_debitor_order_page.php, which it follows.
//
// argv: 1 = query string, e.g. "funktion=kontrolskema&sag_id=12&sag_fase=1&tjek_id=3"
//       2 = session id (must match the seeded online row)
//       3 = form-urlencoded body to POST; '' or none makes the request a GET
//       4 = the page, from the repository root: sager/kontrol_sager.php (default) or sager/sager.php
//       5 = optional: the installation's charset, e.g. "LATIN9", to run the page as on such an installation
//           (support/ConnectEncodingStream.php)
//
// Prints one JSON line on stdout:
//   status   - the HTTP status the page set
//   html     - what the page printed, as UTF-8: on a LATIN9 installation it is converted from the ISO-8859-1 the page declares
//   warnings - every PHP warning and notice the request raised, as "path:line: message"; deprecations apart.
//
// History:
// 20261218 CL/MMR SST-1179 Created for KontrolskemaWithoutTasksTest, after run_debitor_order_page.php.
// 20261225 CL/MMR SST-1316 Also runs sager/sager.php, for CaseCustomerDetailsSyncTest.
//                 A fifth argument runs the page as on a LATIN9 installation, as run_debitor_order_page.php does.

if ($argc < 3) {
    fwrite(STDERR, "usage: php run_sager_page.php <query string> <session_id> [body] [page] [charset]\n");
    exit(2);
}
$chartestQuery = $argv[1];
$chartestSessionId = $argv[2];
$chartestBody = $argv[3] ?? '';
$chartestPage = ($argv[4] ?? '') !== '' ? $argv[4] : 'sager/kontrol_sager.php';
$chartestEncode = $argv[5] ?? '';
if (!in_array($chartestPage, ['sager/kontrol_sager.php', 'sager/sager.php'], true)) {
    fwrite(STDERR, "unknown page $chartestPage\n");
    exit(2);
}

error_reporting(E_ALL);
$chartestRoot = dirname(__DIR__, 3) . '/';
$chartestWarnings = [];
$chartestDeprecations = [];
set_error_handler(static function (int $errno, string $errstr, string $errfile, int $errline) use (&$chartestWarnings, &$chartestDeprecations, $chartestRoot): bool {
    // @-suppressed calls arrive with error_reporting() masked.
    if (error_reporting() & $errno) {
        $file = str_starts_with($errfile, $chartestRoot) ? substr($errfile, strlen($chartestRoot)) : $errfile;
        if ($errno & (E_DEPRECATED | E_USER_DEPRECATED)) {
            $chartestDeprecations[] = "$file:$errline: $errstr";
        } else {
            $chartestWarnings[] = "$file:$errline: $errstr";
        }
    }
    return true; // reported in the JSON line, not in the page's HTML
});

$_SERVER['REQUEST_METHOD'] = $chartestBody === '' ? 'GET' : 'POST';
$_SERVER['REQUEST_URI'] = "/saldi/$chartestPage?" . $chartestQuery;
$_SERVER['PHP_SELF'] = "/saldi/$chartestPage";
$_SERVER['SCRIPT_NAME'] = "/saldi/$chartestPage";
$_SERVER['SCRIPT_FILENAME'] = dirname(__DIR__, 3) . "/$chartestPage";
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

chdir(dirname(__DIR__, 3) . '/' . dirname($chartestPage)); // the page uses ../includes/... relative includes

ob_start();
$chartestLevel = ob_get_level();
$chartestReport = static function () use ($chartestLevel, &$chartestWarnings, &$chartestDeprecations, $chartestEncode): void {
    while (ob_get_level() > $chartestLevel) {
        ob_end_flush();
    }
    $html = (string) ob_get_clean();
    if ($chartestEncode !== '' && $chartestEncode !== 'UTF8') {
        $html = mb_convert_encoding($html, 'UTF-8', 'ISO-8859-1'); // includes/online.php: the charset a non-UTF8 page declares
    }
    if (getenv('SALDI_CHAR_DEBUG')) {
        fwrite(STDERR, $html . "\n" . implode("\n", array_merge($chartestWarnings, $chartestDeprecations)) . "\n");
    }
    fwrite(STDOUT, "\n" . json_encode(['status' => http_response_code(), 'html' => $html, 'warnings' => $chartestWarnings, 'deprecations' => $chartestDeprecations], JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
};
// Registered from a shutdown function, so it runs after the ones the page registers (includes/errorReport.php).
register_shutdown_function(static function () use ($chartestReport): void {
    register_shutdown_function($chartestReport);
});
if ($chartestEncode !== '') {
    require_once __DIR__ . '/ConnectEncodingStream.php';
    ConnectEncodingStream::register(dirname(__DIR__, 3) . '/includes/connect.php', $chartestEncode);
}
include __DIR__ . '/../../../' . $chartestPage;
