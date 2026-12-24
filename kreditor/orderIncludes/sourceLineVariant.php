<?php
// 20261224 CL/MMR SST-1193 Created: the variant of a purchase order line, for the lines «Kopiér», «Kreditér» and the back order copy from it.

/**
 * Looks up the variant of an existing purchase order line, so a line made from it
 * (a copy, a credit note line or a back order line) keeps the same variant.
 * Receipt and return (kreditor/modtag.php) move the stock of the variant the line holds,
 * so a line that loses its variant moves the stock of the main item instead.
 *
 * The line must belong to the given order and still hold the given item; otherwise no
 * variant is returned, so a line whose item number was changed in the form before the
 * copy does not get a variant of another item.
 *
 * @param int|string $lineId  ordrelinjer.id of the source line
 * @param int|string $orderId ordrer.id of the order the source line belongs to
 * @param int|string $itemId  varer.id the new line is made for
 * @return int The variant_varer.id on the source line, or 0 when it has none
 */
function creditorSourceLineVariantId($lineId, $orderId, $itemId) {
	$lineId = (int)$lineId;
	$orderId = (int)$orderId;
	$itemId = (int)$itemId;
	if ($lineId <= 0 || $orderId <= 0 || $itemId <= 0) {
		return 0;
	}
	$qtxt = "select variant_id, vare_id from ordrelinjer where id = '$lineId' and ordre_id = '$orderId'";
	$row = db_fetch_array(db_select($qtxt, __FILE__ . " linje " . __LINE__));
	if (!$row || (int)$row['vare_id'] !== $itemId) {
		return 0;
	}
	// ordrelinjer.variant_id is a text column; old lines hold '' or '0' for no variant.
	$variantId = trim((string)$row['variant_id']);
	if (!ctype_digit($variantId)) {
		return 0;
	}
	return (int)$variantId;
}
