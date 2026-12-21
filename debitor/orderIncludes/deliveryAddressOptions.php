<?php
//                ___   _   _   ___  _     ___  _ _
//               / __| / \ | | |   \| |   |   \| / /
//               \__ \/ _ \| |_| |) | | _ | |) |  <
//               |___/_/ \_|___|___/|_||_||___/|_\_\
//
// --- debitor/orderIncludes/deliveryAddressOptions.php --- ver 5.1.1 --- 2026-12-21 ---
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
// but WITHOUT ANY KIND OF CLAIM OR WARRANTY. See
// GNU General Public License for more details.
//
// Copyright (c) 2026 Danosoft ApS
// ----------------------------------------------------------------------
// 20261221 CL/MMR SST-1220 Created. The delivery address dropdown on the editable order header (debitor/ordre.php).
//                 delivery_addresses.is_primary is read with db_bool(), as PostgreSQL returns 't'/'f' and 'f' is truthy in PHP.
//                 Before, every saved address was taken as primary: ★ on all, the first one autofilled even without a primary, and every option selected, so the browser showed the last one.

include_once(__DIR__ . '/../../includes/database/compatibility.php');

if (!function_exists('orderDeliveryAddressPrimary')) {
	/**
	 * The customer's primary delivery address, the one the order is filled with when it has none.
	 *
	 * @param list<array<string, mixed>> $addresses delivery_addresses rows as db_fetch_array() returns them.
	 * @return array<string, mixed>|null The first row whose is_primary is true, or null when none is.
	 */
	function orderDeliveryAddressPrimary(array $addresses): ?array
	{
		foreach ($addresses as $address) {
			if (db_bool($address['is_primary'] ?? null)) {
				return $address;
			}
		}
		return null;
	}

	/**
	 * The dropdown's address options: ★ after the primary address, selected on the address the order was filled with.
	 *
	 * @param list<array<string, mixed>> $addresses delivery_addresses rows as db_fetch_array() returns them.
	 * @param array<string, mixed>|null $selected The row the order was just filled with, or null when nothing was filled.
	 * @return string The <option> elements, one per line.
	 */
	function orderDeliveryAddressOptions(array $addresses, ?array $selected): string
	{
		$selectedId = $selected === null ? null : (int)$selected['id'];
		$html = '';
		foreach ($addresses as $address) {
			$id = (int)$address['id'];
			$label = htmlspecialchars((string)($address['description'] ?: $address['company_name'] ?: $address['city']));
			if (db_bool($address['is_primary'] ?? null)) {
				$label .= ' ★';
			}
			$selectedAttr = $id === $selectedId ? ' selected' : '';
			$html .= "<option value='" . $id . "'$selectedAttr>$label</option>\n";
		}
		return $html;
	}
}
