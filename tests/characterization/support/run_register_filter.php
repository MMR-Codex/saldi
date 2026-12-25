<?php
// tests/characterization/support/run_register_filter.php
//
// Child-process runner for KassesporRegisterFilterTest: builds Debitor > Kassespor's «Kasse» filter with the real
// udvaelg() (includes/udvaelg.php) and the field type debitor/kassespor.php passes for it, and runs it on a temporary
// table of register numbers (ordrer.felt_5 is text) in the caller-owned test tenant.
//
// argv: 1 = tenant database, 2 = what the clerk types in «Kasse», e.g. "1" or "1:3".
// Prints one JSON line: the register numbers the filter keeps, sorted as numbers. PHP diagnostics go to stderr.
//
// History:
// 20261225 CL/MMR SST-1305 Created.
// 20261225 CL/MMR SST-1305 E_ALL after the bootstrap, diagnostics on stderr (review round 1).

if ($argc < 3) {
    fwrite(STDERR, "usage: php run_register_filter.php <tenant_db> <filter>\n");
    exit(2);
}
$tenantDb = $argv[1];
$filter = $argv[2];
require __DIR__ . '/bootstrap_ordrefunc.php';
ob_end_clean();
error_reporting(E_ALL);
ini_set('display_errors', 'stderr');
ini_set('log_errors', '0');
include_once dirname(__DIR__, 3) . '/includes/udvaelg.php';

// The field type kassespor.php gives udvaelg() for «Kasse» (ordrer.felt_5).
$source = file_get_contents(dirname(__DIR__, 3) . '/debitor/kassespor.php');
if (!preg_match('/udvaelg\(\$kasser,\s*\'ordrer\.felt_5\',\s*\'([A-Z]*)\'\)/', $source, $m)) {
    fwrite(STDERR, "kassespor.php: the «Kasse» filter call was not found\n");
    exit(3);
}
$condition = udvaelg($filter, 'ordrer.felt_5', $m[1]);

db_modify("create temp table ordrer (id serial, felt_5 text)", __FILE__ . " linje " . __LINE__);
foreach (['1', '2', '3', '10', '11', '12', '21', '100'] as $kasse) {
    db_modify("insert into ordrer (felt_5) values ('$kasse')", __FILE__ . " linje " . __LINE__);
}
$kept = [];
$q = db_select("select felt_5 from ordrer where 1=1 $condition", __FILE__ . " linje " . __LINE__);
while ($r = db_fetch_array($q)) {
    $kept[] = (int)$r['felt_5'];
}
sort($kept);
echo json_encode(['type' => $m[1], 'condition' => trim($condition), 'kept' => $kept]), "\n";
