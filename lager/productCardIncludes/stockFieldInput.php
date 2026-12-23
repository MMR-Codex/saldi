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
// 20261220 CL/MMR SST-1205 Created. The item card reads its stock per warehouse through productCardStockInputs().
//                 A field left empty or holding text keeps that warehouse's current stock instead of stopping the card.

if (!function_exists('productCardStockInputs')) {
	/**
	 * The new stock per warehouse the item card posted (ny_lagerbeh[<warehouse>]), as numbers.
	 *
	 * A field that is empty or does not hold a number is left out, so the card neither books nor carries anything for
	 * that warehouse: its stock stays as it is in the database, also when stock arrives while the stock-change
	 * question is open. productCardStockTotal() counts such a warehouse with its current stock. On PHP 8 adding the
	 * posted value stopped the card with «Unsupported operand types». A decimal comma is read as a decimal point
	 * ("1,5" is 1.5), as the field shows the stored stock with a point.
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
			$number = productCardStockNumber($value);
			if ($number !== null) {
				$stock[$warehouse] = $number;
			}
		}
		return $stock;
	}
}

if (!function_exists('productCardStockTotal')) {
	/**
	 * The stock the card is about to give the item: each warehouse's new figure, or its current one (lagerbeh, the
	 * hidden field the card draws next to the input) where the field was left out by productCardStockInputs().
	 *
	 * @param float|int|string|null $start What the total starts from (the posted ny_beholdning, as before)
	 * @param array<int|string, string> $warehouses The card's warehouses (number => name)
	 * @param array<int|string, string> $newStock productCardStockInputs()
	 * @param mixed $currentStock $_POST['lagerbeh']
	 * @return float|int|string|null $start when no warehouse adds anything, otherwise the sum as a number
	 */
	function productCardStockTotal($start, array $warehouses, array $newStock, $currentStock)
	{
		$total = $start;
		foreach ($warehouses as $warehouse => $name) {
			if (isset($newStock[$warehouse])) {
				$total += $newStock[$warehouse];
			} elseif (is_array($currentStock) && ($current = productCardStockNumber(ifset($currentStock, $warehouse))) !== null) {
				$total += $current;
			}
		}
		return $total;
	}
}

if (!function_exists('productCardStockNumber')) {
	/**
	 * One posted stock figure as a numeric string, or NULL when it is empty or not a number.
	 *
	 * @param mixed $value The posted value
	 * @return string|null
	 */
	function productCardStockNumber($value): ?string
	{
		if (!is_string($value) && !is_int($value) && !is_float($value)) {
			return null;
		}
		$value = trim((string) $value);
		if (preg_match('/^-?\d+,\d+$/', $value)) {
			$value = str_replace(',', '.', $value);
		}
		return is_numeric($value) ? $value : null;
	}
}
