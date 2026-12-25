<?php
// tests/characterization/support/run_dropshipping_page.php
//
// Child-process runner for the purchase order's delivery address page (kreditor/orderIncludes/dropshipping.php):
// one GET request with a fabricated session that CharacterizationEnv has seeded in the `online` table. The page
// ends with header() + exit after a pick, so its output is collected in a shutdown function.
//
// argv: 1 = JSON {"get":{...}}, 2 = session id (must match the seeded online row), 3 = file for the page's output
//
// History:
// 20261225 CL/MMR SST-1314 Created.

if ($argc < 4) {
    fwrite(STDERR, "usage: php run_dropshipping_page.php <request json> <session_id> <page file>\n");
    exit(2);
}
[, $requestJson, $sessionId, $pageFile] = $argv;
$request = json_decode($requestJson, true);

error_reporting(E_ERROR | E_PARSE); // the legacy page is warning-noisy

$_GET = $request['get'] ?? [];
$_POST = [];
$_REQUEST = $_GET;
$query = http_build_query($_GET);
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/saldi/kreditor/orderIncludes/dropshipping.php' . ($query !== '' ? "?$query" : '');
$_SERVER['PHP_SELF'] = '/saldi/kreditor/orderIncludes/dropshipping.php';
$_SERVER['QUERY_STRING'] = $query;
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_USER_AGENT'] = 'chartest';

ini_set('session.save_path', sys_get_temp_dir());
session_id($sessionId);

chdir(dirname(__DIR__, 3) . '/kreditor/orderIncludes'); // the page's links and styles are relative to its folder

ob_start();
register_shutdown_function(static function () use ($pageFile): void {
    $page = '';
    while (ob_get_level() > 0) {
        $page = ob_get_clean() . $page;
    }
    file_put_contents($pageFile, $page);
    fwrite(STDOUT, "CHARTEST_PAGE_DONE\n");
});
include __DIR__ . '/../../../kreditor/orderIncludes/dropshipping.php';
