<?php
// --- includes/crmLegacyRoute.php --- ver 5.1.1 --- 2026.12.23 ---
// Copyright (c) 2026 Danosoft ApS
// 20261110 CDX/ASR Keep old CRM bookmarks usable without maintaining unprotected legacy mutation handlers.
// 20261217 CL/MMR SST-1151 The redirect is left out of the navigation history, and so are earlier CRM visits.
//                 The topbar's came-from chip on the CRM then leads back to the page the user came from (Historik on the customer card: the card).
//                 Only an ordinary page visit changes the history: pop-up windows (popup=1, or the card's window.open with returside luk.php) and background requests leave it as before.
// 20261223 CL/MMR SST-1151 review: earlier CRM visits are only left out for a visit from the customer card (returside or the last page in the history is debitorkort.php).
//                 A return to the CRM through the old route (Tilbage on a document or bilag page goes through historikkort.php) cuts the history back to the CRM visit, as before.

/** @var string $crmLegacyTab Fixed target tab supplied by the legacy entry script. */

if (!function_exists('crm_legacy_keep_history')) {
    /**
     * SST-1151: online.php records every page in the navigation history, this redirect too, and crm.php then offered
     * it as the page the user came from: the chip led here and straight back to the CRM. This puts the history back as
     * it was before the request. For a visit from the customer card it also leaves out earlier CRM visits: opening the
     * CRM from the card is a new visit after the card, not a return that cuts the history back to the old visit (which
     * hid the chip). Any other visit keeps them, so a return to the CRM (Tilbage on a document or bilag page goes
     * through historikkort.php) still cuts the history back to the CRM visit, as before.
     * Only for an ordinary page visit that online.php recorded (_nav_should_record(): a GET in the page or frame, not a
     * fetch/XHR). A pop-up window keeps today's history: popup=1, or the customer card's window.open with
     * returside=../includes/luk.php when the user has pop-ups.
     *
     * @param list<string> $before      the history read before online.php recorded this request (_nav_read())
     * @param string       $requestUri  this request's URI
     * @param bool         $popupWindow true when the request is a pop-up window
     * @param bool         $fromCard    true for a visit from the customer card (crm_legacy_from_card())
     * @return void
     */
    function crm_legacy_keep_history(array $before, string $requestUri, bool $popupWindow, bool $fromCard): void
    {
        if ($popupWindow || !_nav_should_record($requestUri)) {
            return;
        }
        $kept = array();
        foreach ($before as $url) {
            if (!$fromCard || !crm_legacy_page_is($url, '/debitor/crm.php')) {
                $kept[] = (string) $url;
            }
        }
        _nav_write($kept);
    }

    /**
     * SST-1151 review: true when the request comes from the customer card's Historik link. The card sends
     * returside=debitorkort.php?id=…. A direct request without a returside (an old link or bookmark to
     * historikkort.php?id=…) also counts when the card is the last page in the history. Tilbage on a document or bilag
     * page sends neither and comes after another page, so it stays a return to the CRM.
     *
     * @param list<string> $before    the history read before online.php recorded this request
     * @param mixed        $returside the request's returside value
     * @return bool true when the returside's script is debitorkort.php, or the last history entry is debitor/debitorkort.php
     */
    function crm_legacy_from_card(array $before, $returside): bool
    {
        if (is_string($returside) && $returside !== ''
            && basename((string) parse_url($returside, PHP_URL_PATH)) === 'debitorkort.php') {
            return true;
        }
        return $before !== array() && crm_legacy_page_is((string) end($before), '/debitor/debitorkort.php');
    }

    /**
     * Compares a navigation history entry's path, without its query, with a page.
     *
     * @param mixed  $url  a navigation history entry (request URI), cast to string
     * @param string $page the path the entry should end in, e.g. '/debitor/crm.php'
     * @return bool true when the entry's path ends in $page
     */
    function crm_legacy_page_is($url, string $page): bool
    {
        return substr(_nav_page((string) $url), -strlen($page)) === $page;
    }
}

@session_start();
$s_id = session_id();
ob_start();
$header = 'nix';
$css = '';
$title = 'CRM';
$modulnr = 0;
$permission_key = 'crm.access';
$crmLegacyWrites = !in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', array('GET', 'HEAD'), true)
    || ($_GET['handling'] ?? '') === 'slet' || ($_GET['action'] ?? '') === 'toggle';
$permission_level = $crmLegacyWrites ? 'write' : 'read';
$crmLegacyReturn = $_GET['returside'] ?? '';
$crmLegacyPopup = !empty($_GET['popup']) || (is_string($crmLegacyReturn) && strpos($crmLegacyReturn, 'luk.php') !== false);
include __DIR__ . '/connect.php';
include_once __DIR__ . '/stdFunc/navStack.php';
$crmLegacyNav = _nav_read(); // SST-1151: the history before online.php records this redirect
include __DIR__ . '/online.php';
if (!$crmLegacyWrites) {
    crm_legacy_keep_history($crmLegacyNav, (string) ($_SERVER['REQUEST_URI'] ?? ''), $crmLegacyPopup,
        crm_legacy_from_card($crmLegacyNav, $crmLegacyReturn));
}
include_once __DIR__ . '/std_func.php';
require_permission('crm.access', $permission_level);

$params = array('tab' => in_array($crmLegacyTab ?? '', array('follow', 'cal', 'cust', 'act'), true) ? $crmLegacyTab : 'follow');
$customer = (int) ($_GET['konto_id'] ?? $_GET['id'] ?? 0);
if ($customer > 0 && ($crmLegacyTab ?? '') === 'cust') {
    $params['drawer'] = $customer;
}
foreach (array('inframe', 'popup') as $flag) {
    if (!empty($_GET[$flag])) {
        $params[$flag] = '1';
    }
}
$url = '../debitor/crm.php?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
while (ob_get_level() > 0) {
    ob_end_clean();
}
header('Cache-Control: no-store');
if ($crmLegacyWrites) {
    http_response_code(405);
    header('Allow: GET, HEAD');
    header('Content-Type: text/html; charset=utf-8');
    $message = findtekst('crm.legacy.use_current|Denne gamle CRM-handling er udgået. Åbn CRM for at fortsætte.', (int) ($sprog_id ?? 1));
    echo '<p>' . htmlspecialchars((string) $message, ENT_QUOTES, 'UTF-8') . '</p><p><a href="'
        . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '">CRM</a></p>';
    exit;
}
header('Location: ' . $url, true, 302);
exit;
