<?php
//                ___   _   _   ___  _     ___  _ _
//               / __| / \ | | |   \| |   |   \| / /
//               \__ \/ _ \| |_| |) | | _ | |) |  <
//               |___/_/ \_|___|___/|_||_||___/|_\_\
//
// --- debitor/orderIncludes/creditNoteHeader.php --- ver 5.1.1 --- 2026-12-25 ---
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
// 20261225 CL/MMR SST-1336 Created. credit_note_invoice_header(): what a credit note made with Kreditér takes over from the invoice's header.
//                 Codex round 2: credit_note_surcharge_line() identifies the invoice's own surcharge line, which the line copy leaves out.
//                 Codex round 3: the amount is compared in thousandths, so the 0,01 margin is the same at every amount.

/**
 * The invoice's surcharge line, the one bogfor() in includes/ordrefunc.php wrote when the invoice was invoiced, or 0.
 *
 * bogfor() adds the percentage surcharge as the order's last line (posnr after all others), on the surcharge item, with
 * kdo set (not copied by Kopiér/Genfakturer), quantity 1 (or -1) and the surcharge as price: the percentage of the sum
 * of the order's item lines (quantity x price, less the discount in %, times the line's procent), to within 0,01. A line is taken as
 * that surcharge line only when all of this holds for the current surcharge item, so a goods line on an item number
 * that is the surcharge item today, or a surcharge line on an item that no longer is, is not mistaken for it.
 *
 * @param int    $invoiceId     ordrer.id of the invoice.
 * @param string $surchargeItem The current surcharge item number («Varenr. for procenttillæg»), '' when none is set.
 * @param float  $percent       The invoice's ordrer.procenttillag.
 * @return int ordrelinjer.id of the surcharge line, or 0.
 */
function credit_note_surcharge_line(int $invoiceId, string $surchargeItem, float $percent): int {
	if (!$percent || $surchargeItem === '') {
		return 0;
	}
	$qtxt = "select id, varenr, vare_id, antal, pris, rabat, procent, kdo from ordrelinjer where ordre_id = '$invoiceId' order by posnr desc, id desc";
	$q = db_select($qtxt, __FILE__ . " linje " . __LINE__);
	$last = null;
	$sum = 0;
	while ($r = db_fetch_array($q)) {
		if ($last === null) {
			$last = $r;
			continue;
		}
		if ($r['vare_id']) {
			$linjesum = (float)$r['antal'] * (float)$r['pris'];
			if ($r['rabat']) {
				$linjesum -= $linjesum * (float)$r['rabat'] / 100;
			}
			$linjesum -= $linjesum * (100 - (float)$r['procent']) / 100;
			$sum += $linjesum;
		}
	}
	if (!$last || $last['varenr'] !== $surchargeItem || !$last['kdo'] || abs((float)$last['antal']) != 1) {
		return 0;
	}
	// compared in thousandths, the columns' precision, so the 0,01 margin holds the same at every amount
	$expected = (int)round($sum / 100 * $percent * 1000);
	$amount = (int)round((float)$last['antal'] * (float)$last['pris'] * 1000);
	if (abs($amount - $expected) > 10) {
		return 0;
	}
	return (int)$last['id'];
}

/**
 * What a credit note made with Kreditér on debitor/ordre.php takes over from the header of the invoice it credits.
 *
 * - omvbet: the invoice's reverse charge ('on' or ''), so the credit note draws the O/B box and credits no VAT the
 *   invoice never charged.
 * - surchargeLineId: the invoice's surcharge line (credit_note_surcharge_line()), or 0. The page's line copy leaves out
 *   that line, and only that line.
 * - procenttillag: the invoice's percentage surcharge when it has that line, else null. bogfor() then adds the surcharge
 *   again as a line on the current surcharge item when the credit note is invoiced, from the credited lines. Without the
 *   line (the surcharge item was changed or removed after the invoice) every line is copied as it is and the credit note
 *   gets no percentage, so nothing is credited twice.
 *
 * @param int    $invoiceId     ordrer.id of the credited invoice (the page's kred_ord_id).
 * @param string $surchargeItem The current surcharge item number (the page's $procentvare), '' when none is set.
 * @return array{omvbet: string, procenttillag: float|null, surchargeLineId: int}
 */
function credit_note_invoice_header(int $invoiceId, string $surchargeItem): array {
	$header = array('omvbet' => '', 'procenttillag' => null, 'surchargeLineId' => 0);
	$qtxt = "select omvbet, procenttillag from ordrer where id = '$invoiceId'";
	$invoice = db_fetch_array(db_select($qtxt, __FILE__ . " linje " . __LINE__));
	if (!$invoice) {
		return $header;
	}
	if ($invoice['omvbet']) {
		$header['omvbet'] = 'on';
	}
	$percent = (float)$invoice['procenttillag'];
	$header['surchargeLineId'] = credit_note_surcharge_line($invoiceId, $surchargeItem, $percent);
	if ($header['surchargeLineId']) {
		$header['procenttillag'] = $percent;
	}
	return $header;
}
