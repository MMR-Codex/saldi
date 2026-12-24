<?php
// tests/restapi/support/run_product_group_save.php
//
// Child-process runner for VareGruppeModel::save() with a write from another connection in between, which an
// HTTP request cannot time: it loads a product group the way restapi/endpoints/v1/products/groups/ does
// (includes/db_query.php, connect.php and std_func.php, the account database through db_connect() and
// db_select_database(), global $db and $regnaar set), then a second connection commits box14 = argv 3,
// then the loaded model gets the new description (argv 4) and is saved.
//
// argv: 1 = tenant database
//       2 = grupper id of the product group
//       3 = box14 the second connection commits after the load
//       4 = the description the model saves
//
// Prints one JSON line on stdout: {"saved": <what save() returned>}.
//
// History:
// 20261224 CL/MMR SST-1229 Created for ReferenceDataEndpointsTest.

/**
 * Injected by ../../../includes/connect.php, included below:
 * @var string $sqhost
 * @var string $squser
 * @var string $sqpass
 */

if ($argc < 5) {
    fwrite(STDERR, "usage: php run_product_group_save.php <tenant_db> <group id> <box14> <description>\n");
    exit(2);
}
$tenantDb = $argv[1];
$groupId = (int)$argv[2];
$box14 = $argv[3];
$description = $argv[4];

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
TestDatabase::query($other, 'UPDATE grupper SET box14 = $1 WHERE id = $2', [$box14, $groupId]);
pg_close($other);

$group->setDescription($description);
echo "\n" . json_encode(['saved' => $group->save()]) . "\n";
