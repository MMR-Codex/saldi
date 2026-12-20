<?php
// tests/characterization/support/run_formularprint_delivery.php
//
// Child-process runner for includes/formfunk.php formularprint() with delivery notes (SST-1194).
//
// Runs the print the way debitor/formularprint.php does: one order id, or a comma list of order ids
// for a batch print (id -1 with ?skriv=<ids>&ordre_antal=<n>, as Massefakturering opens it), and the
// delivery number in the global $lev_nr (?lev_nr=, 0 when none is chosen). send_mails() is replaced
// by a recorder before formfunk.php loads, so nothing leaves the machine.
//
// Usage: php run_formularprint_delivery.php <ordre_id[,ordre_id...]> <formular, e.g. 3 or 4,3> <tenant_db> [lev_nr]
//
// Prints a single JSON object on the LAST line of stdout: the return value, the recorded mails and
// every file in temp/<db>/<bruger_id>/.
//
// History:
// 20261220 CL/MMR SST-1194: created.

/**
 * Set by bootstrap_ordrefunc.php (included below):
 * @var string $db the tenant database
 * @var int $bruger_id the characterization user
 */

if ($argc < 4) {
    fwrite(STDERR, "usage: php run_formularprint_delivery.php <ordre_id[,ordre_id...]> <formular> <tenant_db> [lev_nr]\n");
    exit(2);
}
$ordreIds = array_map('intval', explode(',', $argv[1]));
$printId = count($ordreIds) > 1 ? -1 : $ordreIds[0];
if ($printId === -1) {
    $_GET['skriv'] = implode(',', $ordreIds);
    $_GET['ordre_antal'] = count($ordreIds);
}
$printFormular = $argv[2];
$tenantDb = $argv[3];

$sentMails = array();
function send_mails($ordre_id, $filnavn, $email, $mailsprog, $form_nr, $subjekt, $mailtext, $mailbilag, $mailnr)
{
    global $sentMails;
    $sentMails[] = array('ordre_id' => $ordre_id, 'email' => $email, 'file' => basename($filnavn));
    return 'OK';
}

require __DIR__ . '/bootstrap_ordrefunc.php';
include __DIR__ . '/../../../includes/formfunk.php';
error_reporting(E_ALL);
$printLevNr = (int) ifset($argv, 4, 0);

/** @return array<string, string> file name => contents */
function run_formularprint_delivery_files(string $dir): array
{
    $files = array();
    foreach (is_dir($dir) ? scandir($dir) : array() as $file) {
        if ($file !== '.' && $file !== '..' && is_file("$dir/$file")) {
            $files[$file] = file_get_contents("$dir/$file");
        }
    }
    ksort($files);
    return $files;
}

// debitor/formularprint.php sets $lev_nr from ?lev_nr= at the top level; formularprint() reads the global.
$lev_nr = $printLevNr;
ob_start();
$returned = formularprint($printId, $printFormular, $printLevNr, 'UTF-8', 'PDF');
ob_get_clean();

ob_end_clean();
fwrite(STDOUT, json_encode(array(
    'returned' => $returned,
    'mails' => $sentMails,
    'print_files' => run_formularprint_delivery_files("../temp/$db/" . abs($bruger_id)),
), JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
