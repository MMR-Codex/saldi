<?php
// tests/characterization/support/run_pos_ordre_page.php
//
// Child-process runner for the till, debitor/pos_ordre.php, opened the way the
// till's browser opens it: a GET (for example ?vare_id=12, a pick in the item
// lookup) or a POST of the till form, with the till's cookies and a fabricated
// session that CharacterizationEnv seeded in `online`. The query string and the
// body are parsed with parse_str(), the way PHP builds $_GET and $_POST.
//
// pos_ordre.php ends with exit() on some branches (the item lookup, redirects),
// so the result is printed from a shutdown function, after the page's own.
//
// argv: 1 = query string, e.g. "id=12" or "vare_id=7"; '' for none
//       2 = session id (must match the seeded online row)
//       3 = form-urlencoded body to POST; '' makes the request a GET
//       4 = optional: the installation's charset, e.g. "LATIN9", to run the till as on
//           such an installation (support/ConnectEncodingStream.php); the body is then
//           sent in that charset, as the browser sends it. Without it the stack's own
//           includes/connect.php decides.
//
// The till is register 1 (cookie saldi_pos), as PosDeliveryNoteNavigationTest opens it.
//
// Prints one JSON line on stdout:
//   html     - what the page printed, as UTF-8: on a LATIN9 installation it is
//              read as the ISO-8859-1 the page declares (includes/online.php),
//              and its charset declaration then says UTF-8
//   warnings - every PHP warning and notice the request raised, as
//              "path:line: message" (path from the repository root); deprecations apart.
//
// History:
// 20261219 CL/MMR SST-1175 Created for PosItemNumberQuoteTest, after run_debitor_order_page.php and run_pos_print_page.php.
// 20261224 CL/MMR SST-1201/SST-1202 Optional argv 4, the installation's charset, as in run_debitor_order_page.php (a LATIN9 till).

if ($argc < 3) {
    fwrite(STDERR, "usage: php run_pos_ordre_page.php <query string> <session_id> [body]\n");
    exit(2);
}
$chartestQuery = $argv[1];
$chartestSessionId = $argv[2];
$chartestBody = $argc > 3 ? $argv[3] : '';
$chartestEncode = $argc > 4 ? $argv[4] : '';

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
$_SERVER['REQUEST_URI'] = '/saldi/debitor/pos_ordre.php' . ($chartestQuery === '' ? '' : '?' . $chartestQuery);
$_SERVER['PHP_SELF'] = '/saldi/debitor/pos_ordre.php';
$_SERVER['SCRIPT_NAME'] = '/saldi/debitor/pos_ordre.php';
$_SERVER['SCRIPT_FILENAME'] = $chartestRoot . 'debitor/pos_ordre.php';
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['SERVER_NAME'] = 'localhost';
$_SERVER['HTTPS'] = '';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_USER_AGENT'] = 'chartest';
$_GET = $_POST = [];
parse_str($chartestQuery, $_GET);
if ($chartestBody !== '') {
    parse_str($chartestBody, $_POST);
}
$_REQUEST = $_GET + $_POST;
$_COOKIE = ['saldi_pos' => '1', 'saldi_pfs' => '10', 'saldi_bordnr' => ''];

ini_set('session.save_path', sys_get_temp_dir());
session_id($chartestSessionId);

chdir($chartestRoot . 'debitor'); // the page uses ../includes/... and pos_ordre_includes/... relative includes

ob_start();
$chartestLevel = ob_get_level();
$chartestReport = static function () use ($chartestLevel, &$chartestWarnings, &$chartestDeprecations, $chartestEncode): void {
    while (ob_get_level() > $chartestLevel) {
        ob_end_flush();
    }
    $html = (string) ob_get_clean();
    if ($chartestEncode !== '' && $chartestEncode !== 'UTF8') {
        $html = mb_convert_encoding($html, 'UTF-8', 'ISO-8859-1'); // includes/online.php: the charset a non-UTF8 page declares
        $html = str_replace('charset=ISO-8859-1', 'charset=UTF-8', $html); // so an HTML parser reads it as the UTF-8 it now is
    }
    if (getenv('SALDI_CHAR_DEBUG')) {
        fwrite(STDERR, $html . "\n" . implode("\n", array_merge($chartestWarnings, $chartestDeprecations)) . "\n");
    }
    fwrite(STDOUT, "\n" . json_encode(['html' => $html, 'warnings' => $chartestWarnings, 'deprecations' => $chartestDeprecations], JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
};
// Registered from a shutdown function, so it runs after the ones the page registers (includes/errorReport.php).
register_shutdown_function(static function () use ($chartestReport): void {
    register_shutdown_function($chartestReport);
});
if ($chartestEncode !== '') {
    require_once __DIR__ . '/ConnectEncodingStream.php';
    ConnectEncodingStream::register($chartestRoot . 'includes/connect.php', $chartestEncode);
}
include $chartestRoot . 'debitor/pos_ordre.php';
