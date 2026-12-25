<?php
//                ___   _   _   ___  _     ___  _ _
//               / __| / \ | | |   \| |   |   \| / /
//               \__ \/ _ \| |_| |) | | _ | |) |  <
//               |___/_/ \_|___|___/|_||_||___/|_\_\
//
// --- debitor/pos_ordre_includes/report/rapportData.php --- ver 5.1.1 --- 2026.12.25 ---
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
//
// Copyright (c) 2019-2026 Danosoft ApS
// ----------------------------------------------------------------------
//
// LN 20190312 Make functions that retrieve all type of payments and sold data to the report
// 20210307 PHR Added $date to allmost all functions as it was countion all orders from day zero
// 20261029 CL/MMR SST-896 calculateTurnover() and paymentMethods() count only register sales (reportOrderArtFilter()), indentation corrected.
//                 productGroupDescription() lists only items from the report's own orders, so an invoice-only item group gets no zero line.
//                 An ordinary invoice in a department with a register was added to the Z-report turnover.
// 20261225 CL/MMR SST-1306 vatPayments() shows each VAT rate's sales without VAT, the way calculateTurnover() counts them, so the section adds up to the turnover without VAT.
//                 It took the rate as a share of the price with VAT (125 kr. with 25 % showed 93,75).
//                 setCountAndTotal() gives an item group's total with VAT to the øre; it was rounded to the nearest 5 kr.
// 20261225 CL/MMR SST-1322 calculateTurnover() and vatPayments() take a discount in kroner (rabatart 'amount') off each item's price, as the sale is settled (reportLineNet()).
//                 They took it as a percentage: 2 x 40 kr. with 5 kr. off counted 76 instead of 70 without VAT.
// 20261225 CL/MMR SST-1322 Codex round 1: a line with a discount in kroner is rounded to the øre before it is added, as settlePOS.php does (2 x 0,5 x (99,97 - 20) gave 79,97, settled 79,98).

/**
 * A register line's sales without VAT, as the sale is settled (exitFunc/settlePOS.php :106): a discount in kroner
 * (rabatart 'amount') is taken off each item's price and the line is rounded to the øre, as settlePOS.php does;
 * any other discount is a percentage of the line, unrounded as before.
 *
 * @param array $line ordrelinjer row with pris, antal, rabat and rabatart
 * @return float
 */
function reportLineNet($line) {
	if (ifset($line, 'rabatart', '') == 'amount') {
		return afrund(((float)$line['pris'] - (float)$line['rabat']) * (float)$line['antal'], 2);
	}
	$amount = (float)$line['pris'] * (float)$line['antal'];
	return $amount - ($amount * (float)$line['rabat'] / 100);
}

function productGroupDescription($kasse,$date) { # LN 20190212 Make varegrupper for the xRapport
	$idArray = makeOrderIdArray($kasse,$date);
	$itemId = $groupArray = array();
	$x=0;
	// Only items sold on this report's own orders, so a group sold only on an excluded invoice gets no line.
	if ($idArray) {
		$qtxt = "select distinct(vare_id) as vare_id from ordrelinjer where "; #added 20210307
		$qtxt.= "ordre_id in (" . implode(',', array_map('intval', $idArray)) . ")";
		$q = db_select($qtxt, __FILE__ . " linje " . __LINE__);
		while ($r = db_fetch_array($q)) {
			$itemId[$x] = $r['vare_id'];
			$x++;
		}
	}
	$query = db_select("select * from varer", __FILE__ . " linje " . __LINE__);
	while ($product = db_fetch_array($query)) {
		if (in_array($product['id'],$itemId)) { #added 20210307
			$productGroup = $product['gruppe'];
			$productNumber = $product['varenr'];
			$productId = $product['id'];
			$qtxt = "select ordrelinjer.momssats from ordrelinjer,ordrer where varenr = '$productNumber'";
			$qtxt.= "and ordrer.id=ordrelinjer.ordre_id and ordrer.fakturadate = '$date'";
			$vat = db_fetch_array(db_select($qtxt,__FILE__ . " linje " . __LINE__))['momssats'];
			$qtxt = "select beskrivelse from grupper where kodenr = '$productGroup' and art = 'VG'";
			$description = db_fetch_array(db_select($qtxt,__FILE__ . " linje " . __LINE__))['beskrivelse'];

			if (!empty($description)) {
				$groupArray = setCountAndTotal($description, $productId, $productGroup, $groupArray, $idArray, $vat,$date);
			}
		}
	}
	$groupArray = subtractItemGroupData("Item group description", $groupArray);
	return $groupArray;
}


function setCountAndTotal($description, $productId, $productGroup, $groupArray, $idArray, $vat, $date) {
	$groupArray[$productGroup]['description'] = $description;
	$salesCount = 0;
	$salesPrice = 0;
	$qtxt = "select * from batch_salg where vare_id='$productId' and fakturadate = '$date'";
	$salesQuery = db_select($qtxt, __FILE__ . " linje " . __LINE__);
	while ($batchSale = db_fetch_array($salesQuery)) {
		if (in_array($batchSale['ordre_id'], $idArray)) {
			$salesCount += $batchSale['antal'];
			$salesPrice += $batchSale['pris'] * $batchSale['antal'];
		}
	}
	$salesPrice = round($salesPrice * (100 + (float)$vat) / 100, 2);
	$groupArray[$productGroup]['count'] += ($salesCount > 0) ? $salesCount : 0;
	$groupArray[$productGroup]['sellPrice'] += $salesPrice;
	return $groupArray;
}


function paymentMethods($kasse,$date) {
	global $regnaar;
	$payment='';
	$paymentArray[$payment]=array();
	$total = 0;
	$qtxt = "select * from ordrer where felt_5 = '" . (int)$kasse . "' and fakturadate = '" . db_escape_string($date) . "'" . reportOrderArtFilter($regnaar);
	$orderQuery = db_select($qtxt, __FILE__ . " linje " . __LINE__);
	while ($order = db_fetch_array($orderQuery)) {
		$payment = $order['felt_1'];
		if ($payment != '') {
			$paymentArray[$payment]['payment'] = $payment;
			if (isset($paymentArray[$payment]['price'])) $paymentArray[$payment]['price'] += $order['betalt'];
			else $paymentArray[$payment]['price'] = $order['betalt'];
			$total += $order['betalt'];
		}
	}

	$paymentArray['sum']['payment'] = "SUM";
	$paymentArray['sum']['price'] = $total;

	$paymentArray = subtractData("Payment method", $paymentArray);
	return $paymentArray;
}

function vatPayments($kasse,$date) {
    $vat;
    $idArray = makeOrderIdArray($kasse,$date);
    # $qtxt = "select * from ordrelinjer"; # made by LSN
    $qtxt = "select ordrelinjer.* from ordrelinjer,ordrer where ordrer.id=ordrelinjer.ordre_id and ordrer.fakturadate =  '$date'";
    $ordrelines = db_select($qtxt, __FILE__ . " linje " . __LINE__);
    $total = 0;
    while($order = db_fetch_array($ordrelines)) {
        $vat = $order['momssats'];
        if (isset($vat) && in_array($order['ordre_id'], $idArray)) {
            // The line's sales without VAT, as calculateTurnover() counts them.
            $price = reportLineNet($order);
            if (!isset($vatArray[$vat])) {
                $vatArray[$vat] = array('vat' => $vat, 'price' => 0);
            }
            $vatArray[$vat]['price'] += $price;
            $total += $price;
        }
    }
    $vatArray['sum']['payment'] = "SUM";
    $vatArray['sum']['price'] = $total;
    $vatArray = subtractData("Vat payment", $vatArray);
    return $vatArray;
}


function drawCount($kasse)
{
    $drawer = db_select("select * from drawer where id='$kasse'", __FILE__ . " linje " . __LINE__);
    $drawArray[$kasse]['kasse'] = $kasse;
    $drawArray[$kasse]['openings'] = 0;
    while($draw = db_fetch_array($drawer)) {
        $box = $draw['id'];
        $drawArray[$box]['kasse'] = $box;
        $drawArray[$box]['openings'] = $draw['openings'];
    }
    $drawArray = subtractData("Draw opening", $drawArray);
    return $drawArray;
}

function calculateTurnover($kasse,$date) {
	global $regnaar;
	$turnover = $totalVat = 0;
	$qtxt = "select * from ordrer where felt_5 = '" . (int)$kasse . "' and fakturadate = '" . db_escape_string($date) . "'" . reportOrderArtFilter($regnaar);
	$ordreQuery = db_select($qtxt, __FILE__ . " linje " . __LINE__);
	while ($order = db_fetch_array($ordreQuery)) {
		$tempOrdreId = $order['id'];
		$price = 0;
		$number = 0;
		$qtxt = "select pris, antal, rabat, rabatart, momssats from ordrelinjer where ordre_id='$tempOrdreId'";
		$orderLineQuery = db_select($qtxt, __FILE__ . " linje " . __LINE__);
		while ($orderLine = db_fetch_array($orderLineQuery)) {
			$amount = reportLineNet($orderLine);
			$turnover += $amount ;
			$totalVat += ($amount * $orderLine['momssats']  / 100);
#			$turnoverWithVat += ($batch['pris'] * $batch['antal']) + ($moms/100 * ($batch['pris'] * $batch['antal']));
		}
	}
	$turnoverWithVat = $turnover + $totalVat;
#	return [$turnover,$turnoverWithVat];
	return ["turnoverWithoutVat" => subtractTurnover($turnover, false),
		"turnoverWithVat" => subtractTurnover($turnoverWithVat, true)]; #reportSubtract.php
}

?>
