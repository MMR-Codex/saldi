<?php
//                         ___   _   _   ___  _
//                        / __| / \ | | |   \| |
//                        \__ \/ _ \| |_| |) | |
//                        |___/_/ \_|___|___/|_|
//
// --- includes/alignOpenpostIncludes/splitPayment.php --- ver 5.1.1 --- 2026-12-25 ---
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
// but WITHOUT ANY KIND OF CLAIM OR WARRANTY.
// See GNU General Public License for more details.
// http://www.saldi.dk/dok/GNU_GPL_v2.html
//
// Copyright (c) 2026 Danosoft ApS
// ----------------------------------------------------------------------
// 20261225 CL/MMR SST-1276 Created: the payment split from includes/udlign_openpost.php, with the copied text, account number, currency, dates and project escaped, so a text with an apostrophe no longer stops the split.
//                 They are escaped as they come from the database, without converting them again (Codex round 1).

if (!function_exists('alignSplitPayment')) {
	/**
	 * Splits the payment on an open post whose amount the user lowered on the Udlign page: the post keeps the new
	 * amount, and the rest is written as a new open post on the same account with the same voucher, text, dates,
	 * currency and project, no invoice reference and not settled.
	 *
	 * @param int    $postId         The open post being settled (openpost.id).
	 * @param float  $amount         Its amount as the form showed it, in the account currency.
	 * @param float  $newAmount      The amount the user entered, in the account currency.
	 * @param string $invoiceRef     Its invoice reference; a payment without one is not split.
	 * @param string $accountCurrency The account's currency (the group's box3).
	 * @param string $postCurrency   The post's currency.
	 * @param float  $conversionRate The rate from the account currency to the post's currency; 0 when none.
	 * @return string The alert to show, '' when the payment was split.
	 */
	function alignSplitPayment(int $postId, float $amount, float $newAmount, string $invoiceRef, string $accountCurrency, string $postCurrency, float $conversionRate): string
	{
		if (!(($amount > 0 && $amount - $newAmount > 0) || ($amount < 0 && $amount - $newAmount < 0))) {
			return "Bel&oslash;b m&aring; ikke &oslash;ges";
		}
		if (!trim($invoiceRef)) {
			return "For at opsplitte en betaling skal posteringen tilknyttes et gyldigt fakturanummer";
		}
		if ($accountCurrency != $postCurrency && $conversionRate) { #20130529
			$newAmount = afrund($newAmount / $conversionRate, 2);
			$amount = afrund($amount / $conversionRate, 2);
		}
		$rest = $amount - $newAmount;
		$r = db_fetch_array(db_select("select * from openpost where id = $postId", __FILE__ . " linje " . __LINE__));
		if (!$r) {
			return "Fakturanummer ikke gyldigt, postering ikke opsplittet";
		}
		// A column the post has no value in stays empty on the rest, as on the post itself. The values come from the
		// database in the connection's encoding, so they are escaped without a second conversion (false).
		$text = static function ($value): string {
			return $value === null ? 'NULL' : "'" . db_escape_string((string)$value, false) . "'";
		};
		$number = static function ($value): string {
			return ($value === null || $value === '') ? 'NULL' : (string)(float)$value;
		};
		$columns = array(
			'konto_id'    => (string)(int)$r['konto_id'],
			'konto_nr'    => $text($r['konto_nr']),
			'faktnr'      => "''",
			'amount'      => "'" . (float)$rest . "'",
			'refnr'       => ($r['refnr'] === null || $r['refnr'] === '') ? 'NULL' : (string)(int)$r['refnr'],
			'beskrivelse' => $text($r['beskrivelse']),
			'udlignet'    => "'0'",
			'transdate'   => $text($r['transdate']),
			'kladde_id'   => ($r['kladde_id'] === null || $r['kladde_id'] === '') ? 'NULL' : (string)(int)$r['kladde_id'],
			'udlign_id'   => "'0'",
			'valuta'      => $text($r['valuta']),
			'valutakurs'  => $number($r['valutakurs']),
			'bilag_id'    => (string)(int)$r['bilag_id'],
			'projekt'     => $text($r['projekt']),
		);
		if ($r['forfaldsdate']) { #20130525
			$columns['forfaldsdate'] = $text($r['forfaldsdate']);
		}
		$qtxt = "insert into openpost (" . implode(',', array_keys($columns)) . ") values (" . implode(',', $columns) . ")";
		db_modify($qtxt, __FILE__ . " linje " . __LINE__);
		db_modify("update openpost set amount = '" . (float)$newAmount . "' where id = $postId", __FILE__ . " linje " . __LINE__);
		return '';
	}
}
