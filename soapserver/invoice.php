<?php
// #----------------- soapserver/invoice.php -----ver 5.1.1---- 2026.12.25 ----------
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
// 20261028 CDX/MJ SST-876 Drain deferred webshop updates only after the caller commits successfully.
// 20261113 CDX/NTR Align the file header with the release version and history conventions.
// 20261224 CL/MMR SST-1239 A delivery levering() turns down (e.g. an item with serial numbers) is rolled back before the error answer, now that levering() returns instead of ending the request.
//                 An order id that is not a positive whole number (leading zeros allowed) is refused before any query (the unused $table split of it is gone), and the includes are anchored to __DIR__ (Codex).
// 20261225 CL/MMR SST-1260 invoice() declares the session values that includes/connect.php and includes/online.php set as globals (fiscal year, account database, base currency, user, PDF converters).
//                 levering(), bogfor() and formularprint() read them as globals and found them empty, so the item group lookup failed in SQL and the order was not invoiced.
//                 An order that is already invoiced is refused before anything is written, with calls for the same order taken one at a time, so a repeated or simultaneous call does not deliver and post it again.
//                 bogfor()'s bare OK is read without an undefined-index warning.
// 20261225 CL/MMR SST-1265 invoice() refuses an order whose date (the invoice date) lies outside the session's fiscal year or in a year closed for posting, before it writes anything, as the order page does.
//                 bogfor() skips its "Fakturadato udenfor regnskabsår" check for webservice callers, so the order was invoiced and posted on any date.
ini_set("soap.wsdl_cache_enabled", "0");

function invoice($string) {
	// includes/connect.php and includes/online.php below set the session's values (fiscal year, account database, base currency, user,
	// PDF converters) in this function; levering(), bogfor() and formularprint() read them as globals, so they are the globals here
	global $baseCurrency, $bruger_id, $brugernavn, $charset, $customAlertText, $db, $db_encode, $db_id, $db_skriv_id, $db_type, $pdftk, $ps2pdf, $regnaar, $sprog_id, $weasyprint, $webservice;
	$webservice='1';

	$fp=fopen("../temp/invoice.log","w");
		
	list($s_id,$tmp)=explode(chr(9),$string);
	if (!$s_id) return('1'.chr(9)."Missing session ID");
#	include("../includes/select.php");
	include (__DIR__ . "/../includes/connect.php");
	$permission_key = 'any';
	include (__DIR__ . "/../includes/online.php");
	include (__DIR__ . "/../includes/std_func.php");
	include (__DIR__ . "/../includes/ordrefunc.php");
	include (__DIR__ . "/../includes/formfunk.php");

	$linje=NULL;
	$ordre_id=str_replace($s_id,"",$string);
	$ordre_id=str_replace(chr(9),"",$ordre_id);
	$ordre_id=str_replace(chr(10),"",$ordre_id);
	$ordre_id=str_replace(chr(13),"",$ordre_id);
#	$ordre_id=str_replace(" ","",$ordre_id);
	$ordre_id=strtolower($ordre_id);
	$svar_id=$ordre_id; # the answer repeats the id as the client sent it, as before
	$ordre_id=trim($ordre_id);
	if (!preg_match('/^[0-9]+$/', $ordre_id) || (int)$ordre_id < 1 || (int)$ordre_id > 2147483647) { # SST-1239 the order id goes into every query below; leading zeros are still taken
		fclose($fp);
		return('1'.chr(9)."Invalid order ID");
	}
	$ordre_id=(int)$ordre_id;
	$r=db_fetch_array(db_select("select momssats from ordrer where id = '$ordre_id'",__FILE__ . " linje " . __LINE__));
	$momssats=$r['momssats']*1;
	$x=0;
	$ordresum=0;
	$momssum=0;
	$kostsum=0;
	$momsdiff=0;
	$q=db_select("select * from ordrelinjer where ordre_id = '$ordre_id'",__FILE__ . " linje " . __LINE__);
	while ($r=db_fetch_array($q)) {
		if ($r['vare_id']) {
			$linjesum=$r['pris']*$r['antal']-($r['pris']*$r['antal']*$r['rabat']/100);
			$ordresum+=$linjesum;
			$linjemoms=$linjesum*$r['momssats']/100;
			$momssum+=$linjemoms;
			if ($r['momssats']!=$momssats || $r['momsfri']) $momsdiff=1;
			$kostsum+=$r['kostpris']*$r['antal'];
		}
		$ordresum=afrund($ordresum,2);
		if (!$momsdiff) $momssum=$ordresum*$momssats/100;
		$momssum=afrund($momssum,2);
	}	
	
	transaktion('begin');
	// One call per order at a time, and the order read again before anything is written, so an invoiced order is not
	// delivered and posted again: not when the client repeats a call whose mail failed, nor when two calls for it run at
	// once. On PostgreSQL the calls queue on a transaction advisory lock, which holds no lock on ordrer, so the posting's
	// LOCK TABLE ordrer (get_next_invoice_number()) cannot deadlock with a waiting call; MySQL and MariaDB lock the row.
	$mysqlEngine = in_array(strtolower((string)$db_type), array('mysql', 'mysqli'), true);
	if (!$mysqlEngine) {
		db_select("select pg_advisory_xact_lock(1260, $ordre_id)",__FILE__ . " linje " . __LINE__);
	}
	$r=db_fetch_array(db_select("select status,fakturanr from ordrer where id = '$ordre_id'" . ($mysqlEngine ? " for update" : ""),__FILE__ . " linje " . __LINE__));
	if ($r && ((int)ifset($r, 'status', 0) >= 3 || !in_array(trim((string)ifset($r, 'fakturanr', '')), array('', '0'), true))) {
		transaktion('rollback');
		fclose($fp);
		return('1'.chr(9)."Order already invoiced");
	}
	// The order is invoiced on its order date. bogfor() skips its fiscal year check for webservice callers, so the date
	// must lie in the session's fiscal year, open for posting, as on the order page; checked before anything is written.
	$r=db_fetch_array(db_select("select ordredate from ordrer where id = '$ordre_id'",__FILE__ . " linje " . __LINE__));
	$invoiceDate=substr(trim((string)ifset($r, 'ordredate', '')), 0, 10);
	if ($invoiceDate) {
		if (!function_exists('checkOpenFiscalYear')) {
			include_once(__DIR__ . '/../includes/stdFunc/checkOpenFiscalYear.php');
		}
		if (!checkOpenFiscalYear($invoiceDate)) {
			transaktion('rollback');
			fwrite($fp,"Invoicedate ($invoiceDate) is outside the open fiscal year\n");
			fclose($fp);
			return('1'.chr(9)."Invoicedate ($invoiceDate) is outside the open fiscal year");
		}
	}
	$linje="update ordrer set status = '2',levdate = ordredate,fakturadate = ordredate,sum='$ordresum',moms='$momssum',udskriv_til='email',mail_fakt='on',momssats='$momssats',kostpris='$kostsum',projekt='' where id = '$ordre_id'";
	fwrite($fp,$linje."\n");
	$svar=db_modify($linje,__FILE__ . " linje " . __LINE__);
	list($fejl,$svar)=explode(chr(9),$svar);
	if ($fejl) return($fejl.chr(9).$svar);
	$linje="update ordrelinjer set projekt = '' where ordre_id = '$ordre_id'";
	fwrite($fp,$linje."\n");
	$svar=db_modify($linje,__FILE__ . " linje " . __LINE__);
	list($fejl,$svar)=explode(chr(9),$svar);
	if ($fejl) return($fejl.chr(9).$svar);
	$linje="update ordrelinjer set leveres = antal where ordre_id = '$ordre_id' and vare_id>'0'";
	fwrite($fp,$linje."\n");
	$svar=db_modify($linje,__FILE__ . " linje " . __LINE__);
	list($fejl,$svar)=explode(chr(9),$svar);
	if ($fejl) return($fejl.chr(9).$svar);
	$linje="levering($ordre_id,'on','','on')";
	fwrite($fp,$linje."\n");
	$svar=levering($ordre_id,'on','','on');
	if ($svar!='OK') { # SST-1239 levering() returns its reason now instead of ending the request; undo what it delivered
		transaktion('rollback');
		return('1'.chr(9).$svar);
	}
	$linje="update ordrelinjer set leveret = antal,leveres='0' where ordre_id = '$ordre_id' and vare_id>'0'";
	fwrite($fp,$linje."\n");
	$svar=db_modify($linje,__FILE__ . " linje " . __LINE__);
	$linje="bogfor($ordre_id,'on')";
	fwrite($fp,$linje."\n");
	$svar=bogfor($ordre_id,'on');
	list($fejl,$svar)=array_pad(explode(chr(9),$svar,2),2,''); # bogfor() answers a bare OK when it posted
	fwrite($fp,$fejl." ".$svar."\n");
	if ($fejl!='OK') {
		$linje="$fejl";
#		fwrite($fp,$linje."\n");
		return('1'.chr(9).$fejl);
	} else {
		transaktion('commit');
		if (empty($GLOBALS['db_modify_fejl'])) {
			shopSyncDrainQueue();
		}
	}
	$linje="formularprint($ordre_id,'4','1',$charset,'email')";
	fwrite($fp,$linje."\n");
	$svar=formularprint($ordre_id,'4','1',$charset,'email');
	fwrite($fp,$linje."Svar ".$svar."\n");
	if ($svar && $svar!='OK') return('1'.chr(9).$svar);
	else {
		fclose($fp);
		return('0'.chr(9).$svar_id);
	}
}
$server = new SoapServer("invoice.wsdl");
$server->addFunction("invoice");
$server->handle();

?>