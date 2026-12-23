<?php
// tests/characterization/support/run_slet_ordre.php
//
// Child runner: calls slet_ordre(<order id>) the way «Massehandlinger: Slet» in debitor/ordreliste.php does, with the
// order id as the raw text the page receives, and reports what slet_ordre() returned and printed.
// A database error ends the child without JSON (db_query.php stops the script), which the calling test reports.
//
// Usage: run_slet_ordre.php <order id as text> <tenant_db>
//
// History:
// 20261223 CL/MMR SST-1121 Created.

if ($argc !== 3) {
    fwrite(STDERR, "usage: run_slet_ordre.php <order id> <tenant_db>\n");
    exit(2);
}
$rawId = $argv[1];
$tenantDb = $argv[2];

require __DIR__ . '/bootstrap_ordrefunc.php';

ob_end_clean();
ob_start();
$returned = slet_ordre($rawId);
$printed = ob_get_clean();

fwrite(STDOUT, json_encode([
    'done' => true,
    'returned' => $returned === null ? null : (string)$returned,
    'printed' => trim(strip_tags((string)$printed)),
]) . "\n");
