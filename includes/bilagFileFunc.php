<?php
//                ___   _   _   ___  _     ___  _ _
//               / __| / \ | | |   \| |   |   \| / /
//               \__ \/ _ \| |_| |) | | _ | |) |  <
//               |___/_/ \_|___|___/|_||_||___/|_\_\
//
// --- includes/bilagFileFunc.php --- ver 5.1.1 --- 2026-12-24 ---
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
// 20261223 CL/MMR SST-1085 Codex round 3: Ghostscript draws image data that stops early without a word, so the pdf check also decodes every stream to its end (bilagPdfDataComplete()).
//                 convert gets -compress (JPEG for a jpg, Zip otherwise), so the image data is Flate (zlib to its end and checksum, exactly width x height) or baseline JPEG (every block decoded, EOI last).
//                 Every page must name only images from the table; any other encoding or colour space is not trusted and the image is kept.
// 20261224 CL/MMR SST-1085 Codex round 4: each page's content is read token by token and must draw one of its checked images inside the page (bilagPdfContentDrawsImage()); only labels may stand beside it.
//                 Codex round 5: the image must lie inside the part a reader shows (MediaBox cut to the page's CropBox); an inherited CropBox, annotations, /ImageMask, /Mask, /OC, /Alternates and a flattening /Decode are not trusted.
//                 A label is accepted only before the first Do, as ImageMagick writes it, so no text can be painted over the image.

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
 * and the Bilagspulje's folder sync, which lists *.pdf and *.xml, never sees it). -compress makes convert store the
 * image data with the two encodings the check can decode to the end: JPEG for a jpg, Zip (Flate) for the others. The new
 * file must come from a convert that ends with status 0, and its structure, its image data and Ghostscript must all
 * confirm every page (bilagPdfLooksComplete()). Then the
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
	array_push($argv, '-compress', in_array(strtolower($ext), array('jpg', 'jpeg'), true) ? 'JPEG' : 'Zip', "pdf:$tmp");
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
 * Whether a converted file is a pdf that opens and shows every page whole (SST-1085). Three checks must agree. First
 * bilagPdfRead() reads the structure as a pdf reader does and lists the pages of the whole page tree. Then
 * bilagPdfDataComplete() decodes every stream of the file to its end and checks that each page draws its own images,
 * so image data that stops early (Ghostscript draws the rows it got and reports nothing) is caught. Last Ghostscript
 * ($execPath/gs, the program behind ps2pdf that Saldi's printing already uses) draws every page with its bbox device:
 * it must end with status 0, report no error and give each page a drawn area, for exactly as many pages as the tree
 * has. Without gs (not executable in $execPath) nothing can be confirmed, so the file is not trusted and the image is kept.
 *
 * @param string $path The file.
 * @param string $execPath The folder that holds gs (the same as for convert).
 * @return bool True when all three checks confirm every page.
 */
function bilagPdfLooksComplete($path, $execPath) {
	$read = bilagPdfRead($path);
	if ($read === null || !bilagPdfDataComplete($read['pdf'], $read['objects'], $read['pages']) || !is_executable("$execPath/gs")) return false;
	list($status, $output) = bilagRunProgramOutput(array("$execPath/gs", '-q', '-dSAFER', '-dBATCH', '-dNOPAUSE', '-dPDFSTOPONERROR', '-dPDFSTOPONWARNING', '-sDEVICE=bbox', $path));
	if ($status !== 0 || strpos($output, '****') !== false || stripos($output, 'error') !== false) return false;
	preg_match_all('/^%%BoundingBox:\s*(-?\d+)\s+(-?\d+)\s+(-?\d+)\s+(-?\d+)\s*$/m', $output, $boxes, PREG_SET_ORDER);
	if (count($boxes) !== count($read['pages'])) return false;
	foreach ($boxes as $box) {
		if ((int) $box[3] <= (int) $box[1] || (int) $box[4] <= (int) $box[2]) return false;
	}
	return true;
}

/**
 * The number of pages of a pdf, read as bilagPdfRead() reads it.
 *
 * @param string $path The file.
 * @return int The pages, or 0 when anything in the chain is missing or wrong.
 */
function bilagPdfPages($path) {
	$read = bilagPdfRead($path);
	return ($read === null) ? 0 : count($read['pages']);
}

/**
 * Reads a pdf as a pdf reader does (SST-1085): %PDF- at the start, the last startxref and %%EOF at the end, the classic
 * cross-reference table it points at (every entry with its offset and generation), the trailer's /Root, the catalogue
 * (/Type /Catalog) and the whole page tree (bilagPdfPageTree()). Every reference must name an object the table lists
 * with the same generation, and that object must stand at its offset. A cross-reference stream (PDF 1.5) is not read,
 * so such a file is not trusted (convert writes the classic table).
 *
 * @param string $path The file.
 * @return array{pdf: string, objects: array<int, array{0: int, 1: int}>, pages: array<int, array{0: int, 1: int}>}|null
 *         The file, its table (object number => offset and generation) and its pages (object number and generation, in
 *         page order), or null when anything in the chain is missing or wrong or the tree has no page.
 */
function bilagPdfRead($path) {
	clearstatcache();
	if (is_link($path) || !is_file($path)) return null;
	$pdf = file_get_contents($path);
	if (!is_string($pdf) || strncmp($pdf, '%PDF-', 5) !== 0) return null;
	$tail = max(0, strlen($pdf) - 1024);
	if (!preg_match_all('/startxref\s+(\d+)\s+%%EOF/', $pdf, $end, PREG_SET_ORDER, $tail)) return null;
	$pos = (int) $end[count($end) - 1][1];
	if ($pos >= strlen($pdf) || !preg_match('/\Gxref\s+/', $pdf, $match, 0, $pos)) return null;
	$pos += strlen($match[0]);
	$objects = array();
	while (preg_match('/\G(\d+)\s+(\d+)\s+/', $pdf, $section, 0, $pos)) {
		$pos += strlen($section[0]);
		if ((int) $section[2] > 1000000) return null;
		for ($i = 0; $i < (int) $section[2]; $i++) {
			if (!preg_match('/\G(\d{10}) (\d{5}) ([nf])\s*/', $pdf, $entry, 0, $pos)) return null;
			$pos += strlen($entry[0]);
			if ($entry[3] === 'n') $objects[(int) $section[1] + $i] = array((int) $entry[1], (int) $entry[2]);
		}
	}
	if (!preg_match('/\Gtrailer\s*<<(.*?)>>\s*startxref/s', $pdf, $trailer, 0, $pos)) return null;
	if (!preg_match('#/Root\s+(\d+)\s+(\d+)\s+R#', $trailer[1], $root)) return null;
	$catalog = bilagPdfObject($pdf, $objects, (int) $root[1], (int) $root[2]);
	if (!preg_match('#/Type\s*/Catalog(?![A-Za-z])#', $catalog) || !preg_match('#/Pages\s+(\d+)\s+(\d+)\s+R#', $catalog, $tree)) return null;
	$seen = $pages = array();
	if (bilagPdfPageTree($pdf, $objects, (int) $tree[1], (int) $tree[2], 0, $seen, $pages) < 1) return null;
	return array('pdf' => $pdf, 'objects' => $objects, 'pages' => $pages);
}

/**
 * Counts the pages below one node of a pdf's page tree: a /Type /Page is one page; a /Type /Pages node lists its
 * children in /Kids (references only), every child must be there, and the pages below it must add up to its /Count. A
 * /Pages node with a /CropBox (its pages would inherit it unseen) is not trusted (round 5).
 *
 * @param string $pdf The whole pdf.
 * @param array<int, array{0: int, 1: int}> $objects Object number => offset and generation, from the table.
 * @param int $number The node's object number.
 * @param int $generation The generation the reference names.
 * @param int $depth How deep the node is (a tree deeper than 32 levels is not trusted).
 * @param array<int, bool> $seen The nodes met so far (a node met twice is a loop).
 * @param array<int, array{0: int, 1: int}> $pages Gets each page found (object number and generation), in page order.
 * @return int The pages, or -1 when the node or anything below it is missing or wrong.
 */
function bilagPdfPageTree($pdf, array $objects, $number, $generation, $depth, array &$seen, array &$pages) {
	if ($depth > 32 || isset($seen[$number])) return -1;
	$seen[$number] = true;
	$node = bilagPdfObject($pdf, $objects, $number, $generation);
	if (preg_match('#/Type\s*/Page(?![A-Za-z])#', $node)) {
		$pages[] = array((int) $number, (int) $generation);
		return 1;
	}
	if (!preg_match('#/Type\s*/Pages(?![A-Za-z])#', $node) || !preg_match('#/Count\s+(\d+)#', $node, $count) || preg_match('#/CropBox(?![A-Za-z])#', $node)) return -1;
	if (!preg_match('#/Kids\s*\[([^\]]*)\]#', $node, $kids) || trim(preg_replace('#\d+\s+\d+\s+R#', '', $kids[1])) !== '') return -1;
	preg_match_all('#(\d+)\s+(\d+)\s+R#', $kids[1], $refs, PREG_SET_ORDER);
	$below = 0;
	foreach ($refs as $ref) {
		$found = bilagPdfPageTree($pdf, $objects, (int) $ref[1], (int) $ref[2], $depth + 1, $seen, $pages);
		if ($found < 0) return -1;
		$below += $found;
	}
	return ($below === (int) $count[1]) ? $below : -1;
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
 * Whether every stream of a pdf decodes to its end and every page draws images whose data is whole (SST-1085, Codex
 * round 3: Ghostscript draws an image whose data stops early, the missing rows blank, and reports nothing).
 *
 * Every object the table lists must stand at its offset; every stream must have the length its /Length names and
 * decode completely (bilagPdfStreamData()), and every image stream (one with /Width and /Height, a page thumbnail too)
 * must give exactly its width x height (bilagPdfImageComplete()). Each page must draw at least one such image
 * (bilagPdfPageDrawsImages()).
 *
 * @param string $pdf The whole pdf.
 * @param array<int, array{0: int, 1: int}> $objects Object number => offset and generation, from the table.
 * @param array<int, array{0: int, 1: int}> $pages The pages (bilagPdfRead()).
 * @return bool True when all of it holds.
 */
function bilagPdfDataComplete($pdf, array $objects, array $pages) {
	if (count($objects) > 100000) return false;
	$images = array();
	foreach ($objects as $number => $entry) {
		$stream = bilagPdfStream($pdf, $objects, $number, $entry[1]);
		if ($stream === null) return false;
		if ($stream['data'] === null) continue;
		if (preg_match('#/Width(?![A-Za-z])#', $stream['dict']) || preg_match('#/Subtype\s*/Image(?![A-Za-z])#', $stream['dict'])) {
			if (!bilagPdfImageComplete($pdf, $objects, $stream['dict'], $stream['data'])) return false;
			if (preg_match('#/Subtype\s*/Image(?![A-Za-z])#', $stream['dict'])) $images[$number] = array($entry[1], (int) bilagPdfDictValue($pdf, $objects, $stream['dict'], 'Width'), (int) bilagPdfDictValue($pdf, $objects, $stream['dict'], 'Height'));
		} elseif (bilagPdfStreamData($pdf, $objects, $stream['dict'], $stream['data'], 0) === null) {
			return false;
		}
	}
	foreach ($pages as $page) {
		if (!bilagPdfPageDrawsImages($pdf, $objects, $images, $page[0], $page[1])) return false;
	}
	return true;
}

/**
 * Whether one page of a converted pdf draws one of its checked images (SST-1085, Codex round 4: a page that names an
 * image but draws only a text label still gave Ghostscript a drawn area). Every entry of the page's /XObject must be an
 * image object from the table, the page needs a /MediaBox, and its /Contents (streams from the table, decoded to their
 * end, read together) must draw at least one of those images (bilagPdfContentDrawsImage()) inside the part a reader
 * shows: the MediaBox cut to the page's own /CropBox (round 5: a crop box can hide the scan and leave only a label). A
 * page with /Annots (an annotation can cover the image) is not trusted.
 *
 * @param string $pdf The whole pdf.
 * @param array<int, array{0: int, 1: int}> $objects Object number => offset and generation, from the table.
 * @param array<int, array{0: int, 1: int, 2: int}> $images The image objects of the table: number => generation, width, height.
 * @param int $number The page's object number.
 * @param int $generation The page's generation.
 * @return bool True when the page draws an image and nothing it cannot be sure of.
 */
function bilagPdfPageDrawsImages($pdf, array $objects, array $images, $number, $generation) {
	$node = bilagPdfObject($pdf, $objects, $number, $generation);
	$xobjects = bilagPdfDictValue($pdf, $objects, bilagPdfDictValue($pdf, $objects, $node, 'Resources'), 'XObject');
	$inner = substr($xobjects, 2, -2);
	if (substr($xobjects, 0, 2) !== '<<' || trim(preg_replace('#/[^\s/<>\[\]()%]+\s*\d+\s+\d+\s+R#', '', $inner)) !== '') return false;
	preg_match_all('#/([^\s/<>\[\]()%]+)\s*(\d+)\s+(\d+)\s+R#', $inner, $refs, PREG_SET_ORDER);
	$names = array();
	foreach ($refs as $ref) {
		if (!isset($images[(int) $ref[2]]) || $images[(int) $ref[2]][0] !== (int) $ref[3]) return false;
		$names['/' . $ref[1]] = array($images[(int) $ref[2]][1], $images[(int) $ref[2]][2]);
	}
	$value = '[-+]?(?:\d+\.?\d*|\.\d+)';
	if (!preg_match("#/MediaBox\\s*\\[\\s*($value)\\s+($value)\\s+($value)\\s+($value)\\s*\\]#", $node, $box)) return false;
	$page = array(min((float) $box[1], (float) $box[3]), min((float) $box[2], (float) $box[4]), max((float) $box[1], (float) $box[3]), max((float) $box[2], (float) $box[4]));
	if (preg_match('#/CropBox(?![A-Za-z])#', $node)) {
		if (!preg_match("#/CropBox\\s*\\[\\s*($value)\\s+($value)\\s+($value)\\s+($value)\\s*\\]#", $node, $crop)) return false;
		$page = array(max($page[0], min((float) $crop[1], (float) $crop[3])), max($page[1], min((float) $crop[2], (float) $crop[4])), min($page[2], max((float) $crop[1], (float) $crop[3])), min($page[3], max((float) $crop[2], (float) $crop[4])));
	}
	if ($page[2] <= $page[0] || $page[3] <= $page[1] || preg_match('#/Annots(?![A-Za-z])#', $node)) return false;
	if (!preg_match('#/Contents\s*(\d+\s+\d+\s+R|\[[^\]]*\])#', $node, $contents) || !preg_match_all('#(\d+)\s+(\d+)\s+R#', $contents[1], $parts, PREG_SET_ORDER)) return false;
	if (trim(preg_replace('#\d+\s+\d+\s+R#', '', trim($contents[1], '[]'))) !== '') return false;
	$drawing = '';
	foreach ($parts as $part) {
		$stream = bilagPdfStream($pdf, $objects, (int) $part[1], (int) $part[2]);
		$data = ($stream === null || $stream['data'] === null) ? null : bilagPdfStreamData($pdf, $objects, $stream['dict'], $stream['data'], 1000000);
		if ($data === null || !is_string($data[1])) return false;
		$drawing .= "\n" . $data[1];
	}
	return bilagPdfContentDrawsImage($drawing, $names, $page);
}

/**
 * Reads a page's content as a pdf reader does, token by token (comments skipped, strings read whole), and answers
 * whether it draws an image (SST-1085, Codex round 4). Only what convert writes is accepted: q / Q, one cm per level
 * (b = c = 0, a and d above 0), the image's Do, and a label in BT ... ET (text operators only) before the first Do, as
 * ImageMagick writes it, so no text is painted over the image. Each Do must name one of
 * the page's checked images, drawn inside the page (1 pt slack) and at most at 2400 dpi (not shrunk to a dot). Paths,
 * fills, inline images, other operators or an unbalanced q / BT are not trusted.
 *
 * @param string $content The page's decoded content.
 * @param array<string, array{0: int, 1: int}> $names The page's images: "/<name>" => width and height in pixels.
 * @param array{0: float, 1: float, 2: float, 3: float} $page The part of the page a reader shows: left, bottom, right, top.
 * @return bool True when at least one image is drawn and nothing else but labels.
 */
function bilagPdfContentDrawsImage($content, array $names, array $page) {
	$text = array('Tf', 'Td', 'TD', 'Tm', 'T*', 'Tj', 'TJ', "'", '"', 'Tc', 'Tw', 'TL', 'Tz', 'Ts');
	$size = strlen((string) $content);
	$operands = $matrices = array();
	$matrix = null;
	$inText = false;
	$drawn = 0;
	for ($pos = 0; $pos < $size;) {
		if (preg_match('/\G(?:[\x00\t\n\f\r ]+|%[^\r\n]*)/', $content, $skip, 0, $pos)) {
			$pos += strlen($skip[0]);
		} elseif ($content[$pos] === '(') {
			$length = bilagPdfStringLength($content, $pos);
			if ($length < 0) return false;
			$operands[] = 'string';
			$pos += $length;
		} elseif (preg_match('/\G(?:<[0-9A-Fa-f\s]*>|[\[\]])/', $content, $token, 0, $pos)) {
			$operands[] = 'string';
			$pos += strlen($token[0]);
		} elseif (preg_match('#\G(?:[-+]?(?:\d+\.?\d*|\.\d+)|/[^\x00\t\n\f\r ()<>\[\]{}/%]*)#', $content, $token, 0, $pos)) {
			$operands[] = $token[0];
			$pos += strlen($token[0]);
		} elseif (preg_match('/\G(?:[A-Za-z][A-Za-z0-9*]*|[\'"])/', $content, $token, 0, $pos)) {
			$pos += strlen($token[0]);
			$operator = $token[0];
			if ($inText) {
				if ($operator === 'ET') {
					$inText = false;
				} elseif (!in_array($operator, $text, true)) {
					return false;
				}
			} elseif ($operator === 'BT' && !$operands && $drawn === 0) {
				$inText = true;
			} elseif ($operator === 'q' && !$operands && count($matrices) < 8) {
				$matrices[] = $matrix;
			} elseif ($operator === 'Q' && !$operands && $matrices) {
				$matrix = array_pop($matrices);
			} elseif ($operator === 'cm' && $matrix === null && $matrices && count($operands) === 6 && count(array_filter($operands, 'is_numeric')) === 6) {
				$matrix = array_map('floatval', $operands);
				if ($matrix[1] != 0 || $matrix[2] != 0 || $matrix[0] <= 0 || $matrix[3] <= 0) return false;
			} elseif ($operator === 'Do' && $matrix !== null && count($operands) === 1 && isset($names[$operands[0]])) {
				list($width, $height) = $names[$operands[0]];
				list($a, , , $d, $e, $f) = $matrix;
				if ($e < $page[0] - 1 || $f < $page[1] - 1 || $e + $a > $page[2] + 1 || $f + $d > $page[3] + 1 || $a * 2400 < $width * 72 || $d * 2400 < $height * 72) return false;
				$drawn++;
			} else {
				return false;
			}
			$operands = array();
		} else {
			return false;
		}
	}
	return $drawn > 0 && !$inText && !$matrices && !$operands;
}

/**
 * The length of a literal pdf string that starts at $pos ("("): balanced parentheses, a backslash escapes the next byte.
 *
 * @param string $content The text.
 * @param int $pos Where the "(" stands.
 * @return int The string's length including both parentheses, or -1 when it does not end.
 */
function bilagPdfStringLength($content, $pos) {
	$size = strlen($content);
	$nested = 0;
	for ($at = $pos; $at < $size; $at++) {
		if ($content[$at] === '\\') {
			$at++;
		} elseif ($content[$at] === '(') {
			$nested++;
		} elseif ($content[$at] === ')' && --$nested === 0) {
			return $at - $pos + 1;
		}
	}
	return -1;
}

/**
 * One object of a pdf as a dictionary and, when it is a stream, the stream's bytes: the object must stand at the offset
 * the table lists with the generation the reference names; a stream's data is exactly /Length bytes (a number or a
 * reference to one) and must be followed by endstream.
 *
 * @param string $pdf The whole pdf.
 * @param array<int, array{0: int, 1: int}> $objects Object number => offset and generation, from the table.
 * @param int $number The object's number.
 * @param int $generation The generation the reference names.
 * @return array{dict: string, data: string|null}|null The dictionary ('' for an object that is no dictionary) and the
 *         stream's bytes (null for no stream), or null when the object is not where and what the table says.
 */
function bilagPdfStream($pdf, array $objects, $number, $generation) {
	if (!isset($objects[$number]) || $objects[$number][1] !== (int) $generation) return null;
	if (!preg_match('/\G' . (int) $number . '\s+' . (int) $generation . '\s+obj\s*/', $pdf, $head, 0, $objects[$number][0])) return null;
	$start = $objects[$number][0] + strlen($head[0]);
	if (substr($pdf, $start, 2) !== '<<') return array('dict' => '', 'data' => null);
	$end = bilagPdfDictEnd($pdf, $start);
	if ($end < 0) return null;
	$dict = substr($pdf, $start, $end - $start);
	if (!preg_match('/\G\s*stream(?:\r\n|\n)/', $pdf, $open, 0, $end)) return array('dict' => $dict, 'data' => null);
	$length = bilagPdfDictValue($pdf, $objects, $dict, 'Length');
	if (!preg_match('/^\d{1,10}$/', $length)) return null;
	$from = $end + strlen($open[0]);
	$data = (string) substr($pdf, $from, (int) $length);
	if (strlen($data) !== (int) $length || !preg_match('/\G(?:\r\n|\r|\n)?endstream(?![A-Za-z])/', $pdf, $close, 0, $from + (int) $length)) return null;
	return array('dict' => $dict, 'data' => $data);
}

/**
 * Where a pdf dictionary that starts at $pos ("<<") ends: just after its own ">>", past nested dictionaries, strings
 * ((...) with escapes and nesting, <hex>) and names.
 *
 * @param string $pdf The whole pdf.
 * @param int $pos Where the dictionary's "<<" stands.
 * @return int The position after its ">>", or -1 when it does not end.
 */
function bilagPdfDictEnd($pdf, $pos) {
	$size = strlen($pdf);
	$depth = 0;
	while ($pos < $size) {
		$pair = substr($pdf, $pos, 2);
		if ($pair === '<<' || $pair === '>>') {
			$depth += ($pair === '<<') ? 1 : -1;
			$pos += 2;
			if ($depth === 0) return $pos;
			continue;
		}
		if ($pdf[$pos] === '(') {
			$nested = 0;
			for (; $pos < $size; $pos++) {
				if ($pdf[$pos] === '\\') {
					$pos++;
				} elseif ($pdf[$pos] === '(') {
					$nested++;
				} elseif ($pdf[$pos] === ')' && --$nested === 0) {
					break;
				}
			}
		} elseif ($pdf[$pos] === '<') {
			$close = strpos($pdf, '>', $pos);
			if ($close === false) return -1;
			$pos = $close;
		}
		$pos++;
	}
	return -1;
}

/**
 * The value of one key of a pdf dictionary, with a reference ("<n> <gen> R") followed to the object it names (as the
 * table lists it): a number, a name, an array or a dictionary as text.
 *
 * @param string $pdf The whole pdf.
 * @param array<int, array{0: int, 1: int}> $objects Object number => offset and generation, from the table.
 * @param string $dict The dictionary's text.
 * @param string $key The key without its slash, e.g. "Length".
 * @return string The value, trimmed; '' when the key is missing or its reference leads nowhere.
 */
function bilagPdfDictValue($pdf, array $objects, $dict, $key) {
	if (!preg_match('#/' . preg_quote($key, '#') . '(?![A-Za-z0-9])\s*#', (string) $dict, $match, PREG_OFFSET_CAPTURE)) return '';
	$pos = $match[0][1] + strlen($match[0][0]);
	if (preg_match('#\G(\d+)\s+(\d+)\s+R(?![A-Za-z])#', $dict, $ref, 0, $pos)) {
		$text = trim(bilagPdfObject($pdf, $objects, (int) $ref[1], (int) $ref[2]));
		if (substr($text, 0, 2) !== '<<') return $text;
		$end = bilagPdfDictEnd($text, 0);
		return ($end < 0) ? '' : substr($text, 0, $end);
	}
	if (substr($dict, $pos, 2) === '<<') {
		$end = bilagPdfDictEnd($dict, $pos);
		return ($end < 0) ? '' : substr($dict, $pos, $end - $pos);
	}
	if (preg_match('#\G(\[[^\]]*\]|/[^\s/<>\[\]()]+|[-+]?\d+(?:\.\d+)?|true|false)#', $dict, $value, 0, $pos)) return $value[1];
	return '';
}

/**
 * Decodes one stream's data through its filters, to the end (SST-1085). Only the filters convert writes are read:
 * ASCII85Decode (first), FlateDecode or DCTDecode (last, DCT only for an image); /DecodeParms, an external file (/F)
 * and any other filter are not trusted. Flate must reach the end of its zlib stream, whose checksum then covers every
 * byte, with no byte left over (bilagFlateLength()).
 *
 * @param string $pdf The whole pdf.
 * @param array<int, array{0: int, 1: int}> $objects Object number => offset and generation, from the table.
 * @param string $dict The stream's dictionary.
 * @param string $data The stream's bytes.
 * @param int $keep Up to how many decoded bytes to return (0 = none, only the length); more than that is not trusted.
 * @return array{0: int, 1: string|null, 2: string}|null The decoded length, the decoded bytes (null when not kept, or
 *         for DCT the JPEG data itself) and the last filter ('' for none), or null when the data does not decode whole.
 */
function bilagPdfStreamData($pdf, array $objects, $dict, $data, $keep) {
	if (preg_match('#/(DecodeParms|DP|F|FFilter|FDecodeParms)(?![A-Za-z0-9])#', $dict)) return null;
	$filter = bilagPdfDictValue($pdf, $objects, $dict, 'Filter');
	if (preg_match('#/(?:Filter)(?![A-Za-z0-9])#', $dict) && $filter === '') return null;
	preg_match_all('#/([A-Za-z0-9]+)#', $filter, $names);
	$filters = $names[1];
	if (trim(preg_replace('#/[A-Za-z0-9]+#', '', trim($filter, '[]'))) !== '' || count($filters) > 2) return null;
	if ($filters && $filters[0] === 'ASCII85Decode') {
		$data = bilagAscii85($data);
		if ($data === null) return null;
		array_shift($filters);
	}
	if (!$filters) return ($keep > 0 && strlen($data) > $keep) ? null : array(strlen($data), ($keep > 0) ? $data : null, '');
	if (count($filters) > 1) return null;
	if ($filters[0] === 'DCTDecode') return array(strlen($data), $data, 'DCTDecode');
	if ($filters[0] !== 'FlateDecode') return null;
	$flate = bilagFlateLength($data, $keep);
	return ($flate === null) ? null : array($flate[0], $flate[1], 'FlateDecode');
}

/**
 * Whether one image stream of a pdf holds a whole image (SST-1085): /Width and /Height (1 to 65535), 8 bits per
 * component for JPEG (1, 2, 4, 8 or 16 otherwise) and a colour space whose number of components is known (DeviceGray,
 * DeviceRGB, DeviceCMYK, or ICCBased with /N 1, 3 or 4). JPEG data must decode to its last block (bilagJpegComplete());
 * other data must decode to exactly height rows of width x components x bits. Entries that can hide or flatten an image
 * convert does not write are not trusted (round 5): /ImageMask, a colour-key or stencil /Mask, optional content (/OC),
 * /Alternates, and a /Decode other than [0 1] or [1 0] per component (/SMask, convert's alpha, is checked as an image).
 *
 * @param string $pdf The whole pdf.
 * @param array<int, array{0: int, 1: int}> $objects Object number => offset and generation, from the table.
 * @param string $dict The image's dictionary.
 * @param string $data The image's stream bytes.
 * @return bool True when the image data is whole.
 */
function bilagPdfImageComplete($pdf, array $objects, $dict, $data) {
	$width = bilagPdfDictValue($pdf, $objects, $dict, 'Width');
	$height = bilagPdfDictValue($pdf, $objects, $dict, 'Height');
	if (!preg_match('/^\d{1,5}$/', $width) || !preg_match('/^\d{1,5}$/', $height) || (int) $width < 1 || (int) $height < 1 || (int) $width > 65535 || (int) $height > 65535) return false;
	if (preg_match('#/(ImageMask|Mask|OC|Alternates)(?![A-Za-z0-9])#', $dict)) return false;
	$bits = bilagPdfDictValue($pdf, $objects, $dict, 'BitsPerComponent');
	$components = bilagPdfComponents($pdf, $objects, bilagPdfDictValue($pdf, $objects, $dict, 'ColorSpace'));
	if ($components < 1 || !in_array($bits, array('1', '2', '4', '8', '16'), true)) return false;
	if (preg_match('#/Decode(?![A-Za-z0-9])#', $dict)) {
		$decode = bilagPdfDictValue($pdf, $objects, $dict, 'Decode');
		if (!preg_match('#^\[\s*((?:[01](?:\.0*)?\s*)*)\]$#', $decode, $pairs)) return false;
		$values = preg_split('/\s+/', trim($pairs[1]));
		if (count($values) !== 2 * $components) return false;
		for ($i = 0; $i < count($values); $i += 2) {
			if ((float) $values[$i] == (float) $values[$i + 1]) return false;
		}
	}
	$decoded = bilagPdfStreamData($pdf, $objects, $dict, $data, 0);
	if ($decoded === null) return false;
	if ($decoded[2] === 'DCTDecode') return $bits === '8' && bilagJpegComplete($decoded[1], (int) $width, (int) $height, $components);
	return $decoded[0] === (int) $height * intdiv((int) $width * $components * (int) $bits + 7, 8);
}

/**
 * The number of colour components of a pdf colour space convert writes: DeviceGray 1, DeviceRGB 3, DeviceCMYK 4, or
 * [/ICCBased <profile>] with the profile stream's /N (1, 3 or 4). The profile itself is checked with the other streams.
 *
 * @param string $pdf The whole pdf.
 * @param array<int, array{0: int, 1: int}> $objects Object number => offset and generation, from the table.
 * @param string $space The colour space (bilagPdfDictValue()).
 * @return int The components, or 0 for a colour space that is not trusted (Indexed, Separation, a pattern ...).
 */
function bilagPdfComponents($pdf, array $objects, $space) {
	$device = array('/DeviceGray' => 1, '/DeviceRGB' => 3, '/DeviceCMYK' => 4);
	if (isset($device[$space])) return $device[$space];
	if (!preg_match('#^\[\s*/ICCBased\s+(\d+)\s+(\d+)\s+R\s*\]$#', $space, $ref)) return 0;
	$profile = bilagPdfStream($pdf, $objects, (int) $ref[1], (int) $ref[2]);
	if ($profile === null || $profile['data'] === null) return 0;
	$count = bilagPdfDictValue($pdf, $objects, $profile['dict'], 'N');
	return in_array($count, array('1', '3', '4'), true) ? (int) $count : 0;
}

/**
 * Inflates zlib data to its end, in steps of 4 kB so a large image is counted rather than held (SST-1085). The data is
 * whole only when inflate reaches the end of the zlib stream (its Adler-32 checksum over every decoded byte then
 * matches) and has read every byte given. inflate's own warning about broken data is answered here (the data is not
 * whole); every other warning goes on to the error handler that was there before (or PHP's own).
 *
 * @param string $data The zlib data.
 * @param int $keep Up to how many decoded bytes to return (0 = none); more than that is not trusted.
 * @return array{0: int, 1: string|null}|null The decoded length and, when kept, the bytes; null when not whole.
 */
function bilagFlateLength($data, $keep) {
	if (!function_exists('inflate_init') || $data === '') return null;
	$context = inflate_init(ZLIB_ENCODING_DEFLATE);
	if ($context === false) return null;
	$broken = false;
	$previous = null;
	$previous = set_error_handler(function ($errno, $message, $file = '', $line = 0) use (&$broken, &$previous) {
		if (strncmp((string) $message, 'inflate_add(): ', 15) === 0) {
			$broken = true;
			return true;
		}
		return is_callable($previous) ? (bool) call_user_func($previous, $errno, $message, $file, $line) : false;
	});
	$length = 0;
	$kept = '';
	$size = strlen($data);
	try {
		for ($at = 0; $at < $size && !$broken; $at += 4096) {
			$out = inflate_add($context, substr($data, $at, 4096), ($at + 4096 >= $size) ? ZLIB_FINISH : ZLIB_SYNC_FLUSH);
			if ($out === false) break;
			$length += strlen($out);
			if ($keep > 0) $kept .= $out;
			if (($keep > 0 && strlen($kept) > $keep) || inflate_get_status($context) === ZLIB_STREAM_END) break;
		}
	} finally {
		restore_error_handler();
	}
	if ($broken || ($keep > 0 && strlen($kept) > $keep) || inflate_get_status($context) !== ZLIB_STREAM_END || inflate_get_read_len($context) !== $size) return null;
	return array($length, ($keep > 0) ? $kept : null);
}

/**
 * Decodes ASCII85 data (the filter convert uses for an ICC profile): groups of five characters ! to u, z for four zero
 * bytes, white space ignored, ending with ~>.
 *
 * @param string $data The encoded data.
 * @return string|null The bytes, or null when the data is not whole ASCII85.
 */
function bilagAscii85($data) {
	$data = (string) preg_replace('/\s+/', '', (string) $data);
	if (substr($data, -2) !== '~>') return null;
	$data = substr($data, (strncmp($data, '<~', 2) === 0) ? 2 : 0, -2);
	$out = '';
	$group = array();
	$size = strlen($data);
	for ($i = 0; $i <= $size; $i++) {
		if ($i === $size) {
			if (count($group) === 1) return null;
			if (!$group) break;
			$missing = 5 - count($group);
			$group = array_pad($group, 5, 84);
		} elseif ($data[$i] === 'z' && !$group) {
			$out .= "\0\0\0\0";
			continue;
		} else {
			$value = ord($data[$i]) - 33;
			if ($value < 0 || $value > 84) return null;
			$group[] = $value;
			$missing = 0;
		}
		if (count($group) < 5) continue;
		$number = (((($group[0] * 85 + $group[1]) * 85 + $group[2]) * 85 + $group[3]) * 85) + $group[4];
		if ($number > 0xFFFFFFFF) return null;
		$out .= substr(pack('N', $number), 0, 4 - $missing);
		$group = array();
	}
	return $out;
}

/**
 * Whether JPEG data (a pdf's DCTDecode image) decodes to its last block (SST-1085): SOI, quantisation and Huffman
 * tables, one baseline frame (SOF0 or SOF1, 8 bits) with the image's width, height and components, one scan that holds
 * every component, then the entropy-coded data decoded block by block (every Huffman code must exist and every block must
 * stay inside its 64 coefficients) for all MCUs, with each restart marker where DRI puts it, and EOI as the last bytes.
 * Data that stops early, or reaches a marker before the last block, is not whole. A progressive, lossless or arithmetic
 * coded JPEG is not read, so it is not trusted (convert writes baseline JPEG).
 *
 * @param string $jpg The JPEG data.
 * @param int $width The image's /Width.
 * @param int $height The image's /Height.
 * @param int $components The colour space's components.
 * @return bool True when every block decodes and EOI ends the data.
 */
function bilagJpegComplete($jpg, $width, $height, $components) {
	$size = strlen((string) $jpg);
	if ($size < 4 || strncmp($jpg, "\xFF\xD8", 2) !== 0) return false;
	$pos = 2;
	$tables = array(array(), array());
	$quant = $frame = array();
	$interval = 0;
	while ($pos < $size) {
		if ($jpg[$pos] !== "\xFF") return false;
		while ($pos < $size && $jpg[$pos] === "\xFF") $pos++;
		if ($pos + 3 > $size) return false;
		$marker = ord($jpg[$pos]);
		$length = (ord($jpg[$pos + 1]) << 8) | ord($jpg[$pos + 2]);
		if (in_array($marker, array(0x00, 0x01, 0xD8, 0xD9), true) || ($marker >= 0xD0 && $marker <= 0xD7) || $length < 2 || $pos + 1 + $length > $size) return false;
		$segment = substr($jpg, $pos + 3, $length - 2);
		$pos += 1 + $length;
		if ($marker === 0xDB) {
			for ($at = 0; $at < strlen($segment); $at += 1 + ((ord($segment[$at]) >> 4) ? 128 : 64)) {
				if (ord($segment[$at]) >> 4 > 1 || (ord($segment[$at]) & 15) > 3) return false;
				$quant[ord($segment[$at]) & 15] = true;
			}
			if ($at !== strlen($segment)) return false;
		} elseif ($marker === 0xC4) {
			if (!bilagJpegHuffmanTables($segment, $tables)) return false;
		} elseif ($marker === 0xC0 || $marker === 0xC1) {
			if ($frame || strlen($segment) < 6 || ord($segment[0]) !== 8) return false;
			$frame = unpack('nheight/nwidth/Ccount', substr($segment, 1, 5));
			if ($frame['height'] !== $height || $frame['width'] !== $width || $frame['count'] !== $components || strlen($segment) !== 6 + 3 * $components) return false;
			$frame['parts'] = array();
			for ($i = 0; $i < $components; $i++) {
				$h = ord($segment[7 + 3 * $i]) >> 4;
				$v = ord($segment[7 + 3 * $i]) & 15;
				if ($h < 1 || $h > 4 || $v < 1 || $v > 4 || !isset($quant[ord($segment[8 + 3 * $i])]) || isset($frame['parts'][ord($segment[6 + 3 * $i])])) return false;
				$frame['parts'][ord($segment[6 + 3 * $i])] = array($h, $v);
			}
		} elseif ($marker === 0xDD) {
			if (strlen($segment) !== 2) return false;
			$interval = (ord($segment[0]) << 8) | ord($segment[1]);
		} elseif ($marker === 0xDA) {
			return bilagJpegScan($jpg, $pos, $segment, $frame, $tables, $interval);
		} elseif (($marker >= 0xC2 && $marker <= 0xCF) || $marker === 0xDC) {
			return false;
		}
	}
	return false;
}

/**
 * Reads one DHT segment of a JPEG into canonical Huffman tables (as in ITU T.81 F.2.2.3): for each code length the
 * largest code, the smallest code and where its values start, and a lookup of the next 8 bits for the codes up to 8 bits
 * long (len 0 = a longer code).
 *
 * @param string $segment The segment without marker and length.
 * @param array<int, array<int, array{max: int[], min: int[], first: int[], values: int[], len: int[], val: int[]}>> $tables DC (0) and AC (1)
 *        tables by id; gets the tables of this segment.
 * @return bool False when the segment is not a set of valid tables.
 */
function bilagJpegHuffmanTables($segment, array &$tables) {
	$at = 0;
	$size = strlen($segment);
	while ($at < $size) {
		if ($at + 17 > $size || ord($segment[$at]) >> 4 > 1 || (ord($segment[$at]) & 15) > 3) return false;
		$class = ord($segment[$at]) >> 4;
		$id = ord($segment[$at]) & 15;
		$counts = array_values(unpack('C16', substr($segment, $at + 1, 16)));
		$total = array_sum($counts);
		if ($total < 1 || $total > 256 || $at + 17 + $total > $size) return false;
		$table = array('max' => array(), 'min' => array(), 'first' => array(), 'values' => array_values(unpack("C$total", substr($segment, $at + 17, $total))));
		$code = $index = 0;
		for ($bits = 1; $bits <= 16; $bits++) {
			$table['first'][$bits] = $index;
			$table['min'][$bits] = $code;
			$code += $counts[$bits - 1];
			$index += $counts[$bits - 1];
			if ($code > (1 << $bits)) return false;
			$table['max'][$bits] = $counts[$bits - 1] ? $code - 1 : -1;
			$code <<= 1;
		}
		$table['len'] = $table['val'] = array_fill(0, 256, 0);
		for ($bits = 1; $bits <= 8; $bits++) {
			for ($i = 0; $i < $counts[$bits - 1]; $i++) {
				$first = ($table['min'][$bits] + $i) << (8 - $bits);
				for ($fill = 0; $fill < (1 << (8 - $bits)); $fill++) {
					$table['len'][$first + $fill] = $bits;
					$table['val'][$first + $fill] = $table['values'][$table['first'][$bits] + $i];
				}
			}
		}
		$tables[$class][$id] = $table;
		$at += 17 + $total;
	}
	return true;
}

/**
 * Decodes the entropy-coded data of a baseline JPEG's one scan (see bilagJpegComplete()). The data after SOS must hold
 * exactly the restart markers RST0-7 in turn that DRI asks for and end with EOI as its last two bytes; no other marker.
 * Each restart interval (the whole scan without DRI) is decoded on its own, with the stuffed 0x00 after a 0xFF data byte
 * removed: every block of each of its MCUs (Huffman DC size and its bits, then AC run and size codes to the end of block
 * or coefficient 63), and the blocks must use up its bytes, the last one only partly (padding).
 *
 * @param string $jpg The JPEG data.
 * @param int $pos Where the entropy-coded data starts (after the SOS segment).
 * @param string $segment The SOS segment without marker and length.
 * @param array{height: int, width: int, count: int, parts: array<int, array{0: int, 1: int}>} $frame The frame (SOF).
 * @param array<int, array<int, array{max: int[], min: int[], first: int[], values: int[], len: int[], val: int[]}>> $tables The Huffman tables.
 * @param int $interval MCUs between restart markers (0 = none).
 * @return bool True when every block decodes, the data is used up and EOI ends it.
 */
function bilagJpegScan($jpg, $pos, $segment, array $frame, array $tables, $interval) {
	if (!$frame || strlen($segment) !== 4 + 2 * $frame['count'] || ord($segment[0]) !== $frame['count'] || substr($segment, -3) !== "\x00\x3F\x00") return false;
	$blocks = $seen = array();
	for ($i = 0; $i < $frame['count']; $i++) {
		$id = ord($segment[1 + 2 * $i]);
		$dc = ord($segment[2 + 2 * $i]) >> 4;
		$ac = ord($segment[2 + 2 * $i]) & 15;
		if (!isset($frame['parts'][$id]) || isset($seen[$id]) || !isset($tables[0][$dc]) || !isset($tables[1][$ac])) return false;
		$seen[$id] = true;
		$repeat = ($frame['count'] === 1) ? 1 : $frame['parts'][$id][0] * $frame['parts'][$id][1];
		for ($j = 0; $j < $repeat; $j++) {
			$blocks[] = array($tables[0][$dc], $tables[1][$ac]);
		}
	}
	if ($frame['count'] === 1) {
		$mcus = intdiv($frame['width'] + 7, 8) * intdiv($frame['height'] + 7, 8);
	} else {
		$maxH = max(array_column($frame['parts'], 0));
		$maxV = max(array_column($frame['parts'], 1));
		$mcus = intdiv($frame['width'] + 8 * $maxH - 1, 8 * $maxH) * intdiv($frame['height'] + 8 * $maxV - 1, 8 * $maxV);
	}
	$intervals = ($interval > 0) ? intdiv($mcus + $interval - 1, $interval) : 1;
	$scan = substr($jpg, $pos);
	preg_match_all('/\xFF+([\x01-\xFE])/', $scan, $markers, PREG_OFFSET_CAPTURE);
	if (count($markers[0]) !== $intervals) return false;
	$from = 0;
	foreach ($markers[0] as $number => $marker) {
		$last = ($number === $intervals - 1);
		$expected = $last ? "\xD9" : chr(0xD0 + $number % 8);
		if ($markers[1][$number][0] !== $expected || ($last && $marker[1] + strlen($marker[0]) !== strlen($scan))) return false;
		$count = ($last) ? $mcus - $number * $interval : $interval;
		$data = str_replace("\xFF\x00", "\xFF", substr($scan, $from, $marker[1] - $from));
		if (!bilagJpegInterval($data, $blocks, $count)) return false;
		$from = $marker[1] + strlen($marker[0]);
	}
	return true;
}

/**
 * Decodes the blocks of $count MCUs from one restart interval of a baseline JPEG scan (stuffing already removed). A
 * Huffman code of up to 8 bits is found with the table's 256-entry lookup, a longer one by its length (ITU T.81 F.2.2.3).
 * Bits past the end read as 1 only so the loop can finish; the blocks must then not have needed them, and they must
 * end in the data's last byte.
 *
 * @param string $data The interval's entropy-coded bytes.
 * @param array<int, array{0: array, 1: array}> $blocks The DC and AC table of each block of an MCU, in order.
 * @param int $count How many MCUs the interval holds.
 * @return bool True when every block decodes and uses up the data.
 */
function bilagJpegInterval($data, array $blocks, $count) {
	$size = strlen($data);
	$pos = $bits = $buffer = 0;
	for ($mcu = 0; $mcu < $count; $mcu++) {
		foreach ($blocks as $block) {
			$table = $block[0];
			for ($k = 0; $k < 64;) {
				while ($bits <= 24) {
					$buffer = (($buffer << 8) | (($pos < $size) ? ord($data[$pos]) : 0xFF)) & 0xFFFFFFFF;
					$pos++;
					$bits += 8;
				}
				$peek = ($buffer >> ($bits - 8)) & 0xFF;
				$length = $table['len'][$peek];
				if ($length > 0) {
					$symbol = $table['val'][$peek];
				} else {
					for ($length = 9; $length <= 16; $length++) {
						$code = ($buffer >> ($bits - $length)) & ((1 << $length) - 1);
						if ($code <= $table['max'][$length]) break;
					}
					if ($length > 16) return false;
					$symbol = $table['values'][$table['first'][$length] + $code - $table['min'][$length]];
				}
				$bits -= $length;
				if ($k === 0) {
					if ($symbol > 11) return false;
					$extra = $symbol;
					$table = $block[1];
					$k = 1;
				} elseif ($symbol === 0) {
					break;
				} elseif ($symbol === 0xF0) {
					$k += 16;
					if ($k > 64) return false;
					continue;
				} else {
					$k += ($symbol >> 4) + 1;
					$extra = $symbol & 15;
					if ($k > 64 || $extra === 0 || $extra > 10) return false;
				}
				while ($bits < $extra) {
					$buffer = (($buffer << 8) | (($pos < $size) ? ord($data[$pos]) : 0xFF)) & 0xFFFFFFFF;
					$pos++;
					$bits += 8;
				}
				$bits -= $extra;
			}
		}
	}
	$used = $pos * 8 - $bits;
	return $used <= $size * 8 && intdiv($used + 7, 8) === $size;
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
