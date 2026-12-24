<?php
// tests/characterization/support/run_levering_no_transaction.php
//
// Child-process runner for one levering() call (includes/ordrefunc.php) WITHOUT a transaction around it, the way
// debitor/massefakt.php delivers an order before it invoices it (hurtigfakt 'on', genfakt 'on', webservice empty).
// Every write levering() makes before a stop stays in the database, so a test can see that a stop wrote nothing.
// levering() ends the request on a stop, so a shutdown function reports what it printed and that it exited.
//
// argv: 1 = ordre_id, 2 = tenant db
//
// Prints a single JSON object on the LAST line of stdout:
//   returned  levering()'s answer (null when it exited)
//   printed   what levering() printed
//   exited    true when levering() ended the request itself
//
// History:
// 20261224 CL/MMR SST-1247 Created.

if ($argc < 3) {
    fwrite(STDERR, "usage: php run_levering_no_transaction.php <ordre_id> <tenant_db>\n");
    exit(2);
}
$ordreId = (int)$argv[1];
$tenantDb = $argv[2];

require __DIR__ . '/bootstrap_ordrefunc.php';
error_reporting(E_ALL);

$out = ['returned' => null, 'printed' => '', 'exited' => true];
$finished = false;
register_shutdown_function(static function () use (&$out, &$finished): void {
    if ($finished) {
        return;
    }
    // levering() called exit: its output is still in the buffer opened around the call.
    $out['printed'] = ob_get_level() > 0 ? (string)ob_get_contents() : '';
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    fwrite(STDOUT, json_encode($out) . "\n");
});

ob_start();
$out['returned'] = levering($ordreId, 'on', 'on');
$out['printed'] = (string)ob_get_clean();
$out['exited'] = false;

$finished = true;
while (ob_get_level() > 0) {
    ob_end_clean();
}
fwrite(STDOUT, json_encode($out) . "\n");
