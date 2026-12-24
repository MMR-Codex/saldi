<?php
// tests/characterization/support/run_levering_call.php
//
// Child-process runner for one levering() call (includes/ordrefunc.php) on an existing order, the way the API
// callers make it (webservice set, inside their own transaction) or the order page makes it (webservice empty,
// debitor/levering.php). levering() ends the request on a stop it does not return, so a shutdown function reports
// what it printed and that it exited; the open transaction then ends without a commit.
//
// argv: 1 = ordre_id, 2 = tenant db, 3 = "webservice" or "page", 4 = "quick" (hurtigfakt 'on') or "lines" (the
//       lines' leveres), 5 = "commit" (keep the delivery when levering() answers OK) or "rollback"
//
// Prints a single JSON object on the LAST line of stdout:
//   returned     levering()'s answer (null when it exited)
//   printed      what levering() printed
//   exited       true when levering() ended the request itself
//   writeFailed  true when a write inside levering() failed ($db_modify_fejl)
//
// History:
// 20261224 CL/MMR SST-1247 Created (also used by the batch stop test for API callers).

if ($argc < 6) {
    fwrite(STDERR, "usage: php run_levering_call.php <ordre_id> <tenant_db> <webservice|page> <quick|lines> <commit|rollback>\n");
    exit(2);
}
$ordreId = (int)$argv[1];
$tenantDb = $argv[2];
$mode = $argv[3];
$quick = $argv[4] === 'quick' ? 'on' : null;
$keep = $argv[5] === 'commit';

require __DIR__ . '/bootstrap_ordrefunc.php';
error_reporting(E_ALL);

$out = ['returned' => null, 'printed' => '', 'exited' => true, 'writeFailed' => false];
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

transaktion('begin');
ob_start();
$out['returned'] = levering($ordreId, $quick, null, $mode === 'webservice' ? 'on' : '');
$out['printed'] = (string)ob_get_clean();
$out['exited'] = false;
$out['writeFailed'] = !empty($db_modify_fejl);
transaktion($keep && $out['returned'] === 'OK' && !$out['writeFailed'] ? 'commit' : 'rollback');

$finished = true;
while (ob_get_level() > 0) {
    ob_end_clean();
}
fwrite(STDOUT, json_encode($out) . "\n");
