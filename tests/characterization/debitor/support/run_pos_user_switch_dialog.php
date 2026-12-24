<?php
// tests/characterization/debitor/support/run_pos_user_switch_dialog.php
//
// Child-process runner for PosUserSwitchDialogTest (MB-162).
// It loads the real skift_bruger() from debitor/pos_ordre.php (the page itself cannot be included in a test)
// with the database, text and style lookups stood in for, and shows the user-switch dialog once.
// With "get" in the case it runs the page's real skift_bruger GET block instead, with that query string,
// and also reports every database write the request made.
//
// With "post" in the case it runs the page's real POST block for the dialog (SST-1128), with the password check answered by
// "passwordOk"; the includes of connect.php and online.php in the switch are only recorded.
//
// argv: 1 = JSON case {"users": [...], "active": "...", "preselect": "..."}, {"users": [...], "active": "...", "get": {...}}
//       or {"active": "...", "post": {...}, "passwordOk": true|false}.
//       A user is a name, or {"name": "...", "status": ...} for a user with brugere.status; "targetStatus" in a "post" case
//       is the status of the posted user (left out: a ledger without the status column). With "raw": true the report also has the page's output ("html").
// Prints one JSON line: the dialog's options in order, each with its name and whether it is selected, its hidden
// fields, the target of the page's refresh, whether an alert was shown, the active user afterwards and the list of writes.
//
// History:
// 20261130 CL/MMR MB-162: created.
// 20261203 CL/MMR MB-162: a "get" case runs the real GET block, with ifset() from includes/std_func.php, and records db_modify() calls.
//                 With it, a test shows that the Ekspedient URL skift_bruger=2 writes nothing and only opens the dialog.
// 20261217 CL/MMR SST-1128: a "post" case runs the real POST block of the dialog, and the report also has the dialog's hidden fields, the refresh target, the alert and the active user afterwards.
//                 The helpers from includes/std_func.php are loaded once, before the case is read.
// 20261220 CL/MMR SST-1128 Review: a "post" case may give the order as it is now ("order": {"nr": .., "status": ..} or null), read by posUserSwitchOrder().
//                 A "menuQuery" case runs posUserSwitchMenuQuery() from includes/posmenufunc.php with the menus shown; its optional keys are read with ifset() (Codex).
// 20261224 CL/MMR SST-1195: users may carry brugere.status, and a "post" case may give the posted user's status ("targetStatus"); posUserClosed() and posUserClosedAlert() are loaded with skift_bruger().

$case = json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR);
error_reporting(E_ALL);
ini_set('display_errors', 'stderr');

$brugernavn = $case['active'];
$s_id = 'mb162test';
$db = 'mb162test';
$ifs = '12px';
$sprog_id = 1;
// the real lookup helpers from includes/std_func.php, loaded once before the case is read
$stdFunc = __DIR__ . '/../../../../includes/std_func.php';
foreach (['function ifset(', 'function ifset_resolve_default(', 'function if_array('] as $helper) {
	eval(extractBlock($stdFunc, $helper));
}
$rows = array_map(fn($user) => is_array($user) ? ['brugernavn' => $user['name'], 'status' => $user['status']] : ['brugernavn' => $user],
	if_array($case, 'users'));
$passwordOk = (bool)ifset($case, 'passwordOk', false);
$posNavigationQuery = '';
$writes = [];
$included = [];

/** @return string */
function db_select($qtxt, $spor) { return $qtxt; }
/**
 * The user list comes from the case, the user's id is always found, and the password check answers passwordOk.
 *
 * @return array<string, string>|false
 */
function db_fetch_array($query)
{
	global $rows, $passwordOk;
	if (strpos($query, 'select brugernavn from brugere') === 0 || strpos($query, 'select * from brugere order by') === 0) {
		return $rows ? array_shift($rows) : false;
	}
	if (strpos($query, 'select * from brugere where brugernavn') === 0 && array_key_exists('targetStatus', $GLOBALS['case'])) {
		return ['id' => '7', 'status' => $GLOBALS['case']['targetStatus']];
	}
	if (strpos($query, ' and (kode = ') !== false) {
		return $passwordOk ? ['id' => '7'] : false;
	}
	if (strpos($query, 'select nr, status from ordrer') === 0) {
		$order = ifset($GLOBALS['case'], 'order', null);
		return is_array($order) ? $order : false;
	}
	return ['id' => '7'];
}
/** @return string */
function saldikrypt($id, $kode) { return 'krypt'; }
/** @return string */
function db_escape_string($text) { return str_replace("'", "''", $text); }
/** @return bool */
function db_modify($qtxt, $spor) { global $writes; $writes[] = $qtxt; return true; }
/** @return string */
function findtekst($id, $sprog_id) { return (string)$id; }
/** @return string */
function find_stil($a, $b, $c) { return ''; }
/** @return string */
function nav_popup_query($get, $post) { return ''; }

/**
 * Returns the source of the brace-delimited block that starts at $marker, braces counted on PHP tokens.
 *
 * @return string
 */
function extractBlock(string $file, string $marker): string
{
	$source = (string)file_get_contents($file);
	$start = strpos($source, $marker);
	if ($start === false) {
		fwrite(STDERR, "$marker not found in $file\n");
		exit(1);
	}
	$code = '';
	$depth = 0;
	$opened = false;
	foreach (array_slice(token_get_all('<?php ' . substr($source, $start)), 1) as $token) {
		$text = is_array($token) ? $token[1] : $token;
		$code .= $text;
		if ($text === '{' || (is_array($token) && in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
			$depth++;
			$opened = true;
		} elseif ($text === '}') {
			$depth--;
			if ($opened && $depth === 0) {
				return $code;
			}
		}
	}
	fwrite(STDERR, "end of $marker not found in $file\n");
	exit(1);
}

/**
 * Prints the dialog's options (and the writes) as one JSON line.
 *
 * @return void
 */
function report(string $html): void
{
	global $writes, $brugernavn, $included;
	preg_match_all('/<option( selected)?>([^<]*)<\/option>/', $html, $matches, PREG_SET_ORDER);
	$options = array_map(fn($m) => ['name' => $m[2], 'selected' => $m[1] !== ''], $matches);
	preg_match_all('/<input type="hidden" name="([^"]*)" value="([^"]*)">/', $html, $matches, PREG_SET_ORDER);
	$hidden = [];
	foreach ($matches as $m) {
		$hidden[$m[1]] = $m[2];
	}
	$refresh = preg_match('/URL=([^"]*)"/', $html, $m) ? $m[1] : null;
	$alert = strpos($html, 'alert(') !== false;
	$result = ['options' => $options, 'hidden' => $hidden, 'refresh' => $refresh, 'alert' => $alert,
		'user' => $brugernavn, 'included' => $included, 'writes' => $writes];
	if (ifset($GLOBALS['case'], 'raw', false)) {
		// SST-1195: the page's output itself, to check how the alert is quoted
		$result['html'] = $html;
	}
	echo json_encode($result) . "\n";
}

if (isset($case['menuQuery'])) {
	// the menus the till shows, and the menu the link is drawn in
	$menuCase = if_array($case, 'menuQuery');
	$sidemenu = ifset($menuCase, 'sidemenu', null);
	$bundmenu = ifset($menuCase, 'bundmenu', null);
	eval(extractBlock(__DIR__ . '/../../../../includes/posmenufunc.php', "if (!function_exists('posUserSwitchMenuQuery')) {"));
	echo json_encode(['query' => posUserSwitchMenuQuery(ifset($menuCase, 'menu', ''), ifset($menuCase, 'menuId', null))]) . "\n";
	exit;
}

$page = __DIR__ . '/../../../../debitor/pos_ordre.php';
// the switch re-reads connect.php and online.php; here they are only recorded
eval(str_replace(
	["include(__DIR__ . '/../includes/connect.php');", "include(__DIR__ . '/../includes/online.php');"],
	["\$GLOBALS['included'][] = 'connect.php';", "\$GLOBALS['included'][] = 'online.php';"],
	extractBlock($page, 'function skift_bruger(')));
// loaded when the page has it, so the test also runs against the page before SST-1195 (skift_bruger() calls it, so a page
// that calls it without having it still fails)
if (strpos((string)file_get_contents($page), 'function posUserClosed(') !== false) {
	eval(extractBlock($page, 'function posUserClosed('));
	eval(extractBlock($page, 'function posUserClosedAlert('));
}
if (isset($case['get']) || isset($case['post'])) {
	eval(extractBlock($page, 'function posUserSwitchReturn('));
	eval(extractBlock($page, 'function posUserSwitchOrder('));
}

if (isset($case['post'])) {
	$_GET = [];
	$_POST = $case['post'];
	ob_start();
	// the POST block ends with exit, as the page does; the result is printed on shutdown
	register_shutdown_function(function () {
		report((string)ob_get_clean());
	});
	eval(extractBlock($page, "if (isset(\$_POST['ny_bruger'])) {"));
	exit;
}

if (isset($case['get'])) {
	$_GET = $case['get'];
	$_POST = [];
	ob_start();
	// the GET block ends with exit, as the page does; the result is printed on shutdown
	register_shutdown_function(function () { report((string)ob_get_clean()); });
	eval(extractBlock($page, "if (isset(\$_GET['skift_bruger'])) {"));
	exit;
}

ob_start();
skift_bruger(null, null, 1, $case['preselect']);
report((string)ob_get_clean());
