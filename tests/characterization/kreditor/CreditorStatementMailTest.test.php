<?php
// tests/characterization/kreditor/CreditorStatementMailTest.test.php
//
// Kreditor -> Rapporter -> Mail kontoudtog (kreditor/mail_kontoudtog.php) shows
// and mails a statement per supplier. The page is a copy of the customer page
// and read the account's currency from the customer groups (grupper art 'DG')
// instead of the supplier groups ('KG'), so a supplier in a EUR group got a
// statement in the currency of the customer group with the same number. Opened
// without a from-date, it looks for the first open date in the supplier's posts;
// a supplier with no posts stopped with a fatal error, and the next supplier in
// the same run reused the previous one's posts for that search.
//
// All data is made up. Requires the docker-compose stack - skips cleanly otherwise.
//
// History:
// 20261225 CL/MMR SST-1278 Created.
// 20261225 CL/MMR SST-1278 The creditor group's currency of the active fiscal year, when the next year has another (Codex round 1).
// 20261225 CL/MMR SST-1279 With several suppliers the form posts every supplier's e-mail, period and account, not only the last one's.

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

final class CreditorStatementMailTest extends CharacterizationTestCase
{
    /** A creditor in a copy of the first creditor group, with the group's currency set to $code. */
    private static function creditorInCurrency(string $code): array
    {
        $creditor = self::$fx->creditor();
        $kodenr = (int)self::one(
            "SELECT GREATEST(
                (SELECT COALESCE(max(kodenr::int), 0) FROM grupper WHERE art = 'KG'),
                (SELECT COALESCE(max(kodenr::int), 0) FROM grupper WHERE art = 'DG')) + 1 AS kodenr"
        )['kodenr'];
        self::rows(
            "INSERT INTO grupper (beskrivelse, kode, kodenr, art, box1, box2, box3, fiscal_year)
             SELECT 'Udland ' || $1, kode, $2, 'KG', box1, box2, $1, fiscal_year
               FROM grupper WHERE art = 'KG' AND kodenr = (SELECT min(kodenr) FROM grupper WHERE art = 'KG')",
            [$code, (string)$kodenr]
        );
        // A customer group with the same number in DKK: the number is all the two groups share.
        self::rows(
            "INSERT INTO grupper (beskrivelse, kode, kodenr, art, box1, box2, box3, fiscal_year)
             SELECT 'Kunder ' || $2, kode, $1, 'DG', box1, box2, 'DKK', fiscal_year
               FROM grupper WHERE art = 'DG' AND kodenr = (SELECT min(kodenr) FROM grupper WHERE art = 'DG')",
            [(string)$kodenr, (string)$kodenr]
        );
        self::rows('UPDATE adresser SET gruppe = $1 WHERE id = $2', [$kodenr, $creditor['id']]);
        return $creditor;
    }

    /** An open supplier invoice on the creditor, in DKK. */
    private static function invoice(array $creditor, float $amount, string $date, string $faktnr): void
    {
        self::rows(
            "INSERT INTO openpost (konto_id, konto_nr, faktnr, amount, refnr, beskrivelse, udlignet, transdate, forfaldsdate, valuta, valutakurs, kladde_id, projekt)
             VALUES ($1, $2, $3, $4, 1, $5, '0', $6, $6, 'DKK', 100, 0, '')",
            [$creditor['id'], $creditor['kontonr'], $faktnr, $amount, 'Leverandoerfaktura ' . $faktnr, $date]
        );
    }

    private static function open(string $query): string
    {
        $res = self::runChild('run_kreditor_mail_kontoudtog_page.php', [CharacterizationEnv::sessionId(), $query]);
        self::assertStringContainsString('CHARTEST_PAGE_DONE', $res['stdout'], "the page stopped:\n" . substr($res['stdout'] . $res['stderr'], -2000));
        return $res['stdout'];
    }

    public function test_the_statement_is_in_the_currency_of_the_supplier_group(): void
    {
        $creditor = self::creditorInCurrency('EUR');
        self::invoice($creditor, -500.00, date('Y') . '-01-15', '9301');

        $html = self::open('kontoliste=' . $creditor['id'] . '&kontoantal=1&dato_fra=01-01-' . date('Y') . '&dato_til=31-12-' . date('Y'));

        $this->assertMatchesRegularExpression('#<td align=right>EUR</td>#', $html, 'the supplier group\'s currency is shown');
    }

    public function test_a_supplier_without_posts_opens_without_a_from_date(): void
    {
        $creditor = self::$fx->creditor();

        $html = self::open('kontoliste=' . $creditor['id'] . '&kontoantal=1&dato_til=31-12-' . date('Y'));

        $this->assertStringContainsString('<td align=right>DKK</td>', $html, 'the statement is drawn');
        $this->assertStringContainsString('name="fra[1]" value="' . date('Y') . '-12-31"', $html, 'with no posts the period starts at its end, as on the customer page');
    }

    public function test_a_supplier_without_posts_does_not_reuse_the_previous_suppliers_posts(): void
    {
        $first = self::$fx->creditor();
        self::invoice($first, -300.00, (date('Y') - 1) . '-03-10', '9401');
        $second = self::$fx->creditor();

        $html = self::open('kontoliste=' . $first['id'] . ';' . $second['id'] . '&kontoantal=2&dato_til=31-12-' . date('Y'));

        $this->assertStringContainsString('<td align=left> 10-03-' . (date('Y') - 1) . '&nbsp;</td>', $html, 'the first supplier\'s statement starts at its first open post');
        $this->assertStringContainsString('name="fra[2]" value="' . date('Y') . '-12-31"', $html, 'the second supplier has no posts of its own to start from');
    }

    /** A creditor group can have another currency in another fiscal year; the active year's counts (Codex round 1). */
    public function test_the_currency_of_the_active_fiscal_year_is_used(): void
    {
        $creditor = self::creditorInCurrency('EUR');
        $gruppe = (string)self::one('SELECT gruppe FROM adresser WHERE id = $1', [$creditor['id']])['gruppe'];
        self::rows(
            "INSERT INTO grupper (beskrivelse, kode, kodenr, art, box1, box2, box3, fiscal_year)
             SELECT beskrivelse, kode, kodenr, art, box1, box2, 'USD', fiscal_year + 1 FROM grupper WHERE art = 'KG' AND kodenr = $1 AND fiscal_year = $2",
            [$gruppe, self::$regnaar]
        );
        // Rewriting the active year's row puts it after next year's row in an unordered read.
        self::rows("UPDATE grupper SET box3 = 'EUR' WHERE art = 'KG' AND kodenr = $1 AND fiscal_year = $2", [$gruppe, self::$regnaar]);
        $first = self::one("SELECT box3 FROM grupper WHERE art = 'KG' AND kodenr = $1", [$gruppe]);
        $this->assertSame('USD', $first['box3'], 'precondition: an unfiltered read finds next year\'s row first');
        self::invoice($creditor, -500.00, date('Y') . '-01-15', '9302');

        $html = self::open('kontoliste=' . $creditor['id'] . '&kontoantal=1&dato_fra=01-01-' . date('Y') . '&dato_til=31-12-' . date('Y'));

        $this->assertStringContainsString('<td align=right>EUR</td>', $html, 'the active fiscal year\'s currency');
        $this->assertStringNotContainsString('<td align=right>USD</td>', $html);
    }

    /**
     * Send mail(s) and Send som PDF work through the posted konto_id/email/fra/til rows. With several
     * suppliers the form only carried the last supplier's row, so only that one was mailed.
     */
    public function test_the_form_posts_every_suppliers_row(): void
    {
        $first = self::$fx->creditor();
        $second = self::$fx->creditor();
        self::rows('UPDATE adresser SET email = $1 WHERE id = $2', ['first@example.invalid', $first['id']]);
        self::rows('UPDATE adresser SET email = $1 WHERE id = $2', ['second@example.invalid', $second['id']]);
        self::invoice($first, -300.00, date('Y') . '-02-10', '9501');
        self::invoice($second, -400.00, date('Y') . '-03-10', '9502');

        $html = self::open('kontoliste=' . $first['id'] . ';' . $second['id'] . '&kontoantal=2&dato_fra=01-01-' . date('Y') . '&dato_til=31-12-' . date('Y'));

        preg_match_all('#<input[^>]*name="(konto_id|email|fra|til)\[(\d+)\]"[^>]*value="([^"]*)"#', $html, $m, PREG_SET_ORDER);
        $posted = array();
        foreach ($m as $field) {
            $posted[$field[1]][(int)$field[2]] = $field[3];
        }
        $this->assertSame([1 => (string)$first['id'], 2 => (string)$second['id']], $posted['konto_id'] ?? null, 'both suppliers are posted');
        $this->assertSame([1 => 'first@example.invalid', 2 => 'second@example.invalid'], $posted['email'] ?? null, 'each with its own e-mail');
        $this->assertSame([1 => date('Y') . '-01-01', 2 => date('Y') . '-01-01'], $posted['fra'] ?? null, 'each with its period start');
        $this->assertSame([1 => date('Y') . '-12-31', 2 => date('Y') . '-12-31'], $posted['til'] ?? null, 'each with its period end');
    }

    /** One supplier keeps its fields in the footer, as before. */
    public function test_a_single_supplier_keeps_its_fields_in_the_footer(): void
    {
        $creditor = self::$fx->creditor();
        self::rows('UPDATE adresser SET email = $1 WHERE id = $2', ['only@example.invalid', $creditor['id']]);
        self::invoice($creditor, -250.00, date('Y') . '-02-10', '9503');

        $html = self::open('kontoliste=' . $creditor['id'] . '&kontoantal=1&dato_fra=01-01-' . date('Y') . '&dato_til=31-12-' . date('Y'));

        $footer = substr($html, (int)strpos($html, 'id="fixedFooter"'));
        $this->assertStringContainsString('name="konto_id[1]" value="' . $creditor['id'] . '"', $footer);
        $this->assertStringContainsString('name="email[1]" value="only@example.invalid"', $footer);
        $this->assertSame(1, substr_count($html, 'name="konto_id['), 'one account field');
    }
}
