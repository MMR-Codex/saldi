<?php
// tests/characterization/includes/support/tenant_column_repair_runner.php
//
// Child process for TenantColumnRepairTest: one login's tenant_column_repair() (includes/structure/tenantColumnRepair.php,
// called at the end of includes/betweenUpdates.php) in a schema of its own. db_modify() behaves as includes/db_query.php's:
// with $GLOBALS['db_throw_errors'] set a failed statement throws, otherwise it stands for the error box and ends the request
// with exit code 1. Prints one JSON line: what it added and every ALTER and CREATE it ran.
//
// argv: 1 = the SQL fixture database (TestDatabase::sqlFixture()) to connect to; the connection settings come from the
//           same SALDI_CHAR_* environment as the test's. 2 = the schema the tables are in. 3 = "transaction" to call it
//           inside an open transaction (optional).
//
// History:
// 20261220 CL/ASR Created.

if ($argc < 3 || !preg_match('/^[a-z_][a-z0-9_]*$/', $argv[2])) {
    fwrite(STDERR, "usage: php tenant_column_repair_runner.php <database> <schema> [transaction]\n");
    exit(2);
}
require __DIR__ . '/../../support/database/TestDatabase.php';
$GLOBALS['connection'] = TestDatabase::connect($argv[1]);
$GLOBALS['db_type'] = 'postgresql';
$GLOBALS['__statements'] = [];

function db_query_connection($global = false)
{
    return $GLOBALS['connection'];
}
function db_select($q, $where = '')
{
    $r = @pg_query($GLOBALS['connection'], $q);
    if ($r === false) {
        fwrite(STDERR, pg_last_error($GLOBALS['connection']) . " in: $q\n");
        exit(1);
    }
    return $r;
}
function db_modify($q, $where = '')
{
    $GLOBALS['__statements'][] = $q;
    $r = @pg_query($GLOBALS['connection'], $q);
    if ($r === false) {
        if (!empty($GLOBALS['db_throw_errors'])) {
            throw new RuntimeException('Database write failed.');
        }
        // On a page this is the error box, and the request ends.
        fwrite(STDERR, pg_last_error($GLOBALS['connection']) . " in: $q\n");
        exit(1);
    }
    return '0';
}
function db_fetch_array($r)
{
    return pg_fetch_assoc($r);
}

db_select("SET search_path TO {$argv[2]}");
if (($argv[3] ?? '') === 'transaction') {
    db_select("BEGIN");
}
require __DIR__ . '/../../../../includes/structure/tenantColumnRepair.php';

$added = tenant_column_repair();
$alters = array_values(array_filter($GLOBALS['__statements'], static fn($q) => stripos($q, 'ALTER TABLE') === 0 || stripos($q, 'CREATE') === 0));
$lockTimeout = pg_fetch_result(pg_query($GLOBALS['connection'], "SHOW lock_timeout"), 0, 0);
echo json_encode(['added' => $added, 'alters' => $alters, 'lock_timeout_after' => $lockTimeout, 'throw_flag_after' => isset($GLOBALS['db_throw_errors'])]), "\n";
