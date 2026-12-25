<?php

declare(strict_types=1);

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

/**
 * Debitor > Rapporter > Kontokort (includes/rapportfunc.php kontokort()) for a customer whose debtor group is in a
 * foreign currency. The report also opens from the account number on Åbne poster and from a contact's card.
 *
 * kontokort() found the currency's group and then set it back to 0, so the rate for a post in DKK on such an account
 * was never found: a payment of 7.450 kr. on a customer in EUR showed as 7.450 EUR, and the balance as -6.450 EUR.
 *
 * Pins: the DKK payment is converted with the currency's rate on its date and shown as 1.000 EUR, the balance after it
 * is 0; an invoice in the account's own currency is shown as it is; with the menu a new user gets (S, which looks
 * the rates up through kk_lookup_kurs()) and with the classic one. The page runs as a child process
 * (support/run_openpost_report.php).
 *
 * History:
 * 20261225 CL/MMR SST-1318 Created.
 */
final class AccountCardForeignCurrencyTest extends CharacterizationTestCase
{
	/** A new currency group EUR at 745 and a debtor group in EUR; returns the group number of the debtor group. */
	private function euroDebtorGroup(): int
	{
		$vk = (int)self::one("SELECT coalesce(max(kodenr::int), 0) + 1 AS k FROM grupper WHERE art = 'VK'")['k'];
		self::one("INSERT INTO grupper (beskrivelse, kodenr, kode, art, box1, box2, fiscal_year) VALUES ('Euro', $1, '', 'VK', 'EUR', '', 0) RETURNING id", [(string)$vk]);
		self::rows("INSERT INTO valuta (gruppe, valdate, kurs) VALUES ($1, '2020-01-01', 745)", [$vk]);
		$dg = (int)self::one("SELECT coalesce(max(kodenr::int), 0) + 1 AS k FROM grupper WHERE art = 'DG'")['k'];
		$base = self::one("SELECT box1, box2, fiscal_year FROM grupper WHERE art = 'DG' ORDER BY kodenr LIMIT 1");
		self::one(
			"INSERT INTO grupper (beskrivelse, kodenr, kode, art, box1, box2, box3, fiscal_year) VALUES ('Euro-kunder', $1, '', 'DG', $2, $3, 'EUR', $4) RETURNING id",
			[(string)$dg, $base['box1'], $base['box2'], $base['fiscal_year']]
		);
		return $dg;
	}

	/**
	 * The cells of each post row on the account card, by the row's text.
	 *
	 * @return array<string, array{debet: string, kredit: string, saldo: string, tekst: string}>
	 */
	private function accountCard(string $kontonr, string $menu): array
	{
		$request = json_encode(['get' => ['rapportart' => 'kontokort', 'konto_fra' => $kontonr, 'konto_til' => $kontonr, 'submit' => 'ok']]);
		// the user's menu setting (grupper USET box3) is made on the user's first page; 'S' is what a new user gets
		if (!self::one("SELECT id FROM grupper WHERE art = 'USET'")) {
			self::runChild('run_openpost_report.php', [CharacterizationEnv::sessionId(), $request]);
		}
		self::rows("UPDATE grupper SET box3 = $1 WHERE art = 'USET'", [$menu]);
		$res = self::runChild('run_openpost_report.php', [CharacterizationEnv::sessionId(), $request]);
		$this->assertStringNotContainsString('db_select failed', $res['stderr'], 'no database error');
		$dom = new DOMDocument();
		libxml_use_internal_errors(true);
		$dom->loadHTML('<?xml encoding="UTF-8">' . $res['stdout']);
		libxml_clear_errors();
		$rows = [];
		foreach ((new DOMXPath($dom))->query('//tr[count(td) = 9]') as $tr) {
			$cells = array_map(static fn(DOMNode $td) => trim(str_replace("\u{a0}", ' ', $td->textContent)), iterator_to_array($tr->getElementsByTagName('td')));
			if (preg_match('/^(Faktura|Betaling) F1/', $cells[3], $m)) {
				$rows[$m[0]] = ['debet' => $cells[6], 'kredit' => $cells[7], 'saldo' => $cells[8], 'tekst' => $cells[3]];
			}
		}
		return $rows;
	}

	/** @return array<string, array{string}> the menu setting: the standard menu (S, a new user's) and the classic one */
	public static function menus(): array
	{
		return ['standard menu' => ['S'], 'classic menu' => ['']];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('menus')]
	public function test_a_payment_in_dkk_on_a_customer_in_eur_is_converted_with_the_rate(string $menu): void
	{
		$debtor = self::$fx->debtor();
		self::rows('UPDATE adresser SET gruppe = $1 WHERE id = $2', [$this->euroDebtorGroup(), $debtor['id']]);
		$today = date('Y-m-d');
		$insert = "INSERT INTO openpost (konto_id, konto_nr, faktnr, amount, beskrivelse, udlignet, transdate, forfaldsdate, valuta, valutakurs, projekt, kladde_id, refnr)
			VALUES ($1, $2, 'F1', $3, $4, '0', $5, $5, $6, $7, '', $8, $8)";
		// the invoice in the customer's EUR (as a posted invoice stores it), the payment in DKK (as the kassekladde posts it)
		self::rows($insert, [$debtor['id'], $debtor['kontonr'], 1000, 'Faktura F1', $today, 'EUR', 745, 0]);
		self::rows($insert, [$debtor['id'], $debtor['kontonr'], -7450, 'Betaling F1', $today, 'DKK', 100, 1]);

		$rows = $this->accountCard($debtor['kontonr'], $menu);
		$this->assertSame(['Faktura F1', 'Betaling F1'], array_keys($rows), 'both posts are on the account card');
		$this->assertSame(
			['Faktura F1' => ['1.000,00', '', '1.000,00'], 'Betaling F1' => ['', '1.000,00', '0,00']],
			array_map(static fn(array $r) => [$r['debet'] === '0' ? '' : $r['debet'], $r['kredit'] === '0' ? '' : $r['kredit'], $r['saldo']], $rows),
			'the payment of 7.450 kr. is 1.000 EUR at 745, and the balance after it is 0'
		);
		$this->assertStringContainsString('7.450,00', $rows['Betaling F1']['tekst'], 'the text tells the DKK amount it was converted from');
	}
}
