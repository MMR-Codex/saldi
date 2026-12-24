<?php
// --- includes/stdFunc/orderLineVatRate.php --- ver 5.1.1 --- 2026-12-24 ---
// Copyright (c) 2026 Danosoft ApS
// SPDX-License-Identifier: GPL-2.0-or-later
// 20261224 CL/MMR SST-1245 Created: the VAT rate a new line on a customer order gets, for the price preview on an order incl. VAT.
//                 It follows Gem in debitor/ordre.php and opret_ordrelinje() (includes/ordrefunc.php), which pick the rate when the line is saved, and ordre.php, which caps it at the order's rate when the line is shown.
//                 Codex r1: the department is the one the order form sends with Gem, a reverse-charge line has no VAT, and a department change on Gem that changes the order's rate is followed.

/**
 * The department the order form sends with Gem (the field afd), as ordreside() draws it.
 *
 * With more than one department the select shows the order's own department selected, or else the first
 * one; with exactly one there is a hidden field with it; with none there is no field and Gem falls back to
 * the order's stored department.
 *
 * @param int|string|null $afd the order's department as ordreside() has it
 * @param array<int, mixed> $departments the departments (grupper art 'AFD' kodenr) in the order ordreside() lists them
 * @return int the department Gem receives, or 0 when the form sends none
 */
function order_form_department($afd, array $departments): int
{
	$departments = array_values(array_filter($departments, static fn($department): bool => !is_array($department)));
	if (count($departments) > 1) {
		foreach ($departments as $department) {
			if ($department == $afd) {
				return (int)$department;
			}
		}
		return (int)$departments[0];
	}
	if (count($departments) === 1) {
		return (int)$departments[0];
	}
	return 0;
}

/**
 * The VAT rate an item's new order line is shown with after Gem saves it.
 *
 * Gem uses the department the form sends; when it differs from the order's stored department and that
 * department has the setting maxDepVatRate_<department> and its own sales VAT code, the order takes that
 * code's rate. opret_ordrelinje() then stores 0 for a VAT-free group, 0 shown for a reverse-charge line
 * (a debtor group with reverse charge and an item group with reverse charge), the rate of the department's
 * VAT code when maxDepVatRate_<department> exists, else the rate of the VAT code on the item group's sales
 * account in the fiscal year, and the order's rate when no rate is found. ordre.php shows a line without a
 * rate, or with a rate above the order's, at the order's rate. The preview of a picked item's price uses
 * the same result, so it shows the gross price the line gets on Gem.
 *
 * @param int $orderId the order (ordrer.id)
 * @param int|string|null $formDepartment the department the order form sends with Gem (order_form_department()), 0 for none
 * @param string|null $itemGroup the item's group (varer.gruppe, grupper.kodenr with art 'VG')
 * @param float|string|null $orderVatRate the order's VAT rate (ordrer.momssats)
 * @param int|string|null $fiscalYear the fiscal year in use ($regnaar)
 * @return float the rate in percent: 0 for a VAT-free or reverse-charge line, otherwise at most the order's rate
 */
function order_line_vat_rate($orderId, $formDepartment, $itemGroup, $orderVatRate, $fiscalYear): float
{
	$orderVatRate = (float)$orderVatRate;
	$fiscalYear = (int)$fiscalYear;
	$formDepartment = (int)$formDepartment;
	$qtxt = "select ordrer.afd as afd, adresser.gruppe as debitorgruppe from adresser, ordrer ";
	$qtxt .= "where ordrer.id = '" . (int)$orderId . "' and adresser.id = ordrer.konto_id";
	$order = db_fetch_array(db_select($qtxt, __FILE__ . " linje " . __LINE__));
	$storedDepartment = $order ? (int)$order['afd'] : 0;
	// Gem (debitor/ordre.php): another department than the stored one with its own VAT code gives the order that rate
	if ($storedDepartment && $formDepartment && $storedDepartment != $formDepartment && order_department_vat_setting($formDepartment)) {
		$qtxt = "select box2 from grupper where fiscal_year = '$fiscalYear' and kodenr = '$formDepartment' and art = 'SM'";
		if ($vat = db_fetch_array(db_select($qtxt, __FILE__ . " linje " . __LINE__))) {
			$orderVatRate = (float)$vat['box2'];
		}
	}
	// opret_ordrelinje(): the department Gem sent, else the stored one
	$afd = $formDepartment ? $formDepartment : $storedDepartment;

	$qGroup = db_escape_string((string)$itemGroup);
	$qtxt = "select box4,box6,box7 from grupper where art = 'VG' and kodenr = '$qGroup' and fiscal_year = '$fiscalYear'";
	$group = db_fetch_array(db_select($qtxt, __FILE__ . " linje " . __LINE__));
	if (!$group || !$group['box4']) {
		// opret_ordrelinje() refuses such a line; the preview keeps the order's rate
		return $orderVatRate;
	}
	if ($group['box7']) {
		return 0.0;
	}
	if ($group['box6'] && $order) {
		$qDebtorGroup = db_escape_string((string)$order['debitorgruppe']);
		$qtxt = "select box9 from grupper where kodenr = '$qDebtorGroup' and art = 'DG' and fiscal_year = '$fiscalYear'";
		$debtorGroup = db_fetch_array(db_select($qtxt, __FILE__ . " linje " . __LINE__));
		if ($debtorGroup && $debtorGroup['box9']) {
			return 0.0;
		}
	}
	$rate = 0.0;
	if (order_department_vat_setting($afd)) {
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

/**
 * Whether the department has the setting maxDepVatRate_<department>, which gives its lines its own VAT code.
 *
 * @param int $department grupper art 'AFD' kodenr, or 0
 */
function order_department_vat_setting(int $department): bool
{
	$qtxt = "select var_value from settings where var_name = 'maxDepVatRate_" . $department . "'";
	return (bool)db_fetch_array(db_select($qtxt, __FILE__ . " linje " . __LINE__));
}
