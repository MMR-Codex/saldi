<?php
//                ___   _   _   ___  _     ___  _ _
//               / __| / \ | | |   \| |   |   \| / /
//               \__ \/ _ \| |_| |) | | _ | |) |  <
//               |___/_/ \_|___|___/|_||_||___/|_\_\
//
// --- includes/salesInvoicePosting.php --- ver 5.1.1 --- 2026-12-23 ---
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
// Copyright (c) 2003-2026 Danosoft ApS
// -------------------------------------------------------------------------
// 20261113 CDX/NTR Extract debtor invoice ledger posting from ordrefunc.php (SD-599).
// 20261201 CDX/NTR Preserve MB-49 refusal checks for POS card payments that write no ledger rows.
// 20261210 CDX/NTR Carry master's reverse-charge VAT rules and mixed Konto tender posting into the sales engine.
// 20261217 CL/MMR SST-1162 A line's VAT is calculated on its invoiced share (procent) in the posting and in the balance check before it.
// 20261217 CL/MMR SST-1162 The VAT comparison before posting counts a line like the posting (amount discount, invoiced share), so the step to the header VAT stays a few øre (Codex).
// 20261217 CL/MMR SST-1162 The step of the line VAT to the header VAT is made at once instead of one øre per pass, and the order id in its query is cast (Codex).
// 20261223 CL/MMR MB-80 Port of PR #1217 from bogfor_nu() in ordrefunc.php (see its history, 20261125-20261222), after SD-599 moved the posting here.
//                 A foreign-currency invoice posts its VAT rounded to øre in the invoice currency before conversion (includes/salesPostingVat.php).
//                 Lines are grouped per revenue account and VAT account, and a net-0 group posts its VAT and writes its revenue row with the VAT in moms.
//                 The plan, the difference account and the VAT accounts are checked before anything is written, and the posting writes that plan.
//                 sales_invoice_balance_difference() predicts with the same plan (MB-80's forkontrolPosteringsbalance()), and its helpers forkontrol*() moved here.
//                 A reverse-charge (omvbet) line carries no VAT in the plan, except on a POS sale, as master posts it.
//                 SST-1162's VAT on the invoiced share is the plan's own rule (salesPostingGroupLines()), so it is computed once.
//                 A POS sale paid partly on Konto keeps master's till row, with its values cast or quoted like the other rows here.
// 20261223 CL/MMR MB-80 (CodeRabbit): a VAT account looked up for a line without one is looked up once, for the allocation and the posting alike.
//                 For a net-0 group (which master refused) the looked-up account must be in this year's kontoplan before anything is written.

require_once __DIR__ . '/invoicePosting.php';
require_once __DIR__ . '/orderFuncIncludes/posPaymentType.php';
require_once __DIR__ . '/salesPostingVat.php';

/**
 * Post debtor invoices or POS batches with the existing caller-owned transaction.
 *
 * @param int|string $id Order ID or the legacy POS closing list.
 * @param string $kilde Posting source, including Dagsafslutning for POS closings.
 * @return string Existing posting status or validation message.
 */
function post_sales_invoice($id, $kilde) {

	include(__DIR__ . '/genberegn.php');
	include(__DIR__ . '/forfaldsdag.php');
	global $baseCurrency;
	$brugernavn;
	global $db, $db_skriv_id;
	global $regnaar, $reportNumber;
	global $valuta;
	global $valutakurs;
	global $difkto;
	global $title;
	global $sprog_id;

	$korttyper = $kortkonti = $vatAccount = $cardPosted = $zeroTotalPayments = array();
	# MB-80 (Codex round 26): the order id, or each id of a list, is an integer before any query is built from it
	$id = is_numeric($id) ? (int)$id : implode(',', array_map('intval', explode(',', (string)$id)));
	// 20260312 next 2 lines
	if (!$valuta)    $valuta      = $baseCurrency;
	if (!$valutakurs) $valutakurs = 100;

	# MB-80: the posting plan and MB-80's own checks run before anything is written: before the report_number column
	# check below (Codex round 29) and before the order loop inserts the till payment of an ordinary order with till
	# fields (Codex rounds 24-25), so a refusal leaves nothing behind. An order the balance pre-flight (JOB-056, after
	# the order loop) refuses is left to that refusal, as before MB-80.
	$ordersHeader = forkontrolOrdersHeader($id, $kilde);
	# MB-80 (review): the allocation gets ordrer.moms also when the header VAT rate is 0 (a free-text line with VAT)
	# a reverse-charge line of an invoice carries no VAT; a POS sale posts it with VAT, as before (20261119)
	$postingControl = forkontrolPosteringsdifference($id, $ordersHeader['sum'], $valutakurs, $ordersHeader['headerVat'], $ordersHeader['valuta'], $ordersHeader['art'] != 'PO');
	if ($ordersHeader['art'] == 'PO') {
		# a POS sale or day-end batch is posted from the same plan, without VAT allocation or difference account check
		$postingControl['vatAllocations'] = NULL;
	}
	$differenceAccount = NULL;
	if ($ordersHeader['art'] == 'PO' || !sales_invoice_balance_difference($id, $ordersHeader['sum'], $ordersHeader['valuta'], $valutakurs, $ordersHeader['headerVat'], $postingControl)) {
		# the currency or øre difference account is found and checked when a difference row will be written
		if ($ordersHeader['art'] != 'PO' && $postingControl['rounding']) {
			$differenceAccount = forkontrolDifferenceAccount($ordersHeader['valuta'], $postingControl['sideDifference']);
			if ($differenceAccount['error']) {
				return ($differenceAccount['error']);
			}
		}
		# MB-80 (CodeRabbit): every VAT row's account is found and checked, so an order with VAT on an account without
		# a VAT code, or on a stored VAT account missing from this year's kontoplan, is refused here (a net-0 group now
		# posts its VAT too). The checked plan is the one posted (Codex round 14); POS lines are not read again.
		$vatAccountError = forkontrolVatAccounts($postingControl, $id);
		if ($vatAccountError) {
			return ($vatAccountError);
		}
	}

	include __DIR__ . '/opdat_func/ensureInvoiceReportNumber.php';

	($kilde == 'webservice') ? $webservice = 'webservice' : $webservice = NULL;
	$webservice = 'webservice';
	$amount = $lineVatTotal = 0;
	$indbetaling = $konto_id = $kontonr = $no_faktbill = NULL;
	$svar = "OK";

	$reportNumber = (int)$reportNumber; # MB-80 (Codex round 38): an integer, as report_number
	$regnaar = (int)$regnaar; # MB-80: an integer

	#20130820 -->
	$x = 0;
	if ($webservice) {
		$qtxt = "select distinct(kontonr) as kontonr from kontoplan where (kontotype='D' or kontotype='S')";
	} else {
		$qtxt = "select kontonr,moms from kontoplan where regnskabsaar='$regnaar' and (kontotype='D' or kontotype='S')";
	}
	$q = db_select($qtxt, __FILE__ . " linje " . __LINE__);
	while ($r = db_fetch_array($q)) {
		$kontoplan[$x] = $r['kontonr'];
		$x++;
	}
	# <-- 20130820
	$d_kontrol = 0;
	$k_kontrol = 0;
	$d_posted = $k_posted = 0; # MB-80: the posted 2-decimal amounts of the debtor, revenue and VAT rows (not POS card rows)
	$logdate = date("Y-m-d");
	$logtime = date("H:i");
	$uxtid = date("U");
	$q = db_select("select box1, box2, box3, box4, box5 from grupper where art='RB'", __FILE__ . " linje " . __LINE__);
	if ($r = db_fetch_array($q)) {
		if (trim($r['box3']) == "on") {
			$faktbill = 1;
		} else {
			$faktbill = 0;
		}
		if (trim($r['box4']) == "on") {
			$modtbill = 1;
		} else {
			$modtbill = 0;
		}
		if (trim($r['box5']) == "on") {
			$no_faktbill = 1;
			$faktbill = 0;
		} else {
			$no_faktbill = 0;
		}
	}
	$x = 0;
	$qtxt = "select distinct(box1) from grupper where art = 'SM' and box2 != '0.00' and fiscal_year = '$regnaar' order by box1"; #20190428
	$q = db_select($qtxt, __FILE__ . " linje " . __LINE__);
	while ($r = db_fetch_array($q)) {
		$vatAccount[$x] = $r['box1'];
		$vatAmount[$x] = 0;
		$exVatAmount[$x] = 0;
		$x++;
	}

	$projekt = array();
	$idliste = array();
	if (is_numeric($id)) {
		$tmp = "id = '" . $id . "'";
	} else {
		$idliste = explode(",", $id);
		$antal = count($idliste);
		$tmp = "(id = '" . $idliste[0] . "'";
		for ($x = 1; $x < $antal; $x++) {
			$tmp .= " or id = '" . $idliste[$x] . "'";
		}
		$tmp .= ")";
	}
	$x = 0;
	$moms = 0;
	$headerVat = 0; # MB-80: ordrer.moms whatever the header VAT rate, for the foreign-currency VAT allocation
	$sum = 0;
	$modtaget = 0;
	$modtaget2 = 0;
	$betaling = array(); #20150518 (Denne og de to næste er flyttet fra "over select * from pos_betalinger")
	$modtaget = array(); #20150518
	$bnr = -1; #20150518
	$qtxt = "select * from ordrer where $tmp";
	$q = db_select($qtxt, __FILE__ . " linje " . __LINE__);
	while ($r = db_fetch_array($q)) {
		$art = $r['art'];
		$afd = (int)$r['afd']; # 21081206 (MB-80: integer)
		if ($kilde == 'Dagsafslutning') {
			$art = 'PO';
		}
		$ordre_id = (int)$r['id']; #20120905 (MB-80: the ids read here are integers, Codex round 38)
		$konto_id = (int)$r['konto_id'];
		$kontonr = str_replace(" ", "", $r['kontonr']);
		$kundeordnr = trim($r['kundeordnr']);
		$firmanavn = trim($r['firmanavn']);
		$modtagelse = $r['modtagelse'];
		$transdate = ($r['fakturadate']);
		$fakturanr = $r['fakturanr'];
		$ordrenr = $r['ordrenr'];
		$momssats = $r['momssats'] * 1;
		$valuta = $r['valuta'];
		$kred_ord_id = (int)$r['kred_ord_id'];
		if (!$valuta) {
			$valuta = $baseCurrency;
		}
		$projekt[0] = salesPostingSqlText($r['projekt']); # MB-80: only used in SQL literals
		$betalingsbet = $r['betalingsbet'];
		$betalingsdage = (int)$r['betalingsdage'];
		$betalt = (float)$r['betalt'];
		$felt_1 = $r['felt_1'];
		$felt_2 = $r['felt_2'];
		$felt_3 = $r['felt_3'];
		$felt_4 = $r['felt_4'];
		$felt_5 = $r['felt_5'];
		$betalings_id = $r['betalings_id'];
		if ($felt_1 && is_numeric($felt_2) && is_numeric($felt_4) && is_numeric($felt_5) && (int)$felt_5 > 0) { #20171004 Alm. ordre der behandles som pos
			$qtxt = "select id from pos_betalinger where ordre_id='$ordre_id' limit 1";
			if (db_fetch_array(db_select($qtxt, __FILE__ . " linje " . __LINE__))) {
				$art = 'PO';
			} else {
				$qtxt = "insert into pos_betalinger(ordre_id,betalingstype,amount,valuta,valutakurs)values('" . (int)$ordre_id . "','" . salesPostingSqlText($felt_1) . "','" . (float)$felt_2 . "','" . salesPostingSqlText($baseCurrency) . "','100')";
				db_modify($qtxt, __FILE__ . " linje " . __LINE__);
				if ($felt_3 && $felt_4 > 0) {
					$qtxt = "insert into pos_betalinger(ordre_id,betalingstype,amount,valuta,valutakurs)values('" . (int)$ordre_id . "','" . salesPostingSqlText($felt_3) . "','" . (float)$felt_4 . "','" . salesPostingSqlText($baseCurrency) . "','100')";
					db_modify($qtxt, __FILE__ . " linje " . __LINE__);
				}
				$art = 'PO';
			}
		}
		if ($art == 'PO') { #20150505
			$orderAccountPart = 0;
			$qtxt = "select * from pos_betalinger where ordre_id='$ordre_id' order by betalingstype";
			$q2 = db_select($qtxt, __FILE__ . " linje " . __LINE__);
			$orderPaid = array();
			while ($r2 = db_fetch_array($q2)) {
				if (strtolower((string)$r2['betalingstype']) == 'konto') {
					$orderAccountPart += (float)$r2['amount'];
				}
				if (in_array($r2['betalingstype'], $betaling)) {
					for ($c = 0; $c < count($betaling); $c++) {
						if ($betaling[$c] == $r2['betalingstype']) {
							$modtaget[$c] += $r2['amount'];
							$b = $c;
						}
					}
				} else {
					$bnr++;
					$betaling[$bnr] = $r2['betalingstype'];
					$modtaget[$bnr] = $r2['amount'];
					$b = $bnr;
				}
				$orderPaid[$b] = ($orderPaid[$b] ?? 0) + (float)$r2['amount'];
			}
			if (!afrund((float)$r['sum'] + (float)$r['moms'], 2)) {
				foreach ($orderPaid as $b => $paid) {
					$zeroTotalPayments[] = array($b, $paid);
				}
			}
			// 20260305 To make sure that cash sale is not acconted on account sale account.
			// 20261117 A Konto part keeps the customer also when another tender was paid last (felt_1).
			if ($felt_1 != 'Konto' && $felt_3 != 'Konto' && !afrund($orderAccountPart, 2)) {
				$konto_id = 0;
			}
			// -----
			$kasse = (int)$r['felt_5'];
			if ($betalingsbet == 'Kontant') {
				$konto_id = 0;
				$kontonr = NULL;
			}
		} else {
			$kasse = 0;
		}
		if ($momssats) {
			$moms += $r['moms'] * 1;
		}
		$headerVat += (float)$r['moms'];
		$sum += $r['sum'] + $r['moms'];
		$ordreantal = $x;
		$forfaldsdate = usdate(forfaldsdag($r['fakturadate'], $betalingsbet, $betalingsdage));
		if ($art == 'PO') {
			$r2 = db_fetch_array(db_select("select id, afd from ansatte where initialer = '" . salesPostingSqlText($r['ref']) . "'", __FILE__ . " linje " . __LINE__));
		} else {
			$r2 = db_fetch_array(db_select("select id, afd from ansatte where navn = '" . salesPostingSqlText($r['ref']) . "'", __FILE__ . " linje " . __LINE__));
		}
		#		$afd=$r2['afd']*1;#sikkerhed for at 'afd' har en vaerdi # udkommenteret 20181128
		$ansat = (int)$r2['id'];
		if ($no_faktbill == 1) {
			$bilag = '0';
		} else {
			$bilag = trim($fakturanr);
		}
		$udlign = 0;
		$qtxt = "select pris,vat_price,antal,rabat,rabatart,procent,momssats,momsfri,omvbet,vat_account from ordrelinjer where ordre_id='" . (int)$ordre_id . "' order by vat_account";
		$q2 = db_select($qtxt, __FILE__ . " linje " . __LINE__);
		while ($r2 = db_fetch_array($q2)) {
			if ($r2['momssats'] && !$r2['momsfri'] && !($r2['omvbet'] && $art != 'PO')) { # 20261119 no VAT on a reverse-charge line of an invoice
				if (!$r2['vat_account']) {
					$r2['vat_account'] = $vatAccount[0]; # kan fjernes fra ver 3.7.6
				}
				# 20261217 SST-1162 The line is counted as the posting counts it: an amount discount per unit, and only the invoiced share (procent).
				if ($r2['rabatart'] == 'amount') {
					$lineTotal = $r2['pris'] * $r2['antal'] - $r2['rabat'] * $r2['antal'];
				} else {
					$lineTotal = $r2['pris'] * $r2['antal'] - $r2['pris'] * $r2['antal'] * $r2['rabat'] / 100;
				}
				if ($r2['procent'] || $r2['procent'] != '') {
					$lineTotal = $lineTotal * $r2['procent'] / 100;
				}
				$lineTotal = afrund($lineTotal, 2);
				$lineVat = afrund($lineTotal * $r2['momssats'] / 100, 2);
				for ($v = 0; $v < count($vatAccount); $v++) {
					if ($r2['vat_account'] == $vatAccount[$v]) {
						$exVatAmount[$v] += $lineTotal;
						$vatAmount[$v] += $lineVat;
						$lineVatTotal += $lineVat;
					}
				}
			}
		}
	}
	if ($kilde == 'Dagsafslutning') { #20180911
		$konto_id = '0';
		$kontonr = NULL;
	}
	# 20260824 Sawaneh JOB-056 ->
	# MB-80: on the plan read before the order loop (above), which the posting uses
	if ($art != 'PO' && ($balancediff = sales_invoice_balance_difference($id, $sum, $valuta, $valutakurs, $headerVat, $postingControl))) {
		$svar = "Bogf&oslash;ring afbrudt: ordren balancerer ikke (difference " . dkdecimal($balancediff, 2) . " $baseCurrency). ";
		$svar .= "Ordrens moms stemmer ikke med ordrelinjernes momssatser - &aring;bn ordren, kontroller konto og momssats p&aring; linjerne og gem den igen f&oslash;r bogf&oslash;ring.";
		$message = $db . " | Bogfoering blokeret foer postering: ordre_id=$id, diff=$balancediff | " . __FILE__ . " linje " . __LINE__ . " | " . $brugernavn . " " . date("Y-m-d H:i:s");
		$headers = 'From: fejl@saldi.dk' . "\r\n" . 'Reply-To: fejl@saldi.dk' . "\r\n" . 'X-Mailer: PHP/' . phpversion();
		mail('fejl@saldi.dk', 'SALDI Fejl', $message, $headers);
		return ($svar);
	}
	# <- 20260824 Sawaneh JOB-056
	if ($konto_id && $kontonr) {
		$r = db_fetch_array(db_select("select gruppe from adresser where id='$konto_id'", __FILE__ . " linje " . __LINE__));
		$debitorgruppe = $r['gruppe'];
		$r = db_fetch_array(db_select("select box1 from grupper where art='DG' and kodenr='" . salesPostingSqlText($debitorgruppe) . "' and fiscal_year = '" . (int)$regnaar . "'", __FILE__ . " linje " . __LINE__));
		$momskode = substr(trim($r['box1']), 1, 1);
		if ($moms && !$momskode) {
			return ("Debitorgruppe $debitorgruppe ikke tilnkyttet en momsgruppe");
		}
	} else { #saa er det en kontantordre
		$tmparray = array();
		$r = db_fetch_array(db_select("select * from grupper where art = 'POS' and kodenr = '1' and fiscal_year = '$regnaar'", __FILE__ . " linje " . __LINE__));
		$tmparray = explode(chr(9), $r['box7']);
		$momskode = $tmparray[$kasse - 1];
		if ($moms && !$momskode) {
			return ("Fejl i momskode for kasse $kasse!");
		}
	}
	if (!is_numeric($id) || $betalingsbet == 'Kontant' || $betalingsbet == 'Kreditkort' || ($betalingsbet == 'Forud' && $art == 'PO' && $felt_1 != 'konto')) { #20130820+20150306
		$tmp = NULL;
		$openpost = NULL;
		$r = db_fetch_array(db_select("select * from grupper where art = 'DIV' and kodenr = '3'", __FILE__ . " linje " . __LINE__));
		if ($betalingsbet == "Kontant") {
			$tmp = $r['box7'];
		} elseif ($betalingsbet == "Kreditkort") {
			$tmp = $r['box10'];
		}
		if ($tmp) {
			if (in_array($tmp, $kontoplan)) {
				$openpost = NULL;
				$kontonr = $tmp;
			} elseif ($art != 'PO') {	#20170802
				$tekst = "Kontonummer for $betalingsbet er ikke gyldigt\\nTjek Indstillinger > Diverse >Ordrerelaterede valg";
				return ($tekst);
			} else {
				$openpost = NULL;
			}
		} else {
			$openpost = 1;
		}
	} elseif ($art == 'PO' && !$kontonr) {
		$openpost = NULL; #20130917 + #20140115
	} else {
		$openpost = 1;
	}
	$posting = invoice_posting_for_type($art);
	$receivable = $posting->prepareReceivable([
		'invoiceNumber' => $fakturanr,
		'openItem' => $openpost,
		'orderId' => $id,
		'source' => $kilde,
		'webservice' => $webservice,
		'paymentId' => $betalings_id,
		'customerOrderNumber' => $kundeordnr,
		'paymentTerms' => $betalingsbet,
		'register' => $kasse,
		'referenceOrderId' => $kred_ord_id,
		'customerId' => $konto_id,
		'total' => $sum,
		'transactionDate' => $transdate,
	]);
	$beskrivelse = $receivable['description'];
	$udlign = $receivable['settled'];
	$udlign_date = $receivable['settlementDate'];
	$udlign_id = $receivable['settlementId'];
	$qtxt = "select id,ordre_id from transaktioner where ordre_id='$ordre_id'";
	if ($r = db_fetch_array(db_select($qtxt, __FILE__ . " linje " . __LINE__))) {
		$tekst = "Bogf&oslash;ring afbrudt - tjek kontrolspor id $r[id] oid $r[ordre_id]";
		print "<BODY onLoad=\"javascript:alert('$tekst')\">";
		return ($tekst);
	}
	$postedRows = 0;
	$hmlog = fopen("../temp/$db/hmlog.log", "a");
	if (is_numeric($id)) {
		$id *= 1;
	}
	fwrite($hmlog, __LINE__ . " $kontonr && $konto_id && $openpost && " . is_integer($id) . "\n");
	# 20261117 A POS sale paid partly on Konto and partly with another tender: only the Konto part is the
	# customer's receivable (open post and debtor account, or the DIV box10 account for Kreditkort terms).
	# The cards and the till get the rest further down.
	$accountPart = NULL;
	if ($art == 'PO' && $kontonr && $konto_id && is_integer($id)) {
		$accountAmount = 0;
		$otherTender = false;
		for ($b = 0; $b < count($betaling); $b++) {
			if (strtolower((string)$betaling[$b]) == 'konto') {
				$accountAmount += (float)$modtaget[$b];
			} elseif ($betaling[$b] != '!' && afrund($modtaget[$b], 2)) {
				$otherTender = true;
			}
		}
		if ($otherTender && afrund($accountAmount, 2)) {
			$accountPart = afrund($accountAmount, 2);
		}
	}
	if ($kontonr && $konto_id && $openpost && is_integer($id)) { #20161211
		$tmp = ($accountPart !== NULL) ? $accountPart : $sum;
		$qtxt = "select id from openpost where konto_id='" . (int)$konto_id . "' and konto_nr='" . salesPostingSqlText($kontonr) . "' and faktnr='" . salesPostingSqlText($fakturanr) . "' and amount='" . (float)$tmp . "' ";
		$qtxt .= "and beskrivelse='" . salesPostingSqlText($beskrivelse) . "' and udlignet='" . (int)$udlign . "' and transdate='" . salesPostingSqlText($transdate) . "' and kladde_id='" . (int)$udlign . "' and refnr='" . (int)$id . "' ";
		$qtxt .= "and valuta='" . salesPostingSqlText($valuta) . "' and valutakurs='" . (float)$valutakurs . "' and forfaldsdate='" . salesPostingSqlText($forfaldsdate) . "'";
		fwrite($hmlog, __LINE__ . "  $qtxt\n");
		if (db_fetch_array(db_select($qtxt, __FILE__ . " linje " . __LINE__))) {
			echo "$qtxt<br>";
			$tekst = "Bogf&oslash;ring afbrudt - tjek kontrolspor Fakt. nr $fakturanr";
			print "<BODY onLoad=\"javascript:alert('$tekst')\">";
			return ($tekst);
		}
		if ($udlign && $udlign_id && $udlign_date) {
			$qtxt = "insert into openpost (konto_id,konto_nr,faktnr,amount,beskrivelse,udlignet,udlign_id,udlign_date,transdate,uxtid,kladde_id,refnr,";
			$qtxt .= "valuta,valutakurs,forfaldsdate,projekt) values ('" . (int)$konto_id . "','" . salesPostingSqlText($kontonr) . "','" . salesPostingSqlText($fakturanr) . "','" . (float)$tmp . "','" . salesPostingSqlText($beskrivelse) . "','" . (int)$udlign . "','" . (int)$udlign_id . "',";
			$qtxt .= "'" . salesPostingSqlText($udlign_date) . "','" . salesPostingSqlText($transdate) . "','" . (int)$uxtid . "','" . (int)$udlign . "','" . (int)$id . "','" . salesPostingSqlText($valuta) . "','" . (float)$valutakurs . "','" . salesPostingSqlText($forfaldsdate) . "','$projekt[0]')";
		} else {
			$qtxt = "insert into openpost (konto_id,konto_nr,faktnr,amount,beskrivelse,udlignet,transdate,uxtid,kladde_id,refnr,valuta,valutakurs,";
			$qtxt .= "forfaldsdate,projekt) values ('" . (int)$konto_id . "','" . salesPostingSqlText($kontonr) . "','" . salesPostingSqlText($fakturanr) . "','" . (float)$tmp . "','" . salesPostingSqlText($beskrivelse) . "','" . (int)$udlign . "','" . salesPostingSqlText($transdate) . "','" . (int)$uxtid . "','" . (int)$udlign . "',";
			$qtxt .= "'" . (int)$id . "','" . salesPostingSqlText($valuta) . "','" . (float)$valutakurs . "','" . salesPostingSqlText($forfaldsdate) . "','$projekt[0]')";
		}
		fwrite($hmlog, __LINE__ . "  $qtxt\n");
		db_modify($qtxt, __FILE__ . " linje " . __LINE__);
		$r = db_fetch_array(db_select("select max(id) as id from openpost where konto_id = '" . (int)$konto_id . "' and faktnr = '" . salesPostingSqlText($fakturanr) . "' and refnr='" . (int)$id . "'", __FILE__ . " linje " . __LINE__));
		$openpost_id = (int)$r['id'];
		$r = db_fetch_array(db_select("select gruppe from adresser where id='$konto_id'", __FILE__ . " linje " . __LINE__));
		$r = db_fetch_array(db_select("select beskrivelse, box2 from grupper where art = 'DG' and kodenr='" . salesPostingSqlText($r['gruppe']) . "' and fiscal_year = '" . (int)$regnaar . "'", __FILE__ . " linje " . __LINE__));
		$kontonr = $r['box2']; # Kontonr aendres fra at vaere leverandoerkontonr til finanskontonr

		$tekst = "Kontonummer for Debitorgruppe `$r[beskrivelse]` er ikke gyldigt";
		if (!$kontonr && $webservice) {
			return ($tekst);
		} elseif (!$kontonr) {
			print "<BODY onLoad=\"javascript:alert('$tekst')\">";
		}
	}
	#	fwrite($log, __line__." if ($webservice)\n");
	if ($webservice) { # 20181128
		$log = fopen("../temp/$db/bfweb.log", "a");
		fwrite($log, "\n" . date("H:s:i") . "\n");
		$qtxt = "select * from grupper where art = 'POS' and kodenr = '1' and fiscal_year = '$regnaar'";
		fwrite($log, __LINE__ . " $qtxt\n");
		$r = db_fetch_array(db_select($qtxt, __FILE__ . " linje " . __LINE__));
		if ($r['box5']) {
			$korttyper = explode(chr(9), $r['box5']);
		}
		if ($r['box6']) {
			$kortkonti = explode(chr(9), $r['box6']);
		}
		$txt = "if (";
		$txt .= count($korttyper);
		$txt .= " && ";
		$txt .= $felt_2;
		$txt .= " == ";
		$txt .= $sum;
		$txt .= ")";
		fwrite($log, __LINE__ . " $txt\n");
		if (count($korttyper) && $felt_2 == $sum) { # 20181128
			for ($b = 0; $b < count($korttyper); $b++) {
				fwrite($log, __LINE__ . " if ($korttyper[$b]==$felt_1)\n");
				if (strtolower($korttyper[$b]) == strtolower($felt_1)) {
					$kontonr = $kortkonti[$b];
					fwrite($log, __LINE__ . " $kontonr=$kortkonti[$b]\n");
				}
			}
		}
	}
	fclose($log);

	if (!in_array($kontonr, $kontoplan) && $art != 'PO' && !$webservice) {
		$tekst = "Kontonummer $kontonr findes ikke i kontoplanen for regnskabsaar $regnaar";
		return ($tekst);
		exit;
	}
	# if "$art=='PO' && $sum<br>"; # 20181127 rettet fra ($art=='PO' && $sum) da der ikke er nogen sum ved hævning af kontanter!!
	if ($art == 'PO') { #saa er det en kontantordre (POS)
		$retur = $sum;
		$tmparray = array();
		$qtxt = "select box6 from grupper where art = 'POS' and kodenr = '2' and fiscal_year = '$regnaar'";
		$r = db_fetch_array(db_select($qtxt, __FILE__ . " linje " . __LINE__));
		$div_kort_kto = trim($r['box6']);
		$qtxt = "select * from grupper where art = 'POS' and kodenr = '1' and fiscal_year = '$regnaar'";
		$r = db_fetch_array(db_select($qtxt, __FILE__ . " linje " . __LINE__));
		if (!$konto_id) { #20140616
			$tmparray = explode(chr(9), $r['box2']);
			$kassekto = $tmparray[$kasse - 1];
			$kontonr = $kassekto;
		} elseif ($accountPart !== NULL) { # 20261117 the till takes the cash of a sale paid partly on Konto
			$tmparray = explode(chr(9), $r['box2']);
			$kassekto = $tmparray[$kasse - 1];
			$debtorAccount = $kontonr; # the card loop below overwrites $kontonr
		} #else
		$tmparray = explode(chr(9), $r['box3']);
		#		if (!$afd) $afd=$tmparray[$kasse-1]*1; # udkommenteret 20181128
		$tmparray = explode(chr(9), $r['box5']);
		$l_cardNames = explode(chr(9), strtolower($r['box5']));
		$korttyper = explode(chr(9), $r['box5']);
		$l_cartTypes = explode(chr(9), strtolower($r['box5']));
		$kortkonti = explode(chr(9), $r['box6']);
		$kortnavn = NULL;

		/*
					  if ($div_kort_kto) { #20140129
						  $i=count($korttyper); #20231210
						  $qtxt = "select distinct(betalingstype) as paymenttype from pos_betalinger, ordrer ";
						  $qtxt.= "where betalingstype != 'Kontant' and betalingstype != 'Konto' and betalingstype != '!' ";
						  $qtxt.= "and pos_betalinger.amount != 0 ";
						  $qtxt.= "and ordre_id = pos_betalinger.ordre_id and ordrer.status = 3";
						  $q = db_select($qtxt,__FILE__ . " linje " . __LINE__);
						  while ($r = db_fetch_array($q)) {
							  if (!in_array(strtolower($r['paymenttype']),$l_cartTypes)) {
								  if ($div_kort_kto) {
									  $korttyper[$i] = $r['paymenttype'];
									  $kortkonti[$i] = $div_kort_kto;
									  $i++;
								  } else {
									  alert("Konto for $r[paymenttype] mangler");
									  return "Konto for $r[paymenttype] mangler";
								  }
							  }
						  }
					  }
			  */
		if ($div_kort_kto) { #20140129
			for ($b = 0; $b < count($betaling); $b++) {
				if (
					!in_array(strtolower($betaling[$b]), $l_cardNames)
					&& $betaling[$b] != 'Kontant' && $betaling[$b] != 'Konto'
				) {
					$i = count($kortkonti);
					$korttyper[$i] = $betaling[$b];
					$l_cardNames[$i] = strtolower($betaling[$b]);
					$kortkonti[$i] = $div_kort_kto;
				}
			}
			for ($b = 0; $b < count($betaling); $b++) { #20150505
				if (strpos($betaling[$b], "|")) {
					list($betaling[$b], $kortnavn) = explode("|", $betaling[$b]);
				}
			}
			$i = count($korttyper);
			$korttyper[$i] = 'UnknownCard';
			$kortkonti[$i] = $div_kort_kto;
		}
		for ($x = 0; $x < count($kortkonti); $x++) { #20150505
			for ($b = 0; $b < count($betaling); $b++) {
				$cardVat = $cardVatPercent = $cardVatAccount = 0;
				if (strtolower($betaling[$b]) == strtolower($korttyper[$x])) { #20170816
					$cardPosted[$b] = true;
					$kontonr = $kortkonti[$x]; #20150507
					$qtxt = "select moms from kontoplan where kontonr='" . salesPostingSqlText($kontonr) . "' and regnskabsaar = '" . (int)$regnaar . "'";
					if ($r = db_fetch_array(db_select($qtxt, __FILE__ . " linje " . __LINE__))) {
						$kodenr = (int) substr($r['moms'], 1);
						$qtxt = "select box1,box2 from grupper where art = 'SM' ";
						$qtxt .= "and kode='S' and kodenr = '$kodenr' and fiscal_year = '$regnaar'";
						if ($r = db_fetch_array(db_select($qtxt, __FILE__ . " linje " . __LINE__))) {
							$cardVatAccount = $r['box1'];
							$cardVatPercent = $r['box2'];
						}
					}
					$debet = afrund($modtaget[$b], 2);
					if ($debet && $cardVatAccount && $cardVatPercent) {
						$cardVat = afrund($debet * $cardVatPercent / (100 + $cardVatPercent), 2);
						$debet -= $cardVat;
					}
					$kredit = '0';
					$d_kontrol = $d_kontrol + $debet;
					$k_kontrol = $k_kontrol + $kredit;
					$retur = $retur - $modtaget[$b];
					$sum = $sum - $modtaget[$b];
					if ($debet) {
						$qtxt = "insert into transaktioner (bilag,transdate,beskrivelse,kontonr,debet,kredit,kladde_id,afd,logdate,logtime,";
						$qtxt .= "projekt,ansat,report_number,kasse_nr,moms,faktura,ordre_id) values ";
						$qtxt .= "('0','" . salesPostingSqlText($transdate) . "','" . salesPostingSqlText($beskrivelse) . "','" . salesPostingSqlText($kontonr) . "','" . (float)$debet . "','" . (float)$kredit . "','0','" . (int)$afd . "','" . salesPostingSqlText($logdate) . "','" . salesPostingSqlText($logtime) . "',";
						$qtxt .= "'$projekt[0]','$ansat','$reportNumber','$kasse','$cardVat',";
						(is_numeric($id)) ? $qtxt .= "'" . salesPostingSqlText($fakturanr) . "','" . (int)$id . "')" : $qtxt .= "'0','0')";
						db_modify($qtxt, __FILE__ . " linje " . __LINE__);
						$postedRows++;
						$qtxt = "update kontoplan set saldo=saldo+'" . (float)$debet . "' where kontonr='" . salesPostingSqlText($kontonr) . "' and regnskabsaar='" . (int)$regnaar . "'";
						db_modify($qtxt, __FILE__ . " linje " . __LINE__);
					}
					if ($cardVat) {
						$qtxt = "insert into transaktioner (bilag,transdate,beskrivelse,kontonr,debet,kredit,kladde_id,afd,logdate,logtime,";
						$qtxt .= "projekt,ansat,report_number,kasse_nr,moms,faktura,ordre_id) values ";
						$qtxt .= "('0','" . salesPostingSqlText($transdate) . "','" . salesPostingSqlText($beskrivelse) . "','" . salesPostingSqlText($cardVatAccount) . "','" . (float)$cardVat . "','" . (float)$kredit . "','0','" . (int)$afd . "','" . salesPostingSqlText($logdate) . "','" . salesPostingSqlText($logtime) . "',";
						$qtxt .= "'$projekt[0]','$ansat','$reportNumber','$kasse','0',";
						(is_numeric($id)) ? $qtxt .= "'" . salesPostingSqlText($fakturanr) . "','" . (int)$id . "')" : $qtxt .= "'0','0')";
						db_modify($qtxt, __FILE__ . " linje " . __LINE__);
						$postedRows++;
						$qtxt = "update kontoplan set saldo=saldo+'" . (float)$cardVat . "' where kontonr='" . salesPostingSqlText($cardVatAccount) . "' and regnskabsaar='" . (int)$regnaar . "'";
						db_modify($qtxt, __FILE__ . " linje " . __LINE__);
					}
				}
			}
		}
		if (!$konto_id) {
			$kontonr = $kassekto; #20150518 (Ellers fortsætter den med at bogføre på samme kontonr) #20150521
		} elseif ($accountPart !== NULL) {
			# 20261117 Sale paid partly on Konto: what is left after the cards and the Konto part is till cash
			# (net of change), as findBoxSale() expects it in the count. The debtor account below gets the Konto part only.
			$cashPart = afrund($sum - $accountPart, 3);
			$sum = $accountPart;
			$kontonr = $debtorAccount;
			if ($cashPart) {
				if (!$kassekto) {
					return ("Kassekonto mangler for kasse $kasse");
				}
				if ($cashPart > 0) {
					$debet = $cashPart;
					$kredit = 0;
				} else {
					$debet = 0;
					$kredit = $cashPart * -1;
				}
				if ($valutakurs) {
					$kredit = afrund($kredit * $valutakurs / 100, 3);
					$debet = afrund($debet * $valutakurs / 100, 3);
				}
				$d_kontrol = $d_kontrol + $debet;
				$k_kontrol = $k_kontrol + $kredit;
				$debet = afrund($debet, 2);
				$kredit = afrund($kredit, 2);
				# MB-80: every value cast or quoted, as on the other rows of this posting (projekt[0] is escaped where it is read)
				$qtxt = "insert into transaktioner (bilag,transdate,beskrivelse,kontonr,faktura,debet,kredit,kladde_id,afd,logdate,logtime,";
				$qtxt .= "projekt,ansat,ordre_id,kasse_nr) values ";
				$qtxt .= "('0','" . salesPostingSqlText($transdate) . "','" . salesPostingSqlText($beskrivelse) . "','" . salesPostingSqlText($kassekto) . "',";
				$qtxt .= "'" . salesPostingSqlText($fakturanr) . "','" . (float)$debet . "','" . (float)$kredit . "','0','" . (int)$afd . "',";
				$qtxt .= "'" . salesPostingSqlText($logdate) . "','" . salesPostingSqlText($logtime) . "',";
				$qtxt .= "'$projekt[0]','" . (int)$ansat . "','" . (int)$id . "','" . (int)$kasse . "')";
				db_modify($qtxt, __FILE__ . " linje " . __LINE__);
				$postedRows++;   // master MB-49: every row this posting writes is counted
				$tmp = (float)$debet - (float)$kredit;
				$qtxt = "update kontoplan set saldo=saldo+'$tmp' where kontonr='" . salesPostingSqlText($kassekto) . "' and regnskabsaar='" . (int)$regnaar . "'";
				db_modify($qtxt, __FILE__ . " linje " . __LINE__);
			}
		}
	}
	$sum = afrund($sum, 3);
	if ($sum) {
		if ($sum > 0) {
			$debet = $sum;
			$kredit = '0';
		} else {
			$debet = '0';
			$kredit = $sum * -1;
		}
		$d_kontrol = $d_kontrol + salesPostingControlAmount($debet, $valutakurs);
		$k_kontrol = $k_kontrol + salesPostingControlAmount($kredit, $valutakurs);
		$kredit = salesPostingAmount($kredit, $valutakurs); # Omregning til DKR (MB-80: a foreign currency is rounded once)
		$debet = salesPostingAmount($debet, $valutakurs);
		$d_posted += $debet;
		$k_posted += $kredit;
		if (is_numeric($id)) {
			$qtxt = "insert into transaktioner (bilag,transdate,beskrivelse,kontonr,faktura,debet,kredit,kladde_id,afd,logdate,logtime,projekt,ansat,ordre_id,kasse_nr) values ('0','" . salesPostingSqlText($transdate) . "','" . salesPostingSqlText($beskrivelse) . "','" . salesPostingSqlText($kontonr) . "','" . salesPostingSqlText($fakturanr) . "','" . (float)$debet . "','" . (float)$kredit . "','0','" . (int)$afd . "','" . salesPostingSqlText($logdate) . "','" . salesPostingSqlText($logtime) . "','$projekt[0]','" . (int)$ansat . "','" . (int)$id . "','" . (int)$kasse . "')";
		} else {
			$qtxt = "insert into transaktioner (bilag,transdate,beskrivelse,kontonr,faktura,debet,kredit,kladde_id,afd,logdate,logtime,projekt,ansat,ordre_id,kasse_nr) values ('0','" . salesPostingSqlText($transdate) . "','" . salesPostingSqlText($beskrivelse) . "','" . salesPostingSqlText($kontonr) . "','0','" . (float)$debet . "','" . (float)$kredit . "','0','" . (int)$afd . "','" . salesPostingSqlText($logdate) . "','" . salesPostingSqlText($logtime) . "','$projekt[0]','" . (int)$ansat . "','0','" . (int)$kasse . "')";
		}
		fwrite($hmlog, __LINE__ . "  $qtxt\n");
		fclose($hmlog);
		db_modify($qtxt, __FILE__ . " linje " . __LINE__);
		$postedRows++;
		$tmp = $debet - $kredit;
		$qtxt = "update kontoplan set saldo=saldo+'" . (float)$tmp . "' where kontonr='" . salesPostingSqlText($kontonr) . "' and regnskabsaar='" . (int)$regnaar . "'";
		db_modify($qtxt, __FILE__ . " linje " . __LINE__);
	}
	if ($valutakurs) {
		$maxdif = 2; #Der tillades 2 oeres afrundingsdiff
	}
	$p = 0;
	$projektliste = '';
	if (is_numeric($id)) {
		$tmp = "ordre_id = '" . $id . "'";
	} else {
		$idliste = explode(",", $id);
		$antal = count($idliste);
		$tmp = "(ordre_id = '" . $idliste[0] . "'";
		for ($x = 1; $x < $antal; $x++) {
			$tmp .= " or ordre_id = '" . $idliste[$x] . "'";
		}
		$tmp .= ")";
	}
	db_modify("update ordrelinjer set projekt='' where projekt is NULL and $tmp", __FILE__ . " linje " . __LINE__);
	# 20261125 MB-80: lines are grouped per revenue account AND VAT account (includes/salesPostingVat.php, shared with
	# sales_invoice_balance_difference()). Before, a line on an account already seen with another VAT account was dropped.
	# The groups, projects and foreign-currency VAT (rounded to øre in the invoice currency before it is converted)
	# are exactly those checked before the first row, POS included; the lines are not read again. The open item's
	# project list comes from the same read as the revenue and VAT rows (Codex round 20), escaped once, in the
	# database's order and with the joining it had before MB-80 (Codex round 21), as the rows.
	$postingLines = $postingControl['postingLines'];
	$vatAllocations = $postingControl['vatAllocations'];
	$projektantal = count($postingControl['projects']);
	foreach ($postingControl['projects'] as $p => $project) {
		$projekt[$p] = salesPostingSqlText($project); # MB-80 (CodeRabbit): a project code with an apostrophe
	}
	foreach ($postingControl['projectList'] as $project) {
		$project = salesPostingSqlText($project);
		($projektliste) ? $projektliste .= "<br>" . $project : $projektliste = $project;
	}
	if ($projektliste && $openpost) {
		db_modify("update openpost set projekt='$projektliste' where id='$openpost_id'", __FILE__ . " linje " . __LINE__);
	}
	if ($valutakurs && $valutakurs != 100) {
		$maxdif = $maxdif + 2 * $postingLines['lines']; #Og yderligere 2 pr ordrelinje.
	}
	for ($t = 1; $t <= 2; $t++) {
		for ($p = 1; $p <= $projektantal; $p++) {
			$bogf_konto = $vat_account = $pris = $linjemoms = $postedVat = array();
			$y = 0;
			foreach ($postingLines['groups'][$t][$p] as $group) {
				$y++;
				$bogf_konto[$y] = $group['bogf_konto'];
				$vat_account[$y] = $group['vat_account'];
				$pris[$y] = $group['pris'];
				$linjemoms[$y] = $group['linjemoms'];
				$postedVat[$y] = ($t == 1 && $vatAllocations !== null) ? $vatAllocations[$p][$y] : null;
			}
			$ordrelinjer = $y;
			if ($indbetaling) {
				$ordrelinjer = 0;
			}
			for ($y = 1; $y <= $ordrelinjer; $y++) {
				if ($bogf_konto[$y] && ($pris[$y] || $linjemoms[$y])) { # MB-80: a group with net 0 still posts its VAT
					if ($pris[$y] > 0) {
						$kredit = $pris[$y];
						$debet = 0;
						$vat = $linjemoms[$y] * -1;
					} else {
						$kredit = 0;
						$debet = $pris[$y] * -1;
						$vat = $linjemoms[$y] * -1;
					}
					$rate = ($t == 1) ? $valutakurs : 0;
					$d_kontrol = $d_kontrol + salesPostingControlAmount($debet, $rate);
					$k_kontrol = $k_kontrol + salesPostingControlAmount($kredit, $rate);
					$kredit = salesPostingAmount($kredit, $rate); # Omregning til DKR.
					$debet = salesPostingAmount($debet, $rate);
					$d_posted += $debet;
					$k_posted += $kredit;
					if ($rate) {
						$vat = $vat * $rate / 100;
					}
					$vat = ($postedVat[$y] !== null) ? $postedVat[$y] * -1 : afrund($vat, 2);
					if ($pris[$y] || $vat) { # MB-80: a net-zero group still writes its revenue row, the one that carries its VAT in moms
						# MB-80 (Codex round 27): this insert moved into the MB-80 block, so every value is cast or escaped
						# (projekt is escaped where it is set)
						$rowFaktura = is_numeric($id) ? salesPostingSqlText($fakturanr) : '0';
						$rowOrder = is_numeric($id) ? (int)$id : 0;
						$qtxt = "insert into transaktioner ";
						$qtxt .= "(bilag,transdate,beskrivelse,kontonr,faktura,debet,kredit,kladde_id,afd,logdate,logtime,";
						$qtxt .= "projekt,ansat,ordre_id,kasse_nr,moms)";
						$qtxt .= " values ";
						$qtxt .= "('0','" . salesPostingSqlText($transdate) . "','" . salesPostingSqlText($beskrivelse) . "','" . (int)$bogf_konto[$y] . "',";
						$qtxt .= "'$rowFaktura','" . (float)$debet . "','" . (float)$kredit . "','0','" . (int)$afd . "','" . salesPostingSqlText($logdate) . "',";
						$qtxt .= "'" . salesPostingSqlText($logtime) . "','$projekt[$p]','" . (int)$ansat . "','$rowOrder','" . (int)$kasse . "'," . (float)$vat . ")";
						db_modify($qtxt, __FILE__ . " linje " . __LINE__);
						$postedRows++;
						$tmp = (float)$debet - (float)$kredit;
						$qtxt = "update kontoplan set saldo=saldo+'$tmp' where kontonr='" . (int)$bogf_konto[$y] . "' and regnskabsaar='" . (int)$regnaar . "'";
						db_modify($qtxt, __FILE__ . " linje " . __LINE__);
					}
					if (($postedVat[$y] !== null) ? $postedVat[$y] != 0 : $linjemoms[$y]) {
						if (!$vat_account[$y]) {
							include_once(__DIR__ . '/stdFunc/findAccountVat.php');
							$vat_account[$y] = forkontrolPlainAccount(findAccountVat($bogf_konto[$y])); # MB-80: a plain account number only
						}
						if (!$vat_account[$y]) {
							# 20260914 CL/SZ SST-744: bail out before $d_kontrol/$k_kontrol are touched for this
							# line, so a VAT/account setup problem can never leave the control totals holding an
							# amount that was never actually posted anywhere.
							return ("Kontroller moms & momsopsætning: kontonr $bogf_konto[$y] har ingen momskode, men ordre $id har en linje med moms");
						}
						if ($postedVat[$y] !== null) { # already in the base currency, rounded
							$kredit = max(0, $postedVat[$y]);
							$debet = max(0, $postedVat[$y] * -1);
							$d_kontrol = $d_kontrol + $debet;
							$k_kontrol = $k_kontrol + $kredit;
						} else {
							if ($linjemoms[$y] > 0) {
								$kredit = $linjemoms[$y];
								$debet = 0;
							} else {
								$kredit = 0;
								$debet = $linjemoms[$y] * -1;
							}
							$d_kontrol = $d_kontrol + salesPostingControlAmount($debet, $rate);
							$k_kontrol = $k_kontrol + salesPostingControlAmount($kredit, $rate);
							$kredit = salesPostingAmount($kredit, $rate); # Omregning til DKR.
							$debet = salesPostingAmount($debet, $rate);
						}
						$d_posted += $debet;
						$k_posted += $kredit;
						# MB-80 (Codex round 29): the VAT row of the MB-80 block passes every value as a number or quoted text,
						# as the revenue row (projekt is escaped where it is set)
						# the account forkontrolVatAccounts() checked before writing: a stored line account (an integer, possibly
						# negative, in this year's kontoplan) or a plain account number found from the VAT code (Codex round 30)
						$rowAccount = (int)$vat_account[$y];
						$rowFaktura = is_numeric($id) ? salesPostingSqlText($fakturanr) : '0';
						$rowOrder = is_numeric($id) ? (int)$id : 0;
						$qtxt = "insert into transaktioner ";
						$qtxt .= "(bilag,transdate,beskrivelse,kontonr,faktura,debet,kredit,kladde_id,afd,logdate,logtime,";
						$qtxt .= "projekt,ansat,ordre_id,kasse_nr,moms)";
						$qtxt .= " values ";
						$qtxt .= "('0','" . salesPostingSqlText($transdate) . "','" . salesPostingSqlText($beskrivelse) . "','$rowAccount',";
						$qtxt .= "'$rowFaktura','" . (float)$debet . "','" . (float)$kredit . "','0','" . (int)$afd . "','" . salesPostingSqlText($logdate) . "',";
						$qtxt .= "'" . salesPostingSqlText($logtime) . "','$projekt[$p]','" . (int)$ansat . "','$rowOrder','" . (int)$kasse . "',0)";
						if ($rowAccount == 1) {
							exit; # refused before writing by forkontrolVatAccounts() (MB-80); kept as master's last guard
						}
						db_modify($qtxt, __FILE__ . " linje " . __LINE__);
						$postedRows++;
						$tmp = (float)$debet - (float)$kredit;
						$qtxt = "update kontoplan set saldo=saldo+'$tmp' where kontonr='$rowAccount' and regnskabsaar='" . (int)$regnaar . "'";
						db_modify($qtxt, __FILE__ . " linje " . __LINE__);
					}
				} elseif ($pris[$y]) {
					$svar = "Fejl i kontoopsætning";
					if (!$webservice) {
						print "<BODY onLoad=\"javascript:alert('$svar')\">";
					} else {
						return ("$svar");
					}
					exit;
				}
			}
		}
	}
	$moms = afrund($moms, 2);
	$lineVatTotal = afrund($lineVatTotal, 2);
	# 20261217 SST-1162 The step to the header VAT is made at once: the same 0.01 per VAT account in turn as the loops
	# (#20190311, JOB-056 count()) made, which took one pass per øre and minutes for a large difference.
	$vatAccountCount = count($vatAccount);
	$centDiff = (int)round(($moms - $lineVatTotal) * 100);
	if ($vatAccountCount && $centDiff) {
		$centsPerAccount = intdiv(abs($centDiff), $vatAccountCount);
		$extraCents = abs($centDiff) % $vatAccountCount;
		$centSign = ($centDiff > 0) ? 1 : -1;
		for ($v = 0; $v < $vatAccountCount; $v++) {
			$vatAmount[$v] += $centSign * ($centsPerAccount + (($v < $extraCents) ? 1 : 0)) / 100;
		}
		$lineVatTotal = afrund($lineVatTotal + $centDiff / 100, 2);
	}
	if (abs($moms - $lineVatTotal) >= 0.01) {
		alert("Momsfejl $moms != $lineVatTotal");
		return ("Momsfejl $moms != $lineVatTotal");
		exit;
	}

	#xit;
#				$exVatAmount[$v]+=$lineTotal;
#				$vatAmount[$v]+=$lineVat;
#				$lineVatTotal+=$lineVat;
/*
		for ($v=0;$v<count($vatAccount);$v++) {
			if ($vatAmount[$v] > 0) {$kredit=$vatAmount[$v]; $debet='0';}
			else {$kredit='0'; $debet=$vatAmount[$v]*-1;}
			if ($valutakurs) {$kredit=afrund($kredit*$valutakurs/100,3);$debet=afrund($debet*$valutakurs/100,3);} # Omregning til DKR.
			$kredit=afrund($kredit,3);$debet=afrund($debet,3);
			$d_kontrol=$d_kontrol+$debet; $k_kontrol=$k_kontrol+$kredit;
			$diff=afrund($d_kontrol-$k_kontrol,3);
			$absdiff=abs($diff);
			if ($vatAmount[$v] && $valutakurs && $valutakurs!=100 && $absdiff>=0.01 && $absdiff<=0.05) {
				if ($debet > 0) {
					$debet=$debet+$diff;
					$d_kontrol=$d_kontrol+$diff;
				} elseif ($kredit > 0) {
					$kredit=$kredit+$diff;
					$k_kontrol=$k_kontrol+$diff;
				}
			}
			if ($debet || $kredit) { # 20190220
				if (is_numeric($id)) {
					$qtxt ="insert into transaktioner (bilag,transdate,beskrivelse,kontonr,faktura,debet,kredit,kladde_id, afd, logdate, logtime, projekt, ansat, ordre_id,kasse_nr)";
					$qtxt.=" values ";
					$qtxt.="('0', '$transdate', '$beskrivelse', '$vatAccount[$v]', '$fakturanr', '$debet', '$kredit', '0', '$afd', '$logdate', '$logtime', '$projekt[0]', '$ansat', '$id','$kasse')";
				} else {
					$qtxt ="insert into transaktioner (bilag, transdate, beskrivelse, kontonr, faktura, debet, kredit, kladde_id, afd, logdate, logtime, projekt, ansat, ordre_id,kasse_nr)";
					$qtxt.=" values ";
					$qtxt.="('0', '$transdate', '$beskrivelse', '$vatAccount[$v]', '0', '$debet', '$kredit', '0', '$afd', '$logdate', '$logtime', '$projekt[0]', '$ansat', '0','$kasse')";
				}
				db_modify($qtxt,__FILE__ . " linje " . __LINE__);
				$postedRows++;
				$tmp=$debet-$kredit;
				$qtxt="update kontoplan set saldo=saldo+'$tmp' where kontonr='$vatAccount[$v]' and regnskabsaar='$regnaar'";
				db_modify($qtxt,__FILE__ . " linje " . __LINE__);
			}
		}
*/
	/*
						if ($momskode) {
							$query = db_select("select box1 from grupper where art='SM' and kodenr='$momskode'",__FILE__ . " linje " . __LINE__);
							$row = db_fetch_array($query);
							if ($box1=trim($row['box1'])) {# 20150522
								if ($moms > 0) {$kredit=$moms; $debet='0';}
								else {$kredit='0'; $debet=$moms*-1;}
								if ($valutakurs) {$kredit=afrund($kredit*$valutakurs/100,3);$debet=afrund($debet*$valutakurs/100,3);} # Omregning til DKR.
								$kredit=afrund($kredit,3);$debet=afrund($debet,3);
								$d_kontrol=$d_kontrol+$debet; $k_kontrol=$k_kontrol+$kredit;
								$diff=afrund($d_kontrol-$k_kontrol,3);
								$absdiff=abs($diff);
								if ($moms && $valutakurs && $valutakurs!=100 && $absdiff>=0.01 && $absdiff<=0.05) {
									if ($debet > 0) {
										$debet=$debet+$diff;
										$d_kontrol=$d_kontrol+$diff;
									} elseif ($kredit > 0) {
										$kredit=$kredit+$diff;
										$k_kontrol=$k_kontrol+$diff;
									}
								}
								$moms=afrund($moms,2);
								if ($moms) {
									if (is_numeric($id)) {
										$qtxt="insert into transaktioner (bilag,transdate,beskrivelse,kontonr,faktura,debet,kredit,kladde_id, afd, logdate, logtime, projekt, ansat, ordre_id,kasse_nr) values ('0', '$transdate', '$beskrivelse', '$box1', '$fakturanr', '$debet', '$kredit', '0', '$afd', '$logdate', '$logtime', '$projekt[0]', '$ansat', '$id','$kasse')";
									} else {
										$qtxt="insert into transaktioner (bilag, transdate, beskrivelse, kontonr, faktura, debet, kredit, kladde_id, afd, logdate, logtime, projekt, ansat, ordre_id,kasse_nr) values ('0', '$transdate', '$beskrivelse', '$box1', '0', '$debet', '$kredit', '0', '$afd', '$logdate', '$logtime', '$projekt[0]', '$ansat', '0','$kasse')";
									}
									db_modify($qtxt,__FILE__ . " linje " . __LINE__);
									$postedRows++;
									$tmp=$debet-$kredit;
									$qtxt="update kontoplan set saldo=saldo+'$tmp' where kontonr='$box1' and regnskabsaar='$regnaar'";
									db_modify($qtxt,__FILE__ . " linje " . __LINE__);
								}
								$valutakurs=$valutakurs*1;
							} elseif ($moms) return ("Fejl i momsopsætning");

						}
				*/
	if ($art == 'PO') {
		foreach ($zeroTotalPayments as list($b, $paid)) {
			if (afrund($paid, 2) && empty($cardPosted[$b]) && pos_payment_is_card($betaling[$b])) {
				$txt = findtekst('pos.posting.card_account_missing|Betalingen med %s kan ikke bogføres, da %s ikke har en konto under kortbetalinger. Salget er ikke afsluttet.', $sprog_id);
				return sprintf($txt, $betaling[$b], $betaling[$b]);
			}
		}
		$cardTotal = 0;
		$unpostedCard = '';
		for ($b = 0; $b < count($betaling); $b++) {
			if (!pos_payment_is_card($betaling[$b])) {
				continue;
			}
			$cardTotal += abs((float)$modtaget[$b]);
			if (afrund($modtaget[$b], 2) && empty($cardPosted[$b]) && !$unpostedCard) {
				$unpostedCard = $betaling[$b];
			}
		}
		if (afrund($cardTotal, 2) && !$postedRows) {
			if ($unpostedCard) {
				$txt = findtekst('pos.posting.card_account_missing|Betalingen med %s kan ikke bogføres, da %s ikke har en konto under kortbetalinger. Salget er ikke afsluttet.', $sprog_id);
				return sprintf($txt, $unpostedCard, $unpostedCard);
			}
			return findtekst('pos.posting.nothing_posted|Salget kunne ikke bogføres, da der ikke blev dannet nogen posteringer. Salget er ikke afsluttet.', $sprog_id);
		}
	}
	if (is_numeric($id)) {
		$tmp = "id = '" . $id . "'";
	} else {
		$idliste = explode(",", $id);
		$antal = count($idliste);
		$tmp = "(id = '" . $idliste[0] . "'";
		for ($x = 1; $x < $antal; $x++) {
			$tmp .= " or id = '" . $idliste[$x] . "'";
		}
		$tmp .= ")";
	}
	$tidspkt = date("H:i");
	$qtxt = "update ordrer set status='4',report_number='$reportNumber',valutakurs='" . (float)$valutakurs . "' where $tmp";
	db_modify($qtxt, __FILE__ . " linje " . __LINE__);
	if (is_numeric($id)) {
		$tmp = "ordre_id = '" . $id . "'";
	} else {
		$idliste = explode(",", $id);
		$antal = count($idliste);
		$tmp = "(ordre_id = '" . $idliste[0] . "'";
		for ($x = 1; $x < $antal; $x++) {
			$tmp .= " or ordre_id = '" . $idliste[$x] . "'";
		}
		$tmp .= ")";
	}
	$qtxt = "delete from ordrelinjer where $tmp and posnr < 0 "; #20260630
	$qtxt.= "and exists (select 1 from ordrelinjer ol_keep where ol_keep.ordre_id = ordrelinjer.ordre_id and ol_keep.posnr >= 0)";
	db_modify($qtxt, __FILE__ . " linje " . __LINE__);
	$d_kontrol = afrund($d_kontrol, 2);
	$k_kontrol = afrund($k_kontrol, 2);
	if ($brugernavn == 'saldi') {
		echo __LINE__ . " $d_kontrol != $k_kontrol<br>";
	}

	# MB-80: the difference of the rounded control sides decides, as before (sales_invoice_balance_difference() has
	# already refused an invoice it would refuse). Outside POS the amount booked is what is left between the posted rows.
	$diff = afrund($d_kontrol - $k_kontrol, 2);
	$postedDiff = ($art == 'PO') ? 0 : afrund($d_posted - $k_posted, 2);
	if ($diff || $postedDiff) {
		$bookDiff = ($art == 'PO') ? $diff : $postedDiff;
		$debet = 0;
		$kredit = 0;
		if ($bookDiff < 0) {
			$debet = $bookDiff * -1;
		} elseif ($bookDiff > 0) {
			$kredit = $bookDiff;
		}
		$debet = afrund($debet, 2);
		$kredit = afrund($kredit, 2);
		/*if ($brugernavn == 'saldi') {
				  echo __LINE__ . " Valuta $valuta - Diff $diff - D $debet K $kredit<br>";
				  #	exit;
			  }
			  if ($art == 'PO') { #20140628
				  $r = db_fetch_array(db_select("select box9 from grupper where art = 'POS' and kodenr = '2' and fiscal_year = '$regnaar'", __FILE__ . " linje " . __LINE__)); #20170826 +4 linjer
				  $diffkonti = explode(chr(9), $r['box9']);
				  $difkto = $diffkonti[$kasse - 1];
				  $maxdiff = 0.5;
				  /* 20170826
								   $r= db_fetch_array(db_select("select box1,box2 from grupper where grupper.art='OreDif'",__FILE__ . " linje " . __LINE__));
								   $difkto=$r['box2']*1;
								   $maxdif=$r['box1']*100;
						   *//*
				  if (!db_fetch_array(db_select("select id from kontoplan where kontonr='$difkto' and regnskabsaar='$regnaar'", __FILE__ . " linje " . __LINE__))) {
					  return ("Kontonr $difkto (Øredifferencer) eksisterer ikke");
				  }
				  $diff = 0;

				  $q = db_select("select debet,kredit from transaktioner where beskrivelse='$beskrivelse' and logdate='$logdate' and logtime='$logtime' and kasse_nr='$kasse'", __FILE__ . " linje " . __LINE__);
				  while ($r = db_fetch_array($q)) {
					  $d = afrund($r['debet'], 2);
					  $k = afrund($r['kredit'], 2);
					  $diff += $d - $k;
				  }
				  if ($diff) {
					  if ($diff < 0)
						  $debet = $diff * -1;
					  else
						  $kredit = $diff;
					  $debet = afrund($debet, 2);
					  $kredit = afrund($kredit, 2);
					  $qtxt = "insert into transaktioner (bilag,transdate,beskrivelse,kontonr,faktura,debet,kredit,";
					  $qtxt .= "kladde_id,afd,logdate,logtime,projekt,ansat,ordre_id,kasse_nr,report_number) values ";
					  if (is_numeric($id)) {
						  $qtxt .= "('0','$transdate','$beskrivelse','$difkto','$fakturanr','$debet','$kredit',";
						  $qtxt .= "'0','$afd','$logdate','$logtime','$projekt[0]','$ansat','$id','$kasse','$reportNumber')";
					  } else {
						  $qtxt .= "('0','$transdate','$beskrivelse','$difkto','0','$debet','$kredit',";
						  $qtxt .= "'0','$afd','$logdate','$logtime','$projekt[0]','$ansat','0','$kasse','$reportNumber')";
					  }
					  $moms = afrund($moms, 2);
					  if ($moms) {
						  if (is_numeric($id)) {
							  $qtxt = "insert into transaktioner (bilag,transdate,beskrivelse,kontonr,faktura,debet,kredit,kladde_id, afd, logdate, logtime, projekt, ansat, ordre_id,kasse_nr) values ('0', '$transdate', '$beskrivelse', '$box1', '$fakturanr', '$debet', '$kredit', '0', '$afd', '$logdate', '$logtime', '$projekt[0]', '$ansat', '$id','$kasse')";
						  } else {
							  $qtxt = "insert into transaktioner (bilag, transdate, beskrivelse, kontonr, faktura, debet, kredit, kladde_id, afd, logdate, logtime, projekt, ansat, ordre_id,kasse_nr) values ('0', '$transdate', '$beskrivelse', '$box1', '0', '$debet', '$kredit', '0', '$afd', '$logdate', '$logtime', '$projekt[0]', '$ansat', '0','$kasse')";
						  }
						  db_modify($qtxt, __FILE__ . " linje " . __LINE__);
						  $tmp = $debet - $kredit;
						  $qtxt = "update kontoplan set saldo=saldo+'$tmp' where kontonr='$box1' and regnskabsaar='$regnaar'";
						  db_modify($qtxt, __FILE__ . " linje " . __LINE__);
					  }
					  $valutakurs = $valutakurs * 1;
				  } elseif ($moms)
					  return ("Fejl i momsopsætning");

			  }
			  if (is_numeric($id)) {
				  $tmp = "id = '" . $id . "'";
			  } else {
				  $idliste = explode(",", $id);
				  $antal = count($idliste);
				  $tmp = "(id = '" . $idliste[0] . "'";
				  for ($x = 1; $x < $antal; $x++)
					  $tmp .= " or id = '" . $idliste[$x] . "'";
				  $tmp .= ")";
			  }
			  $tidspkt = date("H:i");
			  $qtxt = "update ordrer set status='4',report_number='$reportNumber',valutakurs='$valutakurs' where $tmp";
			  db_modify($qtxt, __FILE__ . " linje " . __LINE__);
			  if (is_numeric($id))
				  $tmp = "ordre_id = '" . $id . "'";
			  else {
				  $idliste = explode(",", $id);
				  $antal = count($idliste);
				  $tmp = "(ordre_id = '" . $idliste[0] . "'";
				  for ($x = 1; $x < $antal; $x++)
					  $tmp .= " or ordre_id = '" . $idliste[$x] . "'";
				  $tmp .= ")";
			  }
			  db_modify("delete from ordrelinjer where $tmp and posnr < 0", __FILE__ . " linje " . __LINE__);
			  $d_kontrol = afrund($d_kontrol, 2);
			  $k_kontrol = afrund($k_kontrol, 2);
			  if ($diff = afrund($d_kontrol - $k_kontrol, 2)) {
				  $debet = 0;
				  $kredit = 0;
				  if ($diff < 0)
					  $debet = $diff * -1;
				  else
					  $kredit = $diff;
				  $debet = afrund($debet, 2);
				  $kredit = afrund($kredit, 2);*/
		if ($art == 'PO') { #20140628
			$r = db_fetch_array(db_select("select box9 from grupper where art = 'POS' and kodenr = '2' and fiscal_year = '$regnaar'", __FILE__ . " linje " . __LINE__)); #20170826 +4 linjer
			$diffkonti = explode(chr(9), $r['box9']);
			$difkto = $diffkonti[$kasse - 1];
			$maxdiff = 0.5;
			/* 20170826
								$r= db_fetch_array(db_select("select box1,box2 from grupper where grupper.art='OreDif'",__FILE__ . " linje " . __LINE__));
								$difkto=$r['box2']*1;
								$maxdif=$r['box1']*100;
						*/
			if (!db_fetch_array(db_select("select id from kontoplan where kontonr='$difkto' and regnskabsaar='$regnaar'", __FILE__ . " linje " . __LINE__))) {
				return ("Kontonr $difkto (Øredifferencer) eksisterer ikke");
			}
			$diff = 0;

			$q = db_select("select debet,kredit from transaktioner where beskrivelse='$beskrivelse' and logdate='$logdate' and logtime='$logtime' and kasse_nr='$kasse'", __FILE__ . " linje " . __LINE__);
			while ($r = db_fetch_array($q)) {
				$d = afrund($r['debet'], 2);
				$k = afrund($r['kredit'], 2);
				$diff += $d - $k;
			}
			if ($diff) {
				if ($diff < 0) {
					$debet = $diff * -1;
				} else {
					$kredit = $diff;
				}
				$debet = afrund($debet, 2);
				$kredit = afrund($kredit, 2);
				$qtxt = "insert into transaktioner (bilag,transdate,beskrivelse,kontonr,faktura,debet,kredit,";
				$qtxt .= "kladde_id,afd,logdate,logtime,projekt,ansat,ordre_id,kasse_nr,report_number) values ";
				if (is_numeric($id)) {
					$qtxt .= "('0','$transdate','$beskrivelse','$difkto','$fakturanr','$debet','$kredit',";
					$qtxt .= "'0','$afd','$logdate','$logtime','$projekt[0]','$ansat','$id','$kasse','$reportNumber')";
				} else {
					$qtxt .= "('0','$transdate','$beskrivelse','$difkto','0','$debet','$kredit',";
					$qtxt .= "'0','$afd','$logdate','$logtime','$projekt[0]','$ansat','0','$kasse','$reportNumber')";
				}
				db_modify($qtxt, __FILE__ . " linje " . __LINE__);
				$tmp = $debet - $kredit;
				db_modify("update kontoplan set saldo=saldo+'$tmp' where kontonr='$difkto' and regnskabsaar='$regnaar'", __FILE__ . " linje " . __LINE__);
			}
		} elseif (($valuta != $baseCurrency && abs($diff) <= $maxdif) || abs($diff) < 0.05) { #Der maa max vaere en afvigelse paa 1 oere pr ordrelinje m fremmed valuta;
			# MB-80: what is left between the posted rows goes on the currency or øre difference account that
			# forkontrolDifferenceAccount() found before anything was written; nothing is booked when they balance
			if ($debet || $kredit) {
				if ($differenceAccount === NULL) {
					$differenceAccount = forkontrolDifferenceAccount($valuta, $diff);
				}
				if ($differenceAccount['error']) {
					return ($differenceAccount['error']);
				}
				# Codex round 27: every value is cast or escaped here (projekt[0] is escaped where it is read)
				$account = forkontrolPlainAccount($differenceAccount['account']);
				$rowFaktura = is_numeric($id) ? salesPostingSqlText($fakturanr) : '0';
				$rowOrder = is_numeric($id) ? (int)$id : 0;
				$qtxt = "insert into transaktioner (bilag,transdate,beskrivelse,kontonr,faktura,debet,kredit,";
				$qtxt .= "kladde_id,afd,logdate,logtime,projekt,ansat,ordre_id,kasse_nr,report_number) values ";
				$qtxt .= "('0','" . salesPostingSqlText($transdate) . "','" . salesPostingSqlText($beskrivelse) . "','$account','$rowFaktura',";
				$qtxt .= "'" . (float)$debet . "','" . (float)$kredit . "','0','" . (int)$afd . "','" . salesPostingSqlText($logdate) . "',";
				$qtxt .= "'" . salesPostingSqlText($logtime) . "','$projekt[0]','" . (int)$ansat . "','$rowOrder','" . (int)$kasse . "','" . (int)$reportNumber . "')";
				db_modify($qtxt, __FILE__ . " linje " . __LINE__);
				$tmp = (float)$debet - (float)$kredit;
				db_modify("update kontoplan set saldo=saldo+'$tmp' where kontonr='$account' and regnskabsaar='" . (int)$regnaar . "'", __FILE__ . " linje " . __LINE__);
			}
		} else {
			$svar = "Der er konstateret en uoverensstemmelse i posteringssummen, ID $ordre_id ordre $ordrenr, d=$d_kontrol, k=$k_kontrol kontakt Saldi p&aring; telefon 4690 2208";
			/* if ($art=='PO') echo "$svar<br>"; */
			$message = $db . " | Uoverensstemmelse i posteringssum: ordre_id=$id, d=$d_kontrol, k=$k_kontrol | " . __FILE__ . " linje " . __LINE__ . " | " . $brugernavn . " " . date("Y-m-d H:i:s");
			$headers = 'From: fejl@saldi.dk' . "\r\n" . 'Reply-To: fejl@saldi.dk' . "\r\n" . 'X-Mailer: PHP/' . phpversion();
			mail('fejl@saldi.dk', 'SALDI Fejl', $message, $headers);
			return ("$svar"); #20130506
			exit;
		}
	}
	# 201701004 ->
	# MB-80 (Codex rounds 33-35): the description, date and time are quoted (an invoice number with an apostrophe), and
	# outside POS a single order checks only its own rows, which the posting has already balanced, so another
	# posting's rows with the same description, date, minute and till are not corrected. The rest, and POS and
	# day-end batches, as before MB-80 (the øre account used here for POS: SST-1090).
	$qtxt = "select debet,kredit from transaktioner where beskrivelse='" . salesPostingSqlText($beskrivelse) . "' and logdate='" . salesPostingSqlText($logdate) . "' and logtime='" . salesPostingSqlText($logtime) . "' and kasse_nr='" . (int)$kasse . "'";
	if ($art != 'PO' && is_numeric($id)) {
		$qtxt .= " and ordre_id='" . (int)$id . "'";
	}
	$q = db_select($qtxt, __FILE__ . " linje " . __LINE__);
	$diff = 0;
	while ($r = db_fetch_array($q)) {
		$diff += afrund($r['debet'], 2) - afrund($r['kredit'], 2);
	}
	if ($diff = afrund($diff, 2)) {
		if ($diff > 0) {
			$debet = 0;
			$kredit = $diff;
		} else {
			$debet = $diff * -1;
			$kredit = 0;
		}
		if (!$difkto) {
			$r = db_fetch_array(db_select("select * from grupper where art = 'OreDif'", __FILE__ . " linje " . __LINE__));
			$difkto = $r['box2'];
			if (!$difkto) {
				return ('Manglende kontonummer til &oslash;redifferencer - Se indstillinger -> diverse -> &oslash;rediff');
			}
		}
		$qtxt = "insert into transaktioner (bilag,transdate,beskrivelse,kontonr,faktura,debet,kredit,";
		$qtxt .= "kladde_id,afd,logdate,logtime,projekt,ansat,ordre_id,kasse_nr,report_number) values ";
		$qtxt .= "('0','$transdate','$beskrivelse','$difkto','$fakturanr','$debet','$kredit'";
		$qtxt .= ",'0','$afd','$logdate','$logtime','$projekt[0]','$ansat',";
		(is_numeric($id)) ? $qtxt .= "'$id'," : $qtxt .= "'0',";
		$qtxt .= "'$kasse','$reportNumber')";
		db_modify($qtxt, __FILE__ . " linje " . __LINE__);
		$tmp = $debet - $kredit;
		db_modify("update kontoplan set saldo=saldo+'$tmp' where kontonr='$difkto' and regnskabsaar='$regnaar'", __FILE__ . " linje " . __LINE__);
	}
	# <- 201701004
	if ($konto_id) {
		$r = db_fetch_array(db_select("select sum(amount) as amount from openpost where udlignet!='1' and konto_id = '$konto_id'", __FILE__ . " linje " . __LINE__));
		$saldo = (float)$r['amount'];
		db_modify("update adresser set saldo='$saldo' where id='$konto_id'", __FILE__ . " linje " . __LINE__);
	}
	if ($title != "Massefakturering" && !$webservice && $art != 'PO') {
		genberegn($regnaar);
	}
	#xit;
	return ($svar);
} # endfunc bogfor_nu

/**
 * Pre-flight for post_sales_invoice(): predicts the difference between the debtor posting and the revenue and VAT
 * postings, using the same grouping, rounding and VAT allocation as post_sales_invoice() (includes/salesPostingVat.php).
 * Two differences decide whether the invoice balances, as before MB-80: 'difference' is the net of the 3-decimal
 * control amounts rounded once (the pre-flight's own number), 'sideDifference' the difference of the debit and
 * credit control totals each rounded to 2 decimals (the number post_sales_invoice() checks after posting).
 * 'rounding' is what is left between the posted 2-decimal rows; a positive amount is what post_sales_invoice() posts as a
 * credit on the currency or øre difference account.
 *
 * @param int|string $id A single ordrer.id, or a comma-separated list of ids.
 * @param float|string $headerTotal The orders' sum + moms in the invoice currency.
 * @param float|string $valutakurs ordrer.valutakurs (100 for the base currency).
 * @param float|string $headerVat The orders' moms in the invoice currency (used for the foreign-currency VAT allocation).
 * @param string|null $valuta The invoice currency; null or blank is the base currency. A single invoice in another
 *                            currency gets its VAT allocated (salesPostingVatAllocations()), whatever its rate.
 * @param bool $reverseChargeWithoutVat True for an invoice: a reverse-charge (omvbet) line carries no VAT. False for a
 *                                      POS sale, which posts such a line with its VAT, as master does (20261119).
 * @return array{
 *   difference: float,  Control debit minus credit in the base currency, rounded once to 2 decimals.
 *   sideDifference: float,  Control debit and credit each rounded to 2 decimals, then subtracted.
 *   rounding: float,    Posted debit minus credit in the base currency, 2 decimals.
 *   projects: array<int, string>,  The projects posted, 1-based, in the order the database listed them (as before MB-80).
 *   projectList: array<int, string>,  The item lines' projects (none when no item line), for the open item's list.
 *   postingLines: array,  salesPostingLoadGroups() for those projects; post_sales_invoice() posts exactly these groups.
 *   vatAllocations: array<int, array<int, float>>|null,  salesPostingVatAllocations() for them, or null.
 *   foundVatAccounts: array<string, string>,  The VAT account looked up (findAccountVat()) per revenue account for the
 *                     allocation, '' when none; forkontrolVatAccounts() and the posting use the same lookup (CodeRabbit).
 *   lines: int,         Number of order lines posted (post_sales_invoice() allows 2 øre per line in a foreign currency).
 * }
 */
function forkontrolPosteringsdifference($id, $headerTotal, $valutakurs, $headerVat = 0, $valuta = NULL, $reverseChargeWithoutVat = true)
{
	global $baseCurrency;
	if (!$valutakurs) {
		$valutakurs = 100;
	}
	if ($valuta === NULL || $valuta === '') {
		$valuta = $baseCurrency;
	}
	if (is_numeric($id)) {
		$tmp = "ordre_id = '" . (int)$id . "'";
	} else {
		$idliste = explode(",", $id);
		$antal = count($idliste);
		$tmp = "(ordre_id = '" . (int)$idliste[0] . "'";
		for ($x = 1; $x < $antal; $x++) {
			$tmp .= " or ordre_id = '" . (int)$idliste[$x] . "'";
		}
		$tmp .= ")";
	}
	# One read of the item lines' projects, with the query and order post_sales_invoice() used before MB-80 (no order by; the
	# coalesce stands for its NULL→'' update, which comes later). The open item's project list and the posting both use
	# this read, so they agree (Codex rounds 20-21) and the list keeps its old form, which payments are matched against.
	$p = 0;
	$projekt = array();
	$projectList = array();
	$q = db_select("select distinct(coalesce(projekt,'')) as projekt from ordrelinjer where $tmp and vare_id >'0'", __FILE__ . " linje " . __LINE__);
	while ($r = db_fetch_array($q)) {
		$p++;
		$projekt[$p] = trim($r['projekt']);
		$projectList[] = $projekt[$p];
	}
	$projektantal = ($p) ? $p : 1;
	if (!$p) {
		$projekt[1] = '';
	}
	$postingLines = salesPostingLoadGroups($tmp, $projekt, $projektantal, $reverseChargeWithoutVat);
	$vatAllocations = null;
	# MB-80 (CodeRabbit 22/12): each VAT account looked up here is kept, so the allocation's share and the VAT row
	# that posts it use the same lookup (forkontrolVatAccounts() starts from these)
	$foundVatAccounts = array();
	# MB-80 (CodeRabbit): a foreign-currency invoice gets its VAT allocated whatever its rate, also at 100
	if (is_numeric($id) && $valuta != $baseCurrency) {
		$vatAllocations = salesPostingVatAllocations($postingLines['groups'][1], $headerVat, $valutakurs, function ($account) use (&$foundVatAccounts) {
			$account = (string)$account;
			if (!array_key_exists($account, $foundVatAccounts)) {
				include_once(__DIR__ . '/stdFunc/findAccountVat.php');
				$foundVatAccounts[$account] = forkontrolPlainAccount(findAccountVat($account));
			}
			return $foundVatAccounts[$account];
		}, $projekt);
	}
	# Debit and credit control totals as post_sales_invoice() keeps them
	$control = array('d' => 0, 'k' => 0);
	salesPostingControlSide($control, salesPostingControlAmount(afrund($headerTotal, 3), $valutakurs), 'd');
	$posted = salesPostingAmount(afrund($headerTotal, 3), $valutakurs);
	for ($t = 1; $t <= 2; $t++) {
		$rate = ($t == 1) ? $valutakurs : 0;
		for ($p = 1; $p <= $projektantal; $p++) {
			foreach ($postingLines['groups'][$t][$p] as $y => $group) {
				if (!$group['bogf_konto'] || (!$group['pris'] && !$group['linjemoms'])) {
					continue;
				}
				salesPostingControlSide($control, salesPostingControlAmount($group['pris'], $rate), 'k');
				$posted -= salesPostingAmount($group['pris'], $rate);
				if ($t == 1 && $vatAllocations !== null) {
					salesPostingControlSide($control, $vatAllocations[$p][$y], 'k');
					$posted -= $vatAllocations[$p][$y];
				} else {
					salesPostingControlSide($control, salesPostingControlAmount($group['linjemoms'], $rate), 'k');
					$posted -= salesPostingAmount($group['linjemoms'], $rate);
				}
			}
		}
	}
	return array(
		'difference' => afrund($control['d'] - $control['k'], 2),
		'sideDifference' => afrund(afrund($control['d'], 2) - afrund($control['k'], 2), 2),
		'rounding' => afrund($posted, 2),
		'lines' => $postingLines['lines'],
		'projects' => $projekt,
		'projectList' => $projectList,
		'postingLines' => $postingLines,
		'vatAllocations' => $vatAllocations,
		'foundVatAccounts' => $foundVatAccounts,
	);
}

function sales_invoice_balance_difference($id, $headerTotal, $valuta, $valutakurs, $headerVat = 0, $control = NULL)
{
	# 20260824 Sawaneh JOB-056
	# Toerkoersel af posteringsberegningen i bogfor_nu: forudsiger den debet/kredit-difference
	# bogfoeringen vil skabe, saa en ordre i ubalance kan afvises FOER der skrives til
	# transaktioner/openpost. Tolerancerne spejler dem kursdifference-/oeredifference-
	# posteringerne allerede opfanger, saa ordrer der bogfoeres rent i dag paavirkes ikke.
	# 20261125 MB-80: the amounts come from forkontrolPosteringsdifference(), which uses post_sales_invoice()'s own grouping, control amounts and thresholds.
	global $baseCurrency;
	if (!$valutakurs) {
		$valutakurs = 100;
	}
	if ($control === NULL) {
		$control = forkontrolPosteringsdifference($id, $headerTotal, $valutakurs, $headerVat, $valuta);
	}
	$maxdif = 2;
	if ($valutakurs != 100) {
		$maxdif += 2 * $control['lines'];
	}
	# MB-80: both of the checks post_sales_invoice() made before, the pre-flight's net difference and the posting's
	# difference of the rounded sides, so an invoice is refused here, before any write, if either would refuse it
	foreach (array($control['difference'], $control['sideDifference']) as $diff) {
		if (!$diff) {
			continue;
		}
		if ($valuta != $baseCurrency && abs($diff) <= $maxdif) {
			continue;
		}
		if (abs($diff) < 0.05) {
			continue;
		}
		return $diff;
	}
	return NULL;
}
/**
 * An account number read from the settings (VK box3, OreDif box2, the caller's $difkto, a VAT group's account), as
 * the posting writes it: whole digits, possibly negative, at most 15 (kontonr is numeric(15,0)). Anything else is no account, so the posting
 * treats it as missing and refuses before anything is written, instead of casting '3610x' to 3610 (Codex rounds 27-28).
 * The digits are returned as text, so a long account number is not changed by an integer cast.
 *
 * @param mixed $value The configured value.
 * @return string The account number without leading zeroes (with its minus sign), or '' (also for 0).
 */
function forkontrolPlainAccount($value)
{
	$value = trim((string)$value);
	# an account number is whole digits, possibly negative, as kontoplan allows (Codex round 36)
	if (!preg_match('/^(-?)([0-9]+)$/', $value, $m)) {
		return '';
	}
	$digits = ltrim($m[2], '0');
	# kontoplan.kontonr and transaktioner.kontonr are numeric(15,0): a longer number cannot be posted (Codex round 29)
	if ($digits === '' || strlen($digits) > 15) {
		return '';
	}
	return $m[1] . $digits;
}
/**
 * The account post_sales_invoice() books the difference between the posted rows on, found before anything is written.
 * When the rounded control sides balance, the difference is only the rounding of the ledger rows, and it goes to the
 * øre difference account (the caller's $difkto, else OreDif box2), as the stored-row check did before MB-80, in any
 * currency; a foreign-currency invoice without a usable øre account uses its currency difference account instead.
 * When the rounded control sides differ, a foreign-currency invoice needs its currency difference account (VK box3;
 * blank or 0 counts as missing), as the old currency difference posting did, and a base-currency invoice the øre
 * account. Every account is checked in kontoplan before it is returned: the currency account as the old currency
 * difference posting checked it; the øre account for a control difference as the old øre difference posting did
 * (kontotype D), and for a ledger-only rounding only that it exists in the year, since the old stored-row check
 * posted it on the configured account whatever its type.
 *
 * @param string $valuta The invoice currency.
 * @param float $sideDifference forkontrolPosteringsdifference()'s 'sideDifference'.
 * @return array{
 *   account: string|null,  Account number to book on.
 *   error: string|null,    Why the invoice cannot be posted, or null.
 * }
 */
function forkontrolDifferenceAccount($valuta, $sideDifference)
{
	global $baseCurrency, $difkto, $regnaar;

	$currencyAccount = '';
	$currencyUsable = false;
	if ($valuta != $baseCurrency) {
		$qtxt = "select box3 from grupper where art='VK' and box1='" . db_escape_string($valuta) . "'";
		# a plain account number only (Codex round 28): '3610x' is no account, as the old kursdiff posting refused it
		$box3 = trim((string)ifset(db_fetch_array(db_select($qtxt, __FILE__ . " linje " . __LINE__)), 'box3', ''));
		$currencyAccount = forkontrolPlainAccount($box3);
		$qtxt = "select id from kontoplan where kontonr='$currencyAccount' and regnskabsaar='" . (int)$regnaar . "'";
		$currencyUsable = ($currencyAccount !== '' && db_fetch_array(db_select($qtxt, __FILE__ . " linje " . __LINE__)));
		if ($sideDifference) {
			if ($currencyUsable) {
				return array('account' => $currencyAccount, 'error' => NULL);
			}
			$shown = ($box3 === '') ? '0' : htmlspecialchars($box3, ENT_QUOTES);
			return array('account' => NULL, 'error' => "Kontonr $shown (kursdiff) eksisterer ikke");
		}
	}
	$missing = 'Manglende kontonummer til &oslash;redifferencer - Se indstillinger -> diverse -> &oslash;rediff';
	$r = db_fetch_array(db_select("select box2 from grupper where art = 'OreDif'", __FILE__ . " linje " . __LINE__));
	$account = trim((string)ifset($r, 'box2', ''));
	if (!$sideDifference && $difkto) {
		# the old stored-row check took the øre account set by the caller first
		$account = trim((string)$difkto);
	}
	# a plain account number only (Codex rounds 27-28: it goes into the posting's SQL as such); anything else is no account
	$account = forkontrolPlainAccount($account);
	# a control difference is checked as the old øre difference posting checked it (an existing kontotype D account
	# in this year); a ledger-only rounding only needs the account to exist, as the old stored-row check posted it
	# on any type (MB-80 review)
	$qtxt = "select id from kontoplan where kontonr = '$account' and regnskabsaar='" . (int)$regnaar . "'";
	if ($sideDifference) {
		$qtxt .= " and kontotype = 'D'";
	}
	if ($account && db_fetch_array(db_select($qtxt, __FILE__ . " linje " . __LINE__))) {
		return array('account' => $account, 'error' => NULL);
	}
	if ($currencyUsable) {
		# a foreign-currency ledger-only rounding without a usable øre account
		return array('account' => $currencyAccount, 'error' => NULL);
	}
	return array('account' => NULL, 'error' => $missing);
}
/**
 * Finds the VAT account of every VAT row post_sales_invoice() will post from the pre-flight's groups, before anything is
 * written: the line's own VAT account, else its revenue account's (findAccountVat()), as the posting loop does.
 * The found account is stored in the group and in 'foundVatAccounts' (per revenue account), so the posting uses the
 * same one and does not look it up again after its first rows. A VAT account stored on the line must exist in
 * kontoplan for the year being posted.
 *
 * @param array $postingControl forkontrolPosteringsdifference()'s result, updated in place.
 * @param int|string $id The order id(s), for the message.
 * @return string|null Why the order cannot be posted (the posting loop's own message), or null.
 */
function forkontrolVatAccounts(array &$postingControl, $id)
{
	global $regnaar;

	# the accounts the allocation looked up are used as they are, not looked up again (CodeRabbit 22/12)
	$postingControl['foundVatAccounts'] = ifset($postingControl, 'foundVatAccounts', array());
	$checkedVatAccounts = array();
	foreach ($postingControl['postingLines']['groups'] as $t => $projects) {
		foreach ($projects as $p => $groups) {
			foreach ($groups as $y => $group) {
				if (!$group['bogf_konto'] || (!$group['pris'] && !$group['linjemoms'])) {
					continue;
				}
				$postedVat = ($t == 1 && $postingControl['vatAllocations'] !== null) ? $postingControl['vatAllocations'][$p][$y] : null;
				if (!(($postedVat !== null) ? $postedVat != 0 : $group['linjemoms'])) {
					continue;
				}
				$storedVatAccount = (int)$group['vat_account'];
				if (!$storedVatAccount) {
					$account = (string)$group['bogf_konto'];
					if (!array_key_exists($account, $postingControl['foundVatAccounts'])) {
						include_once(__DIR__ . '/stdFunc/findAccountVat.php');
						# a plain account number only (Codex round 28); anything else is no VAT account
						$postingControl['foundVatAccounts'][$account] = forkontrolPlainAccount(findAccountVat($account));
					}
					$vatAccount = $postingControl['foundVatAccounts'][$account];
					if (!$vatAccount) {
						return "Kontroller moms & momsopsætning: kontonr $group[bogf_konto] har ingen momskode, men ordre $id har en linje med moms";
					}
					# MB-80 (CodeRabbit 22/12): a net-0 group's VAT row is new with MB-80 (master refused such an invoice as out of
					# balance), so the account looked up for it must be in this year's kontoplan, or its balance would not move.
					# Other groups keep master's rule for a looked-up account (used as found).
					if (!$group['pris'] && !isset($checkedVatAccounts[$vatAccount])) {
						$qtxt = "select id from kontoplan where kontonr = '" . salesPostingSqlText($vatAccount) . "' and regnskabsaar = '" . (int)$regnaar . "'";
						if (!db_fetch_array(db_select($qtxt, __FILE__ . " linje " . __LINE__))) {
							return "Kontroller moms & momsopsætning: momskonto $vatAccount findes ikke i kontoplanen for regnskabsaar " . (int)$regnaar . " (ordre $id)";
						}
						$checkedVatAccounts[$vatAccount] = true;
					}
					$postingControl['postingLines']['groups'][$t][$p][$y]['vat_account'] = $vatAccount;
				}
				# the posting stops at VAT account 1 (master's guard, after its first rows); refused here, before writing
				# (Codex round 30)
				if ((int)$postingControl['postingLines']['groups'][$t][$p][$y]['vat_account'] == 1) {
					return "Kontroller moms & momsopsætning: momskonto 1 kan ikke bruges (ordre $id)";
				}
				# MB-80 (CodeRabbit): a VAT account stored on the line (possibly in an earlier year) must be in this year's
				# kontoplan; an account found from the revenue account's VAT code is used as before (findAccountVat())
				if ($storedVatAccount && !isset($checkedVatAccounts[$storedVatAccount])) {
					$qtxt = "select id from kontoplan where kontonr = '$storedVatAccount' and regnskabsaar = '" . (int)$regnaar . "'";
					if (!db_fetch_array(db_select($qtxt, __FILE__ . " linje " . __LINE__))) {
						return "Kontroller moms & momsopsætning: momskonto $storedVatAccount findes ikke i kontoplanen for regnskabsaar " . (int)$regnaar . " (ordre $id)";
					}
					$checkedVatAccounts[$storedVatAccount] = true;
				}
			}
		}
	}
	return NULL;
}
/**
 * The orders' totals as post_sales_invoice()'s order loop adds them up, read before anything is written, so MB-80's checks can
 * run before that loop inserts the till payment of an ordinary order with till fields (Codex rounds 24-25).
 * An order posts as POS when its art is PO, at the day-end count, or when it has till fields (felt_1 … felt_5), as the
 * loop decides it; the loop then reads or inserts its payment rows.
 *
 * @param int|string $id A single ordrer.id, or a comma-separated list of ids (each cast to an integer here).
 * @param string $kilde post_sales_invoice()'s $kilde.
 * @return array{
 *   art: string,       The art the loop ends with (the last order's), 'PO' for a till posting.
 *   sum: float,        Sum of sum + moms.
 *   headerVat: float,  Sum of moms, whatever the header VAT rate.
 *   valuta: string,    The last order's currency, the base currency when blank.
 * }
 */
function forkontrolOrdersHeader($id, $kilde)
{
	global $baseCurrency;

	$ids = array();
	foreach (explode(',', (string)$id) as $orderId) {
		$ids[] = "'" . (int)$orderId . "'";
	}
	$orderCondition = "id in (" . implode(',', $ids) . ")";
	$header = array('art' => '', 'sum' => 0, 'headerVat' => 0, 'valuta' => $baseCurrency);
	$q = db_select("select art, sum, moms, valuta, felt_1, felt_2, felt_4, felt_5 from ordrer where $orderCondition", __FILE__ . " linje " . __LINE__);
	while ($r = db_fetch_array($q)) {
		$header['art'] = $r['art'];
		if ($kilde == 'Dagsafslutning') {
			$header['art'] = 'PO';
		}
		if ($r['felt_1'] && is_numeric($r['felt_2']) && is_numeric($r['felt_4']) && is_numeric($r['felt_5']) && (int)$r['felt_5'] > 0) {
			$header['art'] = 'PO';
		}
		$header['valuta'] = ($r['valuta']) ? $r['valuta'] : $baseCurrency;
		$header['sum'] += $r['sum'] + $r['moms'];
		$header['headerVat'] += (float)$r['moms'];
	}
	return $header;
}
