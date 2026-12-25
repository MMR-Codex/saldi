<?php

declare(strict_types=1);

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

/**
 * «Ret varenummer» (lager/ret_varenr.php): merging an item into a variant of another item, by typing
 * «=<variant barcode>».
 *
 * The page passed the target item number from a row that does not hold it, so every order line of the merged item
 * (open orders and invoiced ones alike) got an empty item number.
 *
 * Pins: after the merge, the item's order lines (stored without a variant, variant_id 0) name the target item by its id and its item number, on an open order
 * and on an invoiced one. The page runs as a child process (support/run_ret_varenr_page.php).
 *
 * History:
 * 20261225 CL/MMR SST-1287 Created.
 */
final class ItemMergeIntoVariantTest extends CharacterizationTestCase
{
	public function test_merging_into_a_variant_keeps_the_item_number_on_the_order_lines(): void
	{
		$source = self::$fx->item(['varenr' => 'MRGSRC1']);
		$target = self::$fx->item(['varenr' => 'MRGTGT1']);
		$variant = self::one(
			"INSERT INTO variant_varer (vare_id, variant_type, variant_beholdning, variant_stregkode, lager) VALUES ($1, 0, 0, 'MRGVAR1', 1) RETURNING id",
			[(int)$target['id']]
		);
		$open = self::$fx->order(self::$fx->debtor(), [['item' => $source, 'antal' => 1, 'pris' => 50.00]]);
		$invoiced = self::$fx->order(self::$fx->debtor(), [['item' => $source, 'antal' => 2, 'pris' => 50.00]], ['status' => 4]);
		self::rows("UPDATE ordrelinjer SET variant_id = '0' WHERE ordre_id IN ($1, $2)", [$open['id'], $invoiced['id']]); // as opret_ordrelinje() stores a line without a variant

		$body = http_build_query(['id' => $source['id'], 'varenr' => 'MRGSRC1', 'stregkode' => '', 'nyt_varenr' => '=MRGVAR1', 'submit' => 'Ret']);
		$res = self::runChild('run_ret_varenr_page.php', [CharacterizationEnv::sessionId(), $body]);
		$this->assertStringNotContainsString('Query failed', $res['stderr'], 'the merge queries ran');
		$this->assertStringNotContainsString('Fatal error', $res['stderr'], 'the page ran to the end');

		$this->assertNull(self::one('SELECT id FROM varer WHERE id = $1', [(int)$source['id']]), 'precondition: the merged item is gone');
		$lines = [];
		foreach (['open' => $open, 'invoiced' => $invoiced] as $what => $order) {
			$line = self::one('SELECT vare_id, varenr FROM ordrelinjer WHERE ordre_id = $1', [$order['id']]);
			$lines[$what] = [(int)$line['vare_id'], (string)$line['varenr']];
		}
		$expected = ['open' => [(int)$target['id'], 'MRGTGT1'], 'invoiced' => [(int)$target['id'], 'MRGTGT1']];
		$this->assertSame($expected, $lines, 'both order lines (open and invoiced) point to the target item and have its item number (the number was emptied)');
	}
}
