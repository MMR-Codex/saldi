<?php
// tests/characterization/debitor/OrderDepartmentVatAccountTest.test.php
//
// Changing the department (Afd.) on a customer order: with the setting maxDepVatRate_<department>, debitor/ordre.php
// gives the order and its item lines the rate and VAT account of the sales VAT code numbered as the department
// (grupper art 'SM', box2 and box1). When that VAT code has no VAT account, the update wrote vat_account = '' into a
// numeric column: an SQL error («Uforudset hændelse»), an error mail, and the order header already had the
// department's rate while its lines kept theirs. Now nothing is changed: the order keeps its department, rate and
// lines, the rest of the form is saved, and the user is told why («Manglende konto for salgsmoms: momskode S..
// for afdeling .. (afdelingen er ikke skiftet)»), the same message opret_ordrelinje() gives (SST-1250).
//
// Driven as a user drives it, through support/run_debitor_order_page.php: open the order, choose the department,
// press Gem. Made-up data only; the departments, VAT code and item are the test's own.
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
    /** @var list<int> adresser.id of the customers a test made */
    private array $debtors = [];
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
        if ($this->debtors) {
            self::rows('DELETE FROM adresser WHERE id = ANY($1::int[])', ['{' . implode(',', $this->debtors) . '}']);
        }
        $this->items = $this->debtors = [];
        $this->removeSetup();
    }

    private function removeSetup(): void
    {
        self::rows("DELETE FROM settings WHERE var_name = 'maxDepVatRate_" . self::DEPARTMENT . "'");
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
        self::rows('UPDATE ordrelinjer SET vat_account = $1, momssats = 25 WHERE ordre_id = $2', [(int)$vatAccount, $orderId]);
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

    /** Open the order, choose the department, change Att. (another field of the form) and press Gem. */
    private function changeDepartment(int $orderId): array
    {
        $form = PageForm::fields($this->page("id=$orderId")['html'], 'ordre');
        $this->assertArrayHasKey('afd', $form, 'the page has the department field');
        $this->assertSame(self::FROM_DEPARTMENT, $form['extAfd'] ?? null, 'the page knows the order\'s department');
        $form['afd'] = self::DEPARTMENT;
        $this->assertArrayHasKey('kontakt', $form, 'the page has the Att. field');
        $form['kontakt'] = 'SST-1254 Att.';
        $form['save'] = 'Gem';
        return $this->page("id=$orderId", $form);
    }

    /** @return array{afd:string, momssats:float, kontakt:string, lines:list<array{momssats:float, vat_account:float}>} */
    private static function state(int $orderId): array
    {
        $order = self::one('SELECT afd, momssats::float8 AS momssats, kontakt FROM ordrer WHERE id = $1', [$orderId]);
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
}
