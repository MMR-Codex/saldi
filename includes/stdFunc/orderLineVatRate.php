<?php
// --- includes/stdFunc/orderLineVatRate.php --- ver 5.1.1 --- 2026-12-24 ---
// Copyright (c) 2026 Danosoft ApS
// SPDX-License-Identifier: GPL-2.0-or-later
// 20261224 CL/MMR SST-1245 Created: the VAT rate a new line on a customer order gets, for the price preview on an order incl. VAT.
//                 It follows opret_ordrelinje() (includes/ordrefunc.php), which picks the rate when the line is saved, and ordre.php, which caps it at the order's rate when the line is shown.

/**
 * The VAT rate an item's new order line is shown with after it is saved.
 *
 * opret_ordrelinje() stores the rate of the VAT code on the item group's sales account in the fiscal year
 * (or the department's rate when the setting maxDepVatRate_<department> exists), 0 for a VAT-free group,
 * and the order's rate when no rate is found. ordre.php then shows a line without a rate, or with a rate
 * above the order's, at the order's rate. The preview of a picked item's price uses the same result,
 * so it shows the gross price the line gets on Gem.
 *
 * @param int $orderId the order (ordrer.id); its department is used, as opret_ordrelinje() does on Gem
 * @param string|null $itemGroup the item's group (varer.gruppe, grupper.kodenr with art 'VG')
 * @param float|string|null $orderVatRate the order's VAT rate (ordrer.momssats)
 * @param int|string|null $fiscalYear the fiscal year in use ($regnaar)
 * @return float the rate in percent: 0 for a VAT-free group, otherwise at most the order's rate
 */
function order_line_vat_rate($orderId, $itemGroup, $orderVatRate, $fiscalYear): float
{
	$orderVatRate = (float)$orderVatRate;
	$fiscalYear = (int)$fiscalYear;
	$qGroup = db_escape_string((string)$itemGroup);
	$qtxt = "select box4,box7 from grupper where art = 'VG' and kodenr = '$qGroup' and fiscal_year = '$fiscalYear'";
	$group = db_fetch_array(db_select($qtxt, __FILE__ . " linje " . __LINE__));
	if (!$group || !$group['box4']) {
		// opret_ordrelinje() refuses such a line; the preview keeps the order's rate
		return $orderVatRate;
	}
	if ($group['box7']) {
		return 0.0;
	}
	$order = db_fetch_array(db_select("select afd from ordrer where id = '" . (int)$orderId . "'", __FILE__ . " linje " . __LINE__));
	$afd = $order ? (int)$order['afd'] : 0;
	$rate = 0.0;
	$qtxt = "select var_value from settings where var_name = 'maxDepVatRate_" . $afd . "'";
	if (db_fetch_array(db_select($qtxt, __FILE__ . " linje " . __LINE__))) {
		$qtxt = "select box2 from grupper where fiscal_year = '$fiscalYear' and kodenr = '$afd' and art = 'SM'";
		if ($vat = db_fetch_array(db_select($qtxt, __FILE__ . " linje " . __LINE__))) {
			$rate = (float)$vat['box2'];
		}
	} else {
		$qAccount = db_escape_string((string)$group['box4']);
		$qtxt = "select moms from kontoplan where kontonr = '$qAccount' and regnskabsaar = '$fiscalYear'";
		$account = db_fetch_array(db_select($qtxt, __FILE__ . " linje " . __LINE__));
		if ($account && $vatCode = (int)substr((string)$account['moms'], 1)) {
			$qtxt = "select box2 from grupper where art = 'SM' and kodenr = '$vatCode' and fiscal_year = '$fiscalYear'";
			if ($vat = db_fetch_array(db_select($qtxt, __FILE__ . " linje " . __LINE__))) {
				$rate = (float)$vat['box2'];
			}
		}
	}
	if (!$rate || $rate > $orderVatRate) {
		$rate = $orderVatRate;
	}
	return $rate;
}

