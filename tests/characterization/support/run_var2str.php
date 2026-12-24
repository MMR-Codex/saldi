<?php
// tests/characterization/support/run_var2str.php
//
// Child-process runner for var2str() (includes/var2str.php), which fills in an order line's text, e.g. $serienr with
// the serial numbers of the line, as debitor/ordre.php and includes/formfunk.php call it.
//
// argv: 1 = ordre_id, 2 = posnr, 3 = the line text, 4 = tenant db
//
// Prints a single JSON object on the LAST line of stdout: {"text": <the filled-in text>}
//
// History:
// 20261225 CL/MMR SST-1247 Created.

if ($argc < 5) {
    fwrite(STDERR, "usage: php run_var2str.php <ordre_id> <posnr> <text> <tenant_db>\n");
    exit(2);
}
$ordreId = (int)$argv[1];
$posnr = (int)$argv[2];
$text = (string)$argv[3];
$tenantDb = $argv[4];

require __DIR__ . '/bootstrap_ordrefunc.php';
include_once dirname(__DIR__, 3) . '/includes/var2str.php';

$out = ['text' => var2str($text, $ordreId, $posnr, '', '', '', '', '', 'on', '', '')];
while (ob_get_level() > 0) {
    ob_end_clean();
}
fwrite(STDOUT, json_encode($out) . "\n");
