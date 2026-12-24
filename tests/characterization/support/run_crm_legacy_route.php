<?php
// tests/characterization/support/run_crm_legacy_route.php
//
// Router script for PHP's built-in web server (php -S, started by CrmLegacyRouteBackChipTest) for the old CRM entry
// scripts that only redirect to the CRM through includes/crmLegacyRoute.php (debitor/historikkort.php,
// debitor/debitor.php?valg=historik, ...). The test sends a real HTTP GET to /saldi/<page>?<query> with the session
// cookie (PHPSESSID) and the navigation history before the request as JSON in the X-Chartest-History header. The
// router writes that history (temp/nav_<session>.json) and runs the page. The page's status and Location header go to
// the client as real HTTP headers, so the test checks the redirect the browser gets.
// When the page has redirected, the router follows the Location header the page actually sent (headers_list(), which
// the built-in server keeps) like the browser: the CRM page records itself (nav_push, with the same popup flag as
// includes/online.php) and asks page_came_from() for the topbar's came-from chip. Without a redirect (a retired write
// action answers 405) there is no CRM visit. The last line of the response body is JSON:
// {"location": <Location header the page sent, or null>, "after": <history after the request>,
//  "crm": <history after the CRM visit, or null>, "back": <chip or false>}.
// Request headers such as Sec-Fetch-Dest or X-Requested-With reach the page as usual and stay set for the CRM visit
// (a background request follows the redirect with the same headers).
// PHP warnings and notices go to the server's stderr (display_errors=stderr), so the JSON stays the last body line.
//
// History:
// 20261217 CL/MMR Created for CrmLegacyRouteBackChipTest (SST-1151).
// 20261217 CL/MMR Codex round 1: request headers (fetch/XHR), warnings on stderr instead of a blanket handler, checked cleanup.
// 20261224 CL/MMR Review (PR #1440): the page runs behind PHP's built-in web server, so the test gets its real status and Location header.
//                 The CRM visit follows the Location header the page sent, not an address from the caller.
//                 It passes the popup flag like online.php.

$chartestPath = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
$chartestPage = substr($chartestPath, strlen('/saldi/'));
if (strncmp($chartestPath, '/saldi/', 7) !== 0 || !preg_match('#^debitor/[a-z_]+\.php$#', $chartestPage)) {
    http_response_code(404);
    echo "unknown page $chartestPath\n";
    return;
}
$chartestSessionId = (string) ($_COOKIE['PHPSESSID'] ?? '');
if (!preg_match('/^[A-Za-z0-9]+$/', $chartestSessionId)) {
    http_response_code(400);
    echo "missing session cookie\n";
    return;
}

error_reporting(E_ALL);
ini_set('display_errors', 'stderr'); // the legacy page's warnings stay visible on the server's stderr, off the JSON

$_SERVER['PHP_SELF'] = "/saldi/$chartestPage";
$_SERVER['SCRIPT_NAME'] = "/saldi/$chartestPage";
$_SERVER['SCRIPT_FILENAME'] = dirname(__DIR__, 3) . "/$chartestPage";

session_id($chartestSessionId); // the page's @session_start() picks this id up -> online row matches

require_once __DIR__ . '/../../../includes/stdFunc/navStack.php';
if (!is_dir(dirname(_nav_file()))) {
    mkdir(dirname(_nav_file()), 0777, true);
}
_nav_write((array) json_decode((string) ($_SERVER['HTTP_X_CHARTEST_HISTORY'] ?? '[]'), true));

register_shutdown_function(static function (): void {
    $after = _nav_read();
    $location = null;
    foreach (headers_list() as $header) {
        if (stripos($header, 'Location:') === 0) {
            $location = trim(substr($header, strlen('Location:')));
        }
    }
    $crm = null;
    $back = false;
    $status = http_response_code();
    // The page's Location is relative to its own folder (debitor/): '../debitor/crm.php?…' -> 'debitor/crm.php?…'.
    if ($status >= 300 && $status < 400 && $location !== null && strncmp($location, '../', 3) === 0) {
        $target = substr($location, 3);
        // The browser follows the redirect: the CRM page records itself and asks for its came-from chip.
        $_SERVER['REQUEST_URI'] = '/saldi/' . $target;
        $_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'] = '/saldi/' . (string) parse_url($target, PHP_URL_PATH);
        $_SERVER['SCRIPT_FILENAME'] = dirname(__DIR__, 3) . '/' . (string) parse_url($target, PHP_URL_PATH);
        parse_str((string) parse_url($target, PHP_URL_QUERY), $_GET);
        $_POST = [];
        $_REQUEST = $_GET;
        nav_push(null, !empty($_GET['popup']) || !empty($_POST['popup'])); // as includes/online.php
        require_once __DIR__ . '/../../../includes/stdFunc/pageChrome.php';
        $back = page_came_from(array(array('label' => 'Debitor'), array('label' => 'CRM')));
        $crm = _nav_read();
    }
    echo "\n" . json_encode(array('location' => $location, 'after' => $after, 'crm' => $crm, 'back' => $back)) . "\n";
    if (is_file(_nav_file())) {
        unlink(_nav_file());
    }
});

chdir(dirname(__DIR__, 3) . '/debitor'); // the pages use ../includes/... relative includes

include __DIR__ . '/../../../' . $chartestPage;
