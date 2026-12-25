<?php
// tests/characterization/support/run_kontrolspor_register_filter.php
//
// Child-process runner for KontrolsporRegisterFilterTest: builds Finans > Kontrolspor's «Kasse» filter with the real
// udvaelg() (includes/udvaelg.php) and the field type finans/kontrolspor.php passes for it, and runs it on a temporary
// table of register numbers (transaktioner.kasse_nr is numeric(15,0)) in the caller-owned test tenant.
//
// argv: 1 = tenant database, 2 = what the user types in «Kasse», e.g. "1" or "1:3".
// Prints one JSON line: the register numbers the filter keeps, sorted as numbers. PHP diagnostics go to stderr.
//
// History:
// 20261225 CL/MMR SST-1324 Created.

if ($argc < 3) {
    fwrite(STDERR, "usage: php run_kontrolspor_register_filter.php <tenant_db> <filter>\n");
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

// The field type kontrolspor.php gives udvaelg() for «Kasse» (transaktioner.kasse_nr).
$source = file_get_contents(dirname(__DIR__, 3) . '/finans/kontrolspor.php');
if (!preg_match('/udvaelg\(\$kassenumre,\s*\'transaktioner\.kasse_nr\',\s*\'([A-Z_]*)\'\)/', $source, $m)) {
    fwrite(STDERR, "kontrolspor.php: the «Kasse» filter call was not found\n");
    exit(3);
}
$condition = udvaelg($filter, 'transaktioner.kasse_nr', $m[1]);

db_modify("create temp table transaktioner (id serial, kasse_nr numeric(15,0) default '0')", __FILE__ . " linje " . __LINE__);
foreach (['0', '1', '2', '3', '10', '11', '12', '21', '100', '1001', '1000000000'] as $kasse) {
    db_modify("insert into transaktioner (kasse_nr) values ('$kasse')", __FILE__ . " linje " . __LINE__);
}
$kept = [];
$q = db_select("select kasse_nr from transaktioner where 1=1 $condition", __FILE__ . " linje " . __LINE__);
while ($r = db_fetch_array($q)) {
    $kept[] = (int)$r['kasse_nr'];
}
sort($kept);
echo json_encode(['type' => $m[1], 'condition' => trim($condition), 'kept' => $kept]), "\n";
