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
 * A target item number with an apostrophe (stored text, the barcode finds it) is stored as it is.
 *
 * History:
 * 20261225 CL/MMR SST-1287 Created.
 */
final class ItemMergeIntoVariantTest extends CharacterizationTestCase
{
	/**
	 * Merge a new item with an open and an invoiced order line into a variant of a new target item with this item
	 * number, and return what the two order lines hold afterwards.
	 *
	 * @return array{target: int, lines: array<string, array{0: int, 1: string}>}
	 */
	private function mergeIntoVariant(string $targetVarenr): array
	{
		$tag = bin2hex(random_bytes(3));
		$source = self::$fx->item(['varenr' => "MRGSRC$tag"]);
		$target = self::$fx->item(['varenr' => $targetVarenr]);
		self::one(
			"INSERT INTO variant_varer (vare_id, variant_type, variant_beholdning, variant_stregkode, lager) VALUES ($1, 0, 0, $2, 1) RETURNING id",
			[(int)$target['id'], "MRGVAR$tag"]
		);
		$open = self::$fx->order(self::$fx->debtor(), [['item' => $source, 'antal' => 1, 'pris' => 50.00]]);
		$invoiced = self::$fx->order(self::$fx->debtor(), [['item' => $source, 'antal' => 2, 'pris' => 50.00]], ['status' => 4]);
		self::rows("UPDATE ordrelinjer SET variant_id = '0' WHERE ordre_id IN ($1, $2)", [$open['id'], $invoiced['id']]); // as opret_ordrelinje() stores a line without a variant

		$body = http_build_query(['id' => $source['id'], 'varenr' => "MRGSRC$tag", 'stregkode' => '', 'nyt_varenr' => "=MRGVAR$tag", 'submit' => 'Ret']);
		$res = self::runChild('run_ret_varenr_page.php', [CharacterizationEnv::sessionId(), $body]);
		$this->assertDoesNotMatchRegularExpression('/Query failed|syntax error|Fatal error|mysqli_sql_exception/i', $res['stdout'] . $res['stderr'], 'the merge ran without a database error');
		$this->assertNull(self::one('SELECT id FROM varer WHERE id = $1', [(int)$source['id']]), 'the merged item is gone');

		$lines = [];
		foreach (['open' => $open, 'invoiced' => $invoiced] as $what => $order) {
			$line = self::one('SELECT vare_id, varenr FROM ordrelinjer WHERE ordre_id = $1', [$order['id']]);
			$lines[$what] = [(int)$line['vare_id'], (string)$line['varenr']];
		}
		return ['target' => (int)$target['id'], 'lines' => $lines];
	}

	public function test_merging_into_a_variant_keeps_the_item_number_on_the_order_lines(): void
	{
		$got = $this->mergeIntoVariant('MRGTGT1');
		$this->assertSame(
			['open' => [$got['target'], 'MRGTGT1'], 'invoiced' => [$got['target'], 'MRGTGT1']],
			$got['lines'],
			'both order lines (open and invoiced) point to the target item and have its item number (the number was emptied)'
		);
	}

	public function test_a_target_item_number_with_an_apostrophe_is_stored_as_it_is(): void
	{
		$got = $this->mergeIntoVariant("MRG'TGT2");
		$this->assertSame(
			['open' => [$got['target'], "MRG'TGT2"], 'invoiced' => [$got['target'], "MRG'TGT2"]],
			$got['lines'],
			'an apostrophe in the target item number is stored on both order lines as it is'
		);
	}
}
