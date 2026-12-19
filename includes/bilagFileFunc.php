<?php
//                ___   _   _   ___  _     ___  _ _
//               / __| / \ | | |   \| |   |   \| / /
//               \__ \/ _ \| |_| |) | | _ | |) |  <
//               |___/_/ \_|___|___/|_||_||___/|_\_\
//
// --- includes/bilagFileFunc.php --- ver 5.1.1 --- 2026-12-19 ---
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
// Copyright (c) 2026 Danosoft ApS
// ----------------------------------------------------------------------
// 20261204 CL/MMR SST-1080 Created: file names, folders and image tools for the voucher page includes/bilag.php, handled with PHP file functions and argument lists instead of command lines.
//                 Ret filnavn and Slet for the voucher pool as named handlers; Slet leaves a .desc that another file with the same base name shares.
//                 Gennemse's pick, space rename, æøå/extension/image steps and temp copy as named handlers that keep the earlier behaviour.
//                 A rename that would land on another file's .desc is left out (bilagPoolDescTaken()), so Slet never takes that .desc along.
//                 The same check guards the conversion's new name, and the page reloads only when the shown file's name has changed.
//                 bilagPostedFields() reads the page's posted pool and voucher fields in one place.
//                 bilagFileInFolder() never takes a link, so Slet and the other steps act on the named entry only.
//                 bilagFileName() keeps the name byte for byte (no trim), so a name with a leading or trailing space never reaches another file.
// 20261207 CL/MMR SST-1080 bilagPostedFields() documents its result as an array shape.
//                 bilagPoolOwnDesc() finds a pool file's own .desc for Slet and Indsæt.
//                 An image is not converted when its pdf name is already taken, so names the shell used to stop (O'Brien.jpg) never replace an existing pdf.
//                 A name taken by a link, also a dangling one, counts as taken (bilagPoolEntryExists()).
// 20261211 CL/MMR SST-1080 A pool request names the cash journal as its kilde, or bilagPoolRefused() turns it away (bilagPoolRequest(), bilagRequestKilde()); the pool's cash-journal key no longer covers another kilde.
//                 bilagPoolTempCopy() also removes links in temp/<db>/pulje, dangling ones included, as rm * did.
//                 bilagPoolTempCopy() clears every entry there, hidden names included, and copies only when the copy's own name is then free (no link, folder or file left) and the folder is not a link.
//                 A temp folder that cannot be written is left as it is and gets no copy (no unlink warning).
// 20261219 CL/MMR SST-1085 An image in the pool is converted by bilagPoolConvertImage(), for the old page and the Bilagspulje (docPool.php): convert reads the image (shrunk with -resize, never mogrify on the original) and writes a temporary file in the pool.
//                 The pdf is published only when convert ends with status 0 and the new file opens as a pdf (bilagPdfLooksComplete()), and never over an existing <name>.pdf (bilagPublishNewFile(): link(), else an exclusive create).
//                 Only then the image is removed; on any failure the image and an existing pdf stay byte for byte as they were and the temporary file is removed.
//                 The pdf check reads the file as a pdf reader does (xref, trailer, catalogue, page tree, a page), the image is taken out with one rename and removed only when it is still the converted file (bilagPoolSwapImage()).
//                 The pdf check counts the pages of the whole page tree with generation numbers checked (bilagPdfPages()), and Ghostscript (gs in exec_path, as ps2pdf) must draw each of them (bbox device); without gs the image is kept.
//                 Only a taken name or missing hard-link support is answered silently (bilagFileCall()); other file warnings are shown.

/**
 * A voucher file name as a folder holds it: a bare name, never a path.
 *
 * A name with a directory part is refused rather than trimmed, so a request cannot point a copy, rename or
 * delete at a file outside the folder it names. Control characters (a newline ends a command line) and values
 * that are not a scalar (name[]=... arrives as an array) are refused as well. Unlike poolFileName() in
 * includes/docsIncludes/docPool.php the name is not trimmed: it is kept byte for byte, so « a.pdf» and «a.pdf» stay two
 * different files.
 *
 * @param mixed $name The name to check.
 * @return string The bare name, or '' when it is empty, a dot name, not a scalar, or carries a path or control character.
 */
function bilagFileName($name) {
	if (!is_scalar($name)) return '';
	$name = (string) $name;
	if ($name === '' || $name === '.' || $name === '..') return '';
	if (strpos($name, '/') !== false || strpos($name, '\\') !== false) return '';
	if (preg_match('/[\x00-\x1f\x7f]/', $name)) return '';
	return $name;
}

/**
 * The full path of a file that lies directly in the given folder.
 *
 * A link is never taken, also not one that points at another file in the same folder, so a copy, rename or delete
 * always acts on the entry the name names.
 *
 * @param string $folder The folder, e.g. "../documents/<db>/pulje".
 * @param mixed $name The file's name.
 * @return string The resolved path, or '' when the name is refused, the folder or file is missing, or the entry is a
 *                link or not a regular file.
 */
function bilagFileInFolder($folder, $name) {
	$name = bilagFileName($name);
	if ($name === '') return '';
	$dir = realpath((string) $folder);
	if ($dir === false || !is_dir($dir)) return '';
	if (is_link($dir . '/' . $name)) return '';
	$path = realpath($dir . '/' . $name);
	if ($path === false || !is_file($path) || dirname($path) !== $dir || basename($path) !== $name) return '';
	return $path;
}

/**
 * Runs an external program (mogrify, convert) with an argument list: no shell reads the arguments, so a
 * file name reaches the program exactly as it is. Output is discarded, as exec() did before.
 *
 * @param string[] $argv The program's full path followed by its arguments.
 * @return int The program's exit code, or -1 when it could not be started.
 */
function bilagRunProgram(array $argv) {
	if (!$argv || !function_exists('proc_open')) return -1;
	$null = (DIRECTORY_SEPARATOR === '\\') ? 'NUL' : '/dev/null';
	$spec = array(0 => array('file', $null, 'r'), 1 => array('file', $null, 'w'), 2 => array('file', $null, 'w'));
	$process = proc_open(array_map('strval', array_values($argv)), $spec, $pipes);
	if (!is_resource($process)) return -1;
	return proc_close($process);
}

/**
 * The session's CSRF token for the page's forms; the same token perm_require_post_csrf() checks.
 *
 * @return string The token, made when the session has none yet.
 */
function bilagCsrfToken() {
	if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
	return (string) $_SESSION['csrf_token'];
}

/**
 * The posted pool and voucher fields of a request to includes/bilag.php, read in one place for the page's actions.
 *
 * Needs includes/std_func.php (ifset()).
 *
 * @param array<string, mixed> $post The posted values.
 * @return array{
 *   puljefil: mixed,      The pool file name as posted ('' when absent; an array stays an array), so an absent name and a refused one can be told apart.
 *   newFileName: string,  The new name typed for Ret filnavn ('' when absent or not a scalar).
 *   bilag: string,        Voucher number ('' when absent or not a scalar).
 *   dato: string,         Date as typed.
 *   beskrivelse: string,  Text.
 *   debet: string,        Debit account as typed.
 *   kredit: string,       Credit account as typed.
 *   fakturanr: string,    Invoice number.
 *   sum: string,          Amount as typed.
 *   sag: string,          Case.
 *   afd: string,          Department.
 *   projekt: string,      Project.
 *   unlink: bool,         Slet was clicked.
 *   rename: bool,         Ret filnavn was clicked.
 *   indsaet: bool,        The old upload_bilag button value 'inds&aelig;t' was posted.
 * }
 */
function bilagPostedFields(array $post) {
	$posted = array('puljefil' => ifset($post, 'puljefil', ''));
	foreach (array('newFileName', 'bilag', 'dato', 'beskrivelse', 'debet', 'kredit', 'fakturanr', 'sum', 'sag', 'afd', 'projekt') as $field) {
		$value = ifset($post, $field, '');
		$posted[$field] = is_scalar($value) ? (string) $value : '';
	}
	$posted['unlink'] = !empty($post['unlink']);
	$posted['rename'] = !empty($post['rename']);
	$posted['indsaet'] = (ifset($post, 'upload_bilag') === 'inds&aelig;t');
	return $posted;
}

/**
 * True when a request to includes/bilag.php uses the voucher pool (Gennemse, Ret filnavn, Slet, Indsæt from the pool).
 * Runs before includes/std_func.php is loaded, so it reads the arrays itself.
 *
 * @param array<string, mixed> $get The query values.
 * @param array<string, mixed> $post The posted values.
 * @return bool
 */
function bilagPoolRequest(array $get, array $post) {
	return (isset($get['funktion']) && $get['funktion'] === 'gennemse')
		|| isset($post['pulje']) || isset($post['unlink']) || isset($post['rename'])
		|| (isset($post['puljefil']) && $post['puljefil'] !== '');
}

/**
 * The kilde the page acts on, read as the page reads it: the posted one when kilde_id is posted, else the one in the
 * address when kilde_id is there, else none.
 *
 * @param array<string, mixed> $get The query values.
 * @param array<string, mixed> $post The posted values.
 * @return string The kilde, '' when there is none.
 */
function bilagRequestKilde(array $get, array $post) {
	if (!empty($post['kilde_id'])) return (isset($post['kilde']) && is_string($post['kilde'])) ? $post['kilde'] : '';
	if (isset($get['kilde_id'])) return (isset($get['kilde']) && is_string($get['kilde'])) ? $get['kilde'] : '';
	return '';
}

/**
 * True when a pool request acts on another kilde than the cash journal. The page offers the pool only from a cash
 * journal line, and the pool is keyed to the cash-journal right, so a pool request for an order or a Historik entry
 * (or without a kilde) is turned away before anything changes.
 *
 * @param array<string, mixed> $get The query values.
 * @param array<string, mixed> $post The posted values.
 * @return bool
 */
function bilagPoolRefused(array $get, array $post) {
	return bilagPoolRequest($get, $post) && bilagRequestKilde($get, $post) !== 'kassekladde';
}

/**
 * The permission key for a request to includes/bilag.php.
 *
 * Viewing and attaching follow the kilde the page acts on (the posted one only together with a posted
 * kilde_id). The voucher pool (Gennemse, Ret filnavn, Indsæt from the pool, Slet) belongs to the cash journal; a pool
 * request for another kilde is refused on its own (bilagPoolRefused()). Runs before includes/std_func.php is loaded,
 * so it reads the arrays itself.
 *
 * @param array<string, mixed> $get The query values.
 * @param array<string, mixed> $post The posted values.
 * @return string The key for $permission_key.
 */
function bilagPermissionKey(array $get, array $post) {
	if (bilagPoolRequest($get, $post)) return 'finans.kassekladde';
	if (!empty($post['kilde_id'])) $kilde = isset($post['kilde']) ? (string) $post['kilde'] : '';
	else $kilde = isset($get['kilde']) ? (string) $get['kilde'] : '';
	if ($kilde === 'kassekladde') return 'finans.kassekladde';
	if ($kilde === 'ordrer') return 'debitor.ordre|kreditor.ordre';
	return 'debitor.konti|kreditor.konti';
}

/**
 * Ret filnavn: renames a pool file to the typed name. The new name keeps a-z, 0-9, _, - and . (æ/ø/å are spelled
 * ae/oe/aa, anything else becomes _) and the file's own extension.
 *
 * @param string $poolDir The pool folder, e.g. "../documents/<db>/pulje".
 * @param mixed $name The pool file's name.
 * @param mixed $newFileName The name the user typed.
 * @return string The file's name afterwards: the new name, or the old one when nothing was renamed.
 */
function bilagPoolRename($poolDir, $name, $newFileName) {
	$name = bilagFileName($name);
	if ($name === '' || bilagFileInFolder($poolDir, $name) === '' || !is_scalar($newFileName)) return $name;
	$legalChars = array('a','b','c','d','e','f','g','h','i','j','k','l','m','n','o','p','q','r','s','t','u','v','x','y','z');
	array_push($legalChars,'0','1','2','3','4','5','6','7','8','9','_','-','.');
	$nfn = trim((string) $newFileName);
	$nfn = str_replace(array('æ', 'Æ', 'ø', 'Ø', 'å', 'Å'), array('ae', 'AE', 'oe', 'OE', 'aa', 'AA'), $nfn);
	$newName = '';
	for ($x = 0; $x < strlen($nfn); $x++) {
		$c1 = substr($nfn, $x, 1);
		if (!in_array(strtolower($c1), $legalChars)) $c1 = '_';
		$newName .= $c1;
	}
	$tmpA = explode('.', $name);
	$ext = (count($tmpA) > 1) ? end($tmpA) : '';
	$newName = trim($newName, ' ._');
	$tmpA = explode('.', $newName);
	$newExt = (count($tmpA) > 1) ? end($tmpA) : '';
	if (strtolower($ext) != strtolower($newExt)) $newName .= ".$ext";
	$newName = trim($newName, ' ._');
	if (bilagFileName($newName) === '' || $newName === $name) return $name;
	if (bilagPoolDescTaken($poolDir, $name, $newName)) return $name;
	return rename("$poolDir/$name", "$poolDir/$newName") ? $newName : $name;
}

/**
 * Whether renaming a pool file would give it a name whose .desc (same base name, extension .desc) already exists.
 *
 * Slet removes a file's .desc by its base name, so a rename that changes the base name must not land on another
 * file's .desc; such a rename is left out and the file keeps its name.
 *
 * @param string $poolDir The pool folder, e.g. "../documents/<db>/pulje".
 * @param string $name The file's present name.
 * @param string $newName The name it would get.
 * @return bool True when the base name changes and the new base name's .desc is there.
 */
function bilagPoolDescTaken($poolDir, $name, $newName) {
	$base = pathinfo($name, PATHINFO_FILENAME);
	$newBase = pathinfo($newName, PATHINFO_FILENAME);
	return $base !== $newBase && bilagPoolEntryExists("$poolDir/$newBase.desc");
}

/**
 * Whether a folder entry exists, a link included even when it points nowhere (file_exists() follows links and says
 * false for a dangling one), so a name taken by a link is never treated as free.
 *
 * @param string $path The entry's path.
 * @return bool True when there is a file, folder or link with that path.
 */
function bilagPoolEntryExists($path) {
	return file_exists($path) || is_link($path);
}

/**
 * Slet: removes a pool file and its .desc (the same name with the extension .desc), and nothing else.
 *
 * The .desc is only removed when it is this file's alone: when another file in the pool has the same name before the
 * extension (invoice.jpg and invoice.pdf), the .desc stays for that file.
 *
 * @param string $poolDir The pool folder, e.g. "../documents/<db>/pulje".
 * @param mixed $name The pool file's name.
 * @return string[] The names removed from the folder.
 */
function bilagPoolDelete($poolDir, $name) {
	$removed = array();
	$name = bilagFileName($name);
	if ($name === '') return $removed;
	$path = bilagFileInFolder($poolDir, $name);
	if ($path === '' || !unlink($path)) return $removed;
	$removed[] = $name;
	$desc = bilagPoolOwnDesc($poolDir, $name);
	if ($desc !== '' && unlink($desc)) $removed[] = basename($desc);
	return $removed;
}

/**
 * A pool file's own .desc: the file with the same name and the extension .desc, when no other file in the pool has
 * that base name (invoice.jpg and invoice.pdf share invoice.desc, so it belongs to neither alone).
 *
 * @param string $poolDir The pool folder, e.g. "../documents/<db>/pulje".
 * @param string $name The pool file's name (it may already be gone, as after Slet).
 * @return string The .desc's resolved path, or '' when there is none or it is shared.
 */
function bilagPoolOwnDesc($poolDir, $name) {
	$name = bilagFileName($name);
	if ($name === '' || substr($name, -5) === '.desc') return '';
	$base = pathinfo($name, PATHINFO_FILENAME);
	foreach (scandir($poolDir) ?: array() as $file) {
		if ($file !== $name && substr($file, -5) !== '.desc' && pathinfo($file, PATHINFO_FILENAME) === $base && bilagFileInFolder($poolDir, $file) !== '') return '';
	}
	return bilagFileInFolder($poolDir, $base . '.desc');
}

/**
 * The pool list's space rule, before the page is drawn: every file whose name has a space (not first) gets _ instead,
 * as the list did with mv. Like mv, a file that already has the new name is replaced.
 *
 * @param string $poolDir The pool folder, e.g. "../documents/<db>/pulje".
 * @return array<string, string> Old name => new name, for the files that were renamed.
 */
function bilagPoolRenameSpaces($poolDir) {
	$renamed = array();
	if (!is_dir($poolDir)) return $renamed;
	$files = scandir($poolDir) ?: array();
	sort($files);
	foreach ($files as $file) {
		if (substr($file, -5) === '.desc' || !strpos($file, ' ') || bilagFileInFolder($poolDir, $file) === '') continue;
		$newFile = str_replace(' ', '_', $file);
		if (!bilagPoolDescTaken($poolDir, $file, $newFile) && rename("$poolDir/$file", "$poolDir/$newFile")) $renamed[$file] = $newFile;
	}
	return $renamed;
}

/**
 * The pool file the page shows: the requested name when it is a regular file in the pool, otherwise the first entry
 * the folder lists that does not start with a dot, is not a .desc and is a regular file in the pool.
 *
 * @param string $poolDir The pool folder, e.g. "../documents/<db>/pulje".
 * @param mixed $requested The name the request asked for, or ''.
 * @return string The name, or '' when the pool has no file to show.
 */
function bilagPoolSelect($poolDir, $requested) {
	$name = bilagFileName($requested);
	if ($name !== '' && bilagFileInFolder($poolDir, $name) !== '') return $name;
	if (!is_dir($poolDir) || !($dh = opendir($poolDir))) return '';
	$name = '';
	while (($file = readdir($dh)) !== false) {
		if (substr($file, 0, 1) !== '.' && substr($file, -5) !== '.desc' && bilagFileInFolder($poolDir, $file) !== '') {
			$name = $file;
			break;
		}
	}
	closedir($dh);
	return $name;
}

/**
 * The shown pool file made viewable, as the page did before (same steps and the same test of success): æ ø å Æ Ø Å are
 * spelled ae oe aa AE OE AA and ( ) ? become _ (rename, which like mv replaces a file with that name), a name without an
 * extension gets .pdf, and an image (bmp, jpg, jpeg, png, tif, tiff) is converted to a pdf by bilagPoolConvertImage(),
 * which replaces the image only with a checked, new pdf (SST-1085).
 * The tool gets an argument list (bilagRunProgram()), never a command line. A step that would give the file the base
 * name of a .desc already there is left out (bilagPoolDescTaken()). An image whose pdf name is already taken is not
 * converted, so an existing pdf is never replaced (the image stays as it is). The page reloads only when the name has changed.
 *
 * @param string $poolDir The pool folder, e.g. "../documents/<db>/pulje".
 * @param string $name The shown file's name.
 * @param string $execPath The folder that holds mogrify and convert.
 * @return array{0: string, 1: int} The file's name afterwards, and 1 when it changed (the page then reloads), else 0.
 */
function bilagPoolPrepare($poolDir, $name, $execPath) {
	if (bilagFileInFolder($poolDir, $name) === '') return array($name, 0);
	$shown = $name;
	$ext = pathinfo($name, PATHINFO_EXTENSION);
	foreach (array('æ' => 'ae', 'ø' => 'oe', 'å' => 'aa', 'Æ' => 'AE', 'Ø' => 'OE', 'Å' => 'AA', '(' => '_', ')' => '_', '?' => '_') as $from => $to) {
		if (strpos($name, $from) === false) continue;
		$newName = str_replace($from, $to, $name);
		if (!bilagPoolDescTaken($poolDir, $name, $newName) && rename("$poolDir/$name", "$poolDir/$newName")) $name = $newName;
	}
	if (!$ext) {
		if (rename("$poolDir/$name", "$poolDir/$name.pdf")) $name .= '.pdf';
	}
	$newName = str_replace($ext, 'pdf', $name);
	if (strtolower($ext) != 'pdf' && in_array(strtolower($ext), array('bmp', 'jpg', 'jpeg', 'png', 'tif', 'tiff')) && !bilagPoolDescTaken($poolDir, $name, $newName)) {
		$pdfName = bilagPoolConvertImage($poolDir, $name, $execPath);
		if ($pdfName !== '') $name = $pdfName;
	}
	return array($name, ($name !== $shown) ? 1 : 0);
}

/**
 * Converts a pool image (bmp, jpg, jpeg, png, tif, tiff) to a pdf with the same name and the extension text replaced by
 * pdf (as before: str_replace() on the name, so jpg-scan.jpg becomes pdf-scan.pdf), and removes the image only when the
 * pdf is in the pool (SST-1085).
 *
 * The image itself is only read: convert shrinks a file over 500 kB with -resize while it converts (mogrify used to
 * shrink the original in place) and writes a hidden temporary file in the pool (pdf: prefix, so the name needs no .pdf
 * and the Bilagspulje's folder sync, which lists *.pdf and *.xml, never sees it). The new file must come from a
 * convert that ends with status 0, and its structure and Ghostscript must both confirm every page (bilagPdfLooksComplete()). Then the
 * image and the pdf change places in bilagPoolSwapImage(): only the very file that was converted is removed, and the
 * pdf never replaces an entry with its name. Any failure leaves the image (or a file that took its name meanwhile) and
 * an existing pdf byte for byte as they were, and the temporary file is removed.
 *
 * @param string $poolDir The pool folder, e.g. "../documents/<db>/pulje".
 * @param string $name The image's name in the pool.
 * @param string $execPath The folder that holds convert.
 * @return string The pdf's name when the image was replaced, or '' when nothing changed.
 */
function bilagPoolConvertImage($poolDir, $name, $execPath) {
	$ext = pathinfo((string) $name, PATHINFO_EXTENSION);
	if (bilagFileInFolder($poolDir, $name) === '' || !in_array(strtolower($ext), array('bmp', 'jpg', 'jpeg', 'png', 'tif', 'tiff'), true)) return '';
	$pdfName = str_replace($ext, 'pdf', $name);
	if (bilagFileName($pdfName) === '' || bilagPoolEntryExists("$poolDir/$pdfName")) return '';
	$image = bilagFileIdentity("$poolDir/$name");
	if ($image === null) return '';
	$tmp = "$poolDir/." . bin2hex(random_bytes(8)) . '.convert';
	$argv = array("$execPath/convert", "$poolDir/$name");
	if ($image['size'] > 500000) array_push($argv, '-resize', round(50000000 / $image['size'], 0) . '%');
	$argv[] = "pdf:$tmp";
	$published = bilagRunProgram($argv) === 0 && bilagPdfLooksComplete($tmp, $execPath) && bilagPoolSwapImage($poolDir, $name, $image, $tmp, $pdfName);
	if (is_link($tmp) || is_file($tmp)) unlink($tmp);
	return $published ? $pdfName : '';
}

/**
 * Who a file is: its device, inode, size and the sha1 of its bytes. Two answers are equal only for the same file with
 * the same content, so a file that was replaced (also by a rename) or changed in place is told apart.
 *
 * @param string $path The file.
 * @return array{dev: int, ino: int, size: int, sha1: string}|null Null for a link or anything but a regular file.
 */
function bilagFileIdentity($path) {
	clearstatcache();
	if (is_link($path) || !is_file($path)) return null;
	$stat = stat($path);
	$sha1 = sha1_file($path);
	if ($stat === false || $sha1 === false) return null;
	return array('dev' => (int) $stat['dev'], 'ino' => (int) $stat['ino'], 'size' => (int) $stat['size'], 'sha1' => $sha1);
}

/**
 * Puts the converted pdf in the image's place (SST-1085). The image is first taken out of the pool under a hidden
 * name with one rename (atomic, like the other pool writers' renames and uploads), so nobody can swap it while it is
 * checked: only when the taken file is still the converted one ($image) and the pdf got its own name
 * (bilagPublishNewFile()) is the image removed. Otherwise the taken file goes back under its name, never over a file
 * that took that name meanwhile; when even that is impossible it stays under the hidden name and a warning names it
 * (nothing is deleted).
 *
 * @param string $poolDir The pool folder.
 * @param string $name The image's name.
 * @param array{dev: int, ino: int, size: int, sha1: string} $image The converted image (bilagFileIdentity()).
 * @param string $pdf The checked, converted pdf (temporary file).
 * @param string $pdfName The name the pdf gets.
 * @return bool True when the pdf is in the pool and the image is gone.
 */
function bilagPoolSwapImage($poolDir, $name, array $image, $pdf, $pdfName) {
	if (bilagFileIdentity("$poolDir/$name") !== $image) return false;
	$taken = "$poolDir/." . bin2hex(random_bytes(8)) . '.image';
	if (!rename("$poolDir/$name", $taken)) return false;
	if (bilagFileIdentity($taken) === $image && bilagPublishNewFile($pdf, "$poolDir/$pdfName")) {
		unlink($taken);
		return true;
	}
	if (bilagPublishNewFile($taken, "$poolDir/$name")) {
		unlink($taken);
	} else {
		trigger_error("Bilagspuljen: $name kunne ikke få sit navn igen og ligger som " . basename($taken), E_USER_WARNING);
	}
	return false;
}

/**
 * Whether a converted file is a pdf that opens and shows every page (SST-1085). Two readers must agree. First
 * bilagPdfPages() reads the structure as a pdf reader does and counts the pages of the whole page tree. Then
 * Ghostscript ($execPath/gs, the program behind ps2pdf that Saldi's printing already uses) draws every page with its
 * bbox device: it must end with status 0, report no error and give each page a drawn area, for exactly as many pages
 * as the tree has. An image whose data cannot be decoded, or a reference of the wrong kind, draws nothing or stops gs.
 * Without gs (not executable in $execPath) nothing can be confirmed, so the file is not trusted and the image is kept.
 *
 * @param string $path The file.
 * @param string $execPath The folder that holds gs (the same as for convert).
 * @return bool True when both readers confirm every page.
 */
function bilagPdfLooksComplete($path, $execPath) {
	$pages = bilagPdfPages($path);
	if ($pages < 1 || !is_executable("$execPath/gs")) return false;
	list($status, $output) = bilagRunProgramOutput(array("$execPath/gs", '-q', '-dSAFER', '-dBATCH', '-dNOPAUSE', '-dPDFSTOPONERROR', '-dPDFSTOPONWARNING', '-sDEVICE=bbox', $path));
	if ($status !== 0 || strpos($output, '****') !== false || stripos($output, 'error') !== false) return false;
	preg_match_all('/^%%BoundingBox:\s*(-?\d+)\s+(-?\d+)\s+(-?\d+)\s+(-?\d+)\s*$/m', $output, $boxes, PREG_SET_ORDER);
	if (count($boxes) !== $pages) return false;
	foreach ($boxes as $box) {
		if ((int) $box[3] <= (int) $box[1] || (int) $box[4] <= (int) $box[2]) return false;
	}
	return true;
}

/**
 * The number of pages of a pdf, read as a pdf reader reads it (SST-1085): %PDF- at the start, the last startxref and
 * %%EOF at the end, the classic cross-reference table it points at (every entry with its offset and generation), the
 * trailer's /Root, the catalogue (/Type /Catalog) and the whole page tree (bilagPdfPageTree()). Every reference must
 * name an object the table lists with the same generation, and that object must stand at its offset. A cross-reference
 * stream (PDF 1.5) is not read, so such a file is not trusted (convert writes the classic table).
 *
 * @param string $path The file.
 * @return int The pages, or 0 when anything in the chain is missing or wrong.
 */
function bilagPdfPages($path) {
	clearstatcache();
	if (is_link($path) || !is_file($path)) return 0;
	$pdf = file_get_contents($path);
	if (!is_string($pdf) || strncmp($pdf, '%PDF-', 5) !== 0) return 0;
	$tail = max(0, strlen($pdf) - 1024);
	if (!preg_match_all('/startxref\s+(\d+)\s+%%EOF/', $pdf, $end, PREG_SET_ORDER, $tail)) return 0;
	$pos = (int) $end[count($end) - 1][1];
	if ($pos >= strlen($pdf) || !preg_match('/\Gxref\s+/', $pdf, $match, 0, $pos)) return 0;
	$pos += strlen($match[0]);
	$objects = array();
	while (preg_match('/\G(\d+)\s+(\d+)\s+/', $pdf, $section, 0, $pos)) {
		$pos += strlen($section[0]);
		if ((int) $section[2] > 1000000) return 0;
		for ($i = 0; $i < (int) $section[2]; $i++) {
			if (!preg_match('/\G(\d{10}) (\d{5}) ([nf])\s*/', $pdf, $entry, 0, $pos)) return 0;
			$pos += strlen($entry[0]);
			if ($entry[3] === 'n') $objects[(int) $section[1] + $i] = array((int) $entry[1], (int) $entry[2]);
		}
	}
	if (!preg_match('/\Gtrailer\s*<<(.*?)>>\s*startxref/s', $pdf, $trailer, 0, $pos)) return 0;
	if (!preg_match('#/Root\s+(\d+)\s+(\d+)\s+R#', $trailer[1], $root)) return 0;
	$catalog = bilagPdfObject($pdf, $objects, (int) $root[1], (int) $root[2]);
	if (!preg_match('#/Type\s*/Catalog(?![A-Za-z])#', $catalog) || !preg_match('#/Pages\s+(\d+)\s+(\d+)\s+R#', $catalog, $tree)) return 0;
	$seen = array();
	return max(0, bilagPdfPageTree($pdf, $objects, (int) $tree[1], (int) $tree[2], 0, $seen));
}

/**
 * Counts the pages below one node of a pdf's page tree: a /Type /Page is one page; a /Type /Pages node lists its
 * children in /Kids (references only), every child must be there, and the pages below it must add up to its /Count.
 *
 * @param string $pdf The whole pdf.
 * @param array<int, array{0: int, 1: int}> $objects Object number => offset and generation, from the table.
 * @param int $number The node's object number.
 * @param int $generation The generation the reference names.
 * @param int $depth How deep the node is (a tree deeper than 32 levels is not trusted).
 * @param array<int, bool> $seen The nodes met so far (a node met twice is a loop).
 * @return int The pages, or -1 when the node or anything below it is missing or wrong.
 */
function bilagPdfPageTree($pdf, array $objects, $number, $generation, $depth, array &$seen) {
	if ($depth > 32 || isset($seen[$number])) return -1;
	$seen[$number] = true;
	$node = bilagPdfObject($pdf, $objects, $number, $generation);
	if (preg_match('#/Type\s*/Page(?![A-Za-z])#', $node)) return 1;
	if (!preg_match('#/Type\s*/Pages(?![A-Za-z])#', $node) || !preg_match('#/Count\s+(\d+)#', $node, $count)) return -1;
	if (!preg_match('#/Kids\s*\[([^\]]*)\]#', $node, $kids) || trim(preg_replace('#\d+\s+\d+\s+R#', '', $kids[1])) !== '') return -1;
	preg_match_all('#(\d+)\s+(\d+)\s+R#', $kids[1], $refs, PREG_SET_ORDER);
	$pages = 0;
	foreach ($refs as $ref) {
		$below = bilagPdfPageTree($pdf, $objects, (int) $ref[1], (int) $ref[2], $depth + 1, $seen);
		if ($below < 0) return -1;
		$pages += $below;
	}
	return ($pages === (int) $count[1]) ? $pages : -1;
}

/**
 * The text of one object of a pdf, found at the offset its cross-reference table lists ("<n> <gen> obj ... endobj"),
 * only when the reference names the generation the table lists.
 *
 * @param string $pdf The whole pdf.
 * @param array<int, array{0: int, 1: int}> $objects Object number => offset and generation, from the table.
 * @param int $number The object's number.
 * @param int $generation The generation the reference names.
 * @return string The object's text between obj and endobj, or '' when it is not where and what the table says.
 */
function bilagPdfObject($pdf, array $objects, $number, $generation) {
	if (!isset($objects[$number]) || $objects[$number][1] !== (int) $generation || $objects[$number][0] >= strlen($pdf)) return '';
	if (!preg_match('/\G' . (int) $number . '\s+' . (int) $generation . '\s+obj\b(.*?)\bendobj\b/s', $pdf, $object, 0, $objects[$number][0])) return '';
	return $object[1];
}

/**
 * Runs a program like bilagRunProgram() (an argument list, never a command line) and returns what it wrote: standard
 * output and standard error go to one temporary file, which is read and removed.
 *
 * @param string[] $argv The program and its arguments.
 * @return array{0: int, 1: string} The exit status (-1 when it could not start) and its output.
 */
function bilagRunProgramOutput(array $argv) {
	if (!$argv || !function_exists('proc_open')) return array(-1, '');
	$log = tempnam(sys_get_temp_dir(), 'bilag');
	if ($log === false) return array(-1, '');
	$null = (DIRECTORY_SEPARATOR === '\\') ? 'NUL' : '/dev/null';
	$spec = array(0 => array('file', $null, 'r'), 1 => array('file', $log, 'a'), 2 => array('file', $log, 'a'));
	$process = proc_open(array_map('strval', array_values($argv)), $spec, $pipes);
	$status = is_resource($process) ? proc_close($process) : -1;
	$output = (string) file_get_contents($log);
	unlink($log);
	return array($status, $output);
}

/**
 * Runs one file call (link(), fopen() with mode x) and answers the warnings it is expected to give: the name is taken
 * («File exists», another request was first) or the file system has no hard links. Every other warning goes on to the
 * error handler that was there before (or PHP's own), so an unexpected failure is shown as usual (SST-1085).
 *
 * @param callable $call The call.
 * @return array{0: mixed, 1: string} The call's result, and 'taken', 'unsupported' or '' for the expected failure seen.
 */
function bilagFileCall(callable $call) {
	$seen = '';
	$previous = null;
	$previous = set_error_handler(function ($errno, $message, $file = '', $line = 0) use (&$seen, &$previous) {
		if (stripos($message, 'File exists') !== false) {
			$seen = 'taken';
			return true;
		}
		if (preg_match('/Operation not (permitted|supported)|Function not implemented|Invalid cross-device link/i', $message)) {
			$seen = 'unsupported';
			return true;
		}
		return is_callable($previous) ? (bool) call_user_func($previous, $errno, $message, $file, $line) : false;
	});
	try {
		$result = $call();
	} finally {
		restore_error_handler();
	}
	return array($result, $seen);
}

/**
 * Gives a finished file a second name without ever replacing an entry with that name: a hard link (link() fails when
 * the name is taken), or, where the file system has no hard links, an exclusive create (fopen mode x) and a copy.
 * A name taken meanwhile is answered by the return value; any other failure also shows its warning (bilagFileCall()).
 * The caller removes the source afterwards.
 *
 * @param string $source The finished file.
 * @param string $target The name it gets.
 * @return bool True when $target is now the new file; false when the name was taken or the copy failed.
 */
function bilagPublishNewFile($source, $target) {
	if (bilagPoolEntryExists($target)) return false;
	list($linked, $failure) = bilagFileCall(function () use ($source, $target) {
		return link($source, $target);
	});
	if ($linked) return true;
	if ($failure !== 'unsupported') return false;
	clearstatcache();
	if (bilagPoolEntryExists($target)) return false;
	list($out) = bilagFileCall(function () use ($target) {
		return fopen($target, 'xb');
	});
	if ($out === false) return false;
	$in = fopen($source, 'rb');
	$copied = ($in !== false && stream_copy_to_stream($in, $out) === filesize($source));
	if ($in !== false) fclose($in);
	$closed = fclose($out);
	if ($copied && $closed) return true;
	unlink($target);
	return false;
}

/**
 * The copy of the shown pool file in temp/<db>/pulje, which holds that one file only (as `rm *; cp` did).
 *
 * Every file and link there goes first, hidden names and dangling links included. The copy is written only when its
 * own name is free afterwards (nothing left there: no link, folder or file that could not be removed) and the folder
 * itself is not a link, so it never writes through a link or outside the folder. A folder that cannot be written is
 * left as it is and gets no copy.
 *
 * @param string $poolDir The pool folder, e.g. "../documents/<db>/pulje".
 * @param string $tempDir The temp folder, e.g. "../temp/<db>/pulje".
 * @param string $name The shown file's name.
 * @return bool True when the copy is there.
 */
function bilagPoolTempCopy($poolDir, $tempDir, $name) {
	$source = bilagFileInFolder($poolDir, $name);
	if ($source === '') return false;
	if (is_link($tempDir)) return false;
	if (!is_dir($tempDir) && !mkdir($tempDir)) return false;
	// Nothing in a folder that cannot be written can be removed or replaced: no clean-up, no copy.
	if (!is_writable($tempDir)) return false;
	foreach (scandir($tempDir) ?: array() as $entry) {
		if ($entry === '.' || $entry === '..') continue;
		$old = "$tempDir/$entry";
		// A link goes too, also a dangling one (is_file() is false for it); folders stay, as rm * left them.
		if (is_link($old) || is_file($old)) unlink($old);
	}
	$target = "$tempDir/" . basename($source);
	if (is_link($target) || file_exists($target)) return false;
	return copy($source, $target);
}
