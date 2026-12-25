<?php
// tests/characterization/support/run_loen_page.php
//
// Child-process runner for the Stillads wage slip page (sager/loen.php), opened the way the browser opens it.
//
// The page starts a session and includes connect/online/std_func at top level, so it runs as a child
// process with the fabricated session that CharacterizationEnv seeded in `online`.
//
// argv: 1 = session id (must match the seeded online row)
//       2 = query string, e.g. "funktion=ret_loen&id=12"
//       3 = optional form fields as a query string; the page is then posted (POST), e.g. a pressed Afvis
//
// stdout: the page's HTML.
// stderr: "CHARTEST_DIAGNOSTICS <json>" - the PHP warnings, notices and fatal errors the page raised.
//
// The slip page writes its date text with IntlDateFormatter. The test stack's PHP has no intl extension,
// so a minimal stand-in is defined when, and only when, the class is missing; it only affects that text.
//
// History:
// 20261221 CL/SZ SST-970 Created for LoenTotalRowTest.
// 20261221 CL/SZ SST-976 Optional form fields (argv 3) post the page, for LoenRejectedCopyTest.
// 20261225 CL/MMR SST-1315 Brought to the live branch for LoenDecimalQuantityTest.

if ($argc < 3) {
    fwrite(STDERR, "usage: php run_loen_page.php <session_id> <query string> [form fields]\n");
    exit(2);
}
$sessionId = $argv[1];
$post = $argv[3] ?? null;

if (!class_exists('IntlDateFormatter')) {
    // stand-in for the intl class (see the header); the slip's date text is not under test
    class IntlDateFormatter
    {
        const FULL = 0;
        const NONE = -1;

        public function __construct(...$args)
        {
        }

        public function setPattern($pattern)
        {
            return true;
        }

        public function format($value)
        {
            if ($value instanceof DateTimeInterface) {
                return $value->format('d-m-Y');
            }
            return date('d-m-Y', is_numeric($value) ? (int)$value : (int)strtotime((string)$value));
        }
    }
}

error_reporting(E_ALL);
$chartestDiagnostics = array();
set_error_handler(static function ($no, $message, $file, $line) use (&$chartestDiagnostics) {
    $chartestDiagnostics[] = "$message at " . basename($file) . ":$line";
    return true; // collected, not printed: the legacy page is warning-noisy
});
register_shutdown_function(static function () use (&$chartestDiagnostics) {
    $last = error_get_last();
    if ($last !== null && in_array($last['type'], array(E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR), true)) {
        $chartestDiagnostics[] = $last['message'] . ' at ' . basename($last['file']) . ':' . $last['line'];
    }
    fwrite(STDERR, "\nCHARTEST_DIAGNOSTICS " . json_encode($chartestDiagnostics) . "\n");
});

$_SERVER['REQUEST_METHOD'] = $post === null ? 'GET' : 'POST';
$_SERVER['REQUEST_URI'] = '/saldi/sager/loen.php' . ($argv[2] === '' ? '' : '?' . $argv[2]);
$_SERVER['PHP_SELF'] = '/saldi/sager/loen.php';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_USER_AGENT'] = 'chartest';

parse_str($argv[2], $_GET);
$_POST = array();
if ($post !== null) {
    parse_str($post, $_POST);
}
$_REQUEST = array_merge($_GET, $_POST);

ini_set('session.save_path', sys_get_temp_dir());
session_id($sessionId); // the page's @session_start() picks this id up -> online row matches

chdir(dirname(__DIR__, 3) . '/sager'); // the page includes ../includes/... relative paths

include __DIR__ . '/../../../sager/loen.php';
