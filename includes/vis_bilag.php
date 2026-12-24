<?php
// --- includes/vis_bilag.php --- ver 5.1.1 --- 2026-12-24 ---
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
// ---------------------------------------------------------------------- 
// 20140701 Mange ændring i forbindelse med indførelse af owncloud bilagsopbevaring
// 20260212 LOE Refactored to handle multiple files, added upload functionality, and improved delete operations.
// 20260916 SS Declared $permission_key (roles & permissions, phase 3)
// 20261018 SS Review 2 (PR #803): key by the attachment's module instead of 'any'; the ledger comes from the session, not ?db=. kilde limited to kassekladde/ordrer/historik (a table name in the queries), ids cast, file name basename.
// 20261113 CDX/NTR Align the file header with the release version and history conventions.
// 20261210 CL/MMR SST-1080 The attachment list encodes each file name in its open and Delete links and escapes the shown name, so a name with " or other special characters opens the file; header names this file.
//                 The list and Delete use the stored name exactly (no trim; trim only spots an empty entry), and Delete keeps the other names as stored.
//                 Delete all removes only this entry's stored files (doc_<id> / bilag_<id> or that name followed by _), not those of an entry whose id starts the same (9015 and 90150).
// 20261219 CL/MMR SST-1130 An uploaded file is stored under a name tagged with its original name (bilagStoredName()), so includes/bilag.php finds exactly that file again.
//                 In own storage a file opens through this page (?hent=, visBilagHent()), found for this entry and name when it is clicked; a name without a file is shown without a link and ?hent= says so.
//                 A name uploaded again replaces the listed one instead of being listed twice, and Delete takes the file the name opened out of use (bilagRetireStoredFiles()).
//                 ?hent= catches what the includes print and throws it away before the file; upload and Delete tag the files the names certainly own first (bilagPinStoredFiles()).
// 20261224 CL/MMR SST-1130 visBilagHent() gets the regnskab and the buffer level as arguments instead of globals.
//                 When the voucher folder cannot be changed, Delete keeps the names and the files and the frame upload stores nothing; the page says so.
//                 The frame upload takes the older files of a replaced name out of use (bilagSupersedeStoredFiles()), refuses a folder that cannot be written and says so when no file could be stored.
// Opening a file (?hent=): what the includes print (online.php's body tag and style block) is caught and thrown away
// before the file is sent, so the answer carries nothing but the file or the reason (SST-1130).
if (isset($_GET['hent'])) {
	$visBilagObBase = ob_get_level();
	ob_start();
}
@session_start();
$s_id=session_id();
$css="../css/standard.css";

include("../includes/connect.php");
// The attachment's own module decides who may see it; deleting (?slet=) needs write there.
$visKilde = isset($_GET['kilde']) ? (string) $_GET['kilde'] : '';
$permission_key = ($visKilde === 'kassekladde') ? 'finans.kassekladde' : (($visKilde === 'ordrer') ? 'debitor.ordre|kreditor.ordre' : 'debitor.konti|kreditor.konti');
// Opening a file (?hent=) sends the file itself, so online.php prints no page head first (SST-1130).
if (isset($_GET['hent'])) $header = 'nix';
include("../includes/online.php");
include("../includes/std_func.php");
require_once(__DIR__ . "/bilagFileFunc.php");

// kilde is a table name in the queries below: only the three attachment sources are accepted; the ids are numbers.
if (!in_array($visKilde, array('kassekladde', 'ordrer', 'historik'), true)) {
	exit;
}
$kilde = $visKilde;
$bilag_id = (int) (isset($_GET['bilag_id']) ? $_GET['bilag_id'] : 0);
$kilde_id = (int) (isset($_GET['kilde_id']) ? $_GET['kilde_id'] : 0);
// $db is the logged-in ledger from online.php; the db= in the link is not used, so a path cannot point at another ledger.

// Own storage: a file is opened through this page (?hent=<name>) and found for this entry and name when it is clicked,
// so a link always opens its own entry's file, also after temp was emptied or another entry used the same name (SST-1130).
if (isset($_GET['hent'])) {
	visBilagHent($kilde, $kilde_id, $bilag_id, (string) $_GET['hent'], $db, $visBilagObBase);
	exit;
}

print "<center><middle>";

// Handle delete operations
if (isset($_GET['slet'])) {
    if ($_GET['slet'] == 'ok' && isset($_GET['filnavn'])) {
        // Delete single file
        $filnavn = basename((string) $_GET['filnavn']);
        // When the voucher folder cannot be changed, nothing is deleted and the page says so (SST-1130).
        $slettet = slet_bilag($bilag_id, $filnavn, $kilde_id, $kilde, false);
        
        // Redirect to clean URL
        $clean_url = "vis_bilag.php?bilag_id=$bilag_id&kilde_id=$kilde_id&kilde=$kilde&db=$db";
        $besked = $slettet ? 'Bilaget er slettet' : 'Bilagsmappen kunne ikke ændres, så bilaget er ikke slettet';
        print "<BODY onLoad=\"javascript:alert('$besked'); window.location.href='$clean_url';\">";
        exit;
    } elseif ($_GET['slet'] == 'all') {
        // Delete all files
        slet_bilag($bilag_id, '', $kilde_id, $kilde, true);
        
        // Redirect to clean URL
        $clean_url = "vis_bilag.php?bilag_id=$bilag_id&kilde_id=$kilde_id&kilde=$kilde&db=$db";
        print "<BODY onLoad=\"javascript:alert('Alle bilag er slettet'); window.location.href='$clean_url';\">";
        exit;
    }
}

// Handle file upload
if (isset($_FILES['uploadedfile']) && isset($_FILES['uploadedfile']['name'][0]) && $_FILES['uploadedfile']['name'][0]) {
    $fileCount = count($_FILES['uploadedfile']['name']);
    $uploadedFiles = 0;
    
    // Get storage settings
    $r = db_fetch_array(db_select("select * from grupper where art='bilag'", __FILE__ . " linje " . __LINE__));
    $box6 = $r['box6'];
    
    // Determine storage paths
    if (file_exists("../documents")) $nfs_mappe = 'documents';
    elseif (file_exists("../owncloud")) $nfs_mappe = 'owncloud';
    elseif (file_exists("../bilag")) $nfs_mappe = 'bilag';
    
    if ($kilde == "kassekladde" || $kilde == "ordrer") {
        $mappe = 'bilag';
        $undermappe = ($kilde == "kassekladde") ? "kladde_$kilde_id" : "ordrer";
    } else {
        $mappe = 'dokumenter';
        $undermappe = "debitor_$kilde_id";
    }
    
    // Create directories if they don't exist
    if (!file_exists("../".$nfs_mappe."/".$db."/".$mappe)) {
        mkdir("../".$nfs_mappe."/".$db."/".$mappe, 0777, true);
    }
    if (!file_exists("../".$nfs_mappe."/".$db."/".$mappe."/".$undermappe)) {
        mkdir("../".$nfs_mappe."/".$db."/".$mappe."/".$undermappe, 0777, true);
    }
    
    // Get existing documents
    $r_existing = db_fetch_array(db_select("select dokument from $kilde where id='$bilag_id'", __FILE__ . " linje " . __LINE__));
    $existing_docs = $r_existing['dokument'];
    // The files the listed names certainly own get their name's tag first, so the new files move none of them; when the
    // voucher folder cannot be written, nothing is stored and the page says so (SST-1130).
    $storedFolder = "../".$nfs_mappe."/".$db."/".$mappe."/".$undermappe;
    $storedPrefix = ($kilde == "kassekladde" || $kilde == "ordrer") ? 'bilag_' : 'doc_';
    $clean_url = "vis_bilag.php?bilag_id=$bilag_id&kilde_id=$kilde_id&kilde=$kilde&db=$db";
    if ($box6 && (!is_dir($storedFolder) || !is_writable($storedFolder) || bilagPinStoredFiles($storedFolder, $storedPrefix, $bilag_id, explode('|', (string) $existing_docs)) === false)) {
        print "<BODY onLoad=\"javascript:alert('Bilagsmappen kunne ikke ændres, så bilaget er ikke gemt'); window.location.href='$clean_url';\">";
        exit;
    }
    $new_filenames = array();
    
    for ($i = 0; $i < $fileCount; $i++) {
        $filnavn = basename($_FILES['uploadedfile']['name'][$i]);
        $tmp = "../temp/".$db."/".$filnavn;
        
        if (move_uploaded_file($_FILES['uploadedfile']['tmp_name'][$i], "$tmp")) {
            // A unique name per file, tagged with the name the entry lists, so includes/bilag.php finds exactly this file (SST-1130).
            $bilagfilnavn = bilagStoredName($storedPrefix, $bilag_id, $filnavn, $storedFolder);
            
            // copy to permanent storage
            $fra = $tmp;
            $til = $storedFolder."/".$bilagfilnavn;
            
            // The older files of the name are taken out of use, so a replaced version never opens again; if that cannot
            // be done, the new file is removed again and the name keeps its file (SST-1130).
            if (copy($fra, $til) && bilagSupersedeStoredFiles($storedFolder, $storedPrefix, $bilag_id, $filnavn, $til)) {
                $new_filenames[] = $filnavn;
                $uploadedFiles++;
            } else {
                if (is_file($til)) unlink($til);
                error_log("Failed to store uploaded file from $fra to $til");
            }
        }
    }
    
    // Update database with all filenames (existing + new); a name already listed is not listed twice (SST-1130).
    if (count($new_filenames) > 0) {
        $updated_docs = (string) $existing_docs;
        foreach ($new_filenames as $new_filename) {
            $updated_docs = bilagAddDocumentName($updated_docs, $new_filename);
        }
        
        db_modify("update $kilde set dokument='".db_escape_string($updated_docs)."' where id='$bilag_id'", __FILE__ . " linje " . __LINE__);
        
        // Redirect to clean URL
        print "<BODY onLoad=\"javascript:alert('$uploadedFiles file(s) uploaded'); window.location.href='$clean_url';\">";
        exit;
    }
    // No file could be stored: the page says so instead of showing the list as if nothing happened (SST-1130).
    print "<BODY onLoad=\"javascript:alert('Bilaget kunne ikke gemmes'); window.location.href='$clean_url';\">";
    exit;
}

// Get the document(s) from database
$r = db_fetch_array(db_select("select dokument from $kilde where id='$bilag_id'", __FILE__ . " linje " . __LINE__));
$dokumenter = $r['dokument'];

error_log("select dokument from $kilde where id='$bilag_id';");
// Split multiple documents (assuming pipe-separated format)
$filnavn_array = array();
if ($dokumenter) {
    if (strpos($dokumenter, '|') !== false) {
        $filnavn_array = explode('|', $dokumenter);
    } else {
        $filnavn_array = array($dokumenter);
    }
}

print "<br><br><table width=\"700px\" style=\"border: 3px solid rgb(180, 180, 255); padding: 10px;\">";
print "<tbody>";

// UPLOAD SECTION
print "<tr><td width=100% align=center>";
print "<h3>Upload New Files</h3>";
print "<form enctype=\"multipart/form-data\" action=\"vis_bilag.php?bilag_id=$bilag_id&kilde_id=$kilde_id&kilde=$kilde&db=$db\" method=\"POST\">";
print "<input type=\"hidden\" name=\"MAX_FILE_SIZE\" value=\"100000000\">";
print "Select file(s): <input class=\"inputbox\" name=\"uploadedfile[]\" type=\"file\" multiple /><br /><br />";
print "<input type=\"submit\" value=\"Upload\" />";
print "</form>";
print "<hr><br>";
print "</td></tr>";

// FILE LIST SECTION
print "<tr><td width=100% align=center>";

// Own storage (box6): each name opens through ?hent=; a name whose file is not in the voucher folder has no link.
$rBilag = db_fetch_array(db_select("select box6 from grupper where art='bilag'", __FILE__ . " linje " . __LINE__));
$ownStorage = (bool) ifset($rBilag, 'box6', '');
list($attachmentFolder, $attachmentPrefix) = bilagAttachmentFolder(visBilagNfsMappe(), $db, $kilde, $kilde_id);

if (count($filnavn_array) > 0 && $filnavn_array[0] != '') {
    print "<h3>Attached Files</h3>";
    print "Click on filename to open, right-click to save<br><br>";
    
    print "<table width=\"100%\" border=\"1\" cellpadding=\"5\" cellspacing=\"0\">";
    print "<tr><th>Filename</th><th>Action</th></tr>";
    
    foreach ($filnavn_array as $filnavn) {
        // The stored name is used exactly (also with a leading or trailing space); trim only spots an empty entry.
        if (trim($filnavn) !== '') {
            // The name is a query value in the open link (own storage) or one path segment (temp, external FTP), and a query value in the Delete link.
            $deleteUrl = "vis_bilag.php?slet=ok&kilde=$kilde&kilde_id=$kilde_id&bilag_id=$bilag_id&db=" . rawurlencode($db) . "&filnavn=" . rawurlencode($filnavn);
            print "<tr>";
            if (!$ownStorage) {
                $openUrl = "../temp/" . rawurlencode($db) . "/" . rawurlencode($filnavn);
                print "<td><a href=\"" . htmlspecialchars($openUrl, ENT_QUOTES) . "\" target=\"_blank\">" . htmlspecialchars($filnavn, ENT_QUOTES) . "</a></td>";
            } elseif (bilagStoredFile($attachmentFolder, $attachmentPrefix, $bilag_id, $filnavn_array, $filnavn) !== '') {
                $openUrl = "vis_bilag.php?kilde=$kilde&kilde_id=$kilde_id&bilag_id=$bilag_id&hent=" . rawurlencode($filnavn);
                print "<td><a href=\"" . htmlspecialchars($openUrl, ENT_QUOTES) . "\" target=\"_blank\">" . htmlspecialchars($filnavn, ENT_QUOTES) . "</a></td>";
            } else {
                print "<td>" . htmlspecialchars($filnavn, ENT_QUOTES) . " <i>(findes ikke i bilagsmappen)</i></td>";
            }
            print "<td><a onclick=\"return confirm('Delete this file?');\" ";
            print "href=\"" . htmlspecialchars($deleteUrl, ENT_QUOTES) . "\">";
            print "Delete</a></td>";
            print "</tr>";
        }
    }
    print "</table>";
    
    // Add "Delete All" button if there are multiple files
    if (count($filnavn_array) > 1) {
        print "<br><br><hr><br>";
        print "<a onclick=\"return confirm('Delete ALL files?');\" ";
        print "href=\"vis_bilag.php?slet=all&kilde=$kilde&kilde_id=$kilde_id&bilag_id=$bilag_id&db=$db\" ";
        print "style=\"color: red; font-weight: bold;\">";
        print "Click here to delete ALL files</a>";
    }
} else {
    print "<p>No attached files</p>";
}

print "</td></tr></tbody></table>";


/**
 * Deletes one attachment name of an entry, or all of them, with the stored files.
 *
 * @param int $bilag_id The entry.
 * @param string $filnavn The name to delete ('' for all).
 * @param int $kilde_id The journal or account.
 * @param string $kilde "kassekladde", "ordrer" or "historik".
 * @param bool $slet_alle True deletes every name and file of the entry.
 * @return bool False when a single name was not deleted because the voucher folder could not be changed (SST-1130).
 */
function slet_bilag($bilag_id, $filnavn, $kilde_id, $kilde, $slet_alle = false){
    global $db, $bruger_id, $exec_path;
    
    if (!isset($exec_path)) $exec_path = "/usr/bin";
    
    // Get current documents
    $r = db_fetch_array(db_select("select dokument from $kilde where id='$bilag_id'", __FILE__ . " linje " . __LINE__));
    $dokumenter = $r['dokument'];
    
    // Get storage settings
    $r = db_fetch_array(db_select("select * from grupper where art='bilag'", __FILE__ . " linje " . __LINE__));
    $box1 = $r['box1'];
    $box2 = $r['box2'];
    $box3 = $r['box3'];
    $box6 = $r['box6'];
    
    // Determine storage paths
    if (file_exists("../documents")) $nfs_mappe = 'documents';
    elseif (file_exists("../owncloud")) $nfs_mappe = 'owncloud';
    elseif (file_exists("../bilag")) $nfs_mappe = 'bilag';
    
    if ($kilde == "kassekladde" || $kilde == "ordrer") {
        $mappe = $box6 ? 'bilag' : $r['box4'];
        $undermappe = ($kilde == "kassekladde") ? "kladde_$kilde_id" : "ordrer";
    } else {
        $mappe = $box6 ? 'dokumenter' : $r['box5'];
        $undermappe = "debitor_$kilde_id";
    }
    
    if ($slet_alle) {
        // Delete all files from filesystem
        if ($box6) {
            // Local storage - delete all files matching pattern
            $dir = "../" . $nfs_mappe . "/" . $db . "/" . $mappe . "/" . $undermappe . "/";
            if (is_dir($dir)) {
                // This entry's files are named <prefix><id> (one file) or <prefix><id>_<time>_<n> (several files); the
                // _ after the id keeps another entry whose id starts the same (9015 and 90150) out.
                $stored = (($kilde == "kassekladde" || $kilde == "ordrer") ? "bilag_" : "doc_") . $bilag_id;
                $files = scandir($dir);
                foreach ($files as $file) {
                    if ($file === $stored || strpos($file, $stored . "_") === 0) {
                        unlink($dir . $file);
                    }
                }
            }
            
            // Also delete from temp
            $temp_files = explode('|', $dokumenter);
            foreach ($temp_files as $tf) {
                if (trim($tf) !== '' && file_exists("../temp/$db/$tf")) {
                    unlink("../temp/$db/$tf");
                }
            }
        } else {
           //Ftp etc.
        }
        
        // Clear all documents from database
        db_modify("update $kilde set dokument='' where id='$bilag_id'", __FILE__ . " linje " . __LINE__);
        
    } else {
        // Delete single file
        $filnavn_array = explode('|', $dokumenter);
        $nye_dokumenter = array();
        
        // Only the exact name is removed; the other names stay as stored.
        foreach ($filnavn_array as $fil) {
            if (trim($fil) !== '' && $fil !== $filnavn) {
                $nye_dokumenter[] = $fil;
            }
        }
        
        // The file the name opened (and older uploads of the name) is taken out of use first, so no other name inherits
        // it; when the voucher folder cannot be changed, the names stay as they are (SST-1130).
        if ($box6) {
            list($folder, $prefix) = bilagAttachmentFolder($nfs_mappe, $db, $kilde, $kilde_id);
            if (bilagPinStoredFiles($folder, $prefix, $bilag_id, $filnavn_array) === false) return false;
            if (bilagRetireStoredFiles($folder, $prefix, $bilag_id, $filnavn_array, $filnavn) === false) return false;
        }

        // Update database with remaining files
        $nye_dok_string = implode('|', $nye_dokumenter);
        db_modify("update $kilde set dokument='" . db_escape_string($nye_dok_string) . "' where id='$bilag_id'", __FILE__ . " linje " . __LINE__);
        
        if ($box6) {
            // Delete from temp folder
            $temp_fil = "../temp/$db/$filnavn";
            if (file_exists($temp_fil)) {
                unlink($temp_fil);
            }
            
            //$dir = "../" . $nfs_mappe . "/" . $db . "/" . $mappe . "/" . $undermappe . "/";
           
        }
    }
    return true;
}

/**
 * The storage folder's name, as the upload above finds it: documents, else owncloud, else bilag.
 *
 * @return string The folder's name.
 */
function visBilagNfsMappe() {
	if (file_exists("../documents")) return 'documents';
	if (file_exists("../owncloud")) return 'owncloud';
	return 'bilag';
}

/**
 * Sends one attachment of an entry in own storage (SST-1130): the name must be one of the entry's names, and the file
 * is the one bilagStoredFile() finds for it now. What was printed into the page's buffer before (every buffer above
 * $obBase, the level the page had before it started its own) is thrown away first, so the answer is the file's bytes
 * only. The browser shows pdf, text and pictures (bilagAttachmentType()) and downloads anything else. A name without
 * a file gets a readable message (status 404) instead of another file.
 *
 * @param string $kilde "kassekladde", "ordrer" or "historik" (checked by the page).
 * @param int $kilde_id The journal or account.
 * @param int $bilag_id The entry.
 * @param string $name The attachment's name.
 * @param string $db The logged-in regnskab (from online.php).
 * @param int $obBase The output buffer level before the page started its buffer for ?hent=.
 * @return void
 */
function visBilagHent($kilde, $kilde_id, $bilag_id, $name, $db, $obBase) {

	$r = db_fetch_array(db_select("select box6 from grupper where art='bilag'", __FILE__ . " linje " . __LINE__));
	$entry = db_fetch_array(db_select("select dokument from $kilde where id='" . (int) $bilag_id . "'", __FILE__ . " linje " . __LINE__));
	$names = explode('|', (string) ifset($entry, 'dokument', ''));
	list($folder, $prefix) = bilagAttachmentFolder(visBilagNfsMappe(), $db, $kilde, $kilde_id);
	$file = ifset($r, 'box6', '') ? bilagStoredFile($folder, $prefix, $bilag_id, $names, $name) : '';
	// Everything printed since the page started its buffer (online.php's body tag and style block) is thrown away.
	while (ob_get_level() > (int) $obBase) {
		ob_end_clean();
	}
	if ($file === '') {
		http_response_code(404);
		print "<html><head><meta charset=\"UTF-8\"></head><body><p>" . htmlspecialchars("Filen findes ikke i bilagsmappen: $name", ENT_QUOTES) . "</p></body></html>";
		return;
	}
	list($type, $disposition) = bilagAttachmentType($name);
	header("Content-Type: $type");
	header("Content-Disposition: $disposition; filename*=UTF-8''" . rawurlencode(basename($name)));
	header('X-Content-Type-Options: nosniff');
	header('Content-Length: ' . filesize($file));
	readfile($file);
}
?>