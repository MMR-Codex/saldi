<?php
// tests/characterization/support/run_soap_invoice.php
//
// Child-process runner for the SOAP invoice function, soapserver/invoice.php.
//
// The file defines invoice() and then answers the SOAP request itself
// (new SoapServer(...)->handle()). The runner keeps everything above the
// SoapServer lines, defines invoice() from it and calls it the way the SOAP
// server would, with the client's string "<session id>\t<order id>".
// The soap extension is not needed. __DIR__ and __FILE__ in that code are set
// to the file's own path.
//
// argv: 1 = session id (a row in the master's online table)
//       2 = order id
//
// Prints one JSON line on stdout:
//   returned - what invoice() returned, or null when the request ended before it returned
//   output   - what was printed on the way
//   warnings - the PHP warnings and notices raised on the way
//   thrown   - an error that ended the call, "Class: message", else null
//   encoding - the client encoding of the database connection the call ended on (UTF8 or LATIN9)
//
// History:
// 20261225 CL/MMR SST-1260 Created for SoapInvoiceSessionTest.

if ($argc < 3) {
    fwrite(STDERR, "usage: php run_soap_invoice.php <session id> <order id>\n");
    exit(2);
}
$chartestSessionId = $argv[1];
$chartestOrderId = $argv[2];

$GLOBALS['chartestWarnings'] = [];
$GLOBALS['chartestReturned'] = null;
$GLOBALS['chartestThrown'] = null;
error_reporting(E_ALL);
set_error_handler(static function (int $errno, string $errstr, string $errfile = '', int $errline = 0): bool {
    $GLOBALS['chartestWarnings'][] = $errstr . ' (' . basename($errfile) . ':' . $errline . ')';
    return true; // keep the legacy code's warnings off stdout
});

$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['REQUEST_URI'] = '/saldi/soapserver/invoice.php';
$_SERVER['PHP_SELF'] = '/saldi/soapserver/invoice.php';
$_SERVER['SCRIPT_NAME'] = '/saldi/soapserver/invoice.php';
$_SERVER['SCRIPT_FILENAME'] = dirname(__DIR__, 3) . '/soapserver/invoice.php';
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['SERVER_NAME'] = 'localhost';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_USER_AGENT'] = 'chartest';
$_GET = [];
$_POST = [];
$_REQUEST = [];

ini_set('session.save_path', sys_get_temp_dir());
ini_set('session.use_cookies', '0');
session_id($chartestSessionId);

chdir(dirname(__DIR__, 3) . '/soapserver'); // the file uses ../includes/... relative includes

ob_start();
$chartestLevel = ob_get_level();
$chartestReport = static function () use ($chartestLevel): void {
    while (ob_get_level() > $chartestLevel) {
        ob_end_flush();
    }
    $output = (string) ob_get_clean();
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy(); // leaves no session file behind in the temp directory
    }
    fwrite(STDOUT, "\n" . json_encode([
        'returned' => $GLOBALS['chartestReturned'],
        'output' => $output,
        'warnings' => $GLOBALS['chartestWarnings'],
        'thrown' => $GLOBALS['chartestThrown'],
        'encoding' => empty($GLOBALS['connection']) ? null : pg_client_encoding($GLOBALS['connection']),
    ], JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
};
// Registered from a shutdown function, so it runs after any the includes register.
register_shutdown_function(static function () use ($chartestReport): void {
    register_shutdown_function($chartestReport);
});

$chartestSource = (string) file_get_contents(dirname(__DIR__, 3) . '/soapserver/invoice.php');
$chartestCut = strpos($chartestSource, '$server = new SoapServer');
if ($chartestCut === false || strpos($chartestSource, 'function invoice(') === false) {
    fwrite(STDERR, "soapserver/invoice.php no longer has invoice() above its SoapServer lines\n");
    exit(2);
}
$chartestCode = substr($chartestSource, 0, $chartestCut);
$chartestCode = (string) preg_replace('/^<\?php/', '', $chartestCode);
// eval() code has the runner's __DIR__ and __FILE__; give it the file's own, as when the SOAP server runs it.
$chartestCode = str_replace(
    ['__DIR__', '__FILE__'],
    [var_export(dirname(__DIR__, 3) . '/soapserver', true), var_export(dirname(__DIR__, 3) . '/soapserver/invoice.php', true)],
    $chartestCode
);
eval($chartestCode);

try {
    $GLOBALS['chartestReturned'] = invoice($chartestSessionId . chr(9) . $chartestOrderId);
} catch (Throwable $e) {
    $GLOBALS['chartestThrown'] = get_class($e) . ': ' . $e->getMessage();
}
