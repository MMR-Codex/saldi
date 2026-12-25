<?php
//                ___   _   _   ___  _     ___  _ _
//               / __| / \ | | |   \| |   |   \| / /
//               \__ \/ _ \| |_| |) | | _ | |) |  <
//               |___/_/ \_|___|___/|_||_||___/|_\_\
//
// --- systemdata/chartOfAccountIncludes/accountSave.php --- ver 5.1.1 --- 2026-12-25 ---
//                           LICENSE
//
// This program is free software. You can redistribute it and / or
// modify it under the terms of the GNU General Public License (GPL)
// which is published by The Free Software Foundation; either in version 2
// of this license or later version of your choice.
// However, respect the following:
//
// It is forbidden to use this program in competition with Saldi.DK ApS
// or other proprietor of the program without prior written agreement.
//
// The program is published with the hope that it will be beneficial,
// but WITHOUT ANY KIND OF CLAIM OR WARRANTY.
// See GNU General Public License for more details.
// http://www.saldi.dk/dok/GNU_GPL_v2.html
//
// Copyright (c) 2003-2026 Danosoft ApS
// ----------------------------------------------------------------------
// 20261225 CL/MMR SST-1268 Created: the save (Gem) of the account card (systemdata/kontokort.php), moved out of the page unchanged except for the escaping below.
//                 Text fields are escaped with db_escape_string() instead of addslashes(), which PostgreSQL does not read as an escape, so a name with an apostrophe is saved.
//                 The name is stored with its backslashes doubled, as addslashes() stored it on PostgreSQL, because the card and Kontoplan show it through stripslashes().
//                 The account id is cast, and a Sum or Resultat account takes its til_kto from the cast account number.
// 20261225 CL/MMR SST-1283 A new account is created in the later fiscal years with the same VAT code, Konto (fra)/(til), Lukket and Map til as in the year it is created in, not with these fields empty.
//                 A heading, sum or result account gets no VAT code also when the form posts its letter code (H, Z, R) with the VAT code of the card it was opened on (Codex round 1).

if (!function_exists('accountNameForStorage')) {
	/**
	 * The account name as kontoplan.beskrivelse holds it: backslashes doubled. addslashes() stored a name that way on
	 * PostgreSQL, and the card (kontokort.php) and Kontoplan (kontoplan.php) show the name through stripslashes(), so
	 * a backslash and an apostrophe both survive a save, a reopen and an unchanged save. Not SQL-escaped.
	 *
	 * @param string $name The name as typed
	 * @return string
	 */
	function accountNameForStorage($name) {
		return str_replace('\\', '\\\\', (string)$name);
	}
}

if (!function_exists('saveAccountCard')) {
	/**
	 * Gem on the account card: create the account (in the fiscal year and every later year that lacks it) or update
	 * it, change its currency, recalculate the balances, and say where to go next.
	 *
	 * @param array $post The posted form ($_POST)
	 * @param int $regnaar The fiscal year in use
	 * @param string $settingsMarker '&settings=1' when the card was opened from Indstillinger, else ''
	 * @return array{
	 *     redirect: string|null,
	 *     refusal: array{kind: string, text: string}|null,
	 *     id: int,
	 *     kontonr: int,
	 *     map_to: int,
	 *     beskrivelse: string,
	 *     kontotype: string,
	 *     moms: string,
	 *     fra_kto: int|string,
	 *     til_kto: int|string,
	 *     saldo: mixed,
	 *     valuta: string,
	 *     genvej: string,
	 *     lukket: string,
	 *     back: array<string, string>
	 * } redirect = the card of the saved account; refusal = the alert to show ('body' = onLoad alert, 'alert' = alert());
	 *   the fields as typed (beskrivelse not escaped) for drawing the form again; back = the report parameters to return with
	 */
	function saveAccountCard(array $post, $regnaar, $settingsMarker) {
		$refusal = null;
		$id = (int)ifset($post, 'id', 0);
		$kontonr = (int)ifset($post, 'kontonr', 0);
		if ($id > 0) {
			$orig = db_fetch_array(db_select("select kontonr from kontoplan where id = '$id'", __FILE__ . " linje " . __LINE__));
			if ($orig && (int)$orig['kontonr'] !== $kontonr) {
				$id = 0;
			}
		}
		$map_to = (int)ifset($post, 'map_to', 0);
		$beskrivelse = (string)ifset($post, 'beskrivelse', '');
		$beskrivelseSql = db_escape_string(accountNameForStorage($beskrivelse));
		$kontotype = db_escape_string((string)ifset($post, 'kontotype', ''));
		$moms = db_escape_string((string)ifset($post, 'moms', ''));
		$fra_kto = (int)ifset($post, 'fra_kto', 0);
		$til_kto = $kontonr;
		$saldo = ifset($post, 'saldo', '');
		$valuta = db_escape_string((string)ifset($post, 'valuta', ''));
		$ny_valuta = db_escape_string((string)ifset($post, 'ny_valuta', ''));
		$genvej = db_escape_string((string)ifset($post, 'genvej', ''));
		$lukket = db_escape_string((string)ifset($post, 'lukket', ''));
		$back = array();
		foreach (array('regnaar', 'maaned_fra', 'maaned_til', 'aar_fra', 'aar_til', 'dato_fra', 'dato_til', 'konto_fra', 'konto_til', 'rapportart') as $key) {
			$back[$key] = (string)ifset($post, $key, '');
		}

		if ($kontotype != 'Z' && $kontotype != 'R') {
			$fra_kto = 0;
			$til_kto = 0;
		}
		if (!$valuta) {
			$valuta = 'DKK';
		}
		if (!$ny_valuta) {
			$ny_valuta = 'DKK';
		}
		if ($ny_valuta != $valuta) {
			$dd = date("Y-m-d");
			$ny_kurs = '';
			if ($ny_valuta == 'DKK') {
				$ny_valutakode = 0;
				$ny_kurs = 100;
			} else {
				$qtxt = "select kodenr from grupper where art='VK' and box1 = '$ny_valuta'";
				$r = db_fetch_array(db_select($qtxt, __FILE__ . " linje " . __LINE__));
				$ny_valutakode = (int)($r['kodenr'] ?? 0);
				$qtxt = "select kurs from valuta where gruppe='$ny_valutakode' and valdate <= '$dd' ";
				$qtxt .= "order by valuta.valdate desc limit 1";
				$r = db_fetch_array(db_select($qtxt, __FILE__ . " linje " . __LINE__));
				if ($r && $r['kurs']) {
					$ny_kurs = $r['kurs'];
				}
			}
			$qtxt = "update kontoplan set valuta ='$ny_valutakode', valutakurs='$ny_kurs' where id = '$id'";
			db_modify($qtxt, __FILE__ . " linje " . __LINE__);
		}
		$types = array('Overskrift' => 'H', 'Drift' => 'D', 'Status' => 'S', 'Lukket' => 'L', 'Sum' => 'Z', 'Resultat' => 'R', 'Sideskift' => 'X');
		if (isset($types[$kontotype])) {
			$kontotype = $types[$kontotype];
		}
		// A heading, sum or result account has no VAT code, also when the form posts the letter code (H, Z, R) and still
		// carries the VAT code of the account the card was opened on
		if (in_array($kontotype, array('H', 'Z', 'R'), true)) {
			$moms = "";
		}

		if ($kontonr < 1) {
			$refusal = array('kind' => 'body', 'text' => 'Kontonummer skal v&aelig;re et positivt heltal');
		} elseif (!$id) {
			$qtxt = "select id from kontoplan where kontonr = $kontonr and regnskabsaar = '$regnaar'";
			if (db_fetch_array(db_select($qtxt, __FILE__ . " linje " . __LINE__))) {
				$refusal = array('kind' => 'body', 'text' => "Der findes allerede en konto med nr: $kontonr");
				$id = 0;
			} else {
				$x = 0;
				$q = db_select("select kodenr from grupper where art = 'RA' order by kodenr", __FILE__ . " linje " . __LINE__);
				while ($r = db_fetch_array($q)) {
					if ($r['kodenr'] >= $x) {
						$x = $r['kodenr'];
					}
				}
				for ($y = $regnaar; $y <= $x; $y++) {
					$qtxt = "select id from kontoplan where kontonr = $kontonr and regnskabsaar = '$y'";
					$q = db_select($qtxt, __FILE__ . " linje " . __LINE__);
					if (!db_fetch_array($q)) {
						// every year gets the fields as typed; the update below only reaches the selected year's row
						$qtxt = "insert into kontoplan (kontonr, beskrivelse, kontotype, primo, regnskabsaar,";
						$qtxt .= "genvej,valuta,valutakurs,moms,fra_kto,til_kto,lukket,map_to)";
						$qtxt .= "values ($kontonr, '$beskrivelseSql', '$kontotype', '0', '$y', '$genvej','0','100',";
						$qtxt .= "'$moms','" . (int)$fra_kto . "','" . (int)$til_kto . "','$lukket','$map_to')";
						db_modify($qtxt, __FILE__ . " linje " . __LINE__);
					}
				}
				$qtxt = "select id from kontoplan where kontonr = $kontonr and regnskabsaar = '$regnaar'";
				$r = db_fetch_array(db_select($qtxt, __FILE__ . " linje " . __LINE__));
				$id = $r ? (int)$r['id'] : 0;
			}
		}
		if ($id > 0) {
			$qtxt = "select id from kontoplan where kontonr = $kontonr and regnskabsaar = '$regnaar' and id!='$id'";
			if (db_fetch_array(db_select($qtxt, __FILE__ . " linje " . __LINE__))) {
				$refusal = array('kind' => 'alert', 'text' => "Der findes allerede en konto med nr: $kontonr");
			} else {
				$qtxt = "update kontoplan set kontonr = $kontonr, beskrivelse = '$beskrivelseSql', kontotype = '$kontotype', ";
				$qtxt .= "moms = '$moms', fra_kto = '$fra_kto', til_kto = '$til_kto', genvej='$genvej', lukket = '$lukket', ";
				$qtxt .= "map_to = '$map_to' where id = '$id'";
				db_modify($qtxt, __FILE__ . " linje " . __LINE__);
			}
		}
		genberegn($regnaar);

		$redirect = null;
		if ($id > 0) {
			$redirect = "kontokort.php?id=" . $id . $settingsMarker;
			foreach ($back as $key => $value) {
				if ($value) {
					$redirect .= "&$key=" . urlencode($value);
				}
			}
		}
		return array(
			'redirect' => $redirect, 'refusal' => $refusal, 'id' => $id, 'kontonr' => $kontonr, 'map_to' => $map_to,
			'beskrivelse' => $beskrivelse, 'kontotype' => $kontotype, 'moms' => $moms, 'fra_kto' => $fra_kto,
			'til_kto' => $til_kto, 'saldo' => $saldo, 'valuta' => $valuta, 'genvej' => $genvej, 'lukket' => $lukket,
			'back' => $back,
		);
	}
}
