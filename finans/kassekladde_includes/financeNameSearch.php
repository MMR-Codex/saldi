<?php
// 20261224 CL/MMR SST-1212 Part of an account name typed in Debet or Kredit opens Finansopslag after the save has checked every line.
//
// A name that matches more than one account used to open Finansopslag from kontroller() in the middle of the save,
// before the lines after it were checked and without marking the staged lines (kk_lookup_staged), so the way back
// saved nothing: every line typed without Gem was empty again, and the account picked was not on the line either.
// Now kontroller() queues the lookup and checks the line with the account it had, the save checks the other lines,
// and kassekladde.php opens the queued Finansopslag when no line was refused. The way back (an account, or Tilbage)
// then saves the lines like the Opslag button's way back does; a second name gets its own Finansopslag first.

/**
 * The open finance accounts (types D and S) of the fiscal year whose name contains $text, case-insensitive, in name
 * order. The match kontroller() has always made for a name typed in Debet or Kredit.
 *
 * @param string $text    What was typed in the account field.
 * @param int    $regnaar Fiscal year (kontoplan.regnskabsaar).
 * @return list<string> The matching account numbers.
 */
function kkFinanceNameMatches($text, $regnaar) {
	$text = (string)$text;
	$lower = strtolower($text);
	$upper = strtoupper($text);
	$matches = array();
	$qtxt = "select beskrivelse,kontonr from kontoplan where (kontotype = 'D' or kontotype = 'S') and ";
	$qtxt.= "regnskabsaar='" . (int)$regnaar . "' and lukket != 'on' order by beskrivelse";
	$q = db_select($qtxt, __FILE__ . " linje " . __LINE__);
	while ($r = db_fetch_array($q)) {
		$name = (string)$r['beskrivelse'];
		if (strstr($name, $text) || strstr(strtolower($name), $lower) || strstr(strtoupper($name), $upper)) {
			$matches[] = $r['kontonr'];
		}
	}
	return $matches;
}

/**
 * The account a saved journal line has in Debet or Kredit, '' for a new line or an empty field.
 *
 * @param int    $kladde_id Journal (kladdeliste.id).
 * @param mixed  $id        The line (kassekladde.id), empty for a line that is not saved yet.
 * @param string $column    'debet' or 'kredit'.
 */
function kkSavedAccount($kladde_id, $id, $column) {
	$id = (int)$id;
	$kladde_id = (int)$kladde_id;
	if ($id <= 0 || !in_array($column, array('debet', 'kredit'), true)) {
		return '';
	}
	$r = db_fetch_array(db_select("select $column from kassekladde where id = $id and kladde_id = $kladde_id", __FILE__ . " linje " . __LINE__));
	return ($r && (int)$r[$column]) ? (string)(int)$r[$column] : '';
}

/**
 * An account field a lookup page sent back, made storable: a name that matches one account becomes that account, and a
 * name that matches more than one (Tilbage from Opslag pressed on a typed name) becomes the account the line had. The
 * way back stages the value as it comes, so a name would be saved as 0.
 *
 * @param int    $kladde_id Journal (kladdeliste.id).
 * @param mixed  $id        The line (kassekladde.id), empty for a line that is not saved yet.
 * @param string $column    'debet' or 'kredit'.
 * @param string $type      The field's type (F, D or K); only a finance account is looked up by name.
 * @param string $value     The value sent back.
 * @param int    $regnaar   Fiscal year.
 * @return string
 */
function kkResolveReturnedAccountName($kladde_id, $id, $column, $type, $value, $regnaar) {
	$value = trim((string)$value);
	if (stristr((string)$type, 'd') || stristr((string)$type, 'k') || strlen($value) < 2 || is_numeric($value)) {
		return $value;
	}
	$matches = kkFinanceNameMatches($value, $regnaar);
	if (count($matches) == 1) {
		return (string)$matches[0];
	}
	if (count($matches) > 1) {
		return kkSavedAccount($kladde_id, $id, $column);
	}
	return $value;
}

/**
 * Queue Finansopslag for a form row whose Debet or Kredit holds a name that matches more than one account. The save
 * opens it once every line is checked (kkOpenNextFinanceLookup()).
 *
 * @param int          $kladde_id Journal (kladdeliste.id).
 * @param int          $row       Form row (tmpkassekl.lobenr).
 * @param string       $field     'debe' or 'kred', the form field's prefix.
 * @param list<string> $find      The matching account numbers, the accounts Finansopslag lists.
 * @param string       $text      The name as typed (not escaped), so a refused save can show it again
 *                                (kkFinanceLookupQueueRestore()).
 * @return bool Whether it was queued (a row number is needed to come back to the line).
 */
function kkQueueFinanceLookup($kladde_id, $row, $field, $find, $text) {
	$kladde_id = (int)$kladde_id;
	$row = (int)$row;
	if ($kladde_id <= 0 || $row <= 0 || !in_array($field, array('debe', 'kred'), true)) {
		return false;
	}
	$_SESSION['kk_lookup_queue'][$kladde_id][] = array('row' => $row, 'field' => $field, 'find' => array_values($find), 'text' => (string)$text);
	return true;
}

/** Whether a Finansopslag is queued for the journal. */
function kkFinanceLookupQueued($kladde_id) {
	return !empty($_SESSION['kk_lookup_queue'][(int)$kladde_id]);
}

/**
 * The save was refused, so no Finansopslag opens: the queued rows get the names typed in them back, so the error page
 * shows them as typed, and the queue is emptied.
 *
 * @param int $kladde_id Journal (kladdeliste.id).
 */
function kkFinanceLookupQueueRestore($kladde_id) {
	$kladde_id = (int)$kladde_id;
	$columns = array('debe' => 'debet', 'kred' => 'kredit');
	foreach (if_array($_SESSION, array('kk_lookup_queue', $kladde_id)) as $entry) {
		$column = ifset($columns, ifset($entry, 'field', ''), null);
		if ($column) {
			$qtxt = "update tmpkassekl set $column = '" . db_escape_string((string)$entry['text']) . "' ";
			$qtxt.= "where kladde_id = $kladde_id and lobenr = " . (int)$entry['row'];
			db_modify($qtxt, __FILE__ . " linje " . __LINE__);
		}
	}
	unset($_SESSION['kk_lookup_queue'][$kladde_id]);
}

/**
 * Open Finansopslag for the next queued row and end the request. The lines are staged and checked, so the way back may
 * save them (kk_lookup_staged, as the Opslag button sets it). Returns only when nothing is left to open.
 *
 * @param int $kladde_id Journal (kladdeliste.id).
 */
function kkOpenNextFinanceLookup($kladde_id) {
	$kladde_id = (int)$kladde_id;
	while (!empty($_SESSION['kk_lookup_queue'][$kladde_id])) {
		$entry = array_shift($_SESSION['kk_lookup_queue'][$kladde_id]);
		$row = (int)ifset($entry, 'row', 0);
		if (kkFinanceLookupHasStagedRow($kladde_id, $row)) {
			$_SESSION['kk_lookup_staged'][$kladde_id] = true;
			kkFinanceLookupForStagedRow($kladde_id, $row, ifset($entry, 'find', array()), 'firmanavn', ifset($entry, 'field', '') . $row);
		}
	}
	unset($_SESSION['kk_lookup_queue'][$kladde_id]);
}

/** Whether the journal has a staged line (tmpkassekl) for the form row. */
function kkFinanceLookupHasStagedRow($kladde_id, $row) {
	$qtxt = "select lobenr from tmpkassekl where kladde_id = " . (int)$kladde_id . " and lobenr = " . (int)$row;
	return (bool)db_fetch_array(db_select($qtxt, __FILE__ . " linje " . __LINE__));
}

/**
 * Show Finansopslag for a form row with the line's values as staged (tmpkassekl holds them as typed, not SQL-escaped),
 * so the links back carry each value once; financeLookup() URL-encodes them. Ends the request; returns false only when
 * the row is not staged.
 *
 * @param int    $kladde_id Journal (kladdeliste.id).
 * @param int    $row       Form row (tmpkassekl.lobenr).
 * @param mixed  $find      The accounts to list (array of account numbers), or empty for all.
 * @param string $sort      Passed on to financeLookup().
 * @param string $fokus     The field the chosen account goes into (debe<row> or kred<row>).
 * @return bool
 */
function kkFinanceLookupForStagedRow($kladde_id, $row, $find, $sort, $fokus) {
	$kladde_id = (int)$kladde_id;
	$row = (int)$row;
	$r = db_fetch_array(db_select("select * from tmpkassekl where kladde_id = $kladde_id and lobenr = $row", __FILE__ . " linje " . __LINE__));
	if (!$r) {
		return false;
	}
	include_once(__DIR__ . '/financeLookup.php');
	financeLookup(
		$find, $sort, $fokus, $row, $r['id'] ? (int)$r['id'] : '', $kladde_id, $r['bilag'],
		$r['transdate'], $r['beskrivelse'], $r['d_type'], $r['debet'], $r['k_type'], $r['kredit'], $r['faktura'], $r['amount'],
		$r['momsfri'], $r['afd'], $r['projekt'], $r['ansat'], $r['valuta'], $r['forfaldsdate'], $r['betal_id'], $row
	);
	return true;
}
