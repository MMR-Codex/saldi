<?php
// tests/characterization/finans/ProvisionsrapportPageTest.test.php
//
// Finans -> Rapporter -> Provisionsrapport (finans/provisionsrapport.php).
//
// The page read several array keys as bare words ($r[ansat_id], $r1[box6], $r1[gruppe_id], $r1[ordre_id],
// $r1[faktdate], $r2[box8] ...). PHP 7 took an unknown constant as its own name with a warning; PHP 8 stops with
// «Undefined constant "ansat_id"», so the page stopped on its first lines for every user. With the keys quoted the
// report is drawn again. When the cut-off day (Indstillinger -> Provision, grupper DIV/1 box3) was never set,
// the page then stopped in predato() on «'' * 1» (Unsupported operand types); an empty cut-off day now counts as
// day 1, the previous calendar month.
// Two older faults on the same page, reachable once it opens: the cost source «Kostpris fra varekort» (DIV/1 box2 'kort')
// was never used, because varelinjer() read an unset global and always took the batch cost; and an employee name with an
// apostrophe broke the query that matches it with ordrer.ref (person source 'ref' and the default). Also: the section totals
// took the last invoice's debtor-group percentage (grupper DG box6) a second time, and the default person source compared
// kontoansvarlig «= NULL», so a customer without one was never matched by reference.
//
// Each test sets the commission settings and the user it opens the page as (the session user `chartest` in the
// tenant's brugere). The employees, the debtor group's commission rates and the invoices are made up in
// setUpBeforeClass(); the invoices are dated in the previous calendar month, the default period for cut-off day 1.
// The runner sends PHP's diagnostics to stderr; a test fails on any diagnostic from provisionsrapport.php.
//
// Requires the docker-compose stack - skips cleanly otherwise.
//
// History:
// 20261224 CL/MMR Created (SST-1228).

require_once __DIR__ . '/../support/CharacterizationTestCase.php';
require_once __DIR__ . '/../support/AppTimezone.php';

final class ProvisionsrapportPageTest extends CharacterizationTestCase
{
    use AppTimezone;

    private const USER = 'chartest';
    /** brugere.rettigheder with Provisionsrapport for all employees (position 4) and without it. */
    private const RIGHTS_ALL = '1111111111111111';
    private const RIGHTS_OWN = '1111011111111111';

    /** @var array<string,int> employee name => ansatte.id */
    private static array $employees = [];
    /** The default period of cut-off day 1: the previous calendar month, as the page prints it (d-m-Y). */
    private static string $periodStart = '';
    private static string $periodEnd = '';
    /** The month before that, for a chosen period (d-m-Y). */
    private static string $earlierStart = '';
    private static string $earlierEnd = '';
    /** The customer of O'Brien's invoice 7103 (adresser.id). */
    private static int $obrienCustomer = 0;

    public static function setUpBeforeClass(): void
    {
        self::useAppTimezone();
        parent::setUpBeforeClass();
        CharacterizationEnv::resyncSequences(self::$tenant);

        $first = new DateTimeImmutable('first day of last month');
        self::$periodStart = $first->format('d-m-Y');
        self::$periodEnd = $first->modify('last day of this month')->format('d-m-Y');
        self::$earlierStart = $first->modify('first day of last month')->format('d-m-Y');
        self::$earlierEnd = $first->modify('first day of last month')->modify('last day of this month')->format('d-m-Y');
        $invoiceDay = $first->modify('+9 days')->format('Y-m-d');

        $group = self::one("SELECT id, kodenr FROM grupper WHERE art = 'DG' ORDER BY kodenr LIMIT 1");
        $rates = ['chartest Sælger A' => 10, 'chartest Sælger B' => 5, 'chartest Uden provision' => 0, "chartest O'Brien" => 10,
                  'chartest Sælger C' => 10];
        foreach ($rates as $name => $rate) {
            $row = self::one("INSERT INTO ansatte (konto_id, navn, lukket) VALUES (0, $1, '') RETURNING id", [$name]);
            self::$employees[$name] = (int)$row['id'];
            self::rows(
                'INSERT INTO provision (gruppe_id, ansat_id, provision) VALUES ($1, $2, $3)',
                [(int)$group['id'], (int)$row['id'], $rate]
            );
        }
        $closed = self::one("INSERT INTO ansatte (konto_id, navn, lukket) VALUES (0, 'chartest Fratrådt', 'on') RETURNING id");
        self::rows('INSERT INTO provision (gruppe_id, ansat_id, provision) VALUES ($1, $2, 20)', [(int)$group['id'], (int)$closed['id']]);

        // Sælger A's customer: invoice 7101, 2 x 100,00 at cost 60,00 (DB 80,00), paid in the period.
        // Sælger B's customer: invoice 7102, 1 x 300,00 at cost 100,00 (DB 200,00), not paid.
        // O'Brien's order by reference (no kontoansvarlig): invoice 7103, 1 x 50,00 at cost 30,00 (DB 20,00), paid.
        $item1 = self::$fx->item(['salgspris' => 100.00, 'kostpris' => 60.00, 'stocked' => false]);
        $item2 = self::$fx->item(['salgspris' => 300.00, 'kostpris' => 100.00, 'stocked' => false]);
        $item3 = self::$fx->item(['salgspris' => 50.00, 'kostpris' => 30.00, 'stocked' => false]);
        self::invoice('chartest Sælger A', 'chartest', $item1, 2, '7101', $invoiceDay, '1');
        self::invoice('chartest Sælger B', 'chartest', $item2, 1, '7102', $invoiceDay, '0');
        $order = self::invoice(null, "chartest O'Brien", $item3, 1, '7103', $invoiceDay, '1');
        self::$obrienCustomer = (int)self::one('SELECT konto_id FROM ordrer WHERE id = $1', [$order])['konto_id'];

        // Sælger C's customers are in two more debtor groups, where the commission counts 50 % and 25 % (DG box6), with
        // a 10 % rate in both: 7105 (group 50 %, 2 x 100,00 at 60,00, DB 80,00 -> 8,00 x 50 % = 4,00, paid),
        // 7106 (group 25 %, 1 x 300,00 at 100,00, DB 200,00 -> 20,00 x 25 % = 5,00, paid) and
        // 7107 (group 25 %, 1 x 50,00 at 30,00, DB 20,00 -> 2,00 x 25 % = 0,50, not paid).
        foreach (['7105' => [50, $item1, 2, '1'], '7106' => [25, $item2, 1, '1'], '7107' => [25, $item3, 1, '0']] as $faktnr => [$pct, $item, $antal, $paid]) {
            $dg = self::one(
                "SELECT id, kodenr FROM grupper WHERE art = 'DG' AND beskrivelse = $1",
                [Fixtures::TAG . " $pct %"]
            ) ?? self::one(
                "INSERT INTO grupper (beskrivelse, kode, kodenr, art, box1, box2, box3, box4, box5, box6, fiscal_year)
                 SELECT $1, kode, (SELECT max(kodenr) + 1 FROM grupper WHERE art = 'DG'), art, box1, box2, box3, box4, box5, $2, fiscal_year
                 FROM grupper WHERE id = $3 RETURNING id, kodenr",
                [Fixtures::TAG . " $pct %", (string)$pct, (int)$group['id']]
            );
            if (!self::one('SELECT id FROM provision WHERE gruppe_id = $1 AND ansat_id = $2', [(int)$dg['id'], self::$employees['chartest Sælger C']])) {
                self::rows(
                    'INSERT INTO provision (gruppe_id, ansat_id, provision) VALUES ($1, $2, 10)',
                    [(int)$dg['id'], self::$employees['chartest Sælger C']]
                );
            }
            $order = self::invoice('chartest Sælger C', 'chartest', $item, $antal, (string)$faktnr, $invoiceDay, $paid);
            self::rows(
                'UPDATE adresser SET gruppe = $1 WHERE id = (SELECT konto_id FROM ordrer WHERE id = $2)',
                [(int)$dg['kodenr'], $order]
            );
        }

        // A customer without kontoansvarlig, reference «chartest Lager», with a stocked item: invoice 7104, 2 x 100,00,
        // card cost 60,00 a piece (120,00), batch cost 40,00 a piece (80,00), paid.
        $stocked = self::$fx->item(['salgspris' => 100.00, 'kostpris' => 60.00, 'stocked' => true]);
        $row = self::one("INSERT INTO ansatte (konto_id, navn, lukket) VALUES (0, 'chartest Lager', '') RETURNING id");
        self::$employees['chartest Lager'] = (int)$row['id'];
        self::rows('INSERT INTO provision (gruppe_id, ansat_id, provision) VALUES ($1, $2, 10)', [(int)$group['id'], (int)$row['id']]);
        $order = self::invoice(null, 'chartest Lager', $stocked, 2, '7104', $invoiceDay, '1');
        $line = self::one('SELECT id FROM ordrelinjer WHERE ordre_id = $1', [$order]);
        $kob = self::one(
            "INSERT INTO batch_kob (kobsdate, vare_id, pris, antal, rest, lager) VALUES ($1, $2, 40, 10, 8, 0) RETURNING id",
            [$invoiceDay, $stocked['id']]
        );
        self::rows(
            "INSERT INTO batch_salg (salgsdate, fakturadate, batch_kob_id, vare_id, linje_id, ordre_id, pris, antal, lager)
             VALUES ($1, $1, $2, $3, $4, $5, 100, 2, 0)",
            [$invoiceDay, (int)$kob['id'], $stocked['id'], (int)$line['id'], $order]
        );
    }

    public static function tearDownAfterClass(): void
    {
        parent::tearDownAfterClass();
        self::restoreTimezone();
    }

    /**
     * An invoiced order with reference $ref for a customer with $employee as kontoansvarlig (null = none), and its open item
     * (udlignet '1' = paid). Returns the order id.
     */
    private static function invoice(?string $employee, string $ref, array $item, float $antal, string $faktnr, string $day, string $udlignet): int
    {
        $debtor = self::$fx->debtor();
        // No kontoansvarlig is stored as 0: the default person source matches «kontoansvarlig = '0'» with the reference.
        self::rows(
            'UPDATE adresser SET kontoansvarlig = $1 WHERE id = $2',
            [$employee === null ? 0 : self::$employees[$employee], $debtor['id']]
        );
        $order = self::$fx->order($debtor, [['item' => $item, 'antal' => $antal]], ['status' => 3, 'ordredate' => $day]);
        self::rows('UPDATE ordrer SET fakturanr = $1, fakturadate = $2, ref = $3 WHERE id = $4', [$faktnr, $day, $ref, $order['id']]);
        self::rows(
            "INSERT INTO openpost (konto_id, konto_nr, faktnr, amount, beskrivelse, udlignet, transdate, udlign_date, forfaldsdate, valuta, valutakurs)
             VALUES ($1, $2, $3, $4, $5, $6, $7, $8, $7, 'DKK', 100)",
            [$debtor['id'], $debtor['kontonr'], $faktnr, $order['sum'] + $order['moms'], Fixtures::TAG . " faktura $faktnr", $udlignet, $day,
             $udlignet === '1' ? $day : null]
        );
        return $order['id'];
    }

    /**
     * Indstillinger -> Provision as grupper DIV/1 stores it (null = never saved, no row).
     *
     * @param array{0:string,1:string,2:string,3:string}|null $boxes box1 person source, box2 cost source, box3 cut-off day, box4 basis
     */
    private static function settings(?array $boxes): void
    {
        self::rows("DELETE FROM grupper WHERE art = 'DIV' AND kodenr = 1");
        if ($boxes !== null) {
            self::rows(
                "INSERT INTO grupper (beskrivelse, kodenr, art, box1, box2, box3, box4) VALUES ('Provisionsrapport', 1, 'DIV', $1, $2, $3, $4)",
                $boxes
            );
        }
    }

    /** The session user in the tenant's brugere, linked to $employee (null = no employee). */
    private static function user(?string $employee, string $rights): void
    {
        self::rows('DELETE FROM brugere WHERE brugernavn = $1', [self::USER]);
        self::rows(
            'INSERT INTO brugere (brugernavn, rettigheder, ansat_id, regnskabsaar) VALUES ($1, $2, $3, $4)',
            [self::USER, $rights, $employee === null ? null : self::$employees[$employee], self::$regnaar]
        );
    }

    private function page(?string $post = null): string
    {
        $args = [CharacterizationEnv::sessionId(), 'inframe=1'];
        if ($post !== null) {
            $args[] = $post;
        }
        $res = self::runChild('run_provisionsrapport_page.php', $args);
        $html = $res['stdout'];
        $this->assertStringNotContainsString('Noget gik galt', $html, "the page showed the error box:\n$html");
        $this->assertStringContainsString('<select name=periode>', $html, "the page was not drawn:\n$html\n{$res['stderr']}");
        $own = array_filter(explode("\n", $res['stderr']), static fn($l) => str_contains($l, 'provisionsrapport.php on line'));
        $this->assertSame([], array_values($own), 'diagnostics from provisionsrapport.php');
        return $html;
    }

    /**
     * The section of $employee: from their name to the next employee's name (or the end).
     *
     * @return array{paid:string, unpaid:string} the paid (or invoiced) part and the «not paid» part
     */
    private function section(string $html, string $employee): array
    {
        $start = strpos($html, "<b>$employee</b>");
        $this->assertNotFalse($start, "no section for $employee");
        $next = strpos($html, '<td colspan=\'3\'><b>', $start + 1);
        $part = substr($html, $start, $next === false ? null : $next - $start);
        $split = strpos($part, 'Fakturaer som ikke er betalt');
        return ['paid' => $split === false ? $part : substr($part, 0, $split), 'unpaid' => $split === false ? '' : substr($part, $split)];
    }

    /** The first option of the Periode select, the period shown, with its spacing normalised. */
    private function firstOption(string $html): string
    {
        $this->assertMatchesRegularExpression('/<select name=periode><option>[^<]*<\/option>/', $html);
        preg_match('/<select name=periode><option>([^<]*)<\/option>/', $html, $m);
        return preg_replace('/\s+/', ' ', trim($m[1]));
    }

    /** The «I alt» row of a section part: Kostpris|Salgspris|DB|Provision|. */
    private function total(string $part): string
    {
        $this->assertSame(1, preg_match('/<td colspan=3> I alt<\/td>(.*?)<\/tr>/s', $part, $m), "no total in:\n$part");
        return strip_tags(str_replace('</td>', '|', $m[1]));
    }

    /** The table row of invoice $faktnr: Fakturadato, Forfalds-/Betalingsdato, Fakturanr, Kostpris, Salgspris, DB, Provision. */
    private function invoiceRow(string $html, string $faktnr): string
    {
        $this->assertMatchesRegularExpression('/<tr><td>[^<]*<\/td><td>[^<]*<\/td><td [^>]*><u><span [^>]*>' . $faktnr . '<\/span><\/u><\/td>.*?<\/tr>/s', $html);
        preg_match('/<td [^>]*><u><span [^>]*>' . $faktnr . '<\/span><\/u><\/td>(.*?)<\/tr>/s', $html, $m);
        return strip_tags(str_replace('</td>', '|', $m[1]));
    }

    /** A user linked to an employee sees their own invoiced orders and the commission on them. */
    public function test_linked_employee_sees_commission_on_invoiced_orders(): void
    {
        self::settings(['kua', 'kort', '1', 'fak']);
        self::user('chartest Sælger A', self::RIGHTS_OWN);

        $html = $this->page();

        $this->assertStringContainsString('<b>chartest Sælger A</b>', $html);
        $this->assertStringNotContainsString('chartest Sælger B', $html);
        $this->assertStringContainsString('Fakturerede ordrer i perioden', $html);
        $this->assertSame(self::$periodStart . ' : ' . self::$periodEnd, $this->firstOption($html));
        // Kostpris 120,00, Salgspris 200,00, DB 80,00, Provision 10 % of DB = 8,00.
        $this->assertSame('120,00|200,00|80,00|8,00|', $this->invoiceRow($html, '7101'));
        $this->assertStringContainsString('>7101<', $this->section($html, 'chartest Sælger A')['paid']);
        $this->assertStringNotContainsString('>7102<', $html);
    }

    /**
     * A user with the right to see all employees gets one section per open employee with a commission rate, with paid
     * invoices in the chosen period and the unpaid ones.
     */
    public function test_all_employees_paid_and_unpaid_invoices_in_a_chosen_period(): void
    {
        self::settings(['kua', 'batch', '1', 'bet']);
        self::user(null, self::RIGHTS_ALL);

        $html = $this->page(http_build_query(['submit' => 'Periode', 'periode' => self::$periodStart . ' : ' . self::$periodEnd]));

        $this->assertStringContainsString('<b>chartest Sælger A</b>', $html);
        $this->assertStringContainsString('<b>chartest Sælger B</b>', $html);
        $this->assertStringNotContainsString('chartest Uden provision', $html);
        $this->assertStringNotContainsString('>7103<', $html); // O'Brien's order has no kontoansvarlig
        $this->assertStringNotContainsString('chartest Fratrådt', $html);
        $this->assertStringContainsString('Betalte fakturaer i peroiden', $html);
        $this->assertStringContainsString('Fakturaer som ikke er betalt', $html);
        // Paid 7101 (Sælger A, 10 %): DB 80,00 -> 8,00. Unpaid 7102 (Sælger B, 5 %): DB 200,00 -> 10,00.
        $this->assertSame('120,00|200,00|80,00|8,00|', $this->invoiceRow($html, '7101'));
        $this->assertSame('100,00|300,00|200,00|10,00|', $this->invoiceRow($html, '7102'));
        $a = $this->section($html, 'chartest Sælger A');
        $b = $this->section($html, 'chartest Sælger B');
        $this->assertStringContainsString('>7101<', $a['paid']);
        $this->assertStringNotContainsString('>7101<', $a['unpaid'] . $b['paid'] . $b['unpaid']);
        $this->assertStringContainsString('>7102<', $b['unpaid']);
        $this->assertStringNotContainsString('>7102<', $b['paid'] . $a['paid'] . $a['unpaid']);
        $this->assertSame(self::$periodStart . ' : ' . self::$periodEnd, $this->firstOption($html));

        // The month before: 7101 was paid in the previous month, so only the unpaid 7102 is listed.
        $html = $this->page(http_build_query(['submit' => 'Periode', 'periode' => self::$earlierStart . ' : ' . self::$earlierEnd]));
        $this->assertSame(self::$earlierStart . ' : ' . self::$earlierEnd, $this->firstOption($html));
        $this->assertStringNotContainsString('>7101<', $html);
        $this->assertStringContainsString('>7102<', $this->section($html, 'chartest Sælger B')['unpaid']);
        $this->assertSame('0,00|0,00|0,00|0,00|', $this->total($this->section($html, 'chartest Sælger A')['paid']));
    }

    /**
     * Each section total is the sum of its lines, also where the debtor group counts the commission at less than 100 %
     * and the invoices of one section are in groups with different percentages.
     */
    public function test_section_totals_are_the_sum_of_the_lines(): void
    {
        self::user('chartest Sælger C', self::RIGHTS_OWN);

        self::settings(['kua', 'kort', '1', 'bet']);
        $html = $this->page();
        $c = $this->section($html, 'chartest Sælger C');
        $this->assertSame('120,00|200,00|80,00|4,00|', $this->invoiceRow($html, '7105'));
        $this->assertSame('100,00|300,00|200,00|5,00|', $this->invoiceRow($html, '7106'));
        $this->assertSame('220,00|500,00|280,00|9,00|', $this->total($c['paid']));
        $this->assertSame('30,00|50,00|20,00|0,50|', $this->invoiceRow($html, '7107'));
        $this->assertSame('30,00|50,00|20,00|0,50|', $this->total($c['unpaid']));

        self::settings(['kua', 'kort', '1', 'fak']);
        $html = $this->page();
        $this->assertSame('250,00|550,00|300,00|9,50|', $this->total($this->section($html, 'chartest Sælger C')['paid']));
    }

    /**
     * The default person source takes the customers with the employee as kontoansvarlig, and the orders with their name as
     * reference for customers without one (NULL or 0), not for a customer with another kontoansvarlig.
     */
    public function test_default_person_source_without_kontoansvarlig(): void
    {
        self::user("chartest O'Brien", self::RIGHTS_OWN);
        self::settings(['', 'batch', '1', 'bet']);
        foreach (['NULL' => null, '0' => 0, 'another employee' => self::$employees['chartest Sælger A']] as $case => $manager) {
            self::rows('UPDATE adresser SET kontoansvarlig = $1 WHERE id = $2', [$manager, self::$obrienCustomer]);

            $html = $this->page();

            if ($manager === self::$employees['chartest Sælger A']) {
                $this->assertStringNotContainsString('>7103<', $html, $case);
            } else {
                $this->assertSame('30,00|50,00|20,00|2,00|', $this->invoiceRow($html, '7103'), $case);
            }
        }
        self::rows('UPDATE adresser SET kontoansvarlig = 0 WHERE id = $1', [self::$obrienCustomer]);
    }

    /** «Kostpris fra varekort» takes the item card's cost; the batch cost source the cost of the batches sold. */
    public function test_cost_source_card_or_batch(): void
    {
        self::user('chartest Lager', self::RIGHTS_OWN);

        self::settings(['ref', 'kort', '1', 'fak']);
        // Card cost 2 x 60,00 = 120,00, DB 80,00, 10 % = 8,00.
        $this->assertSame('120,00|200,00|80,00|8,00|', $this->invoiceRow($this->page(), '7104'));

        self::settings(['ref', 'batch', '1', 'fak']);
        // Batch cost 2 x 40,00 = 80,00, DB 120,00, 10 % = 12,00.
        $this->assertSame('80,00|200,00|120,00|12,00|', $this->invoiceRow($this->page(), '7104'));
    }

    /** An employee name with an apostrophe is matched with the order reference (person source 'ref' and the default). */
    public function test_employee_name_with_an_apostrophe(): void
    {
        self::user("chartest O'Brien", self::RIGHTS_OWN);
        self::rows('UPDATE adresser SET kontoansvarlig = 0 WHERE id = $1', [self::$obrienCustomer]);
        foreach (['ref' => ['ref', 'batch', '1', 'bet'], 'default' => ['', 'batch', '1', 'bet']] as $case => $boxes) {
            self::settings($boxes);

            $html = $this->page();

            $this->assertStringContainsString("<b>chartest O'Brien</b>", $html, $case);
            // 1 x 50,00 at cost 30,00, DB 20,00, 10 % = 2,00.
            $this->assertSame('30,00|50,00|20,00|2,00|', $this->invoiceRow($html, '7103'), $case);
        }
    }

    /** Without a cut-off day (never saved, or saved empty) the default period is the previous calendar month. */
    public function test_without_a_cut_off_day_the_default_period_is_the_previous_month(): void
    {
        self::user('chartest Sælger A', self::RIGHTS_OWN);
        foreach (['never saved' => null, 'saved empty' => ['kua', 'kort', '', 'fak']] as $case => $boxes) {
            self::settings($boxes);

            $html = $this->page();

            $this->assertStringContainsString('<b>chartest Sælger A</b>', $html, $case);
            $this->assertSame(self::$periodStart . ' : ' . self::$periodEnd, $this->firstOption($html), $case);
        }
    }

    /** A user without the right to see all employees and not linked to one is told so and sent back, as before. */
    public function test_user_without_employee_is_sent_back(): void
    {
        self::settings(['kua', 'kort', '1', 'fak']);
        self::user(null, self::RIGHTS_OWN);

        $html = self::runChild('run_provisionsrapport_page.php', [CharacterizationEnv::sessionId(), 'inframe=1'])['stdout'];

        $this->assertStringNotContainsString('Undefined constant', $html);
        $this->assertStringContainsString('er ikke linket til en medarbejder', $html);
        $this->assertStringNotContainsString('<b>chartest', $html);
    }
}
