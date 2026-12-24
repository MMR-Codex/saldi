<?php
// tests/characterization/support/run_soap_addorderline.php
//
// Child-process runner for the SOAP order line function, soapserver/addorderline.php.
//
// The file defines addorderline() and then answers the SOAP request itself
// (new SoapServer(...)->handle()). The runner reads the file, keeps everything
// above the SoapServer lines, defines addorderline() from it and calls it the way
// the SOAP server would, with the client's string
// "<session id>\t<ordre_id>\t<varenr>\t<beskrivelse>\t<antal>\t<salgspris>\t<momssats>\t<posnr>".
// The function itself includes connect.php, online.php (the session row in the
// master's online table) and ordrefunc.php. The soap extension is not needed.
// __DIR__ and __FILE__ in that code are set to the file's own path.
//
// argv: 1 = session id (a row in the master's online table for the tenant)
//       2 = JSON array of the seven fields after the session id
//
// Prints one JSON line on stdout:
//   returned - what addorderline() returned, or null when the request ended before it returned
//   output   - what was printed on the way
//   warnings - the PHP warnings and notices raised on the way
//
// History:
// 20261224 CL/MMR SST-1240 Created for SoapAddOrderLineTest.

if ($argc < 3) {
    fwrite(STDERR, "usage: php run_soap_addorderline.php <session id> <json [ordre_id, varenr, beskrivelse, antal, salgspris, momssats, posnr]>\n");
    exit(2);
}
$chartestSessionId = $argv[1];
$chartestParts = json_decode($argv[2], true);
if (!is_array($chartestParts) || count($chartestParts) !== 7) {
    fwrite(STDERR, "argument 2 must be a JSON array of seven strings\n");
    exit(2);
}

$GLOBALS['chartestWarnings'] = [];
$GLOBALS['chartestReturned'] = null;
error_reporting(E_ALL);
set_error_handler(static function (int $errno, string $errstr, string $errfile = '', int $errline = 0): bool {
    $GLOBALS['chartestWarnings'][] = $errstr . ' (' . basename($errfile) . ':' . $errline . ')';
    return true; // keep the legacy code's warnings off stdout
});

$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['REQUEST_URI'] = '/saldi/soapserver/addorderline.php';
$_SERVER['PHP_SELF'] = '/saldi/soapserver/addorderline.php';
$_SERVER['SCRIPT_NAME'] = '/saldi/soapserver/addorderline.php';
$_SERVER['SCRIPT_FILENAME'] = dirname(__DIR__, 3) . '/soapserver/addorderline.php';
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['SERVER_NAME'] = 'localhost';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_USER_AGENT'] = 'chartest';
$_GET = [];
$_POST = [];
$_REQUEST = [];

chdir(dirname(__DIR__, 3) . '/soapserver'); // the file uses ../includes/... relative includes

ob_start();
$chartestLevel = ob_get_level();
$chartestReport = static function () use ($chartestLevel): void {
    while (ob_get_level() > $chartestLevel) {
        ob_end_flush();
    }
    $output = (string) ob_get_clean();
    fwrite(STDOUT, "\n" . json_encode([
        'returned' => $GLOBALS['chartestReturned'],
        'output' => $output,
        'warnings' => $GLOBALS['chartestWarnings'],
    ], JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
};
// Registered from a shutdown function, so it runs after any the includes register.
register_shutdown_function(static function () use ($chartestReport): void {
    register_shutdown_function($chartestReport);
});

$chartestSource = (string) file_get_contents(dirname(__DIR__, 3) . '/soapserver/addorderline.php');
$chartestCut = strpos($chartestSource, '$server = new SoapServer');
if ($chartestCut === false || strpos($chartestSource, 'function addorderline(') === false) {
    fwrite(STDERR, "soapserver/addorderline.php no longer has addorderline() above its SoapServer lines\n");
    exit(2);
}
$chartestCode = substr($chartestSource, 0, $chartestCut);
$chartestCode = (string) preg_replace('/^<\?php/', '', $chartestCode);
// eval() code has the runner's __DIR__ and __FILE__; give it the file's own, as when the SOAP server runs it.
$chartestCode = str_replace(
    ['__DIR__', '__FILE__'],
    [var_export(dirname(__DIR__, 3) . '/soapserver', true), var_export(dirname(__DIR__, 3) . '/soapserver/addorderline.php', true)],
    $chartestCode
);
eval($chartestCode);

$GLOBALS['chartestReturned'] = addorderline($chartestSessionId . chr(9) . implode(chr(9), array_map('strval', $chartestParts)));
