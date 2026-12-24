<?php
// tests/restapi/support/run_product_group_save.php
//
// Child-process runner for VareGruppeModel::save() with a write from another connection in between, which an
// HTTP request cannot time: it loads a product group the way restapi/endpoints/v1/products/groups/ does
// (includes/db_query.php, connect.php and std_func.php, the account database through db_connect() and
// db_select_database(), global $db and $regnaar set), then a second connection commits the columns of argv 3,
// then the loaded model gets the setter values of argv 4 and is saved.
//
// argv: 1 = tenant database
//       2 = grupper id of the product group
//       3 = JSON object of grupper columns the second connection commits after the load, e.g. {"box14": "1050"}
//       4 = JSON object of model properties and the values their setters get, e.g. {"description": "Renamed"}
//
// Prints one JSON line on stdout: {"saved": <what save() returned>, "group": <toArray() after the save>}.
//
// History:
// 20261224 CL/MMR SST-1229 Created for ReferenceDataEndpointsTest.
// 20261224 CL/MMR SST-1229 Columns and setter values as JSON, and the model's toArray() after the save is printed.
// 20261224 CL/MMR SST-1229 The usage and error messages describe the two JSON objects with an example.

/**
 * Injected by ../../../includes/connect.php, included below:
 * @var string $sqhost
 * @var string $squser
 * @var string $sqpass
 */

if ($argc < 5) {
    fwrite(STDERR, "usage: php run_product_group_save.php <tenant_db> <group id> <columns JSON> <setters JSON>\n"
        . "  e.g. php run_product_group_save.php <tenant_db> <id> '{\"box14\":\"11006\"}' '{\"description\":\"Edited\"}'\n");
    exit(2);
}
$tenantDb = $argv[1];
$groupId = (int)$argv[2];
$columns = json_decode($argv[3], true);
$setters = json_decode($argv[4], true);
if (!is_array($columns) || !is_array($setters)) {
    fwrite(STDERR, "argv 3 (columns) and 4 (setters) must be JSON objects, e.g. '{\"box14\":\"11006\"}' '{\"description\":\"Edited\"}'\n");
    exit(2);
}

$_SERVER['REQUEST_METHOD'] = 'PUT';
$_SERVER['REQUEST_URI'] = '/restapi/endpoints/v1/products/groups/?id=' . $groupId;
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_USER_AGENT'] = 'resttest';

chdir(dirname(__DIR__, 3) . '/restapi/endpoints/v1/products/groups'); // the endpoint's own directory

include_once __DIR__ . '/../../../includes/db_query.php';
include_once __DIR__ . '/../../../includes/connect.php';
include_once __DIR__ . '/../../../includes/std_func.php';
include_once __DIR__ . '/../../../restapi/core/auth.php';
require_once __DIR__ . '/../../characterization/support/database/TestDatabase.php';

$connection = db_connect($sqhost, $squser, $sqpass, $tenantDb, __FILE__ . " linje " . __LINE__);
if (!$connection || !db_select_database($connection, $tenantDb)) {
    fwrite(STDERR, "could not connect to $tenantDb\n");
    exit(1);
}
$db = $tenantDb;
$regnaar = api_current_fiscal_year();

require_once __DIR__ . '/../../../restapi/models/lager/VareGruppeModel.php';

$group = new VareGruppeModel($groupId);
if (!$group->getId()) {
    fwrite(STDERR, "product group $groupId not found\n");
    exit(1);
}

$other = TestDatabase::connect($tenantDb);
foreach ($columns as $column => $value) {
    if (!preg_match('/\A[a-z_][a-z0-9_]*\z/', (string)$column)) {
        fwrite(STDERR, "bad column name\n");
        exit(2);
    }
    TestDatabase::query($other, "UPDATE grupper SET $column = \$1 WHERE id = \$2", [$value, $groupId]);
}
pg_close($other);

foreach ($setters as $property => $value) {
    $setter = 'set' . ucfirst((string)$property);
    if (!method_exists($group, $setter)) {
        fwrite(STDERR, "no setter for $property\n");
        exit(2);
    }
    $group->$setter($value);
}
$saved = $group->save();
echo "\n" . json_encode(['saved' => $saved, 'group' => $saved === true ? $group->toArray() : null]) . "\n";
