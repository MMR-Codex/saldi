<?php
// tests/characterization/support/run_posmenu_import.php
//
// Child-process runner for PosMenuExportImportTest: imports a POS menu file the way
// systemdata/importer_posmenu.php does after the upload, with posmenu_import() (includes/posmenu_import.php)
// against the caller-owned test tenant. The page itself moves an uploaded file, which a CLI process cannot.
//
// argv: 1 = tenant database, 2 = the exported file to import
// Prints one JSON line: done = true when posmenu_import() returned.
//
// History:
// 20261225 CL/MMR Created.

$tenantDb = $argv[1];
$chartestFile = $argv[2];
require __DIR__ . '/bootstrap_ordrefunc.php';
require_once dirname(__DIR__, 3) . '/includes/posmenu_import.php';
$out = array('done' => false);
register_shutdown_function(function () use (&$out) {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    fwrite(STDOUT, "\n" . json_encode($out) . "\n");
});
posmenu_import($chartestFile);
$out['done'] = true;
