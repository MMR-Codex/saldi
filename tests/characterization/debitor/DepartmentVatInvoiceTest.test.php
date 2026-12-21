<?php
// tests/characterization/debitor/DepartmentVatInvoiceTest.test.php
//
// Regression test for SST-1161: an invoice from a department with department-controlled VAT was posted out of
// balance.
//
// With the setting maxDepVatRate_<afd> a department's sales carry the VAT of the department's VAT group
// (grupper art='SM', kodenr = afd). opret_ordrelinje() gives each new line that rate and VAT account, whatever the
// line's sales account's own VAT code is, and the order page saves the order's VAT from it. When the order was
// invoiced, batch_salg() wrote the sales account's own VAT code back onto the line. For a line on an account with a
// lower rate (19 % on an account for sales abroad, 25 % for the department) momsupdat() saw mixed rates and kept the
// header's VAT, so the receivable was booked at 25 % and the output VAT at 19 %. Before JOB-056 the voucher was posted
// out of balance (89,40 kr. on a customer's invoice in March 2026); since JOB-056 the balance check refuses it:
// "Bogføring afbrudt: ordren balancerer ikke".
//
// The order is made on the order page and invoiced with Fakturér, through support/run_debitor_order_page.php.
//
// Requires the docker-compose stack - skips cleanly otherwise.
//
// History:
// 20261219 CL/MMR SST-1161 Created.
//                 The 19 % VAT group gets its own VAT account; a VAT-free line and VAT groups without a VAT account are tested (Codex).
//                 A department VAT account that is not a whole number in the chart stops the invoice, on the page and for web services (Codex).
// 20261221 CL/MMR SST-1161 A department VAT group at rate 0 with an account outside the chart stops the invoice (Codex).
//                 A VAT-free line is not stopped by its sales account's VAT group, stays at 0 % and is posted with a taxable line on its account (Codex).

require_once __DIR__ . '/../support/CharacterizationTestCase.php';
require_once __DIR__ . '/../support/PageForm.php';

final class DepartmentVatInvoiceTest extends CharacterizationTestCase
{
    /** The department the orders are made in; its VAT group is the stock 25 % group (SM kodenr 1). */
    private const DEPARTMENT = 1;

    /** @var list<array{0:string, 1:array}> the statements that put back the settings a test changed */
    private array $restore = [];

    /** debitor/bogfor.php's page from the last pressFakturer() */
    private string $bogforHtml = '';

    protected function tearDown(): void
    {
        foreach (array_reverse($this->restore) as [$sql, $params]) {
            self::rows($sql, $params);
        }
        $this->restore = [];
    }

    /**
     * Two departments (grupper art='AFD'), so the order page draws its Afd. list and posts the order's department
     * back, with self::DEPARTMENT among them, until tearDown().
     */
    private function departments(): void
    {
        foreach ([self::DEPARTMENT, self::DEPARTMENT + 1] as $kodenr) {
            if (self::one("SELECT id FROM grupper WHERE art = 'AFD' AND kodenr = $1", [$kodenr]) === null) {
                $row = self::one(
                    "INSERT INTO grupper (beskrivelse, kode, kodenr, art, fiscal_year, box1) VALUES ($1, '', $2, 'AFD', $3, '') RETURNING id",
                    ["chartest afdeling $kodenr", $kodenr, self::$regnaar]
                );
                $this->restore[] = ['DELETE FROM grupper WHERE id = $1', [$row['id']]];
            }
        }
    }

    /** Department-controlled VAT for self::DEPARTMENT (setting maxDepVatRate_1), until tearDown(). */
    private function departmentVatOn(): void
    {
        $name = 'maxDepVatRate_' . self::DEPARTMENT;
        $this->assertNull(self::one('SELECT id FROM settings WHERE var_name = $1', [$name]), 'precondition: the tenant has no ' . $name);
        $row = self::one(
            "INSERT INTO settings (var_name, var_grp, var_value, var_description) VALUES ($1, 'orders', '25', 'chartest') RETURNING id",
            [$name]
        );
        $this->restore[] = ['DELETE FROM settings WHERE id = $1', [$row['id']]];
        $vatGroup = self::one(
            "SELECT box1, box2 FROM grupper WHERE art = 'SM' AND kodenr = $1 AND fiscal_year = $2",
            [self::DEPARTMENT, self::$regnaar]
        );
        $this->assertNotNull($vatGroup, 'precondition: the department has a VAT group');
        $this->assertEqualsWithDelta(25.0, (float)$vatGroup['box2'], 0.001, 'precondition: the department\'s VAT is 25 %');
    }

    /** A new account in the chart's spare high range, with VAT code $moms ('' for none). */
    private static function newAccount(string $name, string $moms): int
    {
        $free = self::one(
            "SELECT g AS kontonr FROM generate_series(9100, 9899) g
             WHERE NOT EXISTS (SELECT 1 FROM kontoplan k WHERE k.kontonr = g AND k.regnskabsaar = $1) ORDER BY g LIMIT 1",
            [self::$regnaar]
        );
        self::rows(
            "INSERT INTO kontoplan (kontonr, beskrivelse, kontotype, moms, lukket, primo, saldo, regnskabsaar)
             VALUES ($1, $2, 'D', $3, '', 0, 0, $4)",
            [(int)$free['kontonr'], "chartest $name", $moms, self::$regnaar]
        );
        return (int)$free['kontonr'];
    }

    /**
     * An item whose item group (a copy of the stock group) sells on $account, VAT-free with $vatFree.
     *
     * @return array{id:int, varenr:string, salgspris:float, kostpris:float, gruppe:int}
     */
    private static function itemOnAccount(int $account, float $price, bool $vatFree = false): array
    {
        $item = self::$fx->item(['salgspris' => $price, 'kostpris' => 50.00, 'beholdning' => 100]);
        $boxes = implode(', ', array_map(static fn(int $n): string => "box$n", range(1, 14)));
        $copied = str_replace(['box4,', 'box7,'], ['$3,', '$4,'], "$boxes,");
        $group = self::one(
            "INSERT INTO grupper (beskrivelse, kode, kodenr, art, fiscal_year, $boxes)
             SELECT 'chartest salg', kode, (SELECT max(kodenr) + 1 FROM grupper WHERE art = 'VG'), art, fiscal_year, "
            . rtrim($copied, ',') . " FROM grupper WHERE art = 'VG' AND kodenr = $1 AND fiscal_year = $2 RETURNING kodenr",
            [$item['gruppe'], self::$regnaar, (string)$account, $vatFree ? 'on' : '']
        );
        self::rows('UPDATE varer SET gruppe = $1 WHERE id = $2', [(int)$group['kodenr'], $item['id']]);
        $item['gruppe'] = (int)$group['kodenr'];
        return $item;
    }

    /**
     * An item whose item group sells on a new account with a 19 % VAT code (as an account for sales abroad). The 19 %
     * VAT group has its own VAT account, so the test sees which VAT account the VAT goes to.
     *
     * @return array{item: array{id:int, varenr:string}, account:int, vatAccount:int, vatCode:int}
     */
    private static function itemOnA19PercentAccount(float $price, bool $vatFree = false): array
    {
        [$account] = self::$fx->vatSalesAccountAt(19.0);
        $vatAccount = self::newAccount('salgsmoms 19 %', '');
        $code = (int)substr(trim((string)self::one('SELECT moms FROM kontoplan WHERE kontonr = $1 AND regnskabsaar = $2', [$account, self::$regnaar])['moms']), 1);
        self::rows("UPDATE grupper SET box1 = $1 WHERE art = 'SM' AND kodenr = $2 AND fiscal_year = $3", [(string)$vatAccount, $code, self::$regnaar]);
        $item = self::itemOnAccount($account, $price, $vatFree);
        return ['item' => $item, 'account' => $account, 'vatAccount' => $vatAccount, 'vatCode' => $code];
    }

    /** The VAT account (box1) of the stock 25 % VAT group. */
    private static function departmentVatAccount(): int
    {
        return (int)self::one(
            "SELECT box1 FROM grupper WHERE art = 'SM' AND kodenr = $1 AND fiscal_year = $2",
            [self::DEPARTMENT, self::$regnaar]
        )['box1'];
    }

    /**
     * A page, through support/run_debitor_order_page.php: a GET, or a POST of its form.
     *
     * @param array<string, string> $post
     */
    private function page(string $page, string $query, array $post = []): string
    {
        $res = $this->runChildJson(
            'run_debitor_order_page.php',
            [$query, CharacterizationEnv::sessionId(), $post === [] ? '' : http_build_query($post), $page]
        );
        $this->assertStringNotContainsString('Fatal error', $res['html'], "$page?$query crashed");
        return $res['html'];
    }

    /** The query of the page a meta refresh hands over to, or null. */
    private static function refreshTo(string $html, string $page): ?string
    {
        if (!preg_match('~content="0;URL=' . preg_quote($page, '~') . '\?([^"]*)"~', $html, $m)) {
            return null;
        }
        return html_entity_decode($m[1]);
    }

    /**
     * An order made on the order page in self::DEPARTMENT: opened from the customer (ordre.php?konto_id=), the
     * department set, each item typed into the new line and saved with Gem.
     *
     * @param list<array{0:string,1:string}> $lines varenr and Antal as typed
     * @return int the order's id
     */
    private function orderMadeOnThePage(array $debtor, array $lines): int
    {
        $before = (int)self::one('SELECT coalesce(max(id), 0) AS id FROM ordrer')['id'];
        $this->page('debitor/ordre.php', "konto_id={$debtor['id']}");
        $orderId = (int)self::one('SELECT coalesce(max(id), 0) AS id FROM ordrer WHERE konto_id = $1', [$debtor['id']])['id'];
        $this->assertGreaterThan($before, $orderId, 'the order page made an order for the customer');
        self::rows('UPDATE ordrer SET afd = $1 WHERE id = $2', [self::DEPARTMENT, $orderId]);
        foreach ($lines as [$varenr, $antal]) {
            $form = PageForm::fields($this->page('debitor/ordre.php', "id=$orderId"), 'ordre');
            $this->assertSame((string)self::DEPARTMENT, $form['afd'] ?? null, 'the order page posts the order\'s department');
            $form['vare0'] = $varenr;
            $form['dkan0'] = $antal;
            $form['save'] = 'Gem';
            $this->page('debitor/ordre.php', "id=$orderId", $form);
        }
        return $orderId;
    }

    /**
     * Fakturér on the order page, and the pages it hands over to: debitor/levering.php (fast invoicing), then
     * debitor/bogfor.php.
     *
     * @return string debitor/bogfor.php's refusal, or '' when it posted
     */
    private function pressFakturer(int $orderId): string
    {
        $form = PageForm::fields($this->page('debitor/ordre.php', "id=$orderId"), 'ordre');
        $form['doInvoice'] = 'Fakturér';
        $html = $this->page('debitor/ordre.php', "id=$orderId", $form);
        $levering = self::refreshTo($html, 'levering.php');
        if ($levering !== null) {
            $html = $this->page('debitor/levering.php', $levering);
        }
        $bogfor = self::refreshTo($html, 'bogfor.php');
        $this->assertNotNull($bogfor, 'Fakturér hands the order over to debitor/bogfor.php');
        $html = $this->page('debitor/bogfor.php', $bogfor);
        $this->bogforHtml = $html;
        return preg_match('~Svar (.*?)<br>~s', $html, $m) ? html_entity_decode($m[1], ENT_QUOTES, 'UTF-8') : '';
    }

    /** The invoice's credit (credit less debit) on $kontonr, in kr. */
    private static function credited(int $orderId, int $kontonr): float
    {
        return round((float)self::one(
            'SELECT coalesce(sum(kredit), 0) - coalesce(sum(debet), 0) AS amount FROM transaktioner WHERE ordre_id = $1 AND kontonr = $2',
            [$orderId, $kontonr]
        )['amount'], 2);
    }

    /** Asserts that the invoice's voucher balances, and returns its receivable (total debit), in kr. */
    private function balancedReceivable(int $orderId): float
    {
        $total = self::one('SELECT coalesce(sum(debet), 0) AS debet, coalesce(sum(kredit), 0) AS kredit FROM transaktioner WHERE ordre_id = $1', [$orderId]);
        $this->assertGreaterThan(0.0, (float)$total['debet'], 'the invoice is posted');
        $this->assertEqualsWithDelta((float)$total['debet'], (float)$total['kredit'], 0.005, 'the voucher balances');
        return round((float)$total['debet'], 2);
    }

    /**
     * The case of SST-1161: a department with department-controlled VAT at 25 % sells one item on its ordinary
     * 25 % account and one on an account with a 19 % VAT code. The order page gives both lines the department's 25 %
     * (2 x 125 + 200 = 450, VAT 112,50). The invoice keeps it: revenue 450, output VAT 112,50 on the department's VAT
     * account, receivable 562,50. It was refused: the line on the 19 % account got 19 % back at invoicing.
     */
    public function test_an_invoice_from_a_department_with_department_vat_keeps_the_department_vat(): void
    {
        $this->departments();
        $this->departmentVatOn();
        $abroad = self::itemOnA19PercentAccount(200.00);
        $ordinary = self::$fx->item(['salgspris' => 125.00, 'kostpris' => 50.00, 'beholdning' => 100]);
        $orderId = $this->orderMadeOnThePage(self::$fx->debtor(), [[$ordinary['varenr'], '2'], [$abroad['item']['varenr'], '1']]);

        $line = self::one('SELECT bogf_konto, momssats, vat_account FROM ordrelinjer WHERE ordre_id = $1 AND vare_id = $2', [$orderId, $abroad['item']['id']]);
        $this->assertSame(
            [$abroad['account'], 25.0, self::departmentVatAccount()],
            [(int)$line['bogf_konto'], (float)$line['momssats'], (int)$line['vat_account']],
            'precondition: the order page gives the line on the 19 % account the department\'s VAT'
        );
        $order = self::one('SELECT afd, sum, moms FROM ordrer WHERE id = $1', [$orderId]);
        $this->assertSame([self::DEPARTMENT, 450.0, 112.5], [(int)$order['afd'], (float)$order['sum'], (float)$order['moms']], 'precondition: the order\'s VAT is the department\'s 25 %');

        $refusal = $this->pressFakturer($orderId);

        $this->assertSame('', $refusal, 'posting is not refused (it was: Bogføring afbrudt: ordren balancerer ikke)');
        $order = self::one('SELECT status, sum, moms FROM ordrer WHERE id = $1', [$orderId]);
        $this->assertGreaterThanOrEqual(3, (int)$order['status'], 'the order is invoiced');
        $this->assertSame([450.0, 112.5], [(float)$order['sum'], (float)$order['moms']], 'the invoice is 450 + 112,50 VAT');
        $line = self::one('SELECT bogf_konto, momssats, vat_account FROM ordrelinjer WHERE ordre_id = $1 AND vare_id = $2', [$orderId, $abroad['item']['id']]);
        $this->assertSame(
            [$abroad['account'], 25.0, self::departmentVatAccount()],
            [(int)$line['bogf_konto'], (float)$line['momssats'], (int)$line['vat_account']],
            'the invoiced line keeps the department\'s VAT (it got the account\'s 19 %)'
        );
        $this->assertSame(562.5, $this->balancedReceivable($orderId), 'the receivable is 562,50');
        $this->assertSame(200.0, self::credited($orderId, $abroad['account']), 'revenue 200 on the line\'s own account');
        $this->assertSame(112.5, self::credited($orderId, self::departmentVatAccount()), 'output VAT 112,50 on the department\'s VAT account');
        $this->assertSame(0.0, self::credited($orderId, $abroad['vatAccount']), 'nothing on the 19 % VAT account');
    }

    /**
     * A VAT-free line keeps no VAT with department-controlled VAT on: the order page gives it 0 % and no VAT account,
     * and invoicing keeps it at 0 %. 2 x 125 at 25 % and 200 VAT-free = 450 + 62,50 VAT. The line gets the VAT account
     * a taxable line on its sales account gets (the department's), so bogfor_nu() adds such lines together.
     */
    public function test_a_vat_free_line_from_a_department_with_department_vat_stays_vat_free(): void
    {
        $this->departments();
        $this->departmentVatOn();
        $free = self::itemOnAccount(self::newAccount('salg momsfri', ''), 200.00, true);
        $ordinary = self::$fx->item(['salgspris' => 125.00, 'kostpris' => 50.00, 'beholdning' => 100]);
        $orderId = $this->orderMadeOnThePage(self::$fx->debtor(), [[$ordinary['varenr'], '2'], [$free['varenr'], '1']]);
        $line = self::one('SELECT momsfri, momssats, vat_account FROM ordrelinjer WHERE ordre_id = $1 AND vare_id = $2', [$orderId, $free['id']]);
        $this->assertSame(['on', 0.0, 0], [$line['momsfri'], (float)$line['momssats'], (int)$line['vat_account']], 'precondition: the line is VAT-free');

        $refusal = $this->pressFakturer($orderId);

        $this->assertSame('', $refusal, 'posting is not refused');
        $line = self::one('SELECT momssats, vat_account FROM ordrelinjer WHERE ordre_id = $1 AND vare_id = $2', [$orderId, $free['id']]);
        $this->assertSame([0.0, self::departmentVatAccount()], [(float)$line['momssats'], (int)$line['vat_account']], 'the invoiced line stays at 0 % (the department\'s 25 % was written on it)');
        $this->assertSame([450.0, 62.5], array_map('floatval', array_values(self::one('SELECT sum, moms FROM ordrer WHERE id = $1', [$orderId]))), 'the invoice is 450 + 62,50 VAT');
        $this->assertSame(512.5, $this->balancedReceivable($orderId), 'the receivable is 512,50');
        $this->assertSame(62.5, self::credited($orderId, self::departmentVatAccount()), 'output VAT 62,50, on the taxable lines only');
    }

    /**
     * A department VAT group without a VAT account is not used: invoicing gives the line its account's own VAT as
     * before, and a PHP error no longer ends the page. The order's VAT then does not match the lines, so the balance
     * check refuses the invoice as before, and nothing is posted.
     */
    public function test_a_department_vat_group_without_a_vat_account_is_not_used(): void
    {
        $this->departments();
        $this->departmentVatOn();
        $abroad = self::itemOnA19PercentAccount(200.00);
        $orderId = $this->orderMadeOnThePage(self::$fx->debtor(), [[$abroad['item']['varenr'], '1']]);
        $group = self::one("SELECT id, box1 FROM grupper WHERE art = 'SM' AND kodenr = $1 AND fiscal_year = $2", [self::DEPARTMENT, self::$regnaar]);
        $this->restore[] = ['UPDATE grupper SET box1 = $1 WHERE id = $2', [$group['box1'], $group['id']]];
        self::rows("UPDATE grupper SET box1 = '' WHERE id = $1", [$group['id']]);

        $refusal = $this->pressFakturer($orderId);

        $this->assertStringContainsString('balancerer ikke', $refusal, 'the balance check refuses the invoice as before');
        $this->assertNull(self::one('SELECT id FROM transaktioner WHERE ordre_id = $1 LIMIT 1', [$orderId]), 'nothing is posted');
        $line = self::one('SELECT momssats FROM ordrelinjer WHERE ordre_id = $1 AND vare_id = $2', [$orderId, $abroad['item']['id']]);
        $this->assertEqualsWithDelta(25.0, (float)$line['momssats'], 0.001, 'the refused invoice leaves the saved line as it was');
    }

    /**
     * A line whose own VAT group has no VAT account stops the invoice with a message naming the VAT code, and nothing is
     * posted. It ended the page with a PHP error («Unsupported operand types: string * int»).
     */
    public function test_a_vat_group_without_a_vat_account_stops_the_invoice_with_a_message(): void
    {
        $this->departments();
        $abroad = self::itemOnA19PercentAccount(200.00);
        $orderId = $this->orderMadeOnThePage(self::$fx->debtor(), [[$abroad['item']['varenr'], '1']]);
        $code = (int)substr(trim((string)self::one('SELECT moms FROM kontoplan WHERE kontonr = $1 AND regnskabsaar = $2', [$abroad['account'], self::$regnaar])['moms']), 1);
        self::rows("UPDATE grupper SET box1 = '' WHERE art = 'SM' AND kodenr = $1 AND fiscal_year = $2", [$code, self::$regnaar]);

        $this->pressFakturer($orderId);

        $this->assertStringContainsString("Momskode S$code mangler kontonummer for salgsmoms", $this->bogforHtml, 'the invoice stops with a message');
        $this->assertNull(self::one('SELECT id FROM transaktioner WHERE ordre_id = $1 LIMIT 1', [$orderId]), 'nothing is posted');
        $this->assertLessThan(3, (int)self::one('SELECT status FROM ordrer WHERE id = $1', [$orderId])['status'], 'the order is not invoiced');
    }

    /**
     * An order from the department in self::DEPARTMENT, one line of 200 on the 19 % account, saved on the order page with
     * the department's 25 %; then the department VAT group's account (SM box1) is set to $account, and its rate (SM box2)
     * to $rate when given, until tearDown().
     *
     * @return array{order:int, line:int, vatAccount:int}
     */
    private function departmentOrderWithVatAccount(string $account, ?string $rate = null): array
    {
        $this->departments();
        $this->departmentVatOn();
        $abroad = self::itemOnA19PercentAccount(200.00);
        $orderId = $this->orderMadeOnThePage(self::$fx->debtor(), [[$abroad['item']['varenr'], '1']]);
        $group = self::one("SELECT id, box1, box2 FROM grupper WHERE art = 'SM' AND kodenr = $1 AND fiscal_year = $2", [self::DEPARTMENT, self::$regnaar]);
        $this->restore[] = ['UPDATE grupper SET box1 = $1, box2 = $2 WHERE id = $3', [$group['box1'], $group['box2'], $group['id']]];
        self::rows('UPDATE grupper SET box1 = $1, box2 = $2 WHERE id = $3', [str_replace('{vat}', (string)$group['box1'], $account), $rate ?? $group['box2'], $group['id']]);
        $line = self::one('SELECT id FROM ordrelinjer WHERE ordre_id = $1 AND vare_id > 0', [$orderId]);
        return ['order' => $orderId, 'line' => (int)$line['id'], 'vatAccount' => (int)$group['box1']];
    }

    /** An account number with no row in the year's chart. */
    private static function accountNotInTheChart(): string
    {
        return (string)self::one(
            'SELECT g AS kontonr FROM generate_series(9100, 9899) g WHERE NOT EXISTS (SELECT 1 FROM kontoplan k WHERE k.kontonr = g AND k.regnskabsaar = $1) ORDER BY g DESC LIMIT 1',
            [self::$regnaar]
        )['kontonr'];
    }

    /** Nothing of the invoice is written, and the saved line is as the order page left it. */
    private function assertNothingInvoiced(array $case): void
    {
        $this->assertNull(self::one('SELECT id FROM transaktioner WHERE ordre_id = $1 LIMIT 1', [$case['order']]), 'nothing is posted');
        $this->assertNull(self::one('SELECT id FROM openpost WHERE refnr = $1 LIMIT 1', [$case['order']]), 'no open item');
        $this->assertLessThan(3, (int)self::one('SELECT status FROM ordrer WHERE id = $1', [$case['order']])['status'], 'the order is not invoiced');
        $line = self::one('SELECT momssats, vat_account FROM ordrelinjer WHERE id = $1', [$case['line']]);
        $this->assertSame([25.0, $case['vatAccount']], [(float)$line['momssats'], (int)$line['vat_account']], 'the saved line is unchanged');
    }

    /** @return array<string, array{0:string, 1:string}> the department VAT account as stored, and the message */
    public static function unusableDepartmentVatAccounts(): array
    {
        return [
            'not in the chart' => ['notInTheChart', 'findes ikke i kontoplanen'],
            'a fraction' => ['{vat}.5', 'har et ugyldigt kontonummer for salgsmoms'],
            'letters after the number' => ['{vat}x', 'har et ugyldigt kontonummer for salgsmoms'],
        ];
    }

    /**
     * A department VAT account that is not a whole account number in the year's chart stops the invoice with a message
     * naming the VAT code. It was posted: a number not in the chart got the VAT, and «7680.5» or «7680x» posted on 7680.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('unusableDepartmentVatAccounts')]
    public function test_an_unusable_department_vat_account_stops_the_invoice(string $account, string $message): void
    {
        $case = $this->departmentOrderWithVatAccount($account === 'notInTheChart' ? self::accountNotInTheChart() : $account);

        $this->pressFakturer($case['order']);

        $this->assertStringContainsString('Momskode S' . self::DEPARTMENT, $this->bogforHtml, 'the message names the VAT code');
        $this->assertStringContainsString($message, $this->bogforHtml, 'the invoice stops with a message');
        $this->assertNothingInvoiced($case);
    }

    /** A web service caller (remoteBooking, the APIs) gets the message back, and its transaction is closed. */
    public function test_an_unusable_department_vat_account_answers_a_web_service_caller(): void
    {
        $case = $this->departmentOrderWithVatAccount(self::accountNotInTheChart());

        $res = $this->runChildJson('run_order_invoice.php', ['invoice-webservice', $case['order'], CharacterizationEnv::testDb()]);

        $this->assertStringContainsString('findes ikke i kontoplanen', (string)$res['bogfor'], 'bogfor() answers with the message');
        $this->assertSame(0, $res['transactionDepth'], 'no transaction is left open');
        $this->assertTrue($res['connectionIdle'], 'the connection is idle');
        $this->assertNothingInvoiced($case);
    }

    /**
     * A department VAT group whose rate is 0 after the order was saved, with an account outside the chart: batch_salg()
     * writes 0 % on the line, momsupdat() gives it the order's 25 % again, and the VAT was posted on that account. The
     * invoice now stops with a message naming the VAT code, on the page and for a web service caller.
     */
    public function test_a_department_vat_group_at_rate_0_with_an_account_outside_the_chart_stops_the_invoice(): void
    {
        $case = $this->departmentOrderWithVatAccount(self::accountNotInTheChart(), '0');

        $this->pressFakturer($case['order']);

        $this->assertStringContainsString('Momskode S' . self::DEPARTMENT . ': kontonummer', $this->bogforHtml, 'the message names the VAT code');
        $this->assertStringContainsString('findes ikke i kontoplanen', $this->bogforHtml, 'the invoice stops with a message (the VAT was posted on the missing account)');
        $this->assertNothingInvoiced($case);
    }

    /** The same through a web service caller: bogfor() answers with the message, and its transaction is closed. */
    public function test_a_department_vat_group_at_rate_0_with_an_account_outside_the_chart_answers_a_web_service_caller(): void
    {
        $case = $this->departmentOrderWithVatAccount(self::accountNotInTheChart(), '0');

        $res = $this->runChildJson('run_order_invoice.php', ['invoice-webservice', $case['order'], CharacterizationEnv::testDb()]);

        $this->assertStringContainsString('findes ikke i kontoplanen', (string)$res['bogfor'], 'bogfor() answers with the message');
        $this->assertSame(0, $res['transactionDepth'], 'no transaction is left open');
        $this->assertTrue($res['connectionIdle'], 'the connection is idle');
        $this->assertNothingInvoiced($case);
    }

    /**
     * A department VAT group at rate 0 with a usable account still posts: the line gets the order's 25 % back and the
     * VAT goes on that account.
     */
    public function test_a_department_vat_group_at_rate_0_with_a_usable_account_posts_the_order_vat_on_it(): void
    {
        $case = $this->departmentOrderWithVatAccount('{vat}', '0');

        $this->assertSame('', $this->pressFakturer($case['order']), 'posting is not refused');

        $this->assertSame(250.0, $this->balancedReceivable($case['order']), 'the receivable is 200 + 50');
        $this->assertSame(50.0, self::credited($case['order'], $case['vatAccount']), 'output VAT 50 on the department\'s VAT account');
    }

    /** @return array<string, array{0:bool}> */
    public static function withAndWithoutDepartmentVat(): array
    {
        return ['with department VAT' => [true], 'without department VAT' => [false]];
    }

    /**
     * A VAT-free line on a sales account whose VAT code points at an account outside the chart: the line carries no VAT,
     * so the account is never checked and the invoice posts 200 with no VAT. The line stays at 0 % and contributes no VAT;
     * it keeps the VAT account a taxable line on its sales account gets, which bogfor_nu() uses to add the lines together
     * (it was stopped by the unused account, and before that it got the account's 19 % written on it).
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('withAndWithoutDepartmentVat')]
    public function test_a_vat_free_line_is_not_stopped_by_its_sales_accounts_vat_code(bool $departmentVat): void
    {
        [$orderId, $vatAccount] = $this->vatFreeOrderOnACodedAccount($departmentVat);

        $this->assertSame('', $this->pressFakturer($orderId), 'posting is not refused');

        $this->assertVatFreeInvoice($orderId, $vatAccount);
    }

    /** The same through a web service caller. */
    #[\PHPUnit\Framework\Attributes\DataProvider('withAndWithoutDepartmentVat')]
    public function test_a_vat_free_line_is_not_stopped_by_its_sales_accounts_vat_code_for_a_web_service_caller(bool $departmentVat): void
    {
        [$orderId, $vatAccount] = $this->vatFreeOrderOnACodedAccount($departmentVat);

        $res = $this->runChildJson('run_order_invoice.php', ['invoice-webservice', $orderId, CharacterizationEnv::testDb()]);

        $this->assertSame('OK', $res['bogfor'], 'bogfor() posts the invoice');
        $this->assertSame(0, $res['transactionDepth'], 'no transaction is left open');
        $this->assertTrue($res['connectionIdle'], 'the connection is idle');
        $this->assertVatFreeInvoice($orderId, $vatAccount);
    }

    /**
     * An order of one VAT-free item (item group VG box7) of 200, sold on an account with a 19 % VAT code whose VAT account
     * (SM box1) is not in the chart, saved on the order page, from self::DEPARTMENT with or without department VAT.
     *
     * @return array{0:int, 1:int} the order's id, and the VAT account a taxable line on its sales account gets at invoicing
     */
    private function vatFreeOrderOnACodedAccount(bool $departmentVat): array
    {
        $this->departments();
        if ($departmentVat) {
            $this->departmentVatOn();
        }
        $free = self::itemOnA19PercentAccount(200.00, true);
        $missing = self::accountNotInTheChart();
        self::rows("UPDATE grupper SET box1 = $1 WHERE art = 'SM' AND kodenr = $2 AND fiscal_year = $3", [$missing, $free['vatCode'], self::$regnaar]);
        $orderId = $this->orderMadeOnThePage(self::$fx->debtor(), [[$free['item']['varenr'], '1']]);
        $line = self::one('SELECT momsfri, momssats, vat_account FROM ordrelinjer WHERE ordre_id = $1 AND vare_id = $2', [$orderId, $free['item']['id']]);
        $this->assertSame(['on', 0.0, 0], [$line['momsfri'], (float)$line['momssats'], (int)$line['vat_account']], 'precondition: the line is VAT-free');
        $this->assertSame([200.0, 0.0], array_map('floatval', array_values(self::one('SELECT sum, moms FROM ordrer WHERE id = $1', [$orderId]))), 'precondition: 200 with no VAT');
        return [$orderId, $departmentVat ? self::departmentVatAccount() : (int)$missing];
    }

    /** The VAT-free order is invoiced: 200 posted with no VAT, and its line at 0 % with $vatAccount (never posted on). */
    private function assertVatFreeInvoice(int $orderId, int $vatAccount): void
    {
        $this->assertGreaterThanOrEqual(3, (int)self::one('SELECT status FROM ordrer WHERE id = $1', [$orderId])['status'], 'the order is invoiced');
        $this->assertSame(200.0, $this->balancedReceivable($orderId), 'the receivable is 200, no VAT');
        $line = self::one('SELECT momssats, vat_account FROM ordrelinjer WHERE ordre_id = $1 AND vare_id > 0', [$orderId]);
        $this->assertSame([0.0, $vatAccount], [(float)$line['momssats'], (int)$line['vat_account']], 'the invoiced line is at 0 % (it got the account\'s 19 %)');
        $this->assertSame(0.0, self::credited($orderId, $vatAccount), 'no VAT is posted');
    }

    /**
     * A VAT-free and a taxable item on the same sales account (19 % VAT code), 200 each: bogfor_nu() adds the two lines
     * together only when their VAT accounts match, so both lines' revenue is posted. With department VAT: 400 revenue,
     * 50 VAT on the department's VAT account; without: 400 revenue, 38 VAT on the 19 % VAT account.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('withAndWithoutDepartmentVat')]
    public function test_a_vat_free_and_a_taxable_line_on_one_sales_account_are_both_posted(bool $departmentVat): void
    {
        $this->departments();
        if ($departmentVat) {
            $this->departmentVatOn();
        }
        $taxable = self::itemOnA19PercentAccount(200.00);
        $free = self::itemOnAccount($taxable['account'], 200.00, true);
        $orderId = $this->orderMadeOnThePage(self::$fx->debtor(), [[$taxable['item']['varenr'], '1'], [$free['varenr'], '1']]);
        [$vat, $vatAccount] = $departmentVat ? [50.0, self::departmentVatAccount()] : [38.0, $taxable['vatAccount']];

        $this->assertSame('', $this->pressFakturer($orderId), 'posting is not refused');

        $this->assertSame(400.0 + $vat, $this->balancedReceivable($orderId), 'the receivable is 400 + VAT');
        $this->assertSame(400.0, self::credited($orderId, $taxable['account']), 'revenue 400 on the sales account, both lines');
        $this->assertSame($vat, self::credited($orderId, $vatAccount), 'VAT on the taxable line only');
        $line = self::one('SELECT momssats, vat_account FROM ordrelinjer WHERE ordre_id = $1 AND vare_id = $2', [$orderId, $free['id']]);
        $this->assertSame([0.0, $vatAccount], [(float)$line['momssats'], (int)$line['vat_account']], 'the VAT-free line is at 0 % with the taxable line\'s VAT account');
    }

    /** @return array<string, array{0:string}> */
    public static function usableDepartmentVatAccounts(): array
    {
        return ['as it is' => ['{vat}'], 'with a plus sign' => ['+{vat}'], 'with leading zeros' => ['00{vat}']];
    }

    /** The ways the database reads a whole account number still post the VAT on that account. */
    #[\PHPUnit\Framework\Attributes\DataProvider('usableDepartmentVatAccounts')]
    public function test_a_whole_department_vat_account_posts_the_vat_on_it(string $account): void
    {
        $case = $this->departmentOrderWithVatAccount($account);

        $this->assertSame('', $this->pressFakturer($case['order']), 'posting is not refused');

        $this->assertSame(250.0, $this->balancedReceivable($case['order']), 'the receivable is 200 + 50');
        $this->assertSame(50.0, self::credited($case['order'], $case['vatAccount']), 'output VAT 50 on the department\'s VAT account');
    }

    /**
     * Without department-controlled VAT nothing changes: the line on the 19 % account carries 19 % from the order
     * page to the posting. 2 x 125 at 25 % and 200 at 19 % = 450 + 62,50 + 38 VAT.
     */
    public function test_without_department_vat_a_line_keeps_its_accounts_own_vat(): void
    {
        $this->departments();
        $abroad = self::itemOnA19PercentAccount(200.00);
        $ordinary = self::$fx->item(['salgspris' => 125.00, 'kostpris' => 50.00, 'beholdning' => 100]);
        $orderId = $this->orderMadeOnThePage(self::$fx->debtor(), [[$ordinary['varenr'], '2'], [$abroad['item']['varenr'], '1']]);

        $line = self::one('SELECT momssats FROM ordrelinjer WHERE ordre_id = $1 AND vare_id = $2', [$orderId, $abroad['item']['id']]);
        $this->assertEqualsWithDelta(19.0, (float)$line['momssats'], 0.001, 'precondition: the line has its account\'s 19 %');

        $refusal = $this->pressFakturer($orderId);

        $this->assertSame('', $refusal, 'posting is not refused');
        $order = self::one('SELECT sum, moms FROM ordrer WHERE id = $1', [$orderId]);
        $this->assertSame([450.0, 100.5], [(float)$order['sum'], (float)$order['moms']], 'the invoice is 450 + 62,50 + 38 VAT');
        $line = self::one('SELECT bogf_konto, momssats, vat_account FROM ordrelinjer WHERE ordre_id = $1 AND vare_id = $2', [$orderId, $abroad['item']['id']]);
        $this->assertSame(
            [$abroad['account'], 19.0, $abroad['vatAccount']],
            [(int)$line['bogf_konto'], (float)$line['momssats'], (int)$line['vat_account']],
            'the invoiced line keeps its account\'s 19 %'
        );
        $this->assertSame(550.5, $this->balancedReceivable($orderId), 'the receivable is 550,50');
        $this->assertSame(200.0, self::credited($orderId, $abroad['account']), 'revenue 200 on the line\'s own account');
        $this->assertSame(38.0, self::credited($orderId, $abroad['vatAccount']), 'output VAT 38 on the 19 % VAT account');
    }
}
