<?php
//                ___   _   _   ___  _     ___  _ _
//               / __| / \ | | |   \| |   |   \| / /
//               \__ \/ _ \| |_| |) | | _ | |) |  <
//               |___/_/ \_|___|___/|_||_||___/|_\_\
//
// --- debitor/orderIncludes/orderDepartmentVat.php --- ver 5.1.1 --- 2026-12-25 ---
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
// Copyright (c) 2026-2026 Danosoft ApS
// ----------------------------------------------------------------------
// 20261225 CL/MMR SST-1254 Created: the VAT side of changing the department on a customer order (debitor/ordre.php), moved out of the page.
//                 A department VAT code without a valid VAT account or rate refuses the change with a reason, instead of the SQL error its empty value gave.

/**
 * What changing a customer order to department $afd does to its VAT (setting maxDepVatRate_<afd>).
 *
 * With the setting, the order and its item lines get the rate (box2) and VAT account (box1) of the sales VAT code numbered
 * as the department (grupper art 'SM'). A code whose VAT account is not a whole account number above 0, or whose rate is
 * not a number, refuses the change: its empty value gave an SQL error before.
 *
 * @param int $afd The department the order is changed to.
 * @param int $regnaar The fiscal year in use.
 * @return array{setting: bool, vatCode: bool, rate: float, account: int, refusal: string}
 *         setting: the department has maxDepVatRate_<afd>; vatCode: it has a usable sales VAT code (rate and account set);
 *         refusal: '' or the message why the department is not changed.
 */
function orderDepartmentVat(int $afd, int $regnaar): array
{
	$result = array('setting' => false, 'vatCode' => false, 'rate' => 0.0, 'account' => 0, 'refusal' => '');
	$qtxt = "select var_value from settings where var_name = 'maxDepVatRate_" . $afd . "'";
	if (!db_fetch_array(db_select($qtxt, __FILE__ . " linje " . __LINE__))) {
		return $result;
	}
	$result['setting'] = true;
	$qtxt = "select box1,box2 from grupper where fiscal_year = '" . $regnaar . "' and kodenr = '" . $afd . "' and art = 'SM'";
	if (!$r = db_fetch_array(db_select($qtxt, __FILE__ . " linje " . __LINE__))) {
		return $result; # no VAT code numbered as the department: the rates are left as they are, as before
	}
	$account = trim((string) $r['box1']);
	$rate = trim((string) $r['box2']);
	if (!ctype_digit($account) || !(int) $account) {
		$result['refusal'] = "Manglende konto for salgsmoms: momskode S$afd for afdeling $afd (afdelingen er ikke skiftet)";
	} elseif (!is_numeric($rate)) {
		$result['refusal'] = "Manglende sats for salgsmoms: momskode S$afd for afdeling $afd (afdelingen er ikke skiftet)";
	} else {
		$result['vatCode'] = true;
		$result['rate'] = (float) $rate;
		$result['account'] = (int) $account;
	}
	return $result;
}

/**
 * Give the order and its item lines the department's VAT, as orderDepartmentVat() found it (only when it refused nothing).
 *
 * @param int $orderId ordrer.id
 * @param array{setting: bool, vatCode: bool, rate: float, account: int, refusal: string} $vat
 * @return void
 */
function applyOrderDepartmentVat(int $orderId, array $vat): void
{
	db_modify("update ordrelinjer set vare_id = '0' where vare_id is NULL and ordre_id = '$orderId'", __FILE__ . " linje " . __LINE__);
	if ($vat['vatCode']) {
		$rate = (float) $vat['rate'];
		$account = (int) $vat['account'];
		db_modify("update ordrer set momssats='$rate' where id='$orderId'", __FILE__ . " linje " . __LINE__);
		db_modify("update ordrelinjer set momssats='$rate', vat_account = '$account' where vare_id != '0' and ordre_id = '$orderId'", __FILE__ . " linje " . __LINE__);
	}
}
