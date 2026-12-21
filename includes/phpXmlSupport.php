<?php
//                ___   _   _   ___  _     ___  _ _
//               / __| / \ | | |   \| |   |   \| / /
//               \__ \/ _ \| |_| |) | | _ | |) |  <
//               |___/_/ \_|___|___/|_||_||___/|_\_\
//
// --- includes/phpXmlSupport.php --- ver 5.1.1 --- 2026-12-21 ---
//                           LICENSE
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
// Copyright (c) 2026 Danosoft ApS
// ----------------------------------------------------------------------
// 20261221 CL/MMR SST-1219 Created: whether this PHP has the XML extension (php-xml: DOMDocument), and the message for the user when it has not.
//                 The SAF-T exports and the VAT report's SKAT preview check it before they build XML, so a server without php-xml gives a message instead of a fatal "Class not found".

if (!function_exists('phpXmlSupported')) {
	/**
	 * Whether this PHP can build and read XML with DOMDocument. DOMDocument and DOMAttr come from PHP's XML
	 * extension (the php-xml package on Debian/Ubuntu); without it, new DOMDocument() is a fatal "Class not found".
	 * A callable in $GLOBALS['phpXmlSupportedOverride'] (returning bool) replaces the check in tests.
	 *
	 * @return bool
	 */
	function phpXmlSupported() {
		$override = $GLOBALS['phpXmlSupportedOverride'] ?? null;
		if (is_callable($override)) {
			return (bool)call_user_func($override);
		}
		return class_exists('DOMDocument', false) && class_exists('DOMAttr', false);
	}
}

if (!function_exists('phpXmlMissingAlert')) {
	/**
	 * Logs that an XML file cannot be made because PHP lacks the XML extension, and returns the script that tells the user.
	 *
	 * The message and the address are JSON-encoded with every non-ASCII character escaped, so the alert reads the
	 * same whatever the page's character set is.
	 *
	 * @param string $logSubject What could not be made, for the PHP error log (e.g. 'SAF-T Financial').
	 * @param string $message The text for the user, as UTF-8.
	 * @param string|null $redirectUrl The page to go to after the message, or null to stay on the current page.
	 * @return string A <script> block that shows the message (and redirects).
	 */
	function phpXmlMissingAlert($logSubject, $message, $redirectUrl = null) {
		error_log("$logSubject cannot be created: PHP's XML extension (DOMDocument, package php-xml) is not loaded");
		$flags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE;
		$script = 'alert(' . json_encode((string)$message, $flags) . ');';
		if ($redirectUrl !== null) {
			$script .= ' location.replace(' . json_encode((string)$redirectUrl, $flags) . ');';
		}
		return "<script>$script</script>";
	}
}
