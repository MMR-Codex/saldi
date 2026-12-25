<?php
// tests/characterization/support/run_text_filter.php
//
// Child-process runner for KontrolsporTextFilterTest: builds Finans > Kontrolspor's «Søgetekst» filter with the real
// udvaelg() (includes/udvaelg.php) and the field type finans/kontrolspor.php passes for it, and runs it on a temporary
// table of entry texts in the caller-owned test tenant.
//
// argv: 1 = tenant database, 2 = what the user types in «Søgetekst», e.g. "Husleje, januar".
// Prints one JSON line: the texts the filter keeps, sorted.
//
// History:
// 20261225 CL/MMR SST-1308 Created.
// 20261225 CL/MMR SST-1308 E_ALL after the bootstrap, diagnostics on stderr (Codex round 1).

if ($argc < 3) {
    fwrite(STDERR, "usage: php run_text_filter.php <tenant_db> <filter>\n");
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

// The field type kontrolspor.php gives udvaelg() for «Søgetekst» (transaktioner.beskrivelse).
$source = file_get_contents(dirname(__DIR__, 3) . '/finans/kontrolspor.php');
if (!preg_match('/udvaelg\(\$beskrivelse,\s*\'transaktioner\.beskrivelse\',\s*\'([A-Z]*)\'\)/', $source, $m)) {
    fwrite(STDERR, "kontrolspor.php: the «Søgetekst» filter call was not found\n");
    exit(3);
}
$condition = udvaelg($filter, 'transaktioner.beskrivelse', $m[1]);

db_modify("create temp table transaktioner (id serial, beskrivelse text)", __FILE__ . " linje " . __LINE__);
foreach (['Husleje, januar', 'Husleje: januar', 'Husleje februar', 'Varekøb; diverse', 'Varekøb diverse', 'Kl. 12:30 møde'] as $text) {
    db_modify("insert into transaktioner (beskrivelse) values ('" . db_escape_string($text) . "')", __FILE__ . " linje " . __LINE__);
}
$kept = [];
$q = db_select("select beskrivelse from transaktioner where 1=1 $condition", __FILE__ . " linje " . __LINE__);
while ($r = db_fetch_array($q)) {
    $kept[] = $r['beskrivelse'];
}
sort($kept);
echo json_encode(['type' => $m[1], 'condition' => trim($condition), 'kept' => $kept], JSON_UNESCAPED_UNICODE), "\n";
