<?php
//                ___   _   _   ___  _     ___  _ _
//               / __| / \ | | |   \| |   |   \| / /
//               \__ \/ _ \| |_| |) | | _ | |) |  <
//               |___/_/ \_|___|___/|_||_||___/|_\_\
//
// ----------/lager/productCardIncludes/stockFieldInput.php---------ver 5.1.1---2026-12-20-----
// LICENS
//
// Dette program er fri software. Du kan gendistribuere det og / eller
// modificere det under betingelserne i GNU General Public License (GPL)
// som er udgivet af The Free Software Foundation; enten i version 2
// af denne licens eller en senere version efter eget valg
// Fra og med version 3.2.2 dog under iagttagelse af følgende:
//
// Programmet må ikke uden forudgående skriftlig aftale anvendes
// i konkurrence med saldi.dk aps eller anden rettighedshaver til programmet.
//
// Dette program er udgivet med haab om at det vil vaere til gavn,
// men UDEN NOGEN FORM FOR REKLAMATIONSRET ELLER GARANTI. Se
// GNU General Public Licensen for flere detaljer.
//
// En dansk oversaettelse af licensen kan laeses her:
// http://www.saldi.dk/dok/GNU_GPL_v2.html
//
// Copyright (c) 2026 Danosoft ApS
// ----------------------------------------------------------------------
// 20261220 CL/MMR Created. The item card reads its stock per warehouse through productCardStockInputs().
//                 A field left empty or holding text keeps that warehouse's stock instead of stopping the card.

if (!function_exists('productCardStockInputs')) {
	/**
	 * The new stock per warehouse the item card posted (ny_lagerbeh[<warehouse>]), as numbers.
	 *
	 * A field that is empty or does not hold a number is left out, so the caller leaves that warehouse's stock as it
	 * is; on PHP 8 adding such a value stopped the card with «Unsupported operand types». A decimal comma is read as
	 * a decimal point ("1,5" is 1.5), as the field shows the stored stock with a point.
	 *
	 * @param mixed $posted $_POST['ny_lagerbeh'], or NULL when the card posted no such fields
	 * @return array<int|string, string> warehouse => the stock as a numeric string
	 */
	function productCardStockInputs($posted): array
	{
		$stock = array();
		if (!is_array($posted)) {
			return $stock;
		}
		foreach ($posted as $warehouse => $value) {
			if (!is_string($value) && !is_int($value) && !is_float($value)) {
				continue;
			}
			$value = trim((string) $value);
			if (preg_match('/^-?\d+,\d+$/', $value)) {
				$value = str_replace(',', '.', $value);
			}
			if (is_numeric($value)) {
				$stock[$warehouse] = $value;
			}
		}
		return $stock;
	}
}
