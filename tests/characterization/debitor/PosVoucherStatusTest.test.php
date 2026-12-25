<?php

declare(strict_types=1);

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

/**
 * «Gavekort status» on the POS screen (debitor/pos_ordre_includes/voucherFunc/checkVoucher.php voucherstatus()).
 *
 * The typed gift card number went straight into the lookup on the numeric barcode column, so an empty number, letters
 * or an apostrophe stopped the lookup with a database error (the error box, and a mail to the error address) instead of
 * the «ikke fundet» answer.
 *
 * Pins: an empty number, letters, a number with an apostrophe and a number that is too long answer «ikke fundet» with
 * no database error; the alert is a valid JavaScript string, also when the typed text holds an apostrophe or the gift
 * card item's name does; a known number still shows the item name and the balance, also typed with spaces around it or
 * with the decimals the barcode column stores. The function runs in a child process (support/run_voucher_status.php).
 *
 * History:
 * 20261225 CL/MMR SST-1317 Created.
 * 20261225 CL/MMR SST-1317 A typed line break and a typed backslash with n are told apart in the answer (Codex round 1).
 */
final class PosVoucherStatusTest extends CharacterizationTestCase
{
	/**
	 * Posts the status form with this number.
	 *
	 * @return array{dbError: bool, alerts: list<?string>, html: string}
	 */
	private function checkStatus(string $number): array
	{
		return $this->runChildJson('run_voucher_status.php', [CharacterizationEnv::testDb(), $number]);
	}

	/** A gift card of a new item with this name and balance; returns its barcode. */
	private function voucher(string $itemName, float $amount, float $vat): string
	{
		$item = self::$fx->item(['beskrivelse' => $itemName]);
		$barcode = (string)random_int(100000000, 999999999);
		$v = self::one('INSERT INTO voucher (item_id, barcode) VALUES ($1, $2) RETURNING id', [(int)$item['id'], $barcode]);
		self::one('INSERT INTO voucheruse (voucher_id, order_id, amount, vat) VALUES ($1, 0, $2, $3) RETURNING id', [(int)$v['id'], $amount, $vat]);
		return $barcode;
	}

	public function test_a_number_that_cannot_be_a_gift_card_answers_not_found_without_a_database_error(): void
	{
		$got = [];
		foreach (['', '   ', 'abc', "12'3", '12 34', "12\r\n34", '12\\n34', '1e5', '-5', '123456789012345678901234567890'] as $number) {
			$res = $this->checkStatus($number);
			$got[$number] = [$res['dbError'], $res['alerts']];
		}
		// every answer is read before the comparison, so a failure lists each number
		$this->assertSame(
			[
				'' => [false, ['Gavekortnummer: : ikke fundet!']],
				'   ' => [false, ['Gavekortnummer: : ikke fundet!']],
				'abc' => [false, ['Gavekortnummer: abc: ikke fundet!']],
				"12'3" => [false, ["Gavekortnummer: 12'3: ikke fundet!"]],
				'12 34' => [false, ['Gavekortnummer: 12 34: ikke fundet!']],
				// a real line break is shown as one, a typed backslash and n as those two characters
				"12\r\n34" => [false, ["Gavekortnummer: 12\r\n34: ikke fundet!"]],
				'12\\n34' => [false, ['Gavekortnummer: 12\\n34: ikke fundet!']],
				'1e5' => [false, ['Gavekortnummer: 1e5: ikke fundet!']],
				'-5' => [false, ['Gavekortnummer: -5: ikke fundet!']],
				'123456789012345678901234567890' => [false, ['Gavekortnummer: 123456789012345678901234567890: ikke fundet!']],
			],
			$got,
			'each number answers «ikke fundet» without a database error, in a valid alert'
		);
	}

	public function test_an_unknown_number_answers_not_found(): void
	{
		$got = $this->checkStatus('987654321012');
		$this->assertFalse($got['dbError']);
		$this->assertSame(['Gavekortnummer: 987654321012: ikke fundet!'], $got['alerts']);
	}

	public function test_a_known_number_shows_the_item_and_the_balance(): void
	{
		$barcode = $this->voucher('Gavekort jul', 400.00, 100.00);
		// as typed, with spaces around it, and with the decimals the barcode column stores (as a printed receipt shows them)
		foreach ([$barcode => $barcode, " $barcode " => $barcode, "$barcode.000" => "$barcode.000"] as $typed => $shown) {
			$got = $this->checkStatus((string)$typed);
			$this->assertFalse($got['dbError'], "«{$typed}»");
			$this->assertSame(["Gavekort jul #$shown: Saldo: 500,00"], $got['alerts'], "«{$typed}» finds the gift card");
		}
	}

	public function test_an_apostrophe_in_the_item_name_keeps_the_answer_readable(): void
	{
		$barcode = $this->voucher("Gavekort 'Jul'", 80.00, 20.00);
		$got = $this->checkStatus($barcode);
		$this->assertFalse($got['dbError']);
		$this->assertSame(["Gavekort 'Jul' #$barcode: Saldo: 100,00"], $got['alerts'], 'the alert is a valid JavaScript string');
	}
}
