<?php
// 20261224 CL/MMR SST-1212 The journal writes kontroller() makes while it checks a save (deleting a line whose Bilag is "-", and storing a foreign-currency line's rate) wait until the save knows whether it opens Finansopslag.
//
// Since SST-1212 a name that matches more than one account no longer stops the save in the middle: every line is
// checked first, and Finansopslag opens afterwards. kontroller() used to make these writes at once, so a line marked
// "-" was deleted although a later line refused the save, or while the lookup was still on screen and might be left.
// During the check they are held in the session; without a lookup they are made right after the check (as before),
// with a lookup they are made when its last way back saves the lines, and a refused save drops them.

/**
 * Hold a journal write for the save being checked, when kassekladde.php asked for that (kk_hold_journal_writes).
 *
 * @param int    $kladde_id Journal (kladdeliste.id).
 * @param string $kind      'delete' (kkDeleteJournalLine()) or 'valutakurs' (kkJournalLineRate()).
 * @param mixed  $id        The line (kassekladde.id).
 * @param mixed  $value     The rate, for 'valutakurs'.
 * @return bool Whether it was held; false means the caller makes the write now.
 */
function kkHoldJournalWrite($kladde_id, $kind, $id, $value = null) {
	$kladde_id = (int)$kladde_id;
	if (empty($GLOBALS['kk_hold_journal_writes']) || $kladde_id <= 0 || (int)$id <= 0) {
		return false;
	}
	$_SESSION['kk_lookup_writes'][$kladde_id][] = array('kind' => (string)$kind, 'id' => (int)$id, 'value' => $value);
	return true;
}

/**
 * Make the journal writes held for the journal, or drop them, and forget them either way.
 *
 * @param int  $kladde_id Journal (kladdeliste.id).
 * @param bool $make      true: make them now; false: the save was refused, drop them.
 */
function kkRunHeldJournalWrites($kladde_id, $make) {
	$kladde_id = (int)$kladde_id;
	$held = if_array($_SESSION, array('kk_lookup_writes', $kladde_id));
	unset($_SESSION['kk_lookup_writes'][$kladde_id]);
	if (!$make) {
		return;
	}
	foreach ($held as $write) {
		$kind = ifset($write, 'kind', '');
		if ($kind === 'delete') {
			kkDeleteJournalLine(ifset($write, 'id', 0));
		} elseif ($kind === 'valutakurs') {
			kkJournalLineRate(ifset($write, 'id', 0), ifset($write, 'value', ''));
		}
	}
}

/**
 * Store the exchange rate of a saved foreign-currency line (moved here from kontroller()).
 *
 * @param mixed $id   The line (kassekladde.id).
 * @param mixed $kurs The rate.
 */
function kkJournalLineRate($id, $kurs) {
	$id = (int)$id;
	if ($id > 0) {
		db_modify("update kassekladde set valutakurs = '" . db_escape_string((string)$kurs) . "' where id = '$id'", __FILE__ . " linje " . __LINE__);
	}
}

/**
 * Delete a journal line whose Bilag was set to "-" (moved here from kontroller(), unchanged otherwise). A line with an
 * attached document is not deleted. An invoice Hent ordrer moved here goes back to status 3 when its last journal line
 * is deleted and nothing of it is in the ledger, unless it may have lost its stock lines.
 *
 * @param mixed $id The line (kassekladde.id).
 */
function kkDeleteJournalLine($id) {
	$id = (int)$id;
	if ($id <= 0) {
		return;
	}
	$qtxt = "select id from documents where source = 'kassekladde' and source_id = '$id'";
	if (db_fetch_array(db_select($qtxt, __FILE__ . " linje " . __LINE__))) {
		alert('Fjern vedhæftet bilag før du sletter linjen');
		return;
	}
	$r = db_fetch_array(db_select("select ordre_id from kassekladde where id = $id", __FILE__ . " linje " . __LINE__));
	$qtxt = "delete from kassekladde where id = $id";
	db_modify($qtxt, __FILE__ . " linje " . __LINE__);
	// 20261117 Hent ordrer (finans/hentordrer.php) sets an invoice to status 4 when it moves it here. When its last
	// journal line is deleted and nothing of it is in the ledger, it goes back to status 3, so it can be fetched again.
	$hentetOrdre = $r ? (int)$r['ordre_id'] : 0;
	if ($hentetOrdre) {
		$tilbage = "where id = $hentetOrdre and status = 4 ";
		$tilbage.= "and not exists (select 1 from kassekladde where ordre_id = $hentetOrdre) ";
		$tilbage.= "and not exists (select 1 from transaktioner where ordre_id = $hentetOrdre)";
		$ro = db_fetch_array(db_select("select fakturanr from ordrer $tilbage", __FILE__ . " linje " . __LINE__));
		// 20261207 The move deleted the invoice's stock lines (posnr < 0) from the order, so a second move would post it
		// without its stock value and cost of sales: such an invoice stays moved, as before 20261117.
		if ($ro && hent_order_may_have_lost_stock_lines($hentetOrdre)) {
			$fakturanr = preg_replace('/[^0-9A-Za-z_-]/', '', (string)$ro['fakturanr']);   // goes into an inline script
			alert("Faktura $fakturanr har lagerposteringer, som Hent ordrer ikke kan danne igen, så den kan ikke hentes igen. Fakturaen er ikke bogført: indtast dens posteringer, også lagerposteringerne, i kassekladden.");
		} elseif ($ro) {
			db_modify("update ordrer set status = 3 $tilbage", __FILE__ . " linje " . __LINE__);
		}
	}
}
