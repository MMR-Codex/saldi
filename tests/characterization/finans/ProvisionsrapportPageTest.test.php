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
//
// Each test sets the commission settings and the user it opens the page as (the session user `chartest` in the
// tenant's brugere). The employees, the debtor group's commission rates and the invoices are made up in
// setUpBeforeClass(); the invoices are dated in the previous calendar month, the default period for cut-off day 1.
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

    public static function setUpBeforeClass(): void
    {
        self::useAppTimezone();
        parent::setUpBeforeClass();
        CharacterizationEnv::resyncSequences(self::$tenant);

        $first = new DateTimeImmutable('first day of last month');
        self::$periodStart = $first->format('d-m-Y');
        self::$periodEnd = $first->modify('last day of this month')->format('d-m-Y');
        $invoiceDay = $first->modify('+9 days')->format('Y-m-d');

        $group = self::one("SELECT id, kodenr FROM grupper WHERE art = 'DG' ORDER BY kodenr LIMIT 1");
        $rates = ['chartest Sælger A' => 10, 'chartest Sælger B' => 5, 'chartest Uden provision' => 0];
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
        $item1 = self::$fx->item(['salgspris' => 100.00, 'kostpris' => 60.00, 'stocked' => false]);
        $item2 = self::$fx->item(['salgspris' => 300.00, 'kostpris' => 100.00, 'stocked' => false]);
        self::invoice('chartest Sælger A', $item1, 2, '7101', $invoiceDay, '1');
        self::invoice('chartest Sælger B', $item2, 1, '7102', $invoiceDay, '0');
    }

    public static function tearDownAfterClass(): void
    {
        parent::tearDownAfterClass();
        self::restoreTimezone();
    }

    /** An invoiced order for a customer with $employee as kontoansvarlig, and its open item (udlignet '1' = paid). */
    private static function invoice(string $employee, array $item, float $antal, string $faktnr, string $day, string $udlignet): void
    {
        $debtor = self::$fx->debtor();
        self::rows('UPDATE adresser SET kontoansvarlig = $1 WHERE id = $2', [self::$employees[$employee], $debtor['id']]);
        $order = self::$fx->order($debtor, [['item' => $item, 'antal' => $antal]], ['status' => 3, 'ordredate' => $day]);
        self::rows('UPDATE ordrer SET fakturanr = $1, fakturadate = $2 WHERE id = $3', [$faktnr, $day, $order['id']]);
        self::rows(
            "INSERT INTO openpost (konto_id, konto_nr, faktnr, amount, beskrivelse, udlignet, transdate, udlign_date, forfaldsdate, valuta, valutakurs)
             VALUES ($1, $2, $3, $4, $5, $6, $7, $8, $7, 'DKK', 100)",
            [$debtor['id'], $debtor['kontonr'], $faktnr, $order['sum'] + $order['moms'], Fixtures::TAG . " faktura $faktnr", $udlignet, $day,
             $udlignet === '1' ? $day : null]
        );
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
        $html = self::runChild('run_provisionsrapport_page.php', $args)['stdout'];
        $this->assertStringNotContainsString('Undefined constant', $html);
        $this->assertStringNotContainsString('Unsupported operand types', $html);
        $this->assertStringContainsString('Provisionsrapport', $html, "the page was not drawn:\n$html");
        return $html;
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
        $this->assertStringContainsString('<option>' . self::$periodStart . ' : ' . self::$periodEnd . '</option>', $html);
        // Kostpris 120,00, Salgspris 200,00, DB 80,00, Provision 10 % of DB = 8,00.
        $this->assertSame('120,00|200,00|80,00|8,00|', $this->invoiceRow($html, '7101'));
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
        $this->assertStringNotContainsString('chartest Fratrådt', $html);
        $this->assertStringContainsString('Betalte fakturaer i peroiden', $html);
        $this->assertStringContainsString('Fakturaer som ikke er betalt', $html);
        // Paid 7101 (Sælger A, 10 %): DB 80,00 -> 8,00. Unpaid 7102 (Sælger B, 5 %): DB 200,00 -> 10,00.
        $this->assertSame('120,00|200,00|80,00|8,00|', $this->invoiceRow($html, '7101'));
        $this->assertSame('100,00|300,00|200,00|10,00|', $this->invoiceRow($html, '7102'));
        $this->assertLessThan(strpos($html, '<b>chartest Sælger B</b>'), strpos($html, '>7101<'));
        $this->assertGreaterThan(strpos($html, '<b>chartest Sælger B</b>'), strpos($html, '>7102<'));
    }

    /** Without a cut-off day (never saved, or saved empty) the default period is the previous calendar month. */
    public function test_without_a_cut_off_day_the_default_period_is_the_previous_month(): void
    {
        self::user('chartest Sælger A', self::RIGHTS_OWN);
        foreach (['never saved' => null, 'saved empty' => ['kua', 'kort', '', 'fak']] as $case => $boxes) {
            self::settings($boxes);

            $html = $this->page();

            $this->assertStringContainsString('<b>chartest Sælger A</b>', $html, $case);
            $this->assertStringContainsString('<option>' . self::$periodStart . ' : ' . self::$periodEnd . '</option>', $html, $case);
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
