<?php
// tests/characterization/support/run_soap_server_function.php
//
// Child-process runner for one SOAP function in soapserver/<name>.php (singleselect, multiselect, singleinsert,
// singleupdate, addorderline, invoice, logoff).
//
// Each file defines its function and then answers the SOAP request itself (new SoapServer(...)->handle()).
// The runner reads the file, keeps everything above the SoapServer lines, defines the function from it and calls
// it the way the SOAP server would, with the client's one string argument. The soap extension is not needed.
// __DIR__ and __FILE__ in that code are set to the file's own path.
//
// argv: 1 = the function, which is also the file name in soapserver/
//       2 = JSON string: the argument the client sends (e.g. "<session id>\t<query>")
//
// Prints one JSON line on stdout:
//   returned - what the function returned, or null when the request ended before it returned
//   output   - what was printed on the way (an error box, for instance)
//   warnings - the PHP warnings and notices raised on the way
//
// History:
// 20261224 CL/MMR SST-1251 Created for SoapTempLogFileTest.

if ($argc < 3) {
    fwrite(STDERR, "usage: php run_soap_server_function.php <function> <json string>\n");
    exit(2);
}
$chartestFunction = $argv[1];
$chartestArgument = json_decode($argv[2], true);
if (!preg_match('/^[a-z]+$/', $chartestFunction) || !is_string($chartestArgument)) {
    fwrite(STDERR, "argument 1 must be a function name, argument 2 a JSON string\n");
    exit(2);
}

$GLOBALS['chartestWarnings'] = [];
$GLOBALS['chartestReturned'] = null;
error_reporting(E_ALL);
set_error_handler(static function (int $errno, string $errstr, string $errfile = '', int $errline = 0): bool {
    $GLOBALS['chartestWarnings'][] = $errstr . ' (' . basename($errfile) . ':' . $errline . ')';
    return true; // keep the legacy code's warnings off stdout
});

$chartestFile = dirname(__DIR__, 3) . '/soapserver/' . $chartestFunction . '.php';
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['REQUEST_URI'] = '/saldi/soapserver/' . $chartestFunction . '.php';
$_SERVER['PHP_SELF'] = $_SERVER['REQUEST_URI'];
$_SERVER['SCRIPT_NAME'] = $_SERVER['REQUEST_URI'];
$_SERVER['SCRIPT_FILENAME'] = $chartestFile;
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['SERVER_NAME'] = 'localhost';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_USER_AGENT'] = 'chartest';
$_GET = [];
$_POST = [];
$_REQUEST = [];

ini_set('session.save_path', sys_get_temp_dir());
ini_set('session.use_cookies', '0');

chdir(dirname(__DIR__, 3) . '/soapserver'); // the files use ../temp/... and ../includes/... relative paths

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

$chartestSource = (string) file_get_contents($chartestFile);
$chartestCut = strpos($chartestSource, '$server = new SoapServer');
if ($chartestCut === false || strpos($chartestSource, 'function ' . $chartestFunction . '(') === false) {
    fwrite(STDERR, "soapserver/$chartestFunction.php no longer has $chartestFunction() above its SoapServer lines\n");
    exit(2);
}
$chartestCode = substr($chartestSource, 0, $chartestCut);
$chartestCode = (string) preg_replace('/^<\?php/', '', $chartestCode);
// eval() code has the runner's __DIR__ and __FILE__; give it the file's own, as when the SOAP server runs it.
$chartestCode = str_replace(
    ['__DIR__', '__FILE__'],
    [var_export(dirname(__DIR__, 3) . '/soapserver', true), var_export($chartestFile, true)],
    $chartestCode
);
eval($chartestCode);

$GLOBALS['chartestReturned'] = $chartestFunction($chartestArgument);
