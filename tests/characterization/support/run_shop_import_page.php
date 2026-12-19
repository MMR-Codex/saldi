<?php
// tests/characterization/support/run_shop_import_page.php
//
// Child-process runner for the old webshop import, api/hent_ordrer.php.
//
// The shop opens the page with ?prefix=P&nye_ordrer=1,2 and the page reads each order as a tab-separated file
// <shop url>/<prefix>_<shop order id>, where the shop url is the part of HTTP_REFERER before /hent_ordrer.php.
// Here the "shop" is a local folder with those files, so the page reads them with fopen() and nothing is fetched.
// When a file cannot be opened the page falls back to wget, so the runner refuses to start unless every order
// file is in the folder (no network, no shop).
//
// The page starts a session and includes connect/online/std_func/ordrefunc at top level and ends in exit(), so
// it runs as a child process with the session CharacterizationEnv seeded in `online`.
//
// argv: 1 = query string, e.g. "prefix=T&nye_ordrer=101,102"
//       2 = session id (must match the seeded online row)
//       3 = the fake shop folder (an absolute local path)
//       4 = optional: file the page's HTML is written to (an alert); "" for none
//       5 = optional: file every PHP diagnostic raised in api/hent_ordrer.php is written to, one per line as
//           "<line><TAB><message>", apart from the HTML; "" for none. The page's output stays quiet (E_ERROR | E_PARSE)
//           because the legacy includes are warning-noisy, but the handler sees every level.
//
// Prints CHARTEST_PAGE_DONE on stdout when the page ran to its end; the tests assert on database state.
// A fatal error is repeated on stderr, so CharacterizationTestCase::runChild() fails the test with it.
//
// History:
// 20261219 CL/MMR SST-1197 Created.
//                 Diagnostics of api/hent_ordrer.php are written to a file of their own (Codex).

if ($argc < 4) {
    fwrite(STDERR, "usage: php run_shop_import_page.php <query string> <session_id> <shop folder> [<html file> [<diagnostics file>]]\n");
    exit(2);
}
$chartestQuery = $argv[1];
$chartestSessionId = $argv[2];
$chartestShop = rtrim($argv[3], '/');
$chartestHtmlFile = $argv[4] ?? '';
$chartestDiagnosticsFile = $argv[5] ?? '';

parse_str($chartestQuery, $chartestGet);
if (str_contains($chartestShop, '://') || $chartestShop === '' || $chartestShop[0] !== '/' || !is_dir($chartestShop)) {
    fwrite(STDERR, "the shop must be a local folder: $chartestShop\n");
    exit(2);
}
foreach (explode(',', (string)($chartestGet['nye_ordrer'] ?? '')) as $chartestShopOrder) {
    $chartestFile = $chartestShop . '/' . ($chartestGet['prefix'] ?? '') . '_' . trim($chartestShopOrder);
    if (!is_file($chartestFile)) {
        fwrite(STDERR, "missing shop order file $chartestFile (the page would try wget)\n");
        exit(2);
    }
}

error_reporting(E_ERROR | E_PARSE); // the legacy page is warning-noisy; keep child output usable
if ($chartestDiagnosticsFile !== '') {
    // An error handler is called whatever error_reporting() says; returning false leaves PHP's own handling as it was.
    set_error_handler(static function (int $level, string $message, string $file, int $line) use ($chartestDiagnosticsFile): bool {
        if (str_ends_with($file, '/api/hent_ordrer.php')) {
            file_put_contents($chartestDiagnosticsFile, $line . "\t" . $message . "\n", FILE_APPEND);
        }
        return false;
    });
}

$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/saldi/api/hent_ordrer.php?' . $chartestQuery;
$_SERVER['PHP_SELF'] = '/saldi/api/hent_ordrer.php';
$_SERVER['SCRIPT_NAME'] = '/saldi/api/hent_ordrer.php';
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_USER_AGENT'] = 'chartest';
$_SERVER['HTTP_REFERER'] = $chartestShop . '/hent_ordrer.php';
$_GET = $chartestGet;
$_REQUEST = $_GET;

ini_set('session.save_path', sys_get_temp_dir());
session_id($chartestSessionId); // the page's @session_start() picks this id up -> online row matches

chdir(dirname(__DIR__, 3) . '/api'); // the page uses ../includes/..., ../temp/... and ../api/<db>.lock

// The page ends the request with exit, so the result is reported from a shutdown function.
register_shutdown_function(static function () use ($chartestHtmlFile): void {
    $output = '';
    while (ob_get_level() > 0) {
        $output = ob_get_clean() . $output;
    }
    if (getenv('SALDI_CHAR_DEBUG')) {
        fwrite(STDERR, $output . "\n");
    }
    if ($chartestHtmlFile !== '') {
        file_put_contents($chartestHtmlFile, $output);
    }
    $error = error_get_last();
    if ($error !== null && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        fwrite(STDERR, "Fatal error: {$error['message']} in {$error['file']}:{$error['line']}\n");
        return;
    }
    fwrite(STDOUT, "CHARTEST_PAGE_DONE\n");
});

ob_start();
include __DIR__ . '/../../../api/hent_ordrer.php';
