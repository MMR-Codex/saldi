<?php
// tests/characterization/support/run_batch_stock_repair.php
//
// Child-process runner for the SST-1029 lagerstatus repair (includes/opdat_func/repairBatchStockStatus.php).
// Each run is one login: its own database session, with the real db_select()/db_modify()/transaktion()
// from includes/db_query.php through bootstrap_ordrefunc.php.
//
// argv 1: the file error_log() writes to; argv 2 (last): the tenant db.
// Prints a single JSON object on the last line of stdout: {"result": "done|busy|failed"}.
//
// SALDI_CHAR_MEMORY_LIMIT in the environment, when set, is the child's memory_limit (a login under a small limit).
//
// History:
// 20261217 CL/MMR SST-1029 Created.
// 20261220 CL/MMR SST-1029 SALDI_CHAR_MEMORY_LIMIT (Codex).

if ($argc < 3) {
    fwrite(STDERR, "usage: php run_batch_stock_repair.php <error log> <tenant_db>\n");
    exit(2);
}
$errorLog = $argv[1];
$tenantDb = $argv[2];
if (getenv('SALDI_CHAR_MEMORY_LIMIT')) {
    ini_set('memory_limit', (string)getenv('SALDI_CHAR_MEMORY_LIMIT'));
}

require __DIR__ . '/bootstrap_ordrefunc.php';
require_once __DIR__ . '/../../../includes/opdat_func/repairBatchStockStatus.php';

ini_set('error_log', $errorLog);
$result = repairBatchStockStatus($db_type);
ob_end_clean();
echo json_encode(['result' => $result]) . "\n";
