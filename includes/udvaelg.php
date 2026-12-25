<?php
//                ___   _   _   ___  _     ___  _ _
//               / __| / \ | | |   \| |   |   \| / /
//               \__ \/ _ \| |_| |) | | _ | |) |  <
//               |___/_/ \_|___|___/|_||_||___/|_\_\
//
// -------------/includes/udvaelg.php--------ver 5.1.1----2026.12.25-----
// LICENS
//
// Dette program er fri software. Du kan gendistribuere det og / eller
// modificere det under betingelserne i GNU General Public License (GPL)
// som er udgivet af The Free Software Foundation; enten i version 2
// af denne licens eller en senere version efter eget valg.
// Fra og med version 3.2.2 dog under iagttagelse af følgende:
// 
// Programmet må ikke uden forudgående skriftlig aftale anvendes
// i konkurrence med saldi.dk aps eller anden rettighedshaver til programmet.
// 
// Programmet er udgivet med haab om at det vil vaere til gavn,
// men UDEN NOGEN FORM FOR REKLAMATIONSRET ELLER GARANTI. Se
// GNU General Public Licensen for flere detaljer.
// 
// En dansk oversaettelse af licensen kan laeses her:
// http://www.saldi.dk/dok/GNU_GPL_v2.html
//
// Copyright (c) 2003-2026 Danosoft ApS
// ----------------------------------------------------------------------
// 2015.01.05 Retter fejlindtastning til noget brugbart 20150105-1
// 2015.01.05 sikrer at numeriske værdier er numeriske ved at gange med 1 20150105-2
// 2015.06.01 Ved beløb skal , ikke erstattes af ":", for så kan man ikke søge på decimaler.
// 2015.10.19 Ved enkelbeløb findes beløb ikke hvis de ikke stemmer på decimalen da der bogføres med 3 decimaler.
// 20170509 PHR Søgning med wildcards i TXT'er
// 20180228 PHR Fejlrettelse i ovenstående.
// 20231113 PHR Added lower & upper to text search
// 01072025 PBLM Added else $udvaelg= " and $key::text like '$tmp%'"; on line 97 for better search
// 20261206 GEM/LH Anchor std_func.php include on __DIR__.
// 20261225 CL/MMR SST-1305 Field type HELTAL (udvaelg_heltal()) matches a whole number exactly and counts a range as numbers.
//                 Kassespor's «Kasse» uses it: the text match from the start showed register 10-19 for 1, and 1:3 compared text.
//                 Input that is not a whole number or range of whole numbers (1abc, 1.9, abc:3) matches nothing.
// 20261225 CL/MMR SST-1308 Field type TEXT keeps «,» and «;» in the search text instead of turning them into «:».
//                 Kontrolspor's «Søgetekst» missed the entry for a text with a comma, e.g. «Husleje, januar».
// 20261225 CL/MMR SST-1320 On MySQL/MariaDB a text (TEXT) is matched with lower() like, and a single number, date or time with cast(... as char) like.
//                 ilike and ::text are PostgreSQL only and stopped the search with a database error.
//                 The MySQL text search uses the text as typed, escaped once, with lower() in SQL; a backslash is a literal backslash.
//
/*
 * The function 'udvaelg' generates a SQL WHERE condition based on the inputs.
 * It uses `$tmp` (a string to be searched or matched) and `$key` (the column or field to compare against) 
 * to create various types of queries depending on the value of `$art` (which could represent the type of data being processed).
 * 
 * The function handles different types of input:
 * - `$art` can specify types like "DATO", "TID", "TEXT", "NR", "BELOB", etc., which change how `$tmp` is processed.
 * - If `$art` is "BELOB", the function creates a range using the values around `$tmp`.
 * - If `$art` is "DATO", it converts dates to a specific format.
 * - If `$art` is "TEXT", it creates more complex string comparisons, including case-insensitive matching and handling of wildcards.
 * 
 * In general, this function is used to create parts of SQL queries dynamically, based on various input types.
 */




if (!function_exists('udvaelg_heltal')) {
	/**
	 * The condition for field type HELTAL: a whole number matched exactly, or a range «from:to» counted as numbers,
	 * written as a list of the numbers so it also works on a text column (ordrer.felt_5 holds the register number).
	 * Each end must be a whole number of at most 9 digits; anything else (text, a fraction, a third end) matches nothing.
	 * A reversed range is turned around, and at most 1000 numbers from the lower end are listed.
	 *
	 * @param string $tmp what the user typed, «,» and «;» already turned into «:»
	 * @param string $key the column
	 * @return string " and <key> in ('n', ...)", or " and 1 = 0" for input that is not a whole number or range
	 */
	function udvaelg_heltal($tmp, $key) {
		$parts = explode(':', $tmp);
		$from = trim($parts[0]);
		$to = trim((string) ifset($parts, 1, $from));
		if (count($parts) > 2 || !preg_match('/^[0-9]{1,9}$/', $from) || !preg_match('/^[0-9]{1,9}$/', $to)) {
			return " and 1 = 0";
		}
		$from = (int) $from;
		$to = (int) $to;
		if ($to < $from) {
			list($from, $to) = array($to, $from);
		}
		$last = min($to, $from + 999);
		$numbers = array();
		for ($n = $from; $n <= $last; $n++) {
			$numbers[] = "'$n'";
		}
		return " and $key in (" . implode(',', $numbers) . ")";
	}
}

if (!function_exists('udvaelg')){
	function udvaelg ($tmp, $key, $art){
		global $db_type;
		$mysql = in_array(strtolower((string)$db_type), array('mysql', 'mysqli'), true);
		$typed = (string)$tmp; // as typed, for the MySQL/MariaDB text search
		$tmp = db_escape_string($tmp);
		mb_internal_encoding('UTF-8');

		if ($tmp) $tmp=trim($tmp,"'");
		include_once(__DIR__ . '/std_func.php');

		$tmp=strtolower($tmp);
		if ($art) { #20150105-1
			// A text (TEXT) is searched as typed: «,» and «;» are part of it, as TEXT never searches a range
			if ($art!='BELOB' && $art!='TEXT') $tmp=str_replace(",",":",$tmp); #20150601
			if ($art!='TEXT') $tmp=str_replace(";",":",$tmp);
			if ($art=='BELOB' && !strpos($tmp,':')) { #20151019
				$tmp=usdecimal($tmp);
				$tmp1=$tmp-0.005;
				$tmp2=$tmp+0.004;
				$tmp=number_format($tmp1,3,',','').":".number_format($tmp2,3,',','');
			}
		}
		if ($art=='HELTAL') return udvaelg_heltal($tmp, $key);
		if (strstr($tmp,':') && ($art!='TID' && $art!='TEXT')){
			list ($tmp1, $tmp2)=explode(":", $tmp,2);
			if ($art=="DATO"){
				$tmp1=usdate($tmp1);
				$tmp2=usdate($tmp2);
			}
			elseif ($art=="BELOB"){
				$tmp1=usdecimal($tmp1);
				$tmp2=usdecimal($tmp2);
			}
			elseif ($art=="NR") {
				$tmp1=afrund((float)$tmp1,2); #21050105-2
				$tmp2=afrund((float)$tmp2,2);
			}
			$udvaelg= "and $key >= '$tmp1' and $key <= '$tmp2'";
		} else {
			if ($art=="TID") {
				if (!strstr($tmp,':')) {
					$tmp=$tmp*1;
					$tmp=str_replace(".",":",$tmp);
					if (!strstr($tmp,':')) $tmp=$tmp.":";
				}
			}
			elseif ($art=="DATO") $tmp=usdate($tmp);
			if (!$art) {
				$tmp=str_replace("*","%",$tmp);
				$tmp=db_escape_string($tmp);
				$udvaelg= " and lower($key) like '$tmp'";
			} elseif ($art=="TEXT" && $mysql) {
				// MySQL/MariaDB has no ilike: lower() on both sides in SQL, so the text stays in the connection's encoding.
				// The text is used as typed (an apostrophe too) and escaped once; a backslash is a backslash, not LIKE's escape.
				$pattern = str_replace('\\', '\\\\', $typed);
				$wildcard = strstr($pattern, '*');
				$pattern = db_escape_string(str_replace('*', '%', $pattern));
				if ($wildcard) {
					$udvaelg = " and lower($key) like lower('$pattern')";
				} else {
					// supports both exact and partial matches
					$udvaelg = " and (lower($key) like lower('$pattern') or lower($key) like lower('%$pattern%'))";
				}
			} elseif ($art=="TEXT") {
				if (strstr($tmp,'*')) {
					$tmp=str_replace('*','%',$tmp);
					// Use ilike for case-insensitive matching in PostgreSQL
					$udvaelg = " and $key ilike '$tmp'";
				} else {
					// Use ilike for case-insensitive matching - supports both exact and partial matches
					$udvaelg = " and ($key ilike '$tmp' or $key ilike '%$tmp%')";
				}
			} elseif ($mysql) {
				// a single number, date or time is matched as text from the start; ::text is PostgreSQL only
				$udvaelg= " and cast($key as char) like '$tmp%'";
			} else $udvaelg= " and $key::text like '$tmp%'";
		}
		return $udvaelg;
	}
}

?>
