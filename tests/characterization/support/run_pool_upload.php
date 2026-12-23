<?php
// tests/characterization/support/run_pool_upload.php
// Child-process runner for a pool upload: poolUploadIngest() (includes/docsIncludes/poolUpload.php), the
// function documents.php hands an uploaded file to, against the test tenant and a throwaway pool folder.
// The invoice extraction is answered by a fake transport, so the AI service is never called.
// argv: 1 = tenant database
//       2 = the uploaded file's own name, e.g. "DanlonFaktura-12514206.pdf"
//       3 = the pool folder (created when missing)
//       4 = what the extraction answers, as JSON: {"vendor": ..., "invoice_date": ...}; "off" for AI scan off
//       5 = optional "form": the page's form upload, which documents.php sends without renaming (renameFromInvoice false)
//       6 = optional: a file whose bytes are uploaded, instead of a fresh synthetic PDF (to upload the same content twice);
//           a file that cannot be read ends the runner with exit 3 and a message on stderr
// Prints one JSON line on stdout:
//   result - what poolUploadIngest() returned
//   row    - the pool_files row it registered (filename, subject), or null
// History:
// 20261217 CL/SS Created for PoolUploadKeepsFilenameTest (SST-854).
// 20261217 CL/SS An optional fifth argument "form" runs the page's form upload, which does not rename.
// 20261220 CL/MMR Brought to live from master for PoolUploadDuplicateArchiveColumnsTest.
//                 An optional sixth argument names the file to upload, so a test can send the same content twice.

if ($argc < 5) {
    fwrite(STDERR, "usage: php run_pool_upload.php <tenant db> <file name> <pool dir> <extraction json|off>\n");
    exit(2);
}
[$chartestSelf, $tenantDb, $chartestName, $chartestPoolDir, $chartestAnswer] = $argv;
$chartestForm = ($argv[5] ?? '') === 'form';

error_reporting(E_ERROR | E_PARSE);
$_SERVER['REQUEST_URI'] = '/saldi/includes/documents.php';
$_SERVER['PHP_SELF'] = '/saldi/includes/documents.php';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
chdir(dirname(__DIR__, 3) . '/includes');

ob_start();
include __DIR__ . '/../../../includes/connect.php';
include_once __DIR__ . '/../../../includes/std_func.php';
require_once __DIR__ . '/../../../includes/docsIncludes/invoiceExtractionApi.php';
require_once __DIR__ . '/../../../includes/docsIncludes/poolUpload.php';
$db = $tenantDb;
$sprog_id = 1;
$connection = db_connect($sqhost, $squser, $sqpass, $db);
// A real tenant has the pool table from the page, and norm_amount and the unique file name from the 5.0
// update (includes/opdat_5.0.php); the test template predates them.
poolUploadEnsureSchema();
db_modify('ALTER TABLE pool_files ADD COLUMN IF NOT EXISTS norm_amount NUMERIC(15,3)', __FILE__ . ' line ' . __LINE__);
db_modify('CREATE UNIQUE INDEX IF NOT EXISTS pool_files_filename_uidx ON pool_files (filename)', __FILE__ . ' line ' . __LINE__);

$invoiceExtractionApiDependencies = array(
    'key_resolver' => static function () { return 'test-key'; },
    'transport' => static function () use ($chartestAnswer) {
        return array('response' => json_encode(array('status' => 'success', 'extracted_data' => json_decode($chartestAnswer, true))),
            'http_code' => 200, 'error' => '', 'errno' => 0);
    },
);

$source = sys_get_temp_dir() . '/chartest_pool_' . bin2hex(random_bytes(8)) . '.pdf';
$chartestInput = (string) ifset($argv, 6, '');
if ($chartestInput !== '') {
    $staged = is_file($chartestInput) && copy($chartestInput, $source);
} else {
    $staged = file_put_contents($source, "%PDF-1.4\n% chartest " . bin2hex(random_bytes(16)) . "\n%%EOF\n") !== false;
}
if (!$staged) {
    ob_end_clean();
    fwrite(STDERR, "run_pool_upload.php: could not stage the file to upload" . ($chartestInput !== '' ? " from $chartestInput" : '') . "\n");
    if (is_file($source)) {
        unlink($source);
    }
    exit(3);
}
$result = poolUploadIngest($source, $chartestName, $chartestPoolDir, $chartestAnswer !== 'off', !$chartestForm);
if (is_file($source)) {
    unlink($source);
}
$row = null;
if (!empty($result['filename'])) {
    $row = db_fetch_array(db_select("SELECT filename, subject FROM pool_files WHERE filename = '" . db_escape_string($result['filename']) . "'", __FILE__ . ' line ' . __LINE__)) ?: null;
}
ob_end_clean();
echo "\n" . json_encode(array('result' => $result, 'row' => $row), JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
