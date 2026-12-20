<?php
@session_start();
$s_id=session_id();

// 20261220 CL/MMR SST-1081 The function read an undefined $orderId, reused $id as its result and counted it (a fatal TypeError on PHP 8),
//                 and debitor/ordre.php called it with the text '$id'. It now takes the order id and sets each line's cost.

/**
 * Gives every item line of an order the item's cost price (varer.kostpris) when the line's own cost price differs or is
 * empty. Lines of an item without a cost price are left alone. The order's own cost (ordrer.kostpris) is the sum of the
 * lines' cost, which debitor/ordre.php stores when it draws the order.
 *
 * @param int|string $orderId The order (ordrer.id).
 * @return int The number of lines changed.
 */
function updateOrderCost($orderId) {
	$orderId = (int) $orderId;
	$itemCost = array();
	$qtxt = "SELECT ordrelinjer.id as olid, ordrelinjer.kostpris as olkpr, varer.kostpris as vkpr ";
	$qtxt.= "from ordrelinjer,varer where ordrelinjer.vare_id > 0 and ordrelinjer.ordre_id = '$orderId' and varer.id = ordrelinjer.vare_id order by ordrelinjer.id";
	$q = db_select($qtxt, __FILE__ . " linje " . __LINE__);
	while ($r = db_fetch_array($q)) {
		if (!is_numeric($r['vkpr'])) {
			continue;
		}
		if (!is_numeric($r['olkpr']) || round((float) $r['olkpr'], 3) != round((float) $r['vkpr'], 3)) {
			$itemCost[(int) $r['olid']] = (float) $r['vkpr'];
		}
	}
	foreach ($itemCost as $lineId => $cost) {
		$qtxt = "update ordrelinjer set kostpris = '$cost' where id = '$lineId'";
		db_modify($qtxt, __FILE__ . " linje " . __LINE__);
	}
	return count($itemCost);
}
?>
