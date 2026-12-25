<?php
//                ___   _   _   ___  _     ___  _ _
//               / __| / \ | | |   \| |   |   \| / /
//               \__ \/ _ \| |_| |) | | _ | |) |  <
//               |___/_/ \_|___|___/|_||_||___/|_\_\
//
// ---- debitor/pos_ordre_includes/voucherFunc/checkVoucher.php --- ver 5.1.1 --- 2026.12.25 ---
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
// Copyright (c) 2021-2026 Danosoft ApS
// --------------------------------------------------------------------------
// 20261225 CL/MMR SST-1317 «Gavekort status» answers «ikke fundet» without a lookup for a number that cannot be a gift card number (empty, letters, an apostrophe).
//                 The lookup on the numeric barcode gave a database error.
//                 The answer is escaped for the alert, so an apostrophe in the gift card item's name no longer hides it.
// 20261225 CL/MMR SST-1332 SQL functions are written without a space before the parenthesis (sum(, count(): MySQL and MariaDB read «sum (» as an unknown function and stopped the query.

/**
 * The gift card number as typed in «Gavekort status», or null when it cannot be a gift card number.
 *
 * The barcode column is numeric, so only digits (with the decimals the column stores, as a printed receipt shows them)
 * can match; anything else would stop the lookup with a database error.
 */
function voucherStatusBarcode(string $typed): ?string {
	$typed = trim($typed);
	return preg_match('/^[0-9]{1,15}(\.[0-9]{1,3})?$/', $typed) ? $typed : null;
}

/** The text as a JavaScript string for alert(), which puts it between single quotes in a script element. */
function voucherStatusAlertText(string $txt): string {
	return addcslashes($txt, "\\'\"\r\n</>");
}

function voucherstatus($id,$konto_id) {
	global $sprog_id;

	if ($_POST['voucherstatus'] == "status") {
		$typed = trim((string)ifset($_POST, 'giftcardNumber', ''));
		$barcode = voucherStatusBarcode($typed);
		$gkId = 0;
		if ($barcode !== null) {
			$qtxt="select id,item_id from voucher where barcode = '" . db_escape_string($barcode) . "'";
			$r = db_fetch_array(db_select($qtxt,__FILE__ . " linje " . __LINE__));
			if ($r) {
				$gkId   = (int)$r['id'];
				$itemId = (int)$r['item_id'];
			}
		}
		if ($gkId) {
			$qtxt="select beskrivelse from varer where id = '$itemId'";
			$r = db_fetch_array(db_select($qtxt,__FILE__ . " linje " . __LINE__));
			$gkName = $r['beskrivelse'];
            
			$qtxt="select sum(amount+vat) as amount from voucheruse where voucher_id = '$gkId'";
			$gkUses = db_fetch_array(db_select($qtxt,__FILE__ . " linje " . __LINE__));
			$amount = $gkUses[0];
			$amount = number_format((float)$amount, 2, ',', '.');
			$alertTxt="$gkName #" . $typed . ": Saldo: $amount";
		} else {
			$alertTxt=findtekst('2255|Gavekortnummer', $sprog_id) . ": " . $typed . ": ".findtekst('1926|ikke fundet!', $sprog_id);
		}
		alert(voucherStatusAlertText($alertTxt));
	} else {
		print "<p>".findtekst('2254|Indtast nummer', $sprog_id).":</p>\n";
		print "<form name=\"voucherstatus\" action=\"pos_ordre.php\" method=\"post\" autocomplete=\"off\">\n";
		print findtekst('2255|Gavekortnummer', $sprog_id).": <input id='giftcardStatus' name=\"giftcardNumber\" type=\"text\" /><br />\n";
		print "<input value=\"status\" type=\"submit\" name=\"voucherstatus\"/>\n";
		print "</form>\n";
		print "<script>window.onload = function() { $('#giftcardStatus').focus(); } </script>";
	}
}