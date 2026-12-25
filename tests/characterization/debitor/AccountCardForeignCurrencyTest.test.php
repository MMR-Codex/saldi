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
 * Pins, with the menu a new user gets (S, which looks the rates up through kk_lookup_kurs()) and with the classic one:
 * - the DKK payment is converted with the currency's rate on its date and shown as 1.000 EUR, the balance after it is
 *   0; an invoice in the account's own currency is shown as it is;
 * - over a range of accounts, each account in the currency gets its own DKK regulation link with its own amount, also
 *   after another account's link and with an account in DKK between them;
 * - a rate of 0 is not used (the latest rate above 0 is), and the page does not stop;
 * - with no rate for the currency, the payment stays in DKK, its text says there is no rate, and no regulation link
 *   is offered.
 * - a post in a third currency (USD on a EUR account) counts its DKK value from its own amount and rate, and is offered
 *   no regulation; a rate of 0 or below is not used, and without a usable EUR rate the amount stays in USD and says so;
 * - a third-currency post stored at rate 100 (the posting's fallback) gets its own rate, or is kept and labelled without one;
 * - the link for a settled account from an earlier year needs a balance of 0, not a balance that shows as 0 in text;
 * also with the top menu (T).
 * The page runs as a child process (support/run_openpost_report.php).
 *
 * History:
 * 20261225 CL/MMR SST-1318 Created.
 * 20261225 CL/MMR SST-1318 The regulation link per account, a rate of 0 and a missing rate (Codex round 1).
 * 20261225 CL/MMR SST-1318 A post in a third currency, the settled-account link from an earlier year, and the top menu (Codex round 2).
 * 20261225 CL/MMR SST-1318 A third-currency post with the account's rate at 0 or below, or with no usable rate (Codex round 3).
 * 20261225 CL/MMR SST-1318 A third-currency post stored at rate 100 (Codex round 4).
 */
final class AccountCardForeignCurrencyTest extends CharacterizationTestCase
{
	/**
	 * A new currency group with this code and these rates (date => rate) and a debtor group in it; returns the debtor
	 * group. Each test uses its own code: the page finds a currency's group by its code, so a second group with the
	 * same code would not be found.
	 *
	 * @param array<string, float> $rates
	 */
	private function euroDebtorGroup(array $rates, string $code): int
	{
		$used = self::one("SELECT id FROM grupper WHERE art = 'VK' AND box1 = $1", [$code]);
		$this->assertNull($used, "the currency $code is new");
		$vk = (int)self::one("SELECT coalesce(max(kodenr::int), 0) + 1 AS k FROM grupper WHERE art = 'VK'")['k'];
		self::one("INSERT INTO grupper (beskrivelse, kodenr, kode, art, box1, box2, fiscal_year) VALUES ($1, $2, '', 'VK', $1, '', 0) RETURNING id", [$code, (string)$vk]);
		foreach ($rates as $date => $rate) {
			self::rows('INSERT INTO valuta (gruppe, valdate, kurs) VALUES ($1, $2, $3)', [$vk, $date, $rate]);
		}
		$dg = (int)self::one("SELECT coalesce(max(kodenr::int), 0) + 1 AS k FROM grupper WHERE art = 'DG'")['k'];
		$base = self::one("SELECT box1, box2, fiscal_year FROM grupper WHERE art = 'DG' ORDER BY kodenr LIMIT 1");
		self::one(
			"INSERT INTO grupper (beskrivelse, kodenr, kode, art, box1, box2, box3, fiscal_year) VALUES ($5, $1, '', 'DG', $2, $3, $6, $4) RETURNING id",
			[(string)$dg, $base['box1'], $base['box2'], $base['fiscal_year'], "Kunder i $code", $code]
		);
		return $dg;
	}

	/**
	 * A customer in this debtor group (null: the standard group, DKK) with an invoice of 1.000 in the group's currency at
	 * $invoiceRate on $invoiceDate and a payment of 7.450 kr. today, stored as invoicing and the kassekladde store them.
	 *
	 * @return array{id: int, kontonr: string, payment: int}
	 */
	private function customerWithInvoiceAndPayment(?int $group, string $tag, float $invoiceRate, string $invoiceDate, string $code): array
	{
		$debtor = self::$fx->debtor();
		if ($group !== null) {
			self::rows('UPDATE adresser SET gruppe = $1 WHERE id = $2', [$group, $debtor['id']]);
		}
		$insert = "INSERT INTO openpost (konto_id, konto_nr, faktnr, amount, beskrivelse, udlignet, transdate, forfaldsdate, valuta, valutakurs, projekt, kladde_id, refnr)
			VALUES ($1, $2, $3, $4, $5, '0', $6, $6, $7, $8, '', $9, $9) RETURNING id";
		$invoiceAmount = $group === null ? 7450 : 1000;
		self::one($insert, [$debtor['id'], $debtor['kontonr'], $tag, $invoiceAmount, "Faktura $tag", $invoiceDate, $group === null ? 'DKK' : $code, $group === null ? 100 : $invoiceRate, 0]);
		$payment = self::one($insert, [$debtor['id'], $debtor['kontonr'], $tag, -7450, "Betaling $tag", date('Y-m-d'), 'DKK', 100, 1]);
		return $debtor + ['payment' => (int)$payment['id']];
	}

	/**
	 * The account card for these accounts with this menu setting: per post row (by its text) the debet, kredit and
	 * saldo cells, the text, the regulation link's amount and post id when the row has one, and the balance cell's
	 * tooltip (its DKK value, «DKK: <amount>», for an account in a foreign currency).
	 *
	 * @return array<string, array{debet: string, kredit: string, saldo: string, tekst: string, link: ?array{diff: string, post_id: string}, title: string}>
	 */
	private function accountCard(string $from, string $to, string $menu): array
	{
		$request = json_encode(['get' => ['rapportart' => 'kontokort', 'konto_fra' => $from, 'konto_til' => $to, 'submit' => 'ok']]);
		// the user's menu setting (grupper USET box3) is made on the user's first page; 'S' is what a new user gets
		if (!self::one("SELECT id FROM grupper WHERE art = 'USET'")) {
			self::runChild('run_openpost_report.php', [CharacterizationEnv::sessionId(), $request]);
		}
		self::rows("UPDATE grupper SET box3 = $1 WHERE art = 'USET'", [$menu]);
		$res = self::runChild('run_openpost_report.php', [CharacterizationEnv::sessionId(), $request]);
		$this->assertStringNotContainsString('db_select failed', $res['stderr'], 'no database error');
		$this->assertStringNotContainsString('DivisionByZeroError', $res['stdout'] . $res['stderr'], 'no division by zero');
		$dom = new DOMDocument();
		libxml_use_internal_errors(true);
		$dom->loadHTML('<?xml encoding="UTF-8">' . $res['stdout']);
		libxml_clear_errors();
		$rows = [];
		foreach ((new DOMXPath($dom))->query('//tr[count(td) = 9]') as $tr) {
			$cells = array_map(static fn(DOMNode $td) => trim(str_replace("\u{a0}", ' ', $td->textContent)), iterator_to_array($tr->getElementsByTagName('td')));
			if (!preg_match('/^(Faktura|Betaling) F\d+/', $cells[3], $m)) {
				continue;
			}
			$link = null;
			foreach ($tr->getElementsByTagName('a') as $a) {
				$href = html_entity_decode($a->getAttribute('href'));
				if (str_contains($href, 'ret_valutadiff.php')) {
					parse_str((string)parse_url($href, PHP_URL_QUERY), $q);
					$link = ['diff' => (string)$q['diff'], 'post_id' => (string)$q['post_id']];
				}
			}
			$tds = $tr->getElementsByTagName('td');
			$title = $tds->item(8) instanceof DOMElement ? $tds->item(8)->getAttribute('title') : '';
			$rows[$m[0]] = ['debet' => $cells[6], 'kredit' => $cells[7], 'saldo' => $cells[8], 'tekst' => $cells[3], 'link' => $link, 'title' => $title];
		}
		return $rows;
	}

	/** @return array<string, array{string}> the menu setting: the standard menu (S, a new user's), the classic one and the top menu (T) */
	public static function menus(): array
	{
		return ['standard menu' => ['S'], 'classic menu' => [''], 'top menu' => ['T']];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('menus')]
	public function test_a_payment_in_dkk_on_a_customer_in_eur_is_converted_with_the_rate(string $menu): void
	{
		$c = $this->customerWithInvoiceAndPayment($this->euroDebtorGroup(['2020-01-01' => 745], "EUR$menu"), 'F1', 745, date('Y-m-d'), "EUR$menu");

		$rows = $this->accountCard($c['kontonr'], $c['kontonr'], $menu);
		$this->assertSame(['Faktura F1', 'Betaling F1'], array_keys($rows), 'both posts are on the account card');
		$this->assertSame(
			['Faktura F1' => ['1.000,00', '', '1.000,00'], 'Betaling F1' => ['', '1.000,00', '0,00']],
			array_map(static fn(array $r) => [$r['debet'] === '0' ? '' : $r['debet'], $r['kredit'] === '0' ? '' : $r['kredit'], $r['saldo']], $rows),
			'the payment of 7.450 kr. is 1.000 EUR at 745, and the balance after it is 0'
		);
		$this->assertStringContainsString('7.450,00', $rows['Betaling F1']['tekst'], 'the text tells the DKK amount it was converted from');
		$this->assertNull($rows['Betaling F1']['link'], 'no regulation link when the DKK value is right');
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('menus')]
	public function test_each_account_in_a_range_gets_its_own_regulation_link(string $menu): void
	{
		$yesterday = date('Y-m-d', strtotime('-1 day'));
		$group = $this->euroDebtorGroup([$yesterday => 740, date('Y-m-d') => 745], "EUB$menu");
		// invoiced at 740 (7.400 kr.), paid with 7.450 kr. at 745: 0 EUR left, 50 kr. to regulate on each EUR account
		$a = $this->customerWithInvoiceAndPayment($group, 'F2', 740, $yesterday, "EUB$menu");
		$this->customerWithInvoiceAndPayment(null, 'F3', 100, $yesterday, 'DKK');
		$b = $this->customerWithInvoiceAndPayment($group, 'F4', 740, $yesterday, "EUB$menu");

		$rows = $this->accountCard($a['kontonr'], $b['kontonr'], $menu);
		$links = array_filter(array_map(static fn(array $r) => $r['link'], $rows));
		$this->assertSame(
			['Betaling F2' => ['diff' => '50', 'post_id' => (string)$a['payment']], 'Betaling F4' => ['diff' => '50', 'post_id' => (string)$b['payment']]],
			$links,
			"each EUR account's own payment has a link to regulate its own 50 kr.; the DKK account between them has none"
		);
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('menus')]
	public function test_a_rate_of_0_is_not_used(string $menu): void
	{
		$group = $this->euroDebtorGroup([date('Y-m-d', strtotime('-1 day')) => 745, date('Y-m-d') => 0], "EUC$menu");
		$c = $this->customerWithInvoiceAndPayment($group, 'F5', 745, date('Y-m-d'), "EUC$menu");

		$rows = $this->accountCard($c['kontonr'], $c['kontonr'], $menu);
		$this->assertSame(['', '1.000,00', '0,00'], [$rows['Betaling F5']['debet'] === '0' ? '' : $rows['Betaling F5']['debet'], $rows['Betaling F5']['kredit'], $rows['Betaling F5']['saldo']], 'the latest rate above 0 (745) is used');
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('menus')]
	public function test_with_no_rate_the_payment_stays_in_dkk_and_says_so(string $menu): void
	{
		$c = $this->customerWithInvoiceAndPayment($this->euroDebtorGroup([], "EUD$menu"), 'F6', 745, date('Y-m-d'), "EUD$menu");

		$rows = $this->accountCard($c['kontonr'], $c['kontonr'], $menu);
		$this->assertSame('7.450,00', $rows['Betaling F6']['kredit'], 'not converted');
		$this->assertStringContainsString('ingen kurs', $rows['Betaling F6']['tekst'], 'the text says there is no rate');
		$this->assertSame([null, null], [$rows['Faktura F6']['link'], $rows['Betaling F6']['link']], 'no regulation link without a rate');
	}
	#[\PHPUnit\Framework\Attributes\DataProvider('menus')]
	public function test_a_post_in_a_third_currency_counts_its_own_dkk_value(string $menu): void
	{
		$earlier = date('Y-m-d', strtotime('-10 days'));
		$today = date('Y-m-d');
		// the account's EUR rates; USD 149 at 700 is DKK 1.043, which is EUR 140 at 745
		$setups = [
			'EUE' => ['rates' => ['2020-01-01' => 745], 'balance' => '140,00'],
			'EUG' => ['rates' => [$earlier => 745, $today => 0], 'balance' => '140,00'],
			'EUH' => ['rates' => [$earlier => 745, $today => -1], 'balance' => '140,00'],
			// no usable EUR rate: the amount stays in USD and its text says so
			'EUI' => ['rates' => [$today => 0], 'balance' => '149,00'],
		];
		$insert = "INSERT INTO openpost (konto_id, konto_nr, faktnr, amount, beskrivelse, udlignet, transdate, forfaldsdate, valuta, valutakurs, projekt, kladde_id, refnr)
			VALUES ($1, $2, $3, $4, $5, '0', $6, $6, 'USD', 700, '', 0, 0)";
		$got = [];
		$expected = [];
		$n = 10;
		foreach ($setups as $prefix => $setup) {
			$group = $this->euroDebtorGroup($setup['rates'], $prefix . $menu);
			foreach (['-' => -149, '+' => 149] as $sign => $usd) {
				$tag = 'F' . (++$n) . '0'; // the card's rows are found by «Faktura F<number>»
				$debtor = self::$fx->debtor();
				self::rows('UPDATE adresser SET gruppe = $1 WHERE id = $2', [$group, $debtor['id']]);
				self::rows($insert, [$debtor['id'], $debtor['kontonr'], $tag, $usd, "Faktura $tag", $today]);
				$rows = $this->accountCard($debtor['kontonr'], $debtor['kontonr'], $menu);
				$row = $rows["Faktura $tag"] ?? null;
				$this->assertNotNull($row, "the post $tag is on the account card");
				$got["$prefix$sign"] = [$row['saldo'], $row['title'], $row['link'], str_contains($row['tekst'], 'ingen kurs')];
				$expected["$prefix$sign"] = [($sign === '-' ? '-' : '') . $setup['balance'], 'DKK: ' . ($sign === '-' ? '-' : '') . '1.043,00', null, $prefix === 'EUI'];
			}
		}
		$this->assertSame($expected, $got, 'the balance (in EUR, or in USD when EUR has no usable rate), its DKK value from the post\'s own rate, no regulation link; a rate of 0 or below is not used');
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('menus')]
	public function test_the_settled_account_link_needs_a_balance_of_0(string $menu): void
	{
		$lastYear = (int)date('Y') - 1;
		$code = "EUF$menu";
		$group = $this->euroDebtorGroup(["$lastYear-12-20" => 740, "$lastYear-12-21" => 745], $code);
		$insert = "INSERT INTO openpost (konto_id, konto_nr, faktnr, amount, beskrivelse, udlignet, transdate, forfaldsdate, valuta, valutakurs, projekt, kladde_id, refnr)
			VALUES ($1, $2, $3, $4, $5, '0', $6, $6, $7, $8, '', $9, $9)";
		$got = [];
		// last year: invoiced EUR 1.000 at 740, paid 7.446,28 kr. (EUR 999,50 left 0,50) or 7.450 kr. (settled, 50 kr. to regulate)
		foreach (['F9' => 7446.28, 'F10' => 7450] as $tag => $paid) {
			$debtor = self::$fx->debtor();
			self::rows('UPDATE adresser SET gruppe = $1 WHERE id = $2', [$group, $debtor['id']]);
			self::rows($insert, [$debtor['id'], $debtor['kontonr'], $tag, 1000, "Faktura $tag", "$lastYear-12-20", $code, 740, 0]);
			self::rows($insert, [$debtor['id'], $debtor['kontonr'], $tag, -$paid, "Betaling $tag", "$lastYear-12-21", 'DKK', 100, 1]);
			$rows = $this->accountCard($debtor['kontonr'], $debtor['kontonr'], $menu);
			$got[$tag] = [$rows["Betaling $tag"]['saldo'], $rows["Betaling $tag"]['link']['diff'] ?? null];
		}
		$this->assertSame(
			['F9' => ['0,50', null], 'F10' => ['0,00', '50']],
			$got,
			'only the settled account (balance 0) is offered the regulation of its DKK value'
		);
	}
	#[\PHPUnit\Framework\Attributes\DataProvider('menus')]
	public function test_a_third_currency_post_stored_at_100_gets_its_own_rate(string $menu): void
	{
		$today = date('Y-m-d');
		$group = $this->euroDebtorGroup(['2020-01-01' => 745], "EUJ$menu");
		// the post's own currency and its rate today (none: no usable rate); the post is stored at 100, the posting's fallback
		$setups = [
			'USA' => ['rate' => 100, 'balance' => '20,00', 'dkk' => '149,00', 'norate' => false],
			'USB' => ['rate' => 700, 'balance' => '140,00', 'dkk' => '1.043,00', 'norate' => false],
			'USC' => ['rate' => null, 'balance' => '149,00', 'dkk' => '0,00', 'norate' => true],
		];
		$insert = "INSERT INTO openpost (konto_id, konto_nr, faktnr, amount, beskrivelse, udlignet, transdate, forfaldsdate, valuta, valutakurs, projekt, kladde_id, refnr)
			VALUES ($1, $2, $3, $4, $5, '0', $6, $6, $7, 100, '', 0, 0)";
		$got = [];
		$expected = [];
		$n = 20;
		foreach ($setups as $prefix => $setup) {
			$code = $prefix . $menu;
			$vk = (int)self::one("SELECT coalesce(max(kodenr::int), 0) + 1 AS k FROM grupper WHERE art = 'VK'")['k'];
			self::one("INSERT INTO grupper (beskrivelse, kodenr, kode, art, box1, box2, fiscal_year) VALUES ($1, $2, '', 'VK', $1, '', 0) RETURNING id", [$code, (string)$vk]);
			if ($setup['rate'] !== null) {
				self::rows('INSERT INTO valuta (gruppe, valdate, kurs) VALUES ($1, $2, $3)', [$vk, $today, $setup['rate']]);
			}
			foreach (['-' => -149, '+' => 149] as $sign => $amount) {
				$tag = 'F' . (++$n) . '0';
				$debtor = self::$fx->debtor();
				self::rows('UPDATE adresser SET gruppe = $1 WHERE id = $2', [$group, $debtor['id']]);
				self::rows($insert, [$debtor['id'], $debtor['kontonr'], $tag, $amount, "Faktura $tag", $today, $code]);
				$rows = $this->accountCard($debtor['kontonr'], $debtor['kontonr'], $menu);
				$row = $rows["Faktura $tag"] ?? null;
				$this->assertNotNull($row, "the post $tag is on the account card");
				$minus = $sign === '-' ? '-' : '';
				$got["$prefix$sign"] = [$row['saldo'], $row['title'], $row['link'], str_contains($row['tekst'], 'ingen kurs')];
				$expected["$prefix$sign"] = [$minus . $setup['balance'], 'DKK: ' . ($setup['dkk'] === '0,00' ? '' : $minus) . $setup['dkk'], null, $setup['norate']];
			}
		}
		$this->assertSame($expected, $got, 'converted with its own rate into EUR at 745, or kept and labelled without one; never a regulation link');
	}
}
