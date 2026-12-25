<?php
// tests/characterization/support/run_kontoprint_range.php
//
// Child-process runner for includes/formfunk.php kontoprint() when it prints the account statement of a range of
// accounts as PDF (Debitor > Rapporter > Kontokort > Udskriv, and Åbne poster's print), without e-mail.
//
// kontoprint() writes one PostScript/HTML document for every selected account under temp/<db>/<folder>/ and then
// sends the browser on to includes/udskriv.php. This runner calls it, reads the PostScript document it wrote, prints the
// account numbers of the debtors whose statement is in it, in the document's order, and removes the folder again.
//
// Usage: php run_kontoprint_range.php <tenant_db> <konto_fra> <konto_til> <kontonr> [<kontonr> ...]
//   The kontonr arguments are the candidate accounts the test made; each is reported as printed or not.
//
// Prints a single JSON object on the LAST line of stdout: {"printed": [kontonr, ...]}.
//
// History:
// 20261225 CL/MMR SST-1329 Created.

if ($argc < 5) {
    fwrite(STDERR, "usage: php run_kontoprint_range.php <tenant_db> <konto_fra> <konto_til> <kontonr> ...\n");
    exit(2);
}
$tenantDb = $argv[1];
$from = $argv[2];
$to = $argv[3];
$candidates = array_slice($argv, 4);
if (!preg_match('/^[a-z0-9_]+$/', $tenantDb)) {
    fwrite(STDERR, "unknown tenant name\n");
    exit(2);
}

require __DIR__ . '/bootstrap_ordrefunc.php';
include __DIR__ . '/../../../includes/forfaldsdag.php';
include __DIR__ . '/../../../includes/formfunk.php';

if (!is_dir("../temp/$db")) {
    mkdir("../temp/$db", 0700, true);
}
$ps2pdf = '';
$pdftk = '';
$charset = 'UTF-8';
$formularsprog = 'dansk';

ob_start();
kontoprint($from, $to, '01-01-2026', '31-12-2026', 'D', '');
ob_end_clean();

$printed = array();
$ps = is_file("$printfilnavn.ps") ? file_get_contents("$printfilnavn.ps") : '';
foreach ($candidates as $accountNo) {
    // the test names each debtor "Interval konto <kontonr> A"; the statement prints the name
    $at = strpos($ps, "konto $accountNo ");
    if ($at !== false) {
        $printed[$at] = $accountNo;
    }
}
ksort($printed); // in the order the statements are in the document
$printed = array_values($printed);
foreach (array('ps', 'htm', 'pdf') as $ext) {
    if (is_file("$printfilnavn.$ext")) {
        unlink("$printfilnavn.$ext");
    }
}
if (is_dir($mappe)) {
    rmdir($mappe);
}

while (ob_get_level() > 0) {
    ob_end_clean();
}
fwrite(STDOUT, json_encode(array('printed' => $printed), JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
