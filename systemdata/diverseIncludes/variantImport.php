<?php
//                ___   _   _   ___  _     ___  _ _
//               / __| / \ | | |   \| |   |   \| / /
//               \__ \/ _ \| |_| |) | | _ | |) |  <
//               |___/_/ \_|___|___/|_||_||___/|_\_\
//
// --- systemdata/diverseIncludes/variantImport.php --- ver 5.1.1 --- 2026-12-25 ---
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
// Copyright (c) 2026-2026 Danosoft ApS
// ----------------------------------------------------------------------
// 20261225 CL/MMR SST-1302 Created. The variant CSV import (types and values) moved here from systemdata/diverse.php.
//                 Diverse.php keeps the permission and CSRF checks, the messages and the redirects.
//                 A line loses the byte order mark Excel's «CSV UTF-8» starts the file with.

/**
 * One line of an import file as the import reads it: without a UTF-8 byte order mark and without surrounding blanks.
 * Excel's «CSV UTF-8» starts the file with the mark; kept, it became part of the first name.
 *
 * @param string $line A line as fgets() returns it.
 * @return string
 */
function variant_import_line($line) {
	return trim(preg_replace('/^\xEF\xBB\xBF/', '', $line));
}

/**
 * A name from an import file in the database's encoding: an ISO-8859-1 file is converted on a UTF-8 installation.
 *
 * @param string $name     The name as read.
 * @param string $dbEncode The installation's $db_encode.
 * @return string
 */
function variant_import_name($name, $dbEncode) {
	if ($dbEncode == "UTF8" && !mb_check_encoding($name, 'UTF-8')) {
		$name = mb_convert_encoding($name, 'UTF-8', 'ISO-8859-1');
	}
	return $name;
}

/**
 * Imports variant types (main categories like Color, Size) from an uploaded file, one name per line
 * (the first field when the line has ;, comma or tab). A name that exists (any case) is skipped.
 *
 * @param array|null $upload   The upload ($_FILES['variant_types_file']), or null.
 * @param string     $dbEncode The installation's $db_encode.
 * @return array{imported:int, skipped:int}
 */
function variant_import_types($upload, $dbEncode) {
	$imported = 0;
	$skipped  = 0;
	if (is_array($upload) && isset($upload['error'], $upload['tmp_name']) && $upload['error'] == 0) {
		if (($handle = fopen($upload['tmp_name'], "r")) !== FALSE) {
			while (($line = fgets($handle)) !== FALSE) {
				$line = variant_import_line($line);
				// Handle both semicolon and comma separated, but expect single column
				$parts = preg_split('/[;,\t]/', $line);
				$variant_name = variant_import_name(trim($parts[0]), $dbEncode);
				if (!empty($variant_name)) {
					// Check if variant already exists
					$escaped_name = db_escape_string($variant_name);
					$existing = db_fetch_array(db_select("SELECT id FROM varianter WHERE LOWER(beskrivelse) = LOWER('$escaped_name')", __FILE__ . " linje " . __LINE__));
					if (!$existing) {
						db_modify("INSERT INTO varianter (beskrivelse) VALUES ('$escaped_name')", __FILE__ . " linje " . __LINE__);
						$imported++;
					} else {
						$skipped++;
					}
				}
			}
			fclose($handle);
		}
	}
	return array('imported' => $imported, 'skipped' => $skipped);
}

/**
 * Imports variant values (like Red, Blue for Color) from an uploaded file, "type;value" per line (; , or tab).
 * A value that exists for its type (any case) is skipped; a type that does not exist is counted as not found.
 *
 * @param array|null $upload   The upload ($_FILES['variant_values_file']), or null.
 * @param string     $dbEncode The installation's $db_encode.
 * @return array{imported:int, skipped:int, not_found:int}
 */
function variant_import_values($upload, $dbEncode) {
	$imported  = 0;
	$skipped   = 0;
	$not_found = 0;
	if (is_array($upload) && isset($upload['error'], $upload['tmp_name']) && $upload['error'] == 0) {
		if (($handle = fopen($upload['tmp_name'], "r")) !== FALSE) {
			while (($line = fgets($handle)) !== FALSE) {
				$line = variant_import_line($line);
				// Expect format: variant_name;value or variant_name,value
				$parts = preg_split('/[;,\t]/', $line, 2);
				if (count($parts) >= 2) {
					$variant_name = variant_import_name(trim($parts[0]), $dbEncode);
					$value_name = variant_import_name(trim($parts[1]), $dbEncode);
					if (!empty($variant_name) && !empty($value_name)) {
						// Find the variant by name
						$escaped_variant = db_escape_string($variant_name);
						$variant = db_fetch_array(db_select("SELECT id FROM varianter WHERE LOWER(beskrivelse) = LOWER('$escaped_variant')", __FILE__ . " linje " . __LINE__));
						if ($variant) {
							$variant_id = $variant['id'];
							$escaped_value = db_escape_string($value_name);
							// Check if value already exists for this variant
							$existing = db_fetch_array(db_select("SELECT id FROM variant_typer WHERE variant_id = '$variant_id' AND LOWER(beskrivelse) = LOWER('$escaped_value')", __FILE__ . " linje " . __LINE__));
							if (!$existing) {
								db_modify("INSERT INTO variant_typer (beskrivelse, variant_id) VALUES ('$escaped_value', '$variant_id')", __FILE__ . " linje " . __LINE__);
								$imported++;
							} else {
								$skipped++;
							}
						} else {
							$not_found++;
						}
					}
				}
			}
			fclose($handle);
		}
	}
	return array('imported' => $imported, 'skipped' => $skipped, 'not_found' => $not_found);
}
