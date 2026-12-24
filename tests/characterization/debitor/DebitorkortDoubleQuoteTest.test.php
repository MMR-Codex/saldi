<?php
// tests/characterization/debitor/DebitorkortDoubleQuoteTest.test.php
//
// SST-1236: a double quote (") in Postnr., Hjemmeside, CVR-nr., Telefon,
// Mobilnummer, EAN-nr., Bank reg., Bank konto, Bank BIC or BS-nr. on the
// customer card (debitor/debitorkort.php), or in the delivery address's
// Postnr. and Telefon, was saved as typed, but the card printed it into
// value="..." as it was, so the field showed only the text before the first
// quote. The next Gem, even one made to change another field, saved what was
// left. Navn and Adresse were encoded with htmlentities() and kept the quote.
//
// Now the card shows each field whole, also the hidden Hjemmeside and EAN-nr.
// of a private customer, and a Gem without changes keeps it.
//
// The card is drawn and saved through the page itself (support/run_account_card_page.php),
// with the fields a browser posts for the drawn form and the values a browser shows.
//
// Requires the docker-compose stack - skips cleanly otherwise.
//
// History:
// 20261224 CL/MMR SST-1236 Created.

require_once __DIR__ . '/../support/CharacterizationTestCase.php';
require_once __DIR__ . '/../support/AccountCardForm.php';

final class DebitorkortDoubleQuoteTest extends CharacterizationTestCase
{
    private const PAGE = 'debitor/debitorkort.php';
    private const FORM = 'debitorkort';

    /** One value with a double quote per field of a company customer, each within the narrowest width a ledger gives the column. */
    private const QUOTED = [
        'firmanavn' => 'Hotel "Søtten"',
        'addr1' => 'Strandvej "B" 2',
        'postnr' => '"8000"',
        'web' => 'soetten.dk/"om"',
        'cvrnr' => '"DK"12345678',
        'tlf' => '12 34 "omstil"',
        'mobile' => '23 "privat"',
        'ean' => '"5790000"',
        'bank_reg' => '"1234"',
        'bank_konto' => '"0012345678"',
        'swift' => '"NDEA"',
        'pbs_nr' => '"12345"',
        'lev_postnr' => '"9000"',
        'lev_tlf' => '98 "lager"',
    ];

    /** @var list<int> adresser.id of the customers a test made */
    private array $accounts = [];

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        if (!isset(self::$tenant) || !self::$tenant) {
            return;
        }
        // The delivery address fields (Levering) are shown by the setting for the session's bruger_id: the test user's
        // id, or -1 when includes/online.php takes the session as a revisor session, so it is stored for both.
        $user = self::one("SELECT id FROM brugere WHERE brugernavn = 'chartest'");
        foreach ([(int)$user['id'], -1] as $userId) {
            self::rows("DELETE FROM settings WHERE var_name = 'vis_lev_addr' AND var_grp = 'ordrer' AND user_id = $1", [$userId]);
            self::rows("INSERT INTO settings (var_name, var_grp, var_value, user_id) VALUES ('vis_lev_addr', 'ordrer', 'on', $1)", [$userId]);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->accounts as $id) {
            self::rows('DELETE FROM kontakt_emails WHERE konto_id = $1', [$id]);
            self::rows('DELETE FROM delivery_addresses WHERE account_id = $1', [$id]);
            self::rows('DELETE FROM ansatte WHERE konto_id = $1', [$id]);
            self::rows('DELETE FROM adresser WHERE id = $1', [$id]);
        }
        $this->accounts = [];
    }

    public function test_saved_values_with_a_double_quote_are_shown_whole_and_a_plain_gem_keeps_them(): void
    {
        $id = $this->customer(['kontotype' => 'erhverv', 'pbs' => 'on'] + self::QUOTED);

        $html = $this->request('id=' . $id)['html'];
        $this->assertSame(self::QUOTED, AccountCardForm::shownValues($html, array_keys(self::QUOTED)), 'the card shows every field whole');

        $form = AccountCardForm::fields($html, self::FORM);
        $this->request($form['query'], $form['fields']);
        $this->assertSame(self::QUOTED, $this->saved($id, array_keys(self::QUOTED)), 'a Gem without changes keeps every field');
    }

    public function test_a_private_customer_keeps_the_hidden_hjemmeside_and_ean(): void
    {
        $hidden = ['web' => 'soetten.dk/"om"', 'ean' => '"5790000"'];
        $id = $this->customer(['kontotype' => 'privat', 'fornavn' => 'Anna', 'efternavn' => 'Hansen', 'firmanavn' => 'Anna Hansen'] + $hidden);

        $html = $this->request('id=' . $id)['html'];
        $this->assertSame($hidden, AccountCardForm::shownValues($html, array_keys($hidden)), 'the hidden fields carry the whole value');

        $form = AccountCardForm::fields($html, self::FORM);
        $this->request($form['query'], $form['fields']);
        $this->assertSame($hidden, $this->saved($id, array_keys($hidden)), 'a Gem without changes keeps them');
    }

    public function test_values_typed_with_a_double_quote_survive_the_next_gem(): void
    {
        $id = $this->customer(['kontotype' => 'erhverv']);
        $typed = ['tlf' => '12 34 "omstil"', 'web' => 'soetten.dk/"om"', 'bank_reg' => '"1234"', 'cvrnr' => '"DK"1234'];

        $form = AccountCardForm::fields($this->request('id=' . $id)['html'], self::FORM);
        $this->request($form['query'], self::typed($form['fields'], $typed));
        $this->assertSame($typed, $this->saved($id, array_keys($typed)), 'Gem saves what was typed');

        // The card drawn after the save, and a Gem with only Navn changed
        $html = $this->request('id=' . $id)['html'];
        $this->assertSame($typed, AccountCardForm::shownValues($html, array_keys($typed)), 'the card shows what was saved');
        $form = AccountCardForm::fields($html, self::FORM);
        $this->request($form['query'], self::typed($form['fields'], ['firmanavn' => 'Ny Navn ApS']));
        $this->assertSame($typed, $this->saved($id, array_keys($typed)), 'a Gem of another field keeps them');
    }

    /** @param array<string, string> $values columns of adresser to set on a new customer */
    private function customer(array $values): int
    {
        $id = (int)self::$fx->debtor()['id'];
        $this->accounts[] = $id;
        $set = [];
        $params = [$id];
        foreach ($values as $column => $value) {
            $params[] = $value;
            $set[] = "$column = $" . count($params);
        }
        self::rows('UPDATE adresser SET ' . implode(', ', $set) . ' WHERE id = $1', $params);
        return $id;
    }

    /**
     * @param list<string> $columns
     * @return array<string, string>
     */
    private function saved(int $id, array $columns): array
    {
        return self::one('SELECT ' . implode(', ', $columns) . ' FROM adresser WHERE id = $1', [$id]);
    }

    /**
     * One request to the card in a child process; it may not crash or end in the error box.
     *
     * @param list<array{0:string, 1:string}> $form the posted fields in form order, [] for a GET
     * @return array{html:string, alerts:list<string>}
     */
    private function request(string $query, array $form = []): array
    {
        $body = implode('&', array_map(static fn(array $field): string => urlencode($field[0]) . '=' . urlencode($field[1]), $form));
        $res = $this->runChildJson('run_account_card_page.php', [self::PAGE, $query, $body, CharacterizationEnv::sessionId()]);
        $what = ($form === [] ? 'GET' : 'POST') . ' ' . self::PAGE . "?$query";
        $this->assertStringNotContainsString('Fatal error', $res['html'], "$what crashed");
        $this->assertStringNotContainsString('Noget gik galt', $res['html'], "$what ended in the error box");
        foreach ($res['alerts'] as $alert) {
            $this->assertStringNotContainsString('Uforudset hændelse', $alert, "$what stopped with an unexpected error");
        }
        return $res;
    }

    /**
     * @param list<array{0:string, 1:string}> $fields
     * @param array<string, string> $changes
     * @return list<array{0:string, 1:string}>
     */
    private static function typed(array $fields, array $changes): array
    {
        foreach ($changes as $name => $value) {
            $found = false;
            foreach ($fields as $i => $field) {
                if ($field[0] === $name) {
                    $fields[$i][1] = $value;
                    $found = true;
                }
            }
            self::assertTrue($found, "the form has a $name field");
        }
        return $fields;
    }
}
