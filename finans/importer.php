<?php
//                ___   _   _   ___  _     ___  _ _
//               / __| / \ | | |   \| |   |   \| / /
//               \__ \/ _ \| |_| |) | | _ | |) |  <
//               |___/_/ \_|___|___/|_||_||___/|_\_\
//
// --- finans/importer.php --- ver 5.1.1 -- 2026.12.25 ---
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
// Copyright (c) 2003-2026 Danosoft ApS
// ----------------------------------------------------------------------
//
// 20130415 - Fejl hvis linje starter med separatortegn.
// 20150105 - Transdate sættes til dd hvis den ikke er sat20150105
// 20170307 - Tilføjet loppeafregning.
// 20180611 - Udkommenteret datotjek da den genererer en ugyldig dato fra en gyldig. 20180611 
// 20190116 MSC - Rettet topdesign til og rettet isset fejl.
// 20190119 PHR - Added dataløn.
// 20190311 PHR - Added UTF-8 - $fileCharSet.
// 20200305 LOE - Changed table height from '100%' to 'auto' as it looked awfull in FF
// 20210629 LOE - Translated these texts to English and Norsk
// 20210722 LOE - Tranlated some texts and some title tags
// 20200827	PHR	- Removed all non numeric characters from $bilag
// 20231030 PHR php8
// 20240402 PHR - Missing '>'
// 20240419 PHR Some claeanup
// 20250130 migrate utf8_en-/decode() to mb_convert_encoding
// 20250503 LOE reordered mix-up text_id from tekster.csv in findtekst()
// 20260525 CL/PHR - Debitor/kreditor bruger debet/kredit(konto) som fallback hvis feltet er tomt
// 20260525 CL/PHR - Kolonnevalg gemmes nu også ved Flyt (ikke kun ved Vis)
// 20260916 SS Declared $permission_key (roles & permissions, phase 3)
// 20261113 CDX/NTR Align the file header with the release version and history conventions.
// 20261225 CL/MMR SST-1281 Flyt: the column kredit(konto) sets the credit side's type, not the debit side's, and the types start empty on every line.
//                 A filled debitor or kreditor wins over the account column on the same line whatever the column order, and an empty account column changes nothing.
//                 Flyt escapes or casts every value it builds into its SQL, and every multi-line body in flyt_data() has braces (Codex round 1).
// 20261225 CL/MMR SST-1293 A line that starts with an empty cell keeps it: Vis no longer moves the line a column left, and Vis and Flyt keep a tab that starts a line, so the line is shown and imported.
//                 Spaces before the first cell still go, a quoted cell right after the empty one is read in quotes, Vis saves the column choice escaped, braces in the edited blocks (Codex round 1).
// 20261225 CL/MMR SST-1310 A cell in quotes after a cell without quotes keeps a separator in it, e.g. "Husleje, marts" or "1.250,50" in a comma file.
//                 Vis split it, so the later cells moved one column right and the line was left out or imported with a wrong amount and date.
// 20261225 CL/MMR SST-1310 Codex round 1: a closing quote may be followed by spaces before the separator, and a doubled quote in a quoted cell is one quote.
// 20261225 CL/MMR SST-1310 Codex round 2: quoting is decoded once, when Vis reads the file, so Vis and Flyt keep a quote that is part of the text («"""F,123"""» is «"F,123"»).
//                 Spaces may stand between a separator and the opening quote, and a quote after a separator that is never closed is read as before.
// 20261225 CL/MMR SST-1310 Codex round 3: also a quote after a separator followed by a lone quote in the cell, and after an empty first cell, is read as before.
@session_start();
$s_id = session_id();
$css = "../css/standard.css";

$title = "Import til kassekladde";
include("../includes/connect.php");
$permission_key = 'finans.kassekladde';
include("../includes/online.php");
include("../includes/settings.php");
include("../includes/std_func.php");
include("../includes/topline_settings.php");


print "<div align=\"center\">";

$fileCharSet = "ISO-8895-1";
$feltnavn = array();
$fieldnames = array('bilag', 'dato', 'beskrivelse', 'debet(konto)', 'kredit(konto)', 'debet(beløb)', 'kredit(beløb)', 'debitor', 'kreditor', 'fakturanr', 'beløb', 'forfaldsdag', 'afd');


if (($_GET) || ($_POST)) {

	if (isset($_GET['bilagsnr'])) {
		$kladde_id = $_GET['kladde_id'];
		$bilag = $_GET['bilagsnr'];
	} else {
		$submit = if_isset($_POST['submit']);
		$kladde_id = if_isset($_POST['kladde_id']);
		$filnavn = if_isset($_POST['filnavn']);
		$splitter = if_isset($_POST['splitter']);
		(isset($_POST['feltnavn'])) ? $feltnavn = $_POST['feltnavn'] : $feltnavn = array();
		$feltantal = if_isset($_POST['feltantal']);
		#		$kontonr=$_POST['kontonr'];
		$bilag = if_isset($_POST['bilag']);
		$datoformat = if_isset($_POST['datoformat']);
		$fileCharSet = if_isset($_POST['fileCharSet']);
	}
	if ($menu=='T') {
		print "<center><table width=\"75%\" height=\"auto\" border=\"0\" cellspacing=\"0\" cellpadding=\"0\"><tbody>";
	} else {
		print "<center><table width=\"100%\" height=\"auto\" border=\"0\" cellspacing=\"0\" cellpadding=\"0\"><tbody>";
	}
	if ($menu=='T') {
		include_once '../includes/top_header.php';
		include_once '../includes/top_menu.php';
		print "<div id=\"header\"> 
				<div class=\"headerbtnLft\"></div>
				<span class=\"headerTxt\">" . findtekst(1074, $sprog_id) . " " . findtekst(904, $sprog_id) . " " . lcfirst(findtekst(105, $sprog_id)) . " (" . lcfirst(findtekst(105, $sprog_id)) . " $kladde_id)</span>";
		print "<div class=\"headerbtnRght\"></div>";
		print "</div><!-- end of header -->
			<div class=\"maincontentLargeHolder\">\n";
		print "<center><table border='0' cellspacing='1' width='75%'>";
	} elseif ($menu=='S') {
		print "<table width='100%' height='100%' border='0' cellspacing='0' cellpadding='0'><tbody>";
		print "<tr><td height = '25' align='center' valign='top'>";
		print "<table width='100%' align='center' border='0' cellspacing='2' cellpadding='0'><tbody>";

		print "<td width='10%'><a href=kassekladde.php?kladde_id=$kladde_id accesskey=L>
			   <button style='$buttonStyle; width:100%' onMouseOver=\"this.style.cursor = 'pointer'\">"
			   .findtekst(30, $sprog_id)."</button></a></td>";

		print "<td width='80%' style='$topStyle' align='center'>".findtekst(1074, $sprog_id)." ".findtekst(904, $sprog_id)." ".lcfirst(findtekst(105, $sprog_id))." (".lcfirst(findtekst(105, $sprog_id))." $kladde_id)</td>";

		print "<td width='10%' style='$topStyle' align='center'></td>";

		print "</tbody></table>";
		print "</td></tr>";
	} else {
		print "<table width=\"100%\" height=\"100%\" border=\"0\" cellspacing=\"0\" cellpadding=\"0\"><tbody>";
		print "<tr><td height = \"25\" align=\"center\" valign=\"top\">";
		print "<table width=\"100%\" align=\"center\" border=\"0\" cellspacing=\"2\" cellpadding=\"0\"><tbody>";
		print "<td width=\"10%\" $top_bund><font face=\"Helvetica, Arial, sans-serif\" color=\"#000066\"><a href=kassekladde.php?kladde_id=$kladde_id accesskey=L>" . findtekst(30, $sprog_id) . "</a></td>";
		print "<td width=\"80%\" $top_bund><font face=\"Helvetica, Arial, sans-serif\" color=\"#000066\">" . findtekst(1074, $sprog_id) . " " . findtekst(904, $sprog_id) . " " . lcfirst(findtekst(105, $sprog_id)) . " (" . lcfirst(findtekst(105, $sprog_id)) . " $kladde_id)</td>";
		print "<td width=\"10%\" $top_bund ><font face=\"Helvetica, Arial, sans-serif\" color=\"#000066\"></td>";
		print "</tbody></table>";
		print "</td></tr>";
	}

	if (!isset($_FILES['uploadedfile']['name']))
		$_FILES['uploadedfile']['name'] = NULL;
	if (!isset($submit))
		$submit = NULL;

	if (basename($_FILES['uploadedfile']['name'])) {
		#if (file_exists($_FILES['uploadedfile']['name'])) echo $_FILES['uploadedfile']['name']." eksisterer<br>";
		#else echo $_FILES['uploadedfile']['name']." er ikke uploaded<br>";
		$filnavn = "../temp/" . $db . "_" . str_replace(" ", "_", $brugernavn) . ".csv";
		#echo "$filnavn<br>";
		if (move_uploaded_file($_FILES['uploadedfile']['tmp_name'], $filnavn)) {
			if ($r = db_fetch_array(db_select("select * from grupper where ART = 'KASKL' and kode='2' and kodenr='$bruger_id'", __FILE__ . " linje " . __LINE__))) {
				$feltantal = if_isset($r['box1']);
				$feltnavn = explode(",", $r['box2']);
				$datoformat = $r['box3'];
				#box14 bruges at pbswebimport.php
			} else {
				db_modify("insert into grupper (beskrivelse,art,kode,kodenr) values ('Kassekladdeimport','KASKL','2','$bruger_id')", __FILE__ . " linje " . __LINE__);
			}
			if (!$feltantal)
				$feltantal = 1;
			if (in_array('bilag', $feltnavn))
				vis_data($kladde_id, $filnavn, '', $feltnavn, $feltantal, 0, $datoformat);
			else
				vis_data($kladde_id, $filnavn, '', $feltnavn, $feltantal, $bilag, $datoformat);
		} else {
			echo "Der er sket en fejl under hentningen, pr&oslash;v venligst igen";
		}
	} elseif ($submit == 'Vis') {
		if (in_array('bilag', $feltnavn))
			vis_data($kladde_id, $filnavn, $splitter, $feltnavn, $feltantal, 0, $datoformat);
		else
			vis_data($kladde_id, $filnavn, $splitter, $feltnavn, $feltantal, $bilag, $datoformat);
	} elseif ($submit == 'Flyt') {
		if (($kladde_id) && ($filnavn) && ($splitter)) {
			if (in_array('bilag', $feltnavn))
				flyt_data($kladde_id, $filnavn, $splitter, $feltnavn, $feltantal, 0, $datoformat);
			else
				flyt_data($kladde_id, $filnavn, $splitter, $feltnavn, $feltantal, $bilag, $datoformat);
		} else {
			if (in_array('bilag', $feltnavn))
				vis_data($kladde_id, $filnavn, $splitter, $feltnavn, $feltantal, 0, $datoformat);
			else
				vis_data($kladde_id, $filnavn, $splitter, $feltnavn, $feltantal, $bilag, $datoformat);
		}
	} else {
		if (in_array('bilag', $feltnavn))
			upload($kladde_id, 0);
		else
			upload($kladde_id, $bilag);
	}

	/*	
		  if ($kladde_id)
			  {
				  hentdata($kladde_id);
			  }
		  */
}
print "</tbody></table>";
################################################################################################################
function upload($kladde_id, $bilag)
{
	global $charset, $menu, $sprog_id;

	if ($menu == 'T') {
		$hrlinje = "<hr width=100%>";
	} else {
		$hrlinje = "<hr width=30%>";
	}

	print "<tr><td width=100% align=center><table width=\"100%\" border=\"0\" cellspacing=\"0\" cellpadding=\"0\"><tbody>";
	print "<tr><td width=100% align=center><b>" . findtekst(1074, $sprog_id) . " " . lcfirst(findtekst(1076, $sprog_id)) . "</b></td></tr>"; #20210629
	print "<tr><td width=100% align=center><br></td></tr>";
	print "<form enctype=\"multipart/form-data\" action=\"bankimport.php\" method=\"POST\">";
	print "<input type=\"hidden\" name=\"MAX_FILE_SIZE\" value=\"100000\">";
	print "<input type=\"hidden\" name=\"kladde_id\" value=$kladde_id>";
	if ($bilag)
		print "<input type=\"hidden\" name=\"bilag\" value=$bilag>";
	print "<tr><td width=100% align=center> " . findtekst(586, $sprog_id) . " " . findtekst(1077, $sprog_id) . ": <input class=\"inputbox\" name=\"uploadedfile\" type=\"file\" /><br /></td></tr>";
	print "<tr><td><br></td></tr>";
	print "<tr><td align=center><input type=\"submit\" value=\"" . findtekst(1078, $sprog_id) . "\" /></td></tr>";
	print "<tr><td></form></td></tr>";
	print "<tr><td><br></td></tr>";
	print "<tr><td>$hrlinje</td></tr>";
	print "<tr><td width=100% align=center><br></td></tr>";

	$title = '';
	print "<tr><td width=100% align=center title='$title'><b>" . findtekst(1079, $sprog_id) . "</b></td></tr>";
	print "<tr><td width=100% align=center><br></td></tr>";
	print "<form enctype=\"multipart/form-data\" action=\"danlonimport.php\" method=\"POST\">";
	print "<input type=\"hidden\" name=\"MAX_FILE_SIZE\" value=\"100000\">";
	print "<input type=\"hidden\" name=\"kladde_id\" value=$kladde_id>";
	if ($bilag)
		print "<input type=\"hidden\" name=\"bilag\" value=$bilag>";
	print "<tr><td width=100% align=center title='$title'> " . findtekst(586, $sprog_id) . " " . findtekst(1077, $sprog_id) . ": <input class=\"inputbox\" name=\"uploadedfile\" type=\"file\" /><br /></td></tr>";
	print "<tr><td><br></td></tr>";
	print "<tr><td align=center><input type=\"submit\" value=\"" . findtekst(1078, $sprog_id) . "\" /></td></tr>";
	print "<tr><td></form></td></tr>";
	print "<tr><td><br></td></tr>";
	print "<tr><td>$hrlinje</td></tr>";
	print "<tr><td width=100% align=center><br></td></tr>";

	$title = '';
	print "<tr><td width=100% align=center title='$title'><b>" . findtekst(1080, $sprog_id) . "</b></td></tr>";
	print "<tr><td width=100% align=center><br></td></tr>";
	print "<form enctype=\"multipart/form-data\" action=\"datalonimport.php\" method=\"POST\">";
	print "<input type=\"hidden\" name=\"MAX_FILE_SIZE\" value=\"100000\">";
	print "<input type=\"hidden\" name=\"kladde_id\" value=$kladde_id>";
	if ($bilag)
		print "<input type=\"hidden\" name=\"bilag\" value=$bilag>";
	print "<tr><td width=100% align=center title='$title'> " . findtekst(586, $sprog_id) . " " . findtekst(1077, $sprog_id) . ": <input class=\"inputbox\" name=\"uploadedfile\" type=\"file\" /><br /></td></tr>";
	print "<tr><td><br></td></tr>";
	print "<tr><td align=center><input type=\"submit\" value=\"" . findtekst(1078, $sprog_id) . "\" /></td></tr>";
	print "<tr><td></form></td></tr>";
	print "<tr><td><br></td></tr>";
	print "<tr><td>$hrlinje</td></tr>";
	print "<tr><td width=100% align=center><br></td></tr>";

	$title = 'Import af betalingsoplysninger leverance 0602"';
	print "<tr><td width=100% align=center title='$title'><b>" . findtekst(1081, $sprog_id) . " M602</b></td></tr>";
	print "<tr><td width=100% align=center><br></td></tr>";
	print "<form enctype=\"multipart/form-data\" action=\"pbsm602import.php\" method=\"POST\">";
	print "<input type=\"hidden\" name=\"MAX_FILE_SIZE\" value=\"100000\">";
	print "<input type=\"hidden\" name=\"kladde_id\" value='$kladde_id'>";
	if ($bilag)
		print "<input type=\"hidden\" name=\"bilag\" value='$bilag'>";
	print "<tr><td width=100% align=center title='$title'> " . findtekst(586, $sprog_id) . " " . findtekst(1077, $sprog_id) . ": <input class=\"inputbox\" name=\"uploadedfile[]\" type=\"file\" multiple/><br /></td></tr>";
	print "<tr><td><br></td></tr>";
	print "<tr><td align=center><input type=\"submit\" value=\"" . findtekst(1078, $sprog_id) . "\" /></td></tr>";
	print "<tr><td></form></td></tr>";

	print "<tr><td><br></td></tr>";
	print "<tr><td>$hrlinje</td></tr>";
	//PBS Web
	print "<tr><td width=100% align=center><br></td></tr>";
	$title = findtekst(1644, $sprog_id);
	print "<tr><td width=100% align=center title='$title'><b>" . findtekst(1643, $sprog_id) . "</b></td></tr>"; #20210722
	print "<tr><td width=100% align=center><br></td></tr>";
	print "<form enctype=\"multipart/form-data\" action=\"pbswebimport.php\" method=\"POST\">";
	print "<input type=\"hidden\" name=\"MAX_FILE_SIZE\" value=\"100000\">";
	print "<input type=\"hidden\" name=\"kladde_id\" value=$kladde_id>";
	if ($bilag)
		print "<input type=\"hidden\" name=\"bilag\" value=$bilag>";
	print "<tr><td width=100% align=center title='$title'> " . findtekst(586, $sprog_id) . " " . findtekst(1077, $sprog_id) . ": <input class=\"inputbox\" name=\"uploadedfile\" type=\"file\" /><br /></td></tr>";
	print "<tr><td><br></td></tr>";
	print "<tr><td align=center><input type=\"submit\" value=\"" . findtekst(1078, $sprog_id) . "\" /></td></tr>";
	print "<tr><td></form></td></tr>";

	print "<tr><td><br></td></tr>";
	print "<tr><td>$hrlinje</td></tr>";
	//Other data
	print "<tr><td width=100% align=center><br></td></tr>";
	print "<tr><td width=100% align=center><b>" . findtekst(1082, $sprog_id) . "</b></td></tr>";
	print "<tr><td width=100% align=center><br></td></tr>";
	print "<form enctype=\"multipart/form-data\" action=\"importer.php\" method=\"POST\">";
	print "<input type=\"hidden\" name=\"MAX_FILE_SIZE\" value=\"10000000\">";
	print "<input type=\"hidden\" name=\"kladde_id\" value=$kladde_id>";
	if ($bilag)
		print "<input type=\"hidden\" name=\"bilag\" value=$bilag>";
	print "<tr><td width=100% align=center> " . findtekst(586, $sprog_id) . " " . findtekst(1077, $sprog_id) . ": <input class=\"inputbox\" name=\"uploadedfile\" type=\"file\" /><br /></td></tr>";
	print "<tr><td><br></td></tr>";
	print "<tr><td align=center><input type=\"submit\" value=\"" . findtekst(1078, $sprog_id) . "\" /></td></tr>";
	print "<tr><td></form></td></tr>";

	print "<tr><td><br></td></tr>";
	print "<tr><td>$hrlinje</td></tr>";
	//SAF-T XML file
	print "<tr><td width=100% align=center><br></td></tr>";
	print "<tr><td width=100% align=center><b>" . findtekst(2354, $sprog_id) . "</b></td></tr>";
	print "<tr><td width=100% align=center><br></td></tr>";
	print "<form enctype=\"multipart/form-data\" action=\"xmlimport.php\" method=\"POST\">";
	print "<input type=\"hidden\" name=\"MAX_FILE_SIZE\" value=\"10000000\">";
	print "<input type=\"hidden\" name=\"kladde_id\" value=$kladde_id>";
	if ($bilag)
		print "<input type=\"hidden\" name=\"bilag\" value=$bilag>";
	print "<tr><td width=100% align=center> " . findtekst(586, $sprog_id) . " " . findtekst(1077, $sprog_id) . ": <input class=\"inputbox\" name=\"xml\" type=\"file\" /><br /></td></tr>";
	print "<tr><td><br></td></tr>";
	print "<tr><td align=center><input type=\"submit\" value=\"" . findtekst(1078, $sprog_id) . "\" /></td></tr>";
	print "<tr><td></form></td></tr>";

	print "<tr><td><br></td></tr>";
	print "<tr><td>$hrlinje</td></tr>";
	print "<tr><td width=100% align=center><br></td></tr>";
	print "<tr><td width=100% align=center><b>" . findtekst(1083, $sprog_id) . "</b></td></tr>";
	print "<tr><td width=100% align=center><br></td></tr>";
	print "<tr><td width=100% align=center><a href='loppeafregning.php?kladde_id=$kladde_id'><button>Start</button></a></td></tr>";
	print "</tbody></table>";
	print "</td></tr>";
}

function vis_data($kladde_id, $filnavn, $splitter, $feltnavn, $feltantal, $bilag, $datoformat) {
	global $charset, $fileCharSet, $fieldnames, $bruger_id, $sprog_id;

	$x = 0;
	$check = array();
	for ($y = 0; $y < count($feltnavn); $y++) {
		if (in_array($feltnavn[$y], $check))
			alert("Der må kun være en kolonne med $feltnavn[$y]");
		if ($feltnavn[$y]) {
			$check[$x] = $feltnavn[$y];
			$x++;
		}
	}

	$komma = $semikolon = $tabulator = NULL;
	if (!$datoformat)
		$datoformat = "mm-dd-yyyy";

	$fp = fopen("$filnavn", "r");
	if ($fp) {
		for ($y = 1; $y < 10; $y++) {
			if ($linje = fgets($fp)) {
				$tmp = $linje;
				while ($tmp = substr(strstr($tmp, ";"), 1))
					$semikolon++;
				$tmp = $linje;
				while ($tmp = substr(strstr($tmp, ","), 1))
					$komma++;
				$tmp = $linje;
				while ($tmp = substr(strstr($tmp, chr(9)), 1))
					$tabulator++;
				$tmp = '';
			}
		}
		if (($komma > $semikolon) && ($komma > $tabulator)) {
			$tmp = 'Komma';
			$feltantal = $komma;
		} elseif (($semikolon > $tabulator) && ($semikolon > $komma)) {
			$tmp = 'Semikolon';
			$feltantal = $semikolon;
		} elseif (($tabulator > $semikolon) && ($tabulator > $komma)) {
			$tmp = 'Tabulator';
			$feltantal = $tabulator;
		}

		if (!$splitter) {
			$splitter = $tmp;
		}
		if ($splitter == 'Komma')
			$feltantal = $komma;
		elseif ($splitter == 'Semikolon')
			$feltantal = $semikolon;
		elseif ($splitter == 'Tabulator')
			$feltantal = $tabulator;
		$cols = $feltantal + 1;
	}
	fclose($fp);

	$fp = fopen("$filnavn", "r");
	if ($fp) {
		$splittegn = ''; // SST-1293 no separator found in the file: set, as the line reading below uses it
		if ($splitter == 'Komma') {
			$splittegn = ",";
		} elseif ($splitter == 'Semikolon') {
			$splittegn = ";";
		} elseif ($splitter == 'Tabulator') {
			$splittegn = chr(9);
		}

		$y = 0;
		$feltantal = 0;
		#	for ($y=1; $y<20; $y++) {
		while ($linje = fgets($fp)) {
			// SST-1293 trim() also took a tab that starts the line, which is an empty first cell in a tab file:
			// the line end and trailing blanks go as before, at the start only spaces (and tabs unless they separate)
			$linje = ltrim(rtrim($linje), $splittegn === chr(9) ? " \0\x0B" : " \t\0\x0B");
			if ($linje !== '') {
				if (!$y && ord(substr($linje, 0, 1)) == 239 && ord(substr($linje, 1, 1)) == 187 && ord(substr($linje, 2, 1)) == 191) {
					$linje = substr($linje, 3);
				}
				$y++;
				if ($charset == 'UTF-8' && $fileCharSet != 'UTF-8') {
					$linje = mb_convert_encoding($linje, 'UTF-8', 'ISO-8859-1');
				}
				// SST-1310 Quoting is decoded here, once: Vis and Flyt read the cells as written. A quote that opens a cell
				// after a separator (spaces between allowed) but is never closed, or is followed by a lone quote inside the
				// cell, does not take the rest of the line: the line is read again with that quote as before, a character
				// skipped at the start of a plain cell.
				$ikkeCiteret = array(); // positions of such unclosed quotes
				do {
					$anftegn = 0;
					$aabnetVed = -1; // where the open quoted cell started, when a separator opened it
					$felt = array();
					$z = 0;
					for ($x = 0; $x < strlen($linje); $x++) {
						// Spaces between the closing quote of a quoted cell and the separator or the line end
						$pad = ($anftegn && substr($linje, $x, 1) == '"') ? strspn($linje, ' ', $x + 1) : 0;
						// Spaces between a separator and the quote that opens the next cell
						$lead = (!$anftegn && substr($linje, $x, 1) == $splittegn) ? strspn($linje, ' ', $x + 1) : 0;
						if ($x == 0 && substr($linje, $x, 1) == '"') {
							$z++;
							$anftegn = 1;
							$aabnetVed = -1;
							$felt[$z] = '';
						} elseif ($x == 0 && substr($linje, $x, 1) == $splittegn) { #20130415
							// SST-1293 the line starts with an empty cell: that is field 1, and this separator starts field 2.
							// Before, the next cell became field 1 and the line moved a column left.
							$z = 2;
							$felt[1] = '';
							$felt[$z] = '';
							if (substr($linje, $x + 1 + $lead, 1) == '"' && !in_array($x + 1 + $lead, $ikkeCiteret)) {
								// field 2 is in quotes
								$anftegn = 1;
								$aabnetVed = $x + 1 + $lead;
								$x += 1 + $lead;
							} elseif (!$lead && substr($linje, $x + 1, 1) == '"') {
								$x++; // an unclosed quote right after the separator is skipped, as after a plain cell
							}
						} elseif ($x == 0) {
							$z++;
							$felt[$z] = substr($linje, $x, 1);
						} elseif (substr($linje, $x, 1) == '"' && substr($linje, $x - 1, 1) == $splittegn && !$anftegn) {
							$z++;
							$anftegn = 1;
							$aabnetVed = -1;
							$felt[$z] = '';
						} elseif ($anftegn && substr($linje, $x, 1) == '"' && substr($linje, $x + 1, 1) == '"') {
							// A doubled quote inside a quoted cell is one quote of the text, also right before a separator
							$felt[$z] = $felt[$z] . '"';
							$x++;
						} elseif (substr($linje, $x, 1) == '"' && (substr($linje, $x + 1 + $pad, 1) == $splittegn || $x + $pad == strlen($linje) - 1)) {
							$anftegn = 0;
							$x += $pad; // the padding after the closing quote is not part of the cell
							if (substr($linje, $x + 2, 1) == '"') {
								$x++;
							}
							#					if ($x==strlen($linje)) $z--;
						} elseif ($anftegn && $aabnetVed >= 0 && substr($linje, $x, 1) == '"') {
							// A lone quote inside a cell a separator opened, neither doubled nor closing: that opening quote
							// did not start a quoted cell, so the line is read again without it
							break;
						} elseif (!$anftegn && substr($linje, $x, 1) == $splittegn) {
							$z++;
							$felt[$z] = '';
							if (substr($linje, $x + 1 + $lead, 1) == '"' && !in_array($x + 1 + $lead, $ikkeCiteret)) {
								// The next cell is in quotes: a separator in it belongs to the cell until the closing quote
								$anftegn = 1;
								$aabnetVed = $x + 1 + $lead;
								$x += 1 + $lead;
							} elseif (!$lead && substr($linje, $x + 1, 1) == '"') {
								$x++; // an unclosed quote right after the separator is skipped, as before
							}
						} else {
							$felt[$z] = $felt[$z] . substr($linje, $x, 1);
						}
					}
					$igen = ($anftegn && $aabnetVed >= 0);
					if ($igen) {
						$ikkeCiteret[] = $aabnetVed;
					}
				} while ($igen);
				if ($z > $feltantal) {
					$feltantal = $z - 1;
				}
				for ($x = 1; $x <= $z; $x++) {
					if (!isset($felt[$x])) {
						$felt[$x] = NULL;
					}
					if (!isset($ny_linje[$y])) {
						$ny_linje[$y] = NULL;
					}
					$ny_linje[$y] = $ny_linje[$y] . $felt[$x] . chr(9);
				}
				$x++;
				if (!isset($felt[$x])) {
					$felt[$x] = NULL;
				}
				$ny_linje[$y] = $ny_linje[$y] . $felt[$x] . "\n";
			}
		}
	}
	$linjeantal = $y;
	#$cols=$feltantal;
	fclose($fp);
	$fp = fopen($filnavn . "2", "w");
	for ($y = 1; $y <= $linjeantal; $y++) {
		fwrite($fp, $ny_linje[$y]);
	}
	fclose($fp);
	#print "<tr><td><hr></td></tr>";
	#print "<tr><td><hr></td></tr>";
	#print "<tr><td><hr></td></tr>";
	#print "<tr><td><hr></td></tr>";
	print "<tr><td width=100% align=center><table width=\"100%\" border=\"0\" cellspacing=\"1\" cellpadding=\"1\"><tbody>";
	print "<form enctype=\"multipart/form-data\" action=\"importer.php\" method=\"POST\">";
	#print "<tr><td colspan=6 width=100% align=center> $filnavn</td></tr>";
	print "<tr><td colspan='$cols' align=center>";
	print "Tegnsæt <select style=\"width:80px\" type=\"text\" name=\"fileCharSet\" >";
	if ($fileCharSet)
		print "<option>$fileCharSet</option>";
	if ($fileCharSet != 'UTF-8')
		print "<option>UTF-8</option>";
	if ($fileCharSet != 'ISO-8859-1')
		print "<option>ISO-8859-1</option>";
	print "</select> ";
	print "Datoformat <input style=\"width:80px\" type=\"text\" name=\"datoformat\" value=\"$datoformat\"> ";
	print "<span title='" . findtekst(1645, $sprog_id) . "'>" . findtekst(1377, $sprog_id) . "<select name=\"splitter\">\n";
	if ($splitter) {
		print "<option>$splitter</option>\n";
	}
	if ($splitter != 'Semikolon')
		print "<option>" . findtekst(1378, $sprog_id) . "</option>\n"; #20210722
	if ($splitter != 'Komma')
		print "<option>" . findtekst(1379, $sprog_id) . "</option>\n";
	if ($splitter != 'Tabulator')
		print "<option>Tabulator</option>\n";
	print "</select></span>";
	print "<input type=\"hidden\" name=\"filnavn\" value=$filnavn>";
	print "<input type=\"hidden\" name=\"feltantal\" value=$feltantal>";
	print "<input type=\"hidden\" name=\"kladde_id\" value=$kladde_id>";
	print "&nbsp; <input type=\"submit\" name=\"submit\" value=\"Vis\" />";
	if (($kladde_id) && ($filnavn) && ($splitter))
		print "&nbsp; <input type=\"submit\" name=\"submit\" value=\"Flyt\" /></td></tr>";
	print "<tr><td colspan=$cols><hr></td></tr>\n";
	$fil_splitter = $splitter;
	#if ((!$splitter)||($splitter=='Semikolon')) {$splitter=';';}
	#elseif ($splitter=='Komma') {$splitter=',';}
	#elseif ($splitter=='Tabulator') {$splitter=chr(9);}
	$splitter = chr(9);
	print "<tr>";
	if (!in_array('bilag', $feltnavn))
		print "<td><span title='" . findtekst(1404, $sprog_id) . "'><input class=\"inputbox\" type=text size=4 name=bilag value=$bilag></span></td>";
	for ($y = 0; $y <= $feltantal; $y++) {
		// SST-1293 a column without a choice yet (e.g. one more column than the saved choice) is empty
		$navn = (string)ifset($feltnavn, $y, '');
		if ($navn == 'bilag' || $navn == 'afd' || strstr($navn, 'beløb')) {
			print "<td align=right><select name=\"feltnavn[$y]\">\n";
			#	elseif (!$feltnavn[$y]) print "<td><select>\n";
		} else {
			print "<td align=center><select name=\"feltnavn[$y]\">\n";
		}
		if (!$navn) {
			print "<option></option>\n";
		}
		for ($f = 0; $f < count($fieldnames); $f++) {
			if ($navn == $fieldnames[$f]) {
				print "<option \"align=right\" value='$fieldnames[$f]'>$fieldnames[$f]</option>\n";
			}
		}
		for ($f = 0; $f < count($fieldnames); $f++) {
			if ($navn != $fieldnames[$f]) {
				print "<option \"align=right\" value='$fieldnames[$f]'>$fieldnames[$f]</option>\n";
			}
		}
		if ($navn) {
			print "<option></option>\n";
		}
		print "</select></td>";
	}
	if (!in_array('beløb', $feltnavn) && !in_array('debet(beløb)', $feltnavn) && !in_array('kredit(beløb)', $feltnavn)) {
		alert('Der skal være en kolonne med beløb');
	}


	print "</form>";
	$fp = fopen($filnavn . "2", "r");
	if ($fp) {
		$x = 0;
		while ($linje = fgets($fp)) {
			#	while (!feof($fp)) {
			$skriv_linje = 0;
			// SST-1293 keep a tab that starts the line (an empty first cell); spaces and the line end go as before.
			// A line of only separators has no cells: it is not shown (Flyt skips it too)
			$linje = ltrim(rtrim($linje), " \0\x0B");
			if ($linje === '') {
				continue;
			}
			if ($linje !== '') {
				$x++;
				$skriv_linje = 1;
				$felt = array();
				$felt = explode($splitter, $linje);
				for ($y = 0; $y <= $feltantal; $y++) {
					$navn = (string)ifset($feltnavn, $y, ''); // a column without a choice
					$felt[$y] = trim(if_isset($felt[$y])); // SST-1310 already unquoted when the file was read: a quote left is text
					if ($navn == 'dato') {
						$felt[$y] = str_replace(".", "-", $felt[$y]);
					}
					if ($navn == 'belob') {
						if (nummertjek($felt[$y]) == 'US') {
							if ($felt[$y] == 0) {
								$skriv_linje = 0;
							} else {
								$felt[$y] = dkdecimal($felt[$y]);
							}
						} elseif (nummertjek($felt[$y]) == 'DK') {
							if (usdecimal($felt[$y]) == 0) {
								$skriv_linje = 0;
							}
						} else {
							$skriv_linje = 0;
						}
					}
				}
			}
			if ($skriv_linje == 1) {
				print "<tr>";
				if (!in_array('bilag', $feltnavn)) {
					print "<td>$bilag</td>";
				}
				for ($y = 0; $y <= $feltantal; $y++) {
					$navn = (string)ifset($feltnavn, $y, '');
					if ($navn == 'dato') {
						$felt[$y] = datotjek($datoformat, $felt[$y]);
					}
					if ($navn == 'bilag' || $navn == 'afd' || strstr($navn, 'beløb')) {
						print "<td align=right>$felt[$y]&nbsp;</td>";
					} elseif ($navn) {
						print "<td>$felt[$y]&nbsp;</td>";
					} else {
						print "<td align=center><span style=\"color: rgb(153, 153, 153);\">$felt[$y]&nbsp;</span></td>";
					}
				}
				print "</tr>";
				if (!in_array('bilag', $feltnavn)) {
					$bilag++;
				}
			} else {
				print "<tr>";
				if (!in_array('bilag', $feltnavn)) {
					print "<td><span style=\"color: rgb(153, 153, 153);\">-</span></td>";
				}
				for ($y = 0; $y <= $feltantal; $y++) {
					$navn = (string)ifset($feltnavn, $y, '');
					#				if ($feltnavn[$y]=='dato') $felt[$y]=datotjek($datoformat,$felt[$y]);
					if ($navn == 'bilag' || strstr($navn, 'beløb')) {
						print "<td align=right><span style=\"color: rgb(153, 153, 153);\">$felt[$y]&nbsp;</span></td>";
					} elseif ($navn) {
						print "<td><span style=\"color: rgb(153, 153, 153);\">$felt[$y]&nbsp;</span></td>";
					} else {
						print "<td align='center'><span style=\"color: rgb(153, 153, 153);\">$felt[$y]&nbsp;</span></td>";
					}
				}
				print "</tr>";
			}
		}
	}
	fclose($fp);
	print "</tbody></table>";
	print "</td></tr>";
	$box2 = (string)ifset($feltnavn, 0, '');
	for ($y = 1; $y <= $feltantal; $y++) {
		$box2 .= "," . ifset($feltnavn, $y, '');
	}
	// SST-1293 the column choice and date format as Flyt saves them: escaped, the numbers cast
	$qtxt = "update grupper set box1='" . (int)$feltantal . "',box2='" . db_escape_string($box2) . "',box3='" . db_escape_string($datoformat) . "' ";
	$qtxt .= "where ART='KASKL' and kode='2' and kodenr='" . (int)$bruger_id . "'";
	db_modify($qtxt, __FILE__ . " linje " . __LINE__);
} # function vis_data slut;

function flyt_data($kladde_id, $filnavn, $splitter, $feltnavn, $feltantal, $bilag, $datoformat) {

	global $charset, $fieldnames, $bruger_id;

	$box2 = $feltnavn[0];
	for ($y = 1; $y <= $feltantal; $y++) {
		$box2 .= "," . $feltnavn[$y];
	}
	$qtxt = "update grupper set box1='" . (int)$feltantal . "',box2='" . db_escape_string($box2) . "',box3='" . db_escape_string($datoformat) . "' ";
	$qtxt .= "where ART='KASKL' and kode='2' and kodenr='" . (int)$bruger_id . "'";
	db_modify($qtxt, __FILE__ . " linje " . __LINE__);

	$afd = $fakturanr = $d_type = $k_type = $forfaldsdate = $komma = $semikolon = $tabulator = NULL;
	transaktion('begin');
	$splitter = chr(9);
	$fp = fopen($filnavn . "2", "r");
	if ($fp) {
		$x = 0;
		while (!feof($fp)) {
			$skriv_linje = 0;
			// SST-1293 keep a tab that starts the line (an empty first cell); spaces and the line end go as before
			$linje = ltrim(rtrim((string)fgets($fp)), " \0\x0B");
			if ($linje !== '') {
				$x++;
				$skriv_linje = 1;
				$felt = array();
				$felt = explode($splitter, $linje);
				for ($y = 0; $y < $feltantal; $y++) {
					(isset($felt[$y])) ? $felt[$y] = trim($felt[$y]) : $felt[$y] = NULL; // SST-1310 already unquoted by Vis: a quote left is text
					if ($feltnavn[$y] == 'dato') {
						#						$felt[$y]=datotjek($datoformat,$felt[$y]); # Udkommenteret 20180611
					}
					#					if ($feltnavn[$y]=='dato') $felt[$y]=str_replace(".","-",$felt[$y]);
					if (strstr($feltnavn[$y], 'beløb')) {
						if (nummertjek($felt[$y]) == 'DK') {
							$felt[$y] = (float) usdecimal($felt[$y]);
						} elseif (nummertjek($felt[$y]) != 'US') {
							$skriv_linje = 0;
						}
					}
				}
			}
			if ($skriv_linje == 1) {
				$amount = $debet = $kredit = $forfaldsdag = NULL;
				$d_type = $k_type = NULL; // a line's types never carry over from the line before
				for ($y = 0; $y <= $feltantal; $y++) {
					$felt[$y] = if_isset($felt[$y],NULL);
					if ($feltnavn[$y] == 'bilag') {
						$bilag = (int) $felt[$y];
					}
					$bilag = preg_replace("/[^0-9]/", "", $bilag); #20210827
					if (!$amount && $feltnavn[$y] == 'debet(beløb)') {
						if (nummertjek($felt[$y]) == 'DK') {
							$amount = (float) usdecimal($felt[$y]);
						} elseif (nummertjek($felt[$y]) == 'US') {
							$amount = (float) $felt[$y];
						}
					}
					if (!$amount && $feltnavn[$y] == 'kredit(beløb)') {
						if (nummertjek($felt[$y]) == 'DK') {
							$amount = (float) usdecimal($felt[$y]);
						} elseif (nummertjek($felt[$y]) == 'US') {
							$amount = (float) $felt[$y];
						}
						$amount *= -1;
					}
					if (!$amount && $feltnavn[$y] == 'beløb') {
						if (nummertjek($felt[$y]) == 'DK') {
							$amount = (float) usdecimal($felt[$y]);
						} elseif (nummertjek($felt[$y]) == 'US') {
							$amount = (float) $felt[$y];
						}
					} elseif ($feltnavn[$y] == "dato") {
						$transdate = usdate(datotjek($datoformat, $felt[$y]));
					} elseif ($feltnavn[$y] == "beskrivelse") {
						$beskrivelse = $felt[$y];
					} elseif ($feltnavn[$y] == "debet(konto)") {
						// the account is the fallback for an empty debitor, so it never replaces a debitor read earlier on the line
						if ((string)$felt[$y] !== '' && $d_type != "D") {
							$d_type = "F";
							$debet = $felt[$y];
						}
					} elseif ($feltnavn[$y] == "kredit(konto)") {
						// the credit side's type; the fallback for an empty kreditor, so it never replaces a kreditor read earlier
						if ((string)$felt[$y] !== '' && $k_type != "K") {
							$k_type = "F";
							$kredit = $felt[$y];
						}
					} elseif ($feltnavn[$y] == "debitor") {
						if ($felt[$y]) {
							$d_type = "D";
							$debet = $felt[$y];
						}
					} elseif ($feltnavn[$y] == "kreditor") {
						if ($felt[$y]) {
							$k_type = "K";
							$kredit = $felt[$y];
						}
					} elseif ($feltnavn[$y] == "fakturanr") {
						$fakturanr = $felt[$y];
					} elseif ($feltnavn[$y] == "forfaldsdag") {
						($felt[$y]) ? $forfaldsdate = usdate($felt[$y]) : $forfaldsdate = NULL;
					} elseif ($feltnavn[$y] == "afd") {
						$afd = $felt[$y];
					}
				}
				if (!$transdate) {
					$transdate = date('Y-m-d'); #20150105
				}
				if ($amount) {
					$bilag = (int)$bilag;
					$amount = (float)$amount;
					// the file's values are escaped as text: the database still refuses a value its column cannot hold, as before
					$qtxt = "insert into kassekladde (bilag,transdate,beskrivelse,faktura,amount,kladde_id";
					if ($debet)        $qtxt .= ",d_type,debet";
					if ($kredit)       $qtxt .= ",k_type,kredit";
					if ($forfaldsdate) $qtxt .= ",forfaldsdate";
					if ($afd)          $qtxt .= ",afd";
					$qtxt .= ")";
					$qtxt .= " values ";
					$qtxt .= "('$bilag','" . db_escape_string($transdate) . "','" . db_escape_string($beskrivelse) . "','" . db_escape_string($fakturanr) . "',";
					$qtxt .= "'$amount','" . (int)$kladde_id . "'";
					if ($debet)        $qtxt .= ",'$d_type','" . db_escape_string($debet) . "'";
					if ($kredit)       $qtxt .= ",'$k_type','" . db_escape_string($kredit) . "'";
					if ($forfaldsdate) $qtxt .= ",'" . db_escape_string($forfaldsdate) . "'";
					if ($afd)          $qtxt .= ",'" . db_escape_string($afd) . "'";
					$qtxt .= ")";
					db_modify($qtxt, __FILE__ . " linje " . __LINE__);
					if (!in_array('bilag', $feltnavn)) {
						$bilag++;
					}
				}
			}
		}
	}
	fclose($fp);
	unlink($filnavn); # sletter filen.
	unlink($filnavn . "2"); # sletter filen.
	transaktion('commit');
	print "<meta http-equiv=\"refresh\" content=\"0;URL=kassekladde.php?kladde_id=" . (int)$kladde_id . "\">";
}

function nummertjek($nummer) {
	$komma = $punktum = NULL;
	$nummer = trim($nummer);
	$retur = 1;
	$nummerliste = array("1", "2", "3", "4", "5", "6", "7", "8", "9", "0", ",", ".", "-");
	for ($x = 0; $x < strlen($nummer); $x++) {
		if (!in_array($nummer[$x], $nummerliste))
			$retur = 0;
	}
	if ($retur) {
		for ($x = 0; $x < strlen($nummer); $x++) {
			if ($nummer[$x] == ',')
				$komma++;
			elseif ($nummer[$x] == '.')
				$punktum++;
		}
		if ((!$komma) && (!$punktum))
			$retur = 'US';
		elseif (($komma == 1) && (substr($nummer, -3, 1) == ','))
			$retur = 'DK';
		elseif (($punktum == 1) && (substr($nummer, -3, 1) == '.'))
			$retur = 'US';
		elseif (($komma == 1) && (!$punktum))
			$retur = 'DK';
		elseif (($punktum == 1) && (!$komma))
			$retur = 'US';
	}
	return $retur;
}
function datotjek($datoformat, $dato) {
	$dato = trim($dato);
	$datoformat = strtolower($datoformat);

	$dag = $maaned = $aar =NULL;

	$tal = "01234567890";
	$tegn_a = substr($datoformat, 0, 1);
	$dag = $tegn_b = $tegn_c = NULL;
	$a = substr($dato, 0, 1);
	$b = NULL;
	$c = NULL;
	for ($i = 1; $i < strlen($datoformat); $i++) {
		$tegn = substr($datoformat, $i, 1);
		$datotegn = substr($dato, $i, 1);
		if ($b == NULL) {
			if ($tegn == $tegn_a)
				$a .= $datotegn;
			elseif (strstr($tal, $datotegn)) {
				$tegn_b = $tegn;
				$b = $datotegn;
			} else
				$splitter = $tegn;
		} elseif ($c == NULL) {
			if ($tegn == $tegn_b)
				$b .= $datotegn;
			elseif (strstr($tal, $datotegn)) {
				$tegn_c = $tegn;
				$c = $datotegn;
			} else
				$splitter = $tegn;
		} else {
			if ($tegn == $tegn_c)
				$c .= $datotegn;
			else
				$splitter = $tegn;
		}
	}
	if ($tegn_a == 'd')
		$dag = $a;
	elseif ($tegn_a == 'm')
		$maaned = $a;
	else
		$aar = $a;
	if ($tegn_b == 'd')
		$dag = $b;
	elseif ($tegn_b == 'm')
		$maaned = $b;
	else
		$aar = $b;
	if ($tegn_c == 'd')
		$dag = $c;
	elseif ($tegn_c == 'm')
		$maaned = $c;
	else
		$aar = $c;

	return ("$dag-$maaned-$aar");
}
