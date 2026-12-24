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
// 20261219 CL/MMR SST-1130 A stored attachment's name carries a tag of its original name (bilagStoredName()), and bilagStoredFile() finds exactly the file stored for a name: by tag, else the old single file <prefix><id> for the entry's first name, else an untagged file from 13/2 when the match is certain.
//                 Uploads of one name are ordered by time and microseconds, placed after an existing file of that name when needed; a listed name is not added again (bilagAddDocumentName()).
//                 bilagAttachmentFolder() and bilagAttachmentType() serve vis_bilag.php's opening of a file, and bilagRetireStoredFiles() takes a deleted name's files out of use.
//                 bilagPinStoredFiles() tags the files the entry's names certainly own before an upload or a Delete, so neither can move a file to another name.
// 20261224 CL/MMR SST-1130 Before an upload or Delete, an old single or untagged file that no name certainly owns is set aside (.uafklaret-<time>, bytes kept), so a lost file's name never inherits another name's file.
//                 The pins, the set-asides and the retirement of a deleted name's files are each done as one step (bilagRenameAll()): a rename that fails undoes the others and returns false.
//                 A stored replacement takes the older files of its name out of use (bilagSupersedeStoredFiles(), .erstattet-<time>), and bilagPinStoredFiles() refuses a folder that cannot be written.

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
 * extension gets .pdf, and an image (bmp, jpg, jpeg, png, tif, tiff) is shrunk with mogrify when over 500 kB and
 * converted with convert; the pdf replaces the image when it exists and is over 10 bytes, otherwise it is removed.
 * The tools get an argument list (bilagRunProgram()), never a command line. A step that would give the file the base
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
	if (strtolower($ext) != 'pdf' && in_array(strtolower($ext), array('bmp', 'jpg', 'jpeg', 'png', 'tif', 'tiff')) && !bilagPoolEntryExists("$poolDir/$newName") && !bilagPoolDescTaken($poolDir, $name, $newName)) {
		$size = filesize("$poolDir/$name");
		if ($size > 500000) bilagRunProgram(array("$execPath/mogrify", '-resize', round(50000000 / $size, 0) . '%', "$poolDir/$name"));
		bilagRunProgram(array("$execPath/convert", "$poolDir/$name", "$poolDir/$newName"));
		clearstatcache();
		if (file_exists("$poolDir/$newName")) {
			if (filesize("$poolDir/$newName") > 10) {
				unlink("$poolDir/$name");
				$name = $newName;
			} else unlink("$poolDir/$newName");
		}
	}
	return array($name, ($name !== $shown) ? 1 : 0);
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

/**
 * The name an attachment is stored under in the voucher folder: <prefix><id>_<time>_<n>_<tag>, where the tag is the
 * first 16 hex digits of sha1(original name), so the shown name leads to exactly this file (SST-1130). Files stored
 * from 13/2 until this change have no tag (<prefix><id>_<time>_<n>), and older ones are named <prefix><id>.
 *
 * <time> and <n> (the microseconds) order the uploads of one name: when $folder already holds a file of this entry
 * with the same tag at the same or a later point, the new name is placed right after it, so the newest upload of a
 * name is always the one bilagStoredFile() opens, also for two uploads in the same second.
 *
 * @param string $prefix "bilag_" (kassekladde, ordrer) or "doc_" (historik).
 * @param int $id The entry's id (kassekladde, ordrer or historik).
 * @param string $originalName The name the entry's dokument lists.
 * @param string $folder The entry's voucher folder ('' when unknown: then only the clock orders the uploads).
 * @return string The stored name.
 */
function bilagStoredName($prefix, $id, $originalName, $folder = '') {
	$stem = $prefix . (int) $id;
	$tag = substr(sha1((string) $originalName), 0, 16);
	list($micro, $seconds) = explode(' ', microtime());
	$point = array((int) $seconds, min(999999, (int) round((float) $micro * 1000000)));
	foreach (($folder !== '' && is_dir($folder)) ? (scandir($folder) ?: array()) : array() as $entry) {
		if (!preg_match('/^' . preg_quote($stem, '/') . '_(\d+)_(\d+)_' . $tag . '$/', $entry, $m)) continue;
		$stored = array((int) $m[1], (int) $m[2]);
		if ($stored >= $point) $point = array($stored[0], $stored[1] + 1);
	}
	return $stem . '_' . $point[0] . '_' . $point[1] . '_' . $tag;
}

/**
 * Gives every file that one of the entry's names certainly owns the tag of that name (SST-1130), before the entry's
 * names or files change (an upload, a Delete): the old single <prefix><id> of the first name and an untagged file
 * from 13/2 that bilagStoredFile() matches with certainty are renamed to <prefix><id>_<time>_<n>_<tag>, keeping their
 * time and number (the old single file takes its modification time and 0). Afterwards a new file or a removed name
 * cannot move another name's file to a different name. A file that cannot be told apart is not guessed.
 *
 * An old single or untagged file that no name owns (it could not be told apart, or its name is gone) gets
 * «.uafklaret-<time>» added: the bytes stay in the folder, but it is never handed to a name later, also not when the
 * change makes the count of untagged files and open names match again (a.pdf|b.pdf with b's file lost: deleting or
 * replacing a.pdf must not make b.pdf open A's file).
 *
 * Everything is worked out first, then renamed. When the folder is there but cannot be written, or a rename fails (a
 * target name that is already there), the renames already made are undone and the result is false: the caller must
 * then leave the entry's names and files as they are, because the next change could otherwise hand a file to another
 * name. A folder that is not there yet has nothing to rename.
 *
 * @param string $folder The entry's voucher folder.
 * @param string $prefix "bilag_" or "doc_".
 * @param int $id The entry's id.
 * @param string[] $names The entry's names as its dokument lists them now.
 * @return int|false How many files got a tag, or false when the folder could not be changed (nothing is changed).
 */
function bilagPinStoredFiles($folder, $prefix, $id, array $names) {
	if (is_dir($folder) && !is_writable($folder)) return false;
	$stem = $prefix . (int) $id;
	$plan = array();
	foreach ($names as $name) {
		if (trim((string) $name) === '') continue;
		$file = bilagStoredFile($folder, $prefix, $id, $names, $name);
		if ($file === '' || isset($plan[$file])) continue;
		$base = basename($file);
		if ($base === $stem) {
			$point = array((int) filemtime($file), 0);
		} elseif (preg_match('/^' . preg_quote($stem, '/') . '_(\d+)_(\d+)$/', $base, $m)) {
			$point = array((int) $m[1], (int) $m[2]);
		} else {
			continue;
		}
		$plan[$file] = "$folder/{$stem}_{$point[0]}_{$point[1]}_" . substr(sha1((string) $name), 0, 16);
	}
	$pinned = count($plan);
	// Every other old single or untagged file is owned by no name: it is set aside, never matched again.
	foreach (is_dir($folder) ? (scandir($folder) ?: array()) : array() as $entry) {
		if ($entry !== $stem && !preg_match('/^' . preg_quote($stem, '/') . '_\d+_\d+$/', $entry)) continue;
		$file = bilagFileInFolder($folder, $entry);
		if ($file === '' || isset($plan[$file])) continue;
		$plan[$file] = $file . '.uafklaret-' . date('YmdHis') . '-' . bin2hex(random_bytes(3));
	}
	return bilagRenameAll($plan) ? $pinned : false;
}

/**
 * Takes the older files of a name out of use once a new file of that name is stored (SST-1130): every file tagged with
 * the name, except the new one, gets «.erstattet-<time>» added (bytes kept). So a replaced version never opens again,
 * also not when the new file is lost later: the name then says that its file is missing.
 *
 * @param string $folder The entry's voucher folder.
 * @param string $prefix "bilag_" or "doc_".
 * @param int $id The entry's id.
 * @param string $name The name that got a new file.
 * @param string $keep The new file's path.
 * @return bool False when the older files could not be renamed (then none is, see bilagRenameAll()).
 */
function bilagSupersedeStoredFiles($folder, $prefix, $id, $name, $keep) {
	$tag = substr(sha1((string) $name), 0, 16);
	$plan = array();
	foreach (is_dir($folder) ? (scandir($folder) ?: array()) : array() as $entry) {
		if (!preg_match('/^' . preg_quote($prefix . (int) $id, '/') . '_\d+_\d+_' . $tag . '$/', $entry)) continue;
		$path = bilagFileInFolder($folder, $entry);
		if ($path === '' || $path === bilagFileInFolder($folder, basename($keep))) continue;
		$plan[$path] = $path . '.erstattet-' . date('YmdHis') . '-' . bin2hex(random_bytes(3));
	}
	return bilagRenameAll($plan);
}

/**
 * Renames files within their folder as one step (SST-1130): when one rename fails, its target name is already there or
 * the folder cannot be written, the renames made so far are undone, so the folder is left as it was.
 *
 * @param array<string, string> $plan Each file's path and its new path.
 * @return bool True when every file was renamed.
 */
function bilagRenameAll(array $plan) {
	$done = array();
	foreach ($plan as $from => $to) {
		if (bilagPoolEntryExists($to) || !is_writable(dirname($from)) || !rename($from, $to)) {
			foreach (array_reverse($done, true) as $doneFrom => $doneTo) {
				rename($doneTo, $doneFrom);
			}
			return false;
		}
		$done[$from] = $to;
	}
	return true;
}

/**
 * An entry's dokument with one more attachment name: a name the entry already lists is not added again (the new
 * upload replaces it, as the newest file of a name is the one that opens), so every listed name is one attachment.
 *
 * @param mixed $dokument The entry's dokument (names separated by |).
 * @param string $name The uploaded file's name.
 * @return string The dokument to store.
 */
function bilagAddDocumentName($dokument, $name) {
	$dokument = (string) $dokument;
	if (in_array((string) $name, explode('|', $dokument), true)) return $dokument;
	return (trim($dokument) !== '') ? "$dokument|$name" : (string) $name;
}

/**
 * The voucher folder of an entry's attachments in own storage and the prefix of its stored names (SST-1130).
 *
 * @param string $nfsMappe The storage folder's name ("documents", "owncloud" or "bilag").
 * @param string $db The regnskab.
 * @param string $kilde "kassekladde", "ordrer" or "historik".
 * @param int $kildeId The journal (kassekladde) or the account (historik); not used for ordrer.
 * @return array{0: string, 1: string} The folder ("../<nfs>/<db>/<bilag|dokumenter>/<sub>") and the prefix.
 */
function bilagAttachmentFolder($nfsMappe, $db, $kilde, $kildeId) {
	if ($kilde === 'kassekladde') return array("../$nfsMappe/$db/bilag/kladde_" . (int) $kildeId, 'bilag_');
	if ($kilde === 'ordrer') return array("../$nfsMappe/$db/bilag/ordrer", 'bilag_');
	return array("../$nfsMappe/$db/dokumenter/debitor_" . (int) $kildeId, 'doc_');
}

/**
 * How an attachment is sent to the browser: shown in the browser (inline) only for pdf, plain text and the common
 * picture types, with their own content type; anything else (html, svg, office files …) is sent for download, so a
 * stored file never runs as a page of Saldi.
 *
 * @param string $name The attachment's name.
 * @return array{0: string, 1: string} The content type and "inline" or "attachment".
 */
function bilagAttachmentType($name) {
	$types = array('pdf' => 'application/pdf', 'txt' => 'text/plain', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'bmp' => 'image/bmp', 'tif' => 'image/tiff', 'tiff' => 'image/tiff');
	$ext = strtolower(pathinfo((string) $name, PATHINFO_EXTENSION));
	return isset($types[$ext]) ? array($types[$ext], 'inline') : array('application/octet-stream', 'attachment');
}

/**
 * Takes the file an attachment name opens out of use when the name is deleted from the entry (SST-1130): the file
 * bilagStoredFile() finds for it (also the old single <prefix><id> of the first name) and every other file tagged with
 * that name get «.slettet-<time>» added. The bytes stay in the folder, but no name of the entry leads to them again,
 * so a later first name never inherits the deleted name's old file.
 *
 * @param string $folder The entry's voucher folder.
 * @param string $prefix "bilag_" or "doc_".
 * @param int $id The entry's id.
 * @param string[] $names The entry's names before the deletion.
 * @param string $name The deleted name.
 * @return int|false How many files were taken out of use, or false when the folder could not be changed (then
 *                   nothing is changed, see bilagRenameAll()).
 */
function bilagRetireStoredFiles($folder, $prefix, $id, array $names, $name) {
	$files = array();
	$found = bilagStoredFile($folder, $prefix, $id, $names, $name);
	if ($found !== '') $files[] = $found;
	$tag = substr(sha1((string) $name), 0, 16);
	foreach (is_dir($folder) ? (scandir($folder) ?: array()) : array() as $entry) {
		if (!preg_match('/^' . preg_quote($prefix . (int) $id, '/') . '_\d+_\d+_' . $tag . '$/', $entry)) continue;
		$path = bilagFileInFolder($folder, $entry);
		if ($path !== '' && !in_array($path, $files, true)) $files[] = $path;
	}
	$plan = array();
	foreach ($files as $file) {
		$plan[$file] = $file . '.slettet-' . date('YmdHis') . '-' . bin2hex(random_bytes(3));
	}
	return bilagRenameAll($plan) ? count($plan) : false;
}

/**
 * The stored file that belongs to one of an entry's attachment names (SST-1130).
 *
 * In this order: the newest file tagged with the name (bilagStoredName()); the old single file <prefix><id>, which
 * belongs to the entry's first name (it was the only file before 13/2); an untagged file from 13/2 on, matched to the
 * names that have neither, in the order they were added, but only when that match is certain (one name and one file,
 * or as many files as names with a different second each). Anything else is not guessed.
 *
 * @param string $folder The entry's voucher folder, e.g. "../documents/<db>/dokumenter/debitor_<konto id>".
 * @param string $prefix "bilag_" (kassekladde, ordrer) or "doc_" (historik).
 * @param int $id The entry's id.
 * @param string[] $names The entry's names as its dokument lists them (split on |), in order.
 * @param string $name The name to find.
 * @return string The file's path, or '' when it is not there or cannot be told apart.
 */
function bilagStoredFile($folder, $prefix, $id, array $names, $name) {
	$name = (string) $name;
	$names = array_values(array_filter(array_map('strval', $names), function ($n) {
		return trim($n) !== '';
	}));
	if (trim($name) === '' || !in_array($name, $names, true) || !is_dir($folder)) return '';
	$stem = $prefix . (int) $id;
	$tagged = array();
	$untagged = array();
	foreach (scandir($folder) ?: array() as $entry) {
		if (!preg_match('/^' . preg_quote($stem, '/') . '_(\d+)_(\d+)(?:_([0-9a-f]{16}))?$/', $entry, $m)) continue;
		if (bilagFileInFolder($folder, $entry) === '') continue;
		if (isset($m[3])) $tagged[$m[3]][] = array((int) $m[1], (int) $m[2], $entry);
		else $untagged[] = array((int) $m[1], (int) $m[2], $entry);
	}
	$tag = substr(sha1($name), 0, 16);
	if (isset($tagged[$tag])) {
		rsort($tagged[$tag]);
		return bilagFileInFolder($folder, $tagged[$tag][0][2]);
	}
	$legacy = bilagFileInFolder($folder, $stem);
	if ($legacy !== '' && $name === $names[0]) return $legacy;
	// The names still without a file, in the order they were added; the old single file has the first name.
	$open = array();
	foreach ($names as $i => $n) {
		if (($legacy !== '' && $i === 0) || isset($tagged[substr(sha1($n), 0, 16)]) || in_array($n, $open, true)) continue;
		$open[] = $n;
	}
	$position = array_search($name, $open, true);
	if ($position === false || count($untagged) !== count($open)) return '';
	sort($untagged);
	$seconds = array_map(function ($file) {
		return $file[0];
	}, $untagged);
	if (count($untagged) > 1 && count(array_unique($seconds)) !== count($untagged)) return '';
	return bilagFileInFolder($folder, $untagged[$position][2]);
}
