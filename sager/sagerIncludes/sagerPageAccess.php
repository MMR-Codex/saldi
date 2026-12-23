<?php
// --- sager/sagerIncludes/sagerPageAccess.php --- ver 5.1.1 --- 2026-12-23 ---
// Copyright (c) 2026 Danosoft ApS
// SPDX-License-Identifier: GPL-2.0-or-later
// 20261223 CL/MMR SST-945 A Sager page refuses a user whose group holds none of the rights the menus ask for before they link to it, so its address no longer opens what the top bar hides.

require_once(__DIR__ . '/../../includes/constants/SagerPermission.php');

/**
 * Tells whether the user group's Sager rights hold at least one of the given rights.
 *
 * A right counts the way the left menu and the case pages test it: the character at its position is there
 * and is not '0'. A missing rights string (a user without an employee) holds none.
 *
 * @param string|null $sagRettigheder The user group's Sager rights string (grupper.box2), from online.php.
 * @param list<int>   $positions      SagerPermission positions; one of them is enough.
 * @return bool True when the group holds at least one of the rights.
 */
function sager_has_any_right(?string $sagRettigheder, array $positions): bool {
	$rights = (string)$sagRettigheder;
	foreach ($positions as $position) {
		$flag = substr($rights, (int)$position, 1);
		if ($flag !== '' && $flag !== '0') {
			return true;
		}
	}
	return false;
}

/**
 * Refuses the page with HTTP 403 and the standard no-access text, and logs the attempt, when the user group
 * holds none of the given rights. Call it before the page prints anything or reads or writes data.
 *
 * @param string|null $sagRettigheder The user group's Sager rights string (grupper.box2), from online.php.
 * @param list<int>   $positions      SagerPermission positions that open the page; one of them is enough.
 * @return void Returns only when the user may open the page.
 */
function sager_require_any_right(?string $sagRettigheder, array $positions): void {
	if (sager_has_any_right($sagRettigheder, $positions)) {
		return;
	}
	include_once(__DIR__ . '/../../includes/permissions.php');
	$page = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? ($_SERVER['SCRIPT_NAME'] ?? '')), PHP_URL_PATH);
	perm_refuse('sager right ' . implode(',', array_map('intval', $positions)), $page);
}
