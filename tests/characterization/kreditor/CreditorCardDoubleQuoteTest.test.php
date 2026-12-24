<?php
// tests/characterization/kreditor/CreditorCardDoubleQuoteTest.test.php
//
// SST-1236: a double quote (") in Postnr., E-mail, Hjemmeside, CVR-nr.,
// Telefon, Mobil or a bank field (Bank, Reg. nr., Konto, SWIFT nr.,
// FI kreditor nr.) on the creditor card (kreditor/kreditorkort.php) was saved
// as typed, but the card printed it into value="..." as it was, so the field
// showed only the text before the first quote. The next Gem, even one made to
// change another field, saved what was left. Navn and Adresse were encoded
// with htmlentities() and kept the quote.
//
// Now the card shows each field whole, a Gem without changes keeps it, and a
// new card opened from Create in the bill scan
// (?cvrnr=...&firmanavn=...&bank_reg=...&bank_konto=...) shows those values as
// given. The CVR lookup that ?cvrnr= starts gets the card's own CVR-nr. (on an
// existing card the saved one, also when the address has another or none) as
// a JavaScript string.
//
// The card is drawn and saved through the page itself (support/run_account_card_page.php),
// with the fields a browser posts for the drawn form and the values a browser shows.
//
// Requires the docker-compose stack - skips cleanly otherwise.
//
// History:
// 20261224 CL/MMR SST-1236 Created.
// 20261224 CL/MMR SST-1236 Codex r1: on an existing card the CVR lookup gets the card's own number, not the one in the address.

require_once __DIR__ . '/../support/CharacterizationTestCase.php';
require_once __DIR__ . '/../support/AccountCardForm.php';

use PHPUnit\Framework\Attributes\DataProvider;

final class CreditorCardDoubleQuoteTest extends CharacterizationTestCase
{
    private const PAGE = 'kreditor/kreditorkort.php';
    private const FORM = 'kreditorkort';

    /** One value with a double quote per field, each within the narrowest width a ledger gives the column (15). */
    private const QUOTED = [
        'firmanavn' => 'Hotel "Søtten"',
        'addr1' => 'Strandvej "B" 2',
        'postnr' => '"8000"',
        'email' => '"Søtten" <a@b.dk>',
        'web' => 'soetten.dk/"om"',
        'cvrnr' => '"DK"12345678',
        'tlf' => '12 34 "omstil"',
        'mobile' => '23 "privat"',
        'bank_navn' => 'Bank "Nord"',
        'bank_reg' => '"1234"',
        'bank_konto' => '"0012345678"',
        'swift' => '"NDEA"',
        'bank_fi' => '"71"',
    ];

    /** @var list<int> adresser.id of the creditors a test made or the card created */
    private array $accounts = [];

    protected function tearDown(): void
    {
        foreach ($this->accounts as $id) {
            self::rows('DELETE FROM ansatte WHERE konto_id = $1', [$id]);
            self::rows('DELETE FROM adresser WHERE id = $1', [$id]);
        }
        $this->accounts = [];
    }

    public function test_saved_values_with_a_double_quote_are_shown_whole_and_a_plain_gem_keeps_them(): void
    {
        $id = $this->creditor();
        $this->store($id, self::QUOTED);

        $html = $this->request('id=' . $id)['html'];
        $this->assertSame(self::QUOTED, AccountCardForm::shownValues($html, array_keys(self::QUOTED)), 'the card shows every field whole');

        $form = AccountCardForm::fields($html, self::FORM);
        $this->request($form['query'], $form['fields']);
        $this->assertSame(self::QUOTED, $this->saved($id, array_keys(self::QUOTED)), 'a Gem without changes keeps every field');
    }

    public function test_values_typed_with_a_double_quote_survive_the_next_gem(): void
    {
        $id = $this->creditor();
        $typed = ['email' => '"Søtten" <a@b.dk>', 'tlf' => '12 34 "omstil"', 'bank_navn' => 'Bank "Nord"', 'cvrnr' => '"DK"1234'];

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

    public function test_a_new_card_from_the_bill_scan_shows_name_cvr_and_bank_as_given_and_saves_them(): void
    {
        $given = ['cvrnr' => '12\'34"56', 'firmanavn' => 'Hotel "Søtten" & Co', 'bank_reg' => '"1234"', 'bank_konto' => '00"12'];
        $res = $this->request(http_build_query($given + ['returside' => 'ordreliste.php']));
        $this->assertSame($given, AccountCardForm::shownValues($res['html'], array_keys($given)), 'the new card shows the values from the link');
        // The CVR lookup gets the number as one JavaScript string: the quotes in it can't end the string early
        $this->assertStringContainsString(self::lookupCall($given['cvrnr']), $res['html']);

        $form = AccountCardForm::fields($res['html'], self::FORM);
        $this->request($form['query'], $form['fields']);
        $row = self::one('SELECT id, cvrnr, firmanavn, bank_reg, bank_konto FROM adresser WHERE art = $1 AND firmanavn = $2', ['K', $given['firmanavn']]);
        $this->assertNotNull($row, 'Gem created the creditor with the name from the link');
        $this->accounts[] = (int)$row['id'];
        unset($row['id']);
        $this->assertSame($given, $row, 'Gem saved the values from the link');
    }

    /** @return iterable<string, array{0:string}> the CVR-nr. in the address of an existing card */
    public static function otherCvrInTheAddress(): iterable
    {
        yield 'another number' => ['87654321'];
        yield 'empty' => [''];
    }

    #[DataProvider('otherCvrInTheAddress')]
    public function test_the_cvr_lookup_on_an_existing_card_uses_the_cards_own_number(string $inAddress): void
    {
        $id = $this->creditor();
        $this->store($id, ['cvrnr' => '"DK"12345678']);

        $html = $this->request(http_build_query(['id' => $id, 'cvrnr' => $inAddress]))['html'];
        $this->assertSame(['cvrnr' => '"DK"12345678'], AccountCardForm::shownValues($html, ['cvrnr']), 'the field shows the saved CVR-nr.');
        $this->assertStringContainsString(self::lookupCall('"DK"12345678'), $html, 'the lookup gets the CVR-nr. the field shows');
        $this->assertSame(1, substr_count($html, 'cvrapi('), 'one lookup');
    }

    /** The script line a card with ?cvrnr= prints for the CVR lookup of $cvr. */
    private static function lookupCall(string $cvr): string
    {
        return 'cvrapi(' . json_encode($cvr, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ", 'dk', 'vat');";
    }

    /** @param array<string, string> $values */
    private function store(int $id, array $values): void
    {
        $set = [];
        $params = [$id];
        foreach ($values as $column => $value) {
            $params[] = $value;
            $set[] = "$column = $" . count($params);
        }
        self::rows('UPDATE adresser SET ' . implode(', ', $set) . ' WHERE id = $1', $params);
    }

    /**
     * @param list<string> $columns
     * @return array<string, string>
     */
    private function saved(int $id, array $columns): array
    {
        return self::one('SELECT ' . implode(', ', $columns) . ' FROM adresser WHERE id = $1', [$id]);
    }

    private function creditor(): int
    {
        $creditor = self::$fx->creditor();
        $this->accounts[] = $creditor['id'];
        return $creditor['id'];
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
