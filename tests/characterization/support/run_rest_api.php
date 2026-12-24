<?php
// tests/characterization/support/run_rest_api.php
//
// Runs api/rest_api.php for one request in a child process, as an integration's HTTP call would:
// $_GET from the request, REMOTE_ADDR 127.0.0.1, the page's own directory as the working
// directory. The page answers with exit(json_encode(...)), which reaches stdout.
//
// argv: 1 = JSON object of the GET parameters (db, saldiuser, key, action, ...)
//       2 = optional: the installation's charset, e.g. "LATIN9", to run the API as on such an installation
//           (support/ConnectEncodingStream.php); without it the stack's own includes/connect.php decides
//
// History:
// 20261111 CL/SZ MB-154 Created.
// 20261225 CL/MMR SST-1250 Optional argv 2, the installation's charset, as in run_debitor_order_page.php.

if ($argc < 2) {
	fwrite(STDERR, "usage: php run_rest_api.php <get.json>\n");
	exit(2);
}
$get = json_decode($argv[1], true);
if (!is_array($get)) {
	fwrite(STDERR, "the GET parameters must be a JSON object\n");
	exit(2);
}

$_GET = $get;
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['PHP_SELF'] = '/saldi/api/rest_api.php';

chdir(dirname(__DIR__, 3) . '/api'); // the page includes ../includes/... and writes ../temp/<db>/
if (($argv[2] ?? '') !== '') {
	require_once __DIR__ . '/ConnectEncodingStream.php';
	ConnectEncodingStream::register(dirname(__DIR__, 3) . '/includes/connect.php', $argv[2]);
}
include dirname(__DIR__, 3) . '/api/rest_api.php';
