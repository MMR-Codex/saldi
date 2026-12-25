<?php
// tests/characterization/support/run_voucher_status.php
//
// Child-process runner for «Gavekort status» on the POS screen: voucherstatus() in
// debitor/pos_ordre_includes/voucherFunc/checkVoucher.php, which debitor/pos_ordre.php calls when the status form
// (voucherstatus=status, giftcardNumber=<the typed number>) is posted.
//
// pos_ordre.php itself needs a till login and draws the whole till, so the runner loads what voucherstatus() calls
// the way pos_ordre.php does (includes/std_func.php and the voucher file) and posts the form to the function.
// A database error is turned into an exception ($db_throw_errors), so it is reported instead of the error box.
// findtekst() looks for ../importfiler, so it runs in a scratch directory that has it as a link to the repository's.
//
// argv: 1 = tenant database
//       2 = the typed gift card number
//
// Prints one JSON line on stdout:
//   dbError - the lookup failed with a database error
//   alerts  - the text of each alert() the function printed, as the browser shows it (null when the
//             alert is not a valid JavaScript string, so the browser shows nothing)
//   html    - everything the function printed
//
// History:
// 20261225 CL/MMR SST-1317 Created for PosVoucherStatusTest.
// 20261225 CL/MMR SST-1317 \n and \r in an alert are read as the line break and carriage return they stand for (Codex round 1).

if ($argc < 3) {
    fwrite(STDERR, "usage: php run_voucher_status.php <tenant_db> <number>\n");
    exit(2);
}
$tenantDb = $argv[1];

$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['REQUEST_URI'] = '/saldi/debitor/pos_ordre.php';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_USER_AGENT'] = 'chartest';
$_POST = ['voucherstatus' => 'status', 'giftcardNumber' => $argv[2]];

$chartestScratch = sys_get_temp_dir() . '/chartest_voucher_' . getmypid();
mkdir($chartestScratch . '/page', 0700, true);
mkdir($chartestScratch . '/temp/' . $tenantDb, 0700, true);
symlink(dirname(__DIR__, 3) . '/importfiler', $chartestScratch . '/importfiler');
chdir($chartestScratch . '/page');

include_once __DIR__ . '/../../../includes/db_query.php';
include_once __DIR__ . '/../../../includes/connect.php';
include_once __DIR__ . '/../../../includes/std_func.php';
include_once __DIR__ . '/../../../debitor/pos_ordre_includes/voucherFunc/checkVoucher.php';

$connection = db_connect($sqhost, $squser, $sqpass, $tenantDb, __FILE__ . " linje " . __LINE__);
if (!$connection || !db_select_database($connection, $tenantDb)) {
    fwrite(STDERR, "could not connect to $tenantDb\n");
    exit(1);
}
$db = $tenantDb;
$sprog_id = 1;
$brugernavn = 'chartest';
$GLOBALS['db_throw_errors'] = true;

$dbError = false;
ob_start();
try {
    voucherstatus(0, 0);
} catch (RuntimeException $e) {
    $dbError = true;
}
$html = (string)ob_get_clean();

$alerts = [];
if (preg_match_all("/<script type='text\\/javascript'>alert\\((.*?)\\);<\\/script>/s", $html, $m)) {
    foreach ($m[1] as $literal) {
        // a JavaScript string in single quotes, with backslash escapes
        if (preg_match("/^'((?:[^'\\\\\\n]|\\\\.)*)'$/s", $literal, $s)) {
            // \n and \r are a line break and a carriage return, any other escaped character stands for itself
            $alerts[] = preg_replace_callback('/\\\\(.)/s', fn($c) => ['n' => "\n", 'r' => "\r"][$c[1]] ?? $c[1], $s[1]);
        } else {
            $alerts[] = null;
        }
    }
}

foreach (glob("$chartestScratch/temp/$tenantDb/{,.}*", GLOB_BRACE) ?: [] as $file) {
    if (is_file($file)) {
        unlink($file);
    }
}
rmdir("$chartestScratch/temp/$tenantDb");
rmdir("$chartestScratch/temp");
unlink("$chartestScratch/importfiler");
rmdir("$chartestScratch/page");
rmdir($chartestScratch);

echo "\n" . json_encode(['dbError' => $dbError, 'alerts' => $alerts, 'html' => $html], JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
