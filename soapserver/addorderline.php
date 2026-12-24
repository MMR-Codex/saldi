<?php
// #----------------- soapserver/addordreline.php -----ver 5.1.1---- 2026.12.24 ----------
// LICENS
//
// Dette program er fri software. Du kan gendistribuere det og / eller
// modificere det under betingelserne i GNU General Public License (GPL)
// som er udgivet af The Free Software Foundation; enten i version 2
// af denne licens eller en senere version efter eget valg.
// Fra og med version 3.2.2 dog under iagttagelse af følgende:
// 
// Programmet må ikke uden forudgående skriftlig aftale anvendes
// i konkurrence med DANOSOFT ApS eller anden rettighedshaver til programmet.
// 
// Programmet er udgivet med haab om at det vil vaere til gavn,
// men UDEN NOGEN FORM FOR REKLAMATIONSRET ELLER GARANTI. Se
// GNU General Public Licensen for flere detaljer.
// 
// En dansk oversaettelse af licensen kan laeses her:
// http://www.fundanemt.com/gpl_da.html
//
// Copyright (c) 2004-2026 Danosoft ApS
// ----------------------------------------------------------------------
// 2014.03.15 Indsat ,"100" (procent) før ,'DO' i opret_ordrelinje grundet ændring af funktion
// 2014.04.26 - Indsat "" foran $varenr i kald til opret_ordrelinje grundet ændring i funktionen (PHR - Danosoft) Søg 20140426 
// 20261113 CDX/NTR Align the file header with the release version and history conventions.
// 20261224 CL/MMR SST-1240 The description is escaped before opret_ordrelinje() puts it into the order line, as debitor/ordre.php does.
//                 The order id, quantity, price and position are read as numbers, and an empty quantity is 1.
//                 The item number is passed as sent, since opret_ordrelinje() escapes it itself.
// 20261224 CL/MMR SST-1240 Codex: an order id or position that is not a whole number, and a quantity or price that is not a number, is answered with an error instead of being cut to its leading digits or to 0.
//                 A quantity or price may have a decimal comma (12,50), and the includes use __DIR__.
// 20261224 CL/MMR SST-1240 Codex: the fields are split at the tabs after the session id before anything is trimmed, so an empty order id no longer moves the other fields one place.

ini_set("soap.wsdl_cache_enabled", "1");

/**
 * A quantity or price sent by the SOAP client, as a number.
 *
 * @param string $value Trimmed, nonempty value: a decimal number with a point or a comma (12.50 or 12,50), optionally signed.
 * @return float|null The number, or null when the whole value is not a finite decimal number.
 */
function addorderline_number($value) {
	if (!preg_match('/^[+-]?([0-9]+([.,][0-9]*)?|[.,][0-9]+)$/',$value)) {
		return null;
	}
	$number=(float)str_replace(',','.',$value);
	return is_finite($number) ? $number : null;
}

function addorderline($string) {
	global $webservice;
	$webservice='1';

	list($s_id,$tmp)=explode(chr(9),$string);
	if (!$s_id) {
		return('1'.chr(9)."Missing session ID");
	}
	include (__DIR__ . '/../includes/connect.php');
	$permission_key = 'any';
	include (__DIR__ . '/../includes/online.php');
	include (__DIR__ . '/../includes/ordrefunc.php');

	// SST-1240 The fields are what follows the first tab, split before anything is trimmed: trimming the whole string removed the tab
	// of an empty order id, so every field moved one place (the item number was read as the order id).
	$tab=strpos($string,chr(9));
	$addorderline=($tab===false) ? '' : substr($string,$tab+1);
	$addorderline=str_replace(chr(10),"",$addorderline);
	$addorderline=str_replace(chr(13),"",$addorderline);
	list($ordre_id,$varenr,$beskrivelse,$antal,$salgspris,$momssats,$posnr)=array_pad(explode(chr(9),$addorderline),7,'');
	// SST-1240 The numbers are checked whole before anything is written: a value that is not a number is answered
	// with an error instead of being cut to its leading digits or to 0.
	$ordre_id=trim($ordre_id);
	if ($ordre_id==='') {
		$ordre_id=0; // opret_ordrelinje() answers "missing ordre ID"
	} elseif (preg_match('/^[0-9]{1,10}$/',$ordre_id) && (int)$ordre_id>0 && (int)$ordre_id<=2147483647) {
		$ordre_id=(int)$ordre_id;
	} else {
		return('1'.chr(9)."Ugyldigt ordre-id: $ordre_id");
	}
	$posnr=trim($posnr);
	if ($posnr==='') {
		$posnr=0; // the next free position
	} elseif (preg_match('/^[0-9]{1,9}$/',$posnr)) {
		$posnr=(int)$posnr;
	} else {
		return('1'.chr(9)."Ugyldig position: $posnr");
	}
	// An empty quantity is 1, as opret_ordrelinje() means it (it stopped on the empty value)
	$antal=trim($antal);
	if ($antal==='') {
		$antal=1;
	} elseif (($tal=addorderline_number($antal))!==null) {
		$antal=$tal;
	} else {
		return('1'.chr(9)."Ugyldigt antal: $antal");
	}
	// An empty price is the item's own price
	$salgspris=trim($salgspris);
	if ($salgspris!=='') {
		if (($tal=addorderline_number($salgspris))===null) {
			return('1'.chr(9)."Ugyldig pris: $salgspris");
		}
		$salgspris=$tal;
	}
	// SST-1240 opret_ordrelinje() writes the description into the order line as it gets it, so it is escaped here.
	// The item number is passed as sent: opret_ordrelinje() escapes it itself (escaping it here too would double it).
	$beskrivelse=db_escape_string($beskrivelse);
	$svar=opret_ordrelinje($ordre_id,"",$varenr,$antal,$beskrivelse,$salgspris,"0","100","DO","0",$posnr,0,"on","","","");
	if (is_numeric($svar)) {
		return('0'.chr(9).$svar);
	} else {
		return('1'.chr(9).$svar);
	}
}
$server = new SoapServer("addorderline.wsdl");
$server->addFunction("addorderline");
$server->handle();

?>