<?php
// 20261113 CDX/NTR Execute supplier posting against the caller-owned characterization tenant (SD-599).
// 20261113 CDX/NTR Call the extracted supplier posting function directly.
// 20261113 CDX/NTR Exercise the posting interface without loading the debtor order library.
// 20261223 CL/MMR SST-1208 A posting that stops with exit reports whether it rolled its transaction back (CHARTEST_EARLY_EXIT).

if ($argc !== 4) {
    fwrite(STDERR, "usage: run_purchase_posting.php <order_id> <tenant_db> <fiscal_year>\n");
    exit(2);
}
$id = (int)$argv[1];
$tenantDb = $argv[2];
$regnaar = (int)$argv[3];
$sprog_id = 1;
$difkto = 0;
require __DIR__ . '/../../support/bootstrap_invoice_posting.php';
error_reporting(E_ALL);
transaktion('begin');
$chartestDone = false;
// A posting that stops with exit never reaches the commit below. Report the transaction state it left, so a test can
// tell a rollback (idle) from a transaction left open, which PHP would abort only when the connection closes.
register_shutdown_function(static function () use (&$chartestDone): void {
    global $connection;
    if (!$chartestDone) {
        fwrite(STDOUT, 'CHARTEST_EARLY_EXIT transaction=' . pg_transaction_status($connection) . "\n");
    }
});
$row = db_fetch_array(db_select("select art from ordrer where id='$id'", __FILE__ . ' linje ' . __LINE__));
invoice_posting_for_type($row['art'])->post($id, 'characterization');
$out = ['transaction' => pg_transaction_status($connection)];
transaktion('commit');
$chartestDone = true;
ob_end_clean();
fwrite(STDOUT, json_encode($out) . "\n");
