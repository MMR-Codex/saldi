<?php
//                ___   _   _   ___  _     ___  _ _
//               / __| / \ | | |   \| |   |   \| / /
//               \__ \/ _ \| |_| |) | | _ | |) |  <
//               |___/_/ \_|___|___/|_||_||___/|_\_\
//
// --- debitor/reminderIncludes/changeCurrency.php --- ver 5.1.1 --- 2026-12-25 ---
// LICENSE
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
// but WITHOUT ANY KIND OF CLAIM OR WARRANTY. See
// GNU General Public License for more details.
//
// Copyright (c) 2026 Danosoft ApS
// ----------------------------------------------------------------------
// 20261225 CL/MMR SST-1277 Created: the currency change from debitor/rykker.php, without the stray "<br>" that broke the new currency's rate lookup and without clearing the reminder's inkasso mark.

if (!function_exists('reminderChangeCurrency')) {
	/**
	 * Moves a dunning to another currency: its fee lines (the lines with an item number) are converted from the
	 * current rate to the new currency's rate, and the new currency and rate are stored. A rate is the newest one on
	 * or before the dunning's invoice date; DKK is 100. Nothing is changed when a rate is missing.
	 *
	 * @param int    $reminderId  The dunning (ordrer.id, art R1-R3).
	 * @param string $currency    Its current currency, as the form carried it.
	 * @param string $newCurrency The currency picked under Valuta.
	 * @return string '' when the currency was changed, otherwise the alert to show.
	 */
	function reminderChangeCurrency(int $reminderId, string $currency, string $newCurrency): string
	{
		$r = db_fetch_array(db_select("select valutakurs, fakturadate from ordrer where id = $reminderId", __FILE__ . " linje " . __LINE__));
		if (!$r) {
			return '';
		}
		$invoiceDate = (string)$r['fakturadate'];
		$rate = ($currency == 'DKK') ? 100.0 : (float)$r['valutakurs'];
		if (!$rate) {
			$rate = reminderCurrencyRate($currency, $invoiceDate);
			if (!$rate) {
				return "Ups - ingen valutakurs i $currency d. $invoiceDate";
			}
		}
		$newRate = ($newCurrency == 'DKK') ? 100.0 : reminderCurrencyRate($newCurrency, $invoiceDate);
		if (!$newRate) {
			return "Ups - ingen valutakurs i $newCurrency d. $invoiceDate";
		}
		$qtxt = "update ordrelinjer set pris = pris*$rate/$newRate where varenr != '' and varenr is not NULL and ordre_id = $reminderId";
		db_modify($qtxt, __FILE__ . " linje " . __LINE__);
		// felt_5 (the inkasso mark) is left as it is: the Inkasso button sets it on its own.
		$qtxt = "update ordrer set valuta = '" . db_escape_string($newCurrency) . "', valutakurs = '$newRate' where id = $reminderId";
		db_modify($qtxt, __FILE__ . " linje " . __LINE__);
		return '';
	}
}

if (!function_exists('reminderCurrencyRate')) {
	/**
	 * The newest rate (grupper art 'VK', table valuta) of a currency on or before a date.
	 *
	 * @param string $currency The currency code (grupper.box1).
	 * @param string $date     The date, Y-m-d.
	 * @return float The rate, 0 when there is none.
	 */
	function reminderCurrencyRate(string $currency, string $date): float
	{
		$qtxt = "select kurs from grupper, valuta where grupper.art='VK' and grupper.box1='" . db_escape_string($currency) . "' and ";
		$qtxt.= "valuta.gruppe = " . nr_cast("grupper.kodenr") . " and valuta.valdate <= '" . db_escape_string($date) . "' order by valuta.valdate desc limit 1";
		$r = db_fetch_array(db_select($qtxt, __FILE__ . " linje " . __LINE__));
		return $r ? (float)$r['kurs'] : 0.0;
	}
}
