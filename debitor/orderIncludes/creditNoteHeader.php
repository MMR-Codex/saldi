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

/**
 * What a credit note made with Kreditér on debitor/ordre.php takes over from the header of the invoice it credits.
 *
 * - omvbet: the invoice's reverse charge ('on' or ''), so the credit note draws the O/B box and credits no VAT the
 *   invoice never charged.
 * - procenttillag: the invoice's percentage surcharge, or null. bogfor() in includes/ordrefunc.php adds the surcharge as
 *   a line on the current surcharge item («Varenr. for procenttillæg», grupper DIV 3 box13) when the credit note is
 *   invoiced. The page's line copy skips the invoice's surcharge line only when that line is on the current surcharge
 *   item; then the credit note needs the percentage to credit it. When the surcharge item was changed or removed after
 *   the invoice, the old line is copied and credited as an ordinary line, so the credit note gets no percentage (null),
 *   or the surcharge would be credited twice.
 *
 * @param int    $invoiceId     ordrer.id of the credited invoice (the page's kred_ord_id).
 * @param string $surchargeItem The current surcharge item number (the page's $procentvare), '' when none is set.
 * @return array{omvbet: string, procenttillag: float|null}
 */
function credit_note_invoice_header(int $invoiceId, string $surchargeItem): array {
	$header = array('omvbet' => '', 'procenttillag' => null);
	$qtxt = "select omvbet, procenttillag from ordrer where id = '$invoiceId'";
	$invoice = db_fetch_array(db_select($qtxt, __FILE__ . " linje " . __LINE__));
	if (!$invoice) {
		return $header;
	}
	if ($invoice['omvbet']) {
		$header['omvbet'] = 'on';
	}
	$percent = (float)$invoice['procenttillag'];
	if ($percent && $surchargeItem !== '') {
		$qtxt = "select id from ordrelinjer where ordre_id = '$invoiceId' and varenr = '" . db_escape_string($surchargeItem) . "' limit 1";
		if (db_fetch_array(db_select($qtxt, __FILE__ . " linje " . __LINE__))) {
			$header['procenttillag'] = $percent;
		}
	}
	return $header;
}
