<?php
// tests/characterization/support/run_source_line_variant.php
//
// Child runner: calls creditorSourceLineVariantId() (kreditor/orderIncludes/sourceLineVariant.php) against the test
// tenant for each case and prints the results as one JSON object.
// A fatal error ends the child without JSON, which the calling test reports.
//
// Usage: run_source_line_variant.php <cases.json> <tenant_db>
//   cases: {"name": [line id, order id, item id], ...}
//
// History:
// 20261224 CL/MMR SST-1193 Created.

if ($argc !== 3) {
    fwrite(STDERR, "usage: run_source_line_variant.php <cases.json> <tenant_db>\n");
    exit(2);
}
$cases = json_decode($argv[1], true);
if (!is_array($cases)) {
    fwrite(STDERR, "cases are not JSON\n");
    exit(2);
}
$tenantDb = $argv[2];

error_reporting(E_ALL);
chdir(dirname(__DIR__, 3) . '/kreditor'); // connect.php uses ../includes/... relative includes
ob_start();
include __DIR__ . '/../../../includes/connect.php';
$connection = db_connect($sqhost, $squser, $sqpass, $tenantDb);
require dirname(__DIR__, 3) . '/kreditor/orderIncludes/sourceLineVariant.php';

$result = [];
foreach ($cases as $name => $args) {
    $result[$name] = creditorSourceLineVariantId($args[0], $args[1], $args[2]);
}
ob_end_clean();
fwrite(STDOUT, json_encode($result) . "\n");
