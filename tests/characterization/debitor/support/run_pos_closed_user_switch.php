<?php
// tests/characterization/debitor/support/run_pos_closed_user_switch.php
//
// Child-process runner for PosClosedUserSwitchTest (SST-1195, live).
// It loads the real skift_bruger(), posUserClosed() and posUserClosedAlert() from debitor/pos_ordre.php (the page itself
// cannot be included in a test) with the database, text and style lookups stood in for, and runs one case:
// - "dialog": shows the user-switch dialog for "users" with "active" as the session's user;
// - "ekspedient": the Ekspedient button (skift_bruger=2) asks for the user "name" with "targetStatus";
// - "password": the dialog's post for the user "name" with "targetStatus", the password check answered by "passwordOk".
// A user is {"name": "...", "status": ...}; a user without "status" (and a case without "targetStatus") is a ledger
// without the status column. The includes of connect.php and online.php are only recorded.
//
// argv: 1 = JSON case. Prints one JSON line: the dialog's options, the alert text (or null), the refresh target,
// the active user afterwards, the includes and the database writes.
//
// History:
// 20261224 CL/MMR SST-1195: created. ifset(), if_isset() and if_array() are the real helpers from includes/std_func.php (Codex r1).

$case = json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR);
error_reporting(E_ALL);
ini_set('display_errors', 'stderr');

$brugernavn = $case['active'];
$s_id = 'sst1195test';
$db = 'sst1195test';
$ifs = '12px';
$sprog_id = 1;
$writes = [];
$included = [];
// the real lookup helpers from includes/std_func.php (doc/ai/convention_ifset.md), loaded before the case is read
$stdFunc = __DIR__ . '/../../../../includes/std_func.php';
foreach (['function ifset(', 'function ifset_resolve_default(', 'function if_isset(', 'function if_array('] as $helper) {
	eval(extractBlock($stdFunc, $helper));
}
$rows = array_map(function ($user) {
	$row = ['id' => '7', 'brugernavn' => $user['name']];
	if (array_key_exists('status', $user)) {
		$row['status'] = $user['status'];
	}
	return $row;
}, if_array($case, 'users'));

/** @return string */
function db_select($qtxt, $spor) { return $qtxt; }
/**
 * The user list comes from the case, the asked-for user has the case's status, and the password check answers passwordOk.
 *
 * @return array<string, mixed>|false
 */
function db_fetch_array($query)
{
	global $rows, $case;
	if (strpos($query, 'from brugere order by') !== false) {
		return $rows ? array_shift($rows) : false;
	}
	if (strpos($query, ' and (kode = ') !== false) {
		return ifset($case, 'passwordOk', false) ? ['id' => '7'] : false;
	}
	if (strpos($query, 'from brugere where') !== false) {
		$row = ['id' => '7', 'brugernavn' => $case['name']];
		if (array_key_exists('targetStatus', $case)) {
			$row['status'] = $case['targetStatus'];
		}
		return $row;
	}
	if (strpos($query, 'select status from ordrer') === 0) {
		return ['status' => '1'];
	}
	return false;
}
/** @return string */
function saldikrypt($id, $kode) { return 'krypt'; }
/** @return string */
function db_escape_string($text) { return str_replace("'", "''", $text); }
/** @return bool */
function db_modify($qtxt, $spor) { global $writes; $writes[] = $qtxt; return true; }
/** @return string */
function findtekst($id, $sprog_id) { return 'tekst ' . $id; }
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

$page = __DIR__ . '/../../../../debitor/pos_ordre.php';
eval(str_replace(
	// both the page's include forms (the old relative one is still on the page before SST-1195)
	["include(__DIR__ . '/../includes/connect.php');", "include(__DIR__ . '/../includes/online.php');",
		'include("../includes/connect.php");', 'include("../includes/online.php");'],
	["\$GLOBALS['included'][] = 'connect.php';", "\$GLOBALS['included'][] = 'online.php';",
		"\$GLOBALS['included'][] = 'connect.php';", "\$GLOBALS['included'][] = 'online.php';"],
	extractBlock($page, 'function skift_bruger(')));
// loaded when the page has them, so the test also runs against the page before SST-1195 (skift_bruger() calls them,
// so a page that calls them without having them still fails)
foreach (['function posUserClosed(', 'function posUserClosedAlert('] as $marker) {
	if (strpos((string)file_get_contents($page), $marker) !== false) {
		eval(extractBlock($page, $marker));
	}
}

ob_start();
register_shutdown_function(function () {
	global $writes, $brugernavn, $included;
	$html = (string)ob_get_clean();
	preg_match_all('/<option>([^<]*)<\/option>/', $html, $matches);
	$alert = preg_match('/onLoad="javascript:alert\(([^"]*)\)"/', $html, $m) ? html_entity_decode($m[1], ENT_QUOTES) : null;
	$refresh = preg_match('/URL=([^"]*)"/', $html, $m) ? $m[1] : null;
	echo json_encode(['options' => $matches[1], 'alert' => $alert, 'refresh' => $refresh, 'user' => $brugernavn,
		'included' => $included, 'writes' => $writes]) . "\n";
});
if ($case['mode'] === 'dialog') {
	skift_bruger(null, null, 1);
} elseif ($case['mode'] === 'ekspedient') {
	$_GET = ['id' => '12', 'menu_id' => '3'];
	skift_bruger($case['name'], null, 2);
} else {
	$_GET = [];
	skift_bruger($case['name'], 'x', 1);
}
