<?php
// tests/characterization/support/run_order_line_add.php
//
// Child-process runner: adds one line to an order with opret_ordrelinje() from what was typed in the item
// number field (an item number or a variant's barcode), with no item id, no text and no price, the way the
// order page (debitor/ordre.php, new line) calls it.
//
// usage: php run_order_line_add.php <ordre_id> <art, DO> <typed item number or barcode> <antal> <tenant_db> [LATIN9]
// With LATIN9 the connections read and write LATIN9, as on a LATIN9 installation.
// Prints a single JSON object on the LAST line of stdout: what opret_ordrelinje() returned.
//
// History:
// 20261225 CL/MMR SST-1262 Created.

if ($argc < 6) {
    fwrite(STDERR, "usage: php run_order_line_add.php <ordre_id> <art> <typed> <antal> <tenant_db>\n");
    exit(2);
}
$ordreId = (int)$argv[1];
$art = (string)$argv[2];
$typed = (string)$argv[3];
$antal = (float)$argv[4];
$tenantDb = (string)$argv[5];
$charset = $argc > 6 ? (string)$argv[6] : ''; # read before the bootstrap, so no ifset() yet

if ($charset !== '') {
    require_once __DIR__ . '/ConnectEncodingStream.php';
    ConnectEncodingStream::register(dirname(__DIR__, 3) . '/includes/connect.php', $charset); # every connection reads and writes $charset
}
require __DIR__ . '/bootstrap_ordrefunc.php';

transaktion('begin');
$svar = opret_ordrelinje(
    $ordreId, '', $typed, $antal, '', '', 0,
    100, $art, '', '', 0, '', '', '', 0, '', '', '', 0, __LINE__
);
transaktion('commit');

ob_end_clean();
fwrite(STDOUT, json_encode(['opret_ordrelinje' => $svar]) . "\n");
