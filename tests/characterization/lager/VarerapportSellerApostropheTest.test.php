<?php

declare(strict_types=1);

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

/**
 * Varerapport (lager/rapport.php) filtered on a seller (Sælger) whose employee name has an apostrophe.
 *
 * The first sales query escapes the seller's name, the two later ones (the per-item summary and the Detaljeret
 * rows) put it in the SQL as it is, so «O'Brien» gave a database error and the report showed no sales.
 *
 * Pins: with the seller filter, the report shows the seller's sale, in the summary view and in the Detaljeret view,
 * with no database error. The sale is invoiced through levering()/bogfor() (support/run_order_invoice.php), and
 * the report runs as a child process (support/run_varerapport_page.php).
 *
 * History:
 * 20261225 CL/MMR SST-1290 Created.
 */
final class VarerapportSellerApostropheTest extends CharacterizationTestCase
{
	/** @return array{0:int, 1:string} the seller's user id and the item number */
	private function sellerWithASale(): array
	{
		$ansat = self::one("INSERT INTO ansatte (navn) VALUES ('Sælger O''Brien') RETURNING id");
		$user = self::one("INSERT INTO brugere (brugernavn, ansat_id) VALUES ($1, $2) RETURNING id", ['obrien_' . bin2hex(random_bytes(3)), (int)$ansat['id']]);
		$item = self::$fx->item(['varenr' => 'SLRAPO1' . bin2hex(random_bytes(2))]);
		$order = self::$fx->order(self::$fx->debtor(), [['item' => $item, 'antal' => 3, 'pris' => 100.00]]);
		$res = self::runChild('run_order_invoice.php', ['invoice', $order['id'], CharacterizationEnv::testDb()]);
		$lines = array_values(array_filter(explode("\n", trim($res['stdout']))));
		$out = $lines ? json_decode((string)end($lines), true) : null;
		$this->assertSame('OK', $out['bogfor'] ?? null, "the order is invoiced\nstdout: {$res['stdout']}\nstderr: {$res['stderr']}");
		// The seller is set after invoicing: delivery itself looks the seller up unescaped (includes/ordrefunc.php,
		// outside this test); the report only reads ordrer.ref.
		self::rows('UPDATE ordrer SET ref = $1 WHERE id = $2', ["Sælger O'Brien", $order['id']]);
		return [(int)$user['id'], (string)$item['varenr']];
	}

	/** The report's HTML for this seller and item, summary or Detaljeret. */
	private function report(int $ref, string $varenr, bool $detaljer): array
	{
		$query = ['submit' => 'ok', 'varegruppe' => '0', 'date_from' => date('Y-m-d', strtotime('-7 days')), 'date_to' => date('Y-m-d'),
			'varenr' => $varenr, 'ref' => (string)$ref, 'vr_per_page' => '1000'];
		if ($detaljer) {
			$query['detaljer'] = 'on';
		}
		return self::runChild('run_varerapport_page.php', [CharacterizationEnv::sessionId(), http_build_query($query), 'lager']);
	}

	/** @return array<string, array{0: bool}> the report's two views */
	public static function views(): array
	{
		return ['summary' => [false], 'Detaljeret' => [true]];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('views')]
	public function test_the_seller_filter_works_with_an_apostrophe_in_the_name(bool $detaljer): void
	{
		[$ref, $varenr] = $this->sellerWithASale();
		$res = $this->report($ref, $varenr, $detaljer);
		$page = $res['stdout'] . $res['stderr'];
		$shown = [
			'seller in the heading' => str_contains($res['stdout'], "Sælger O'Brien"),
			'error box' => str_contains($res['stdout'], 'Uforudset hændelse'),
			'database error' => (bool)preg_match('/syntax error|Query failed|unterminated/i', $page),
			'sale 300,00 shown' => str_contains($res['stdout'], '300,00'),
		];
		$this->assertSame(
			['seller in the heading' => true, 'error box' => false, 'database error' => false, 'sale 300,00 shown' => true],
			$shown,
			'the report for the seller shows the sale of 3 x 100,00 without a database error'
		);
	}
}
