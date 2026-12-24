<?php
// tests/characterization/support/run_order_line_charset.php
//
// Child runner: adds one line to an order with opret_ordrelinje() (includes/ordrefunc.php), optionally as on an
// installation of another charset (e.g. LATIN9), and reports the PHP warnings and notices opret_ordrelinje() raised in
// ordrefunc.php; others are left to PHP.
// With an item id the line is the item's, as when the order page or the till adds an item it has found; without one,
// the item is looked up by the typed number, which on a LATIN9 installation is converted to ISO-8859-15 first, as the
// browser posts it there.
// A fatal error ends the child without JSON, which the calling test reports.
//
// Usage: run_order_line_charset.php <tenant_db> <order_id> <vare_id|0> <typed number|''> [charset]
//   charset: optional, the installation's charset (e.g. LATIN9), served through support/ConnectEncodingStream.php
//
// History:
// 20261224 CL/MMR SST-1238 Created.

if ($argc !== 5 && $argc !== 6) {
    fwrite(STDERR, "usage: run_order_line_charset.php <tenant_db> <order_id> <vare_id|0> <typed number|''> [charset]\n");
    exit(2);
}
$tenantDb = $argv[1];
$ordreId = (int)$argv[2];
$vareId = (int)$argv[3];
$typed = (string)$argv[4];
$chartestEncode = $argv[5] ?? '';
if ($chartestEncode !== '') {
    require_once __DIR__ . '/ConnectEncodingStream.php';
    ConnectEncodingStream::register(dirname(__DIR__, 3) . '/includes/connect.php', $chartestEncode);
    if ($chartestEncode !== 'UTF8') {
        $typed = mb_convert_encoding($typed, 'ISO-8859-15', 'UTF-8');
    }
}

require __DIR__ . '/bootstrap_ordrefunc.php';

$varenr = $typed;
$beskrivelse = '';
if ($vareId) {
    $r = db_fetch_array(db_select("select varenr from varer where id = '$vareId'", __FILE__ . ' linje ' . __LINE__));
    $varenr = $r['varenr'];
}
$p = db_fetch_array(db_select("select coalesce(max(posnr),0)+1 as posnr from ordrelinjer where ordre_id = '$ordreId'", __FILE__ . ' linje ' . __LINE__));
$posnr = (int)$p['posnr'];

$diagnostics = [];
error_reporting(E_ALL);
set_error_handler(static function (int $no, string $msg, string $file, int $line) use (&$diagnostics): bool {
    if (basename($file) !== 'ordrefunc.php') {
        return false; // PHP reports diagnostics from other files as usual
    }
    $diagnostics[] = "$msg (ordrefunc.php:$line)";
    return true;
});
transaktion('begin');
$answer = opret_ordrelinje(
    $ordreId, $vareId ?: '', $varenr, 1, $beskrivelse, '', 0,
    100, 'DO', '', $posnr, 0, '', '', '', '', 0, 0, '', 0, 0
);
transaktion('commit');
restore_error_handler();

ob_end_clean();
fwrite(STDOUT, json_encode(['opret_ordrelinje' => mb_convert_encoding((string)$answer, 'UTF-8', 'UTF-8'), 'diagnostics' => $diagnostics]) . "\n");
