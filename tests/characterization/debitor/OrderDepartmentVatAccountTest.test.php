<?php
// tests/characterization/debitor/OrderDepartmentVatAccountTest.test.php
//
// Changing the department (Afd.) on a customer order: with the setting maxDepVatRate_<department>, debitor/ordre.php
// gives the order and its item lines the rate and VAT account of the sales VAT code numbered as the department
// (grupper art 'SM', box2 and box1). When that VAT code has no VAT account, the update wrote vat_account = '' into a
// numeric column: an SQL error («Uforudset hændelse»), an error mail, and the order header already had the
// department's rate while its lines kept theirs. Now nothing is changed: the order keeps its department, rate,
// lines and warehouse, the rest of the form is saved, and the user is told why («Manglende konto for salgsmoms:
// momskode S.. for afdeling .. (afdelingen er ikke skiftet)», the form opret_ordrelinje() uses since SST-1250;
// «Manglende sats ...» for a rate that is not a number). Also when the department comes from a new Vor ref.
// (employee) with ourRefStockSwitch: that department's warehouse is not used either, and the «Ref ændret» alert
// names no department.
//
// Driven as a user drives it, through support/run_debitor_order_page.php: open the order, choose the department
// or the employee, press Gem. Made-up data only; the departments, VAT code, employees and item are the test's own.
//
// Requires the docker-compose stack - skips cleanly otherwise.
//
// History:
// 20261225 CL/MMR SST-1254 Created.

require_once __DIR__ . '/../support/CharacterizationTestCase.php';
require_once __DIR__ . '/../support/PageForm.php';

final class OrderDepartmentVatAccountTest extends CharacterizationTestCase
{
    /** The order's department, and the department with its own VAT code and maxDepVatRate setting. */
    private const FROM_DEPARTMENT = '16';
    private const DEPARTMENT = '17';

    /** @var list<int> varer.id of the items a test made */
    private array $items = [];
    /** @var list<int> adresser.id of the customers (and own company) a test made */
    private array $debtors = [];
    /** @var list<int> ansatte.id of the employees a test made */
    private array $employees = [];
    /** ordrer.id before the test: everything above it is the test's own */
    private int $lastOrderId = 0;

    protected function setUp(): void
    {
        $max = self::one('SELECT COALESCE(max(id), 0) AS id FROM ordrer');
        $this->lastOrderId = (int)$max['id'];
        $this->removeSetup();
        foreach ([self::FROM_DEPARTMENT, self::DEPARTMENT] as $department) {
            self::rows("INSERT INTO grupper (beskrivelse, art, kodenr, box1) VALUES ($1, 'AFD', $2, '')", [Fixtures::TAG . " afd $department", $department]);
        }
    }

    protected function tearDown(): void
    {
        self::rows('DELETE FROM ordrelinjer WHERE ordre_id > $1', [$this->lastOrderId]);
        self::rows('DELETE FROM ordrer WHERE id > $1', [$this->lastOrderId]);
        if ($this->items) {
            self::rows('DELETE FROM varer WHERE id = ANY($1::int[])', ['{' . implode(',', $this->items) . '}']);
        }
        if ($this->employees) {
            self::rows('DELETE FROM ansatte WHERE id = ANY($1::int[])', ['{' . implode(',', $this->employees) . '}']);
        }
        if ($this->debtors) {
            self::rows('DELETE FROM adresser WHERE id = ANY($1::int[])', ['{' . implode(',', $this->debtors) . '}']);
        }
        $this->items = $this->debtors = $this->employees = [];
        $this->removeSetup();
    }

    private function removeSetup(): void
    {
        self::rows("DELETE FROM settings WHERE var_name = 'maxDepVatRate_" . self::DEPARTMENT . "'");
        self::rows("DELETE FROM settings WHERE var_name = 'ourRefStockSwitch' AND var_grp = 'ordre'");
        self::rows("DELETE FROM grupper WHERE art = 'SM' AND kodenr = $1 AND fiscal_year = $2", [self::DEPARTMENT, self::$fx->regnaar()]);
        self::rows("DELETE FROM grupper WHERE art = 'AFD' AND kodenr IN ($1, $2)", [self::FROM_DEPARTMENT, self::DEPARTMENT]);
    }

    /** A sales VAT code with a VAT account of the tenant's own: [kodenr, box1]. */
    private function tenantVatCode(): array
    {
        $sm = self::one("SELECT kodenr, box1 FROM grupper WHERE art = 'SM' AND fiscal_year = $1 AND COALESCE(trim(box1), '') <> '' ORDER BY kodenr LIMIT 1", [self::$fx->regnaar()]);
        $this->assertNotNull($sm, 'the tenant has a sales VAT code with a VAT account');
        return [(string)$sm['kodenr'], (string)$sm['box1']];
    }

    /** The department's VAT code SM <DEPARTMENT>, a copy of the tenant's with this VAT account and rate, and the setting. */
    private function departmentVatCode(string $vatAccount, string $rate): void
    {
        [$kodenr] = $this->tenantVatCode();
        $year = self::$fx->regnaar();
        self::rows(
            "INSERT INTO grupper (beskrivelse, art, kodenr, kode, fiscal_year, box1, box2, box3, box4)
             SELECT $1, 'SM', $2, kode, fiscal_year, $3, $4, box3, box4 FROM grupper WHERE art = 'SM' AND kodenr = $5 AND fiscal_year = $6",
            [Fixtures::TAG . ' afdelingsmoms', self::DEPARTMENT, $vatAccount, $rate, $kodenr, $year]
        );
        self::rows("INSERT INTO settings (var_name, var_grp, var_value) VALUES ('maxDepVatRate_" . self::DEPARTMENT . "', 'ordre', $1)", [$rate]);
    }

    /** @return array{order:int, item:int} an open order in FROM_DEPARTMENT at 25 % with one item line on the tenant's VAT account */
    private function order(): array
    {
        [, $vatAccount] = $this->tenantVatCode();
        $item = self::$fx->item(['salgspris' => 100.00]);
        $this->items[] = (int)$item['id'];
        $debtor = self::$fx->debtor();
        $this->debtors[] = (int)$debtor['id'];
        $orderId = (int)self::$fx->order($debtor, [['item' => $item, 'pris' => 100.00]], ['status' => 0])['id'];
        self::rows('UPDATE ordrer SET afd = $1, momssats = 25 WHERE id = $2', [(int)self::FROM_DEPARTMENT, $orderId]);
        self::rows('UPDATE ordrelinjer SET vat_account = $1, momssats = 25, lager = 0 WHERE ordre_id = $2', [(int)$vatAccount, $orderId]);
        return ['order' => $orderId, 'item' => (int)$item['id']];
    }

    /**
     * debitor/ordre.php: a GET of this query, or a POST of the order form to ordre.php?id=.
     *
     * @param array<string, string> $post
     * @return array{html:string, warnings:list<string>}
     */
    private function page(string $query, array $post = []): array
    {
        $res = $this->runChildJson(
            'run_debitor_order_page.php',
            [$query, CharacterizationEnv::sessionId(), $post === [] ? '' : http_build_query($post)]
        );
        $this->assertStringNotContainsString('Fatal error', $res['html'], "ordre.php?$query crashed");
        return ['html' => (string)$res['html'], 'warnings' => $res['warnings'] ?? []];
    }

    /** The SQL errors the request ran into. */
    private static function sqlErrors(array $page): array
    {
        $errors = array_values(array_filter($page['warnings'], static fn(string $w): bool => stripos($w, 'pg_query') !== false));
        if (preg_match_all('/(Uforudset hændelse[^<"\n]*|invalid input syntax[^<"\n]*|syntax error[^<"\n]*)/i', $page['html'], $m)) {
            $errors = array_merge($errors, $m[1]);
        }
        return $errors;
    }

    /** Open the order, choose the department (or with $ref the employee Vor ref.), change Att. (another field of the form) and press Gem. */
    private function changeDepartment(int $orderId, ?string $ref = null): array
    {
        $form = PageForm::fields($this->page("id=$orderId")['html'], 'ordre');
        $this->assertArrayHasKey('afd', $form, 'the page has the department field');
        $this->assertSame(self::FROM_DEPARTMENT, $form['extAfd'] ?? null, 'the page knows the order\'s department');
        if ($ref === null) {
            $form['afd'] = self::DEPARTMENT;
        } else {
            $this->assertArrayHasKey('ref', $form, 'the page has the Vor ref. field');
            $this->assertArrayHasKey('oldRef', $form);
            $form['ref'] = $ref;
        }
        $this->assertArrayHasKey('kontakt', $form, 'the page has the Att. field');
        $form['kontakt'] = 'SST-1254 Att.';
        $form['save'] = 'Gem';
        return $this->page("id=$orderId", $form);
    }

    /** @return array{afd:string, momssats:float, kontakt:string, lines:list<array{momssats:float, vat_account:float}>} */
    private static function state(int $orderId): array
    {
        $order = self::one('SELECT afd, momssats::float8 AS momssats, kontakt FROM ordrer WHERE id = $1', [$orderId]);
        // ref and lager are read by the employee tests (refState())
        $lines = self::rows('SELECT momssats::float8 AS momssats, vat_account::float8 AS vat_account FROM ordrelinjer WHERE ordre_id = $1 AND vare_id > 0 ORDER BY id', [$orderId]);
        return ['afd' => (string)$order['afd'], 'momssats' => (float)$order['momssats'], 'kontakt' => (string)$order['kontakt'], 'lines' => $lines];
    }

    /** The department's VAT code has a rate but no VAT account: nothing about the department changes, and the user is told why. */
    public function test_a_department_vat_code_without_a_vat_account_keeps_the_department_and_says_why(): void
    {
        $this->departmentVatCode('', '12');
        $o = $this->order();
        [, $vatAccount] = $this->tenantVatCode();

        $saved = $this->changeDepartment($o['order']);

        $this->assertSame([], self::sqlErrors($saved), 'Gem runs no broken SQL');
        $this->assertStringContainsString(
            'Manglende konto for salgsmoms: momskode S' . self::DEPARTMENT . ' for afdeling ' . self::DEPARTMENT . ' (afdelingen er ikke skiftet)',
            $saved['html'],
            'the user is told why'
        );
        $state = self::state($o['order']);
        $this->assertSame(self::FROM_DEPARTMENT, $state['afd'], 'the order keeps its department');
        $this->assertEqualsWithDelta(25.0, $state['momssats'], 0.001, 'the order keeps its rate');
        $this->assertEqualsWithDelta([['momssats' => 25.0, 'vat_account' => (float)$vatAccount]], $state['lines'], 0.001, 'the lines keep their rate and VAT account');
        $this->assertSame('SST-1254 Att.', $state['kontakt'], 'the rest of the form is saved');
    }

    /** Control: the department's VAT code has its own VAT account: the order and its lines get its rate and account, as before. */
    public function test_a_department_vat_code_with_a_vat_account_moves_the_order_to_its_rate_and_account(): void
    {
        [, $lineAccount] = $this->tenantVatCode();
        $other = self::one('SELECT kontonr FROM kontoplan WHERE regnskabsaar = $1 AND kontonr <> $2 ORDER BY kontonr DESC LIMIT 1', [self::$fx->regnaar(), (int)$lineAccount]);
        $this->assertNotNull($other, 'the tenant has another account');
        $vatAccount = (string)$other['kontonr'];
        $this->departmentVatCode($vatAccount, '12');
        $o = $this->order();
        $this->assertEqualsWithDelta([['momssats' => 25.0, 'vat_account' => (float)$lineAccount]], self::state($o['order'])['lines'], 0.001, 'the line starts on another account');

        $saved = $this->changeDepartment($o['order']);

        $this->assertSame([], self::sqlErrors($saved), 'Gem runs no broken SQL');
        $this->assertStringNotContainsString('Manglende konto for salgsmoms', $saved['html']);
        $state = self::state($o['order']);
        $this->assertSame(self::DEPARTMENT, $state['afd']);
        $this->assertEqualsWithDelta(12.0, $state['momssats'], 0.001);
        $this->assertEqualsWithDelta([['momssats' => 12.0, 'vat_account' => (float)$vatAccount]], $state['lines'], 0.001);
        $this->assertSame('SST-1254 Att.', $state['kontakt']);
    }

    /** The department's VAT code has a blank VAT account (spaces) or no rate: the same refusal, nothing changes. */
    public function test_a_blank_account_or_a_missing_rate_keeps_the_department_and_says_why(): void
    {
        [, $vatAccount] = $this->tenantVatCode();
        foreach ([['   ', '12', 'Manglende konto'], [$vatAccount, '', 'Manglende sats']] as [$account, $rate, $message]) {
            $this->removeSetup();
            foreach ([self::FROM_DEPARTMENT, self::DEPARTMENT] as $department) {
                self::rows("INSERT INTO grupper (beskrivelse, art, kodenr, box1) VALUES ($1, 'AFD', $2, '')", [Fixtures::TAG . " afd $department", $department]);
            }
            $this->departmentVatCode($account, $rate);
            $o = $this->order();

            $saved = $this->changeDepartment($o['order']);

            $this->assertSame([], self::sqlErrors($saved), "$message: Gem runs no broken SQL");
            $this->assertStringContainsString(
                "$message for salgsmoms: momskode S" . self::DEPARTMENT . ' for afdeling ' . self::DEPARTMENT . ' (afdelingen er ikke skiftet)',
                $saved['html']
            );
            $state = self::state($o['order']);
            $this->assertSame(self::FROM_DEPARTMENT, $state['afd'], "$message: the order keeps its department");
            $this->assertEqualsWithDelta(25.0, $state['momssats'], 0.001);
            $this->assertEqualsWithDelta([['momssats' => 25.0, 'vat_account' => (float)$vatAccount]], $state['lines'], 0.001);
            $this->assertSame('SST-1254 Att.', $state['kontakt']);
        }
    }

    /**
     * Employees TestOld (department 16) and TestNew (department 17) of the tenant's own company, ourRefStockSwitch on,
     * and department 17 on warehouse 7 (grupper AFD box1); the order's Vor ref. is TestOld.
     */
    private function employees(int $orderId): void
    {
        $own = self::one("SELECT id FROM adresser WHERE art = 'S' ORDER BY id LIMIT 1");
        if ($own === null) {
            $own = self::one("INSERT INTO adresser (firmanavn, art, kontonr) VALUES ($1, 'S', '0') RETURNING id", [Fixtures::TAG . ' eget firma']);
            $this->debtors[] = (int)$own['id'];
        }
        foreach (['SST1254 TestOld' => self::FROM_DEPARTMENT, 'SST1254 TestNew' => self::DEPARTMENT] as $name => $department) {
            $row = self::one("INSERT INTO ansatte (konto_id, navn, afd, lukket) VALUES ($1, $2, $3, '') RETURNING id", [(int)$own['id'], $name, (int)$department]);
            $this->employees[] = (int)$row['id'];
        }
        self::rows("UPDATE grupper SET box1 = '7' WHERE art = 'AFD' AND kodenr = $1", [self::DEPARTMENT]);
        self::rows("INSERT INTO settings (var_name, var_grp, var_value) VALUES ('ourRefStockSwitch', 'ordre', 'on')");
        self::rows("UPDATE ordrer SET ref = 'SST1254 TestOld' WHERE id = $1", [$orderId]);
    }

    /** @return array{ref:string, lager:list<int>} */
    private static function refState(int $orderId): array
    {
        $order = self::one('SELECT ref FROM ordrer WHERE id = $1', [$orderId]);
        $lager = self::rows('SELECT COALESCE(lager, 0) AS lager FROM ordrelinjer WHERE ordre_id = $1 AND vare_id > 0 ORDER BY id', [$orderId]);
        return ['ref' => (string)$order['ref'], 'lager' => array_map(static fn(array $r): int => (int)$r['lager'], $lager)];
    }

    /** A new Vor ref. whose department's VAT code has no VAT account: the reference is saved, the department and its warehouse are not used. */
    public function test_a_new_employee_in_a_department_without_a_vat_account_keeps_the_department_and_warehouse(): void
    {
        $this->departmentVatCode('', '12');
        $o = $this->order();
        $this->employees($o['order']);
        [, $vatAccount] = $this->tenantVatCode();

        $saved = $this->changeDepartment($o['order'], 'SST1254 TestNew');

        $this->assertSame([], self::sqlErrors($saved), 'Gem runs no broken SQL');
        $this->assertStringContainsString("alert('Ref ændret til SST1254 TestNew');", $saved['html'], 'the reference alert names no department');
        $this->assertStringNotContainsString('& afd til', $saved['html']);
        $this->assertStringContainsString('Manglende konto for salgsmoms: momskode S' . self::DEPARTMENT . ' for afdeling ' . self::DEPARTMENT . ' (afdelingen er ikke skiftet)', $saved['html']);
        $state = self::state($o['order']);
        $this->assertSame(self::FROM_DEPARTMENT, $state['afd'], 'the order keeps its department');
        $this->assertEqualsWithDelta(25.0, $state['momssats'], 0.001);
        $this->assertEqualsWithDelta([['momssats' => 25.0, 'vat_account' => (float)$vatAccount]], $state['lines'], 0.001);
        $this->assertSame(['ref' => 'SST1254 TestNew', 'lager' => [0]], self::refState($o['order']), 'the reference is saved; the line gets no warehouse from the refused department');
        $this->assertSame('SST-1254 Att.', $state['kontakt']);
    }

    /** Control: a new Vor ref. whose department's VAT code has a VAT account moves the order to that department, its VAT and its warehouse, as before. */
    public function test_a_new_employee_in_a_department_with_a_vat_account_moves_the_order_as_before(): void
    {
        [, $lineAccount] = $this->tenantVatCode();
        $other = self::one('SELECT kontonr FROM kontoplan WHERE regnskabsaar = $1 AND kontonr <> $2 ORDER BY kontonr DESC LIMIT 1', [self::$fx->regnaar(), (int)$lineAccount]);
        $this->departmentVatCode((string)$other['kontonr'], '12');
        $o = $this->order();
        $this->employees($o['order']);

        $saved = $this->changeDepartment($o['order'], 'SST1254 TestNew');

        $this->assertSame([], self::sqlErrors($saved), 'Gem runs no broken SQL');
        $this->assertStringContainsString("alert('Ref ændret til SST1254 TestNew & afd til " . self::DEPARTMENT . "');", $saved['html']);
        $this->assertStringNotContainsString('Manglende konto for salgsmoms', $saved['html']);
        $state = self::state($o['order']);
        $this->assertSame(self::DEPARTMENT, $state['afd']);
        $this->assertEqualsWithDelta(12.0, $state['momssats'], 0.001);
        $this->assertEqualsWithDelta([['momssats' => 12.0, 'vat_account' => (float)$other['kontonr']]], $state['lines'], 0.001);
        $this->assertSame(['ref' => 'SST1254 TestNew', 'lager' => [7]], self::refState($o['order']), 'the line gets the department\'s warehouse, as before');
    }
}
