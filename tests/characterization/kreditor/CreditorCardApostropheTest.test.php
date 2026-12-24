<?php
// tests/characterization/kreditor/CreditorCardApostropheTest.test.php
//
// SST-1235: Gem on the creditor card (kreditor/kreditorkort.php) with an
// apostrophe in E-mail, Telefon, Mobil, Hjemmeside, CVR-nr., Postnr or a bank
// field (Bank, Reg. nr., Konto, FI kreditor nr., SWIFT nr.), for example the
// bank "Bank of St. John's" or the e-mail o'brien@example.com, showed
// "Uforudset hændelse", saved nothing and sent a "SALDI Fejl - modify" mail:
// these fields went into the insert and update as typed, while Navn and
// Adresse were escaped with db_escape_string(). A value with an apostrophe
// and a comma could also change another column of the creditor.
//
// Now every field is saved exactly as typed, a second Gem keeps it, no other
// column changes, and a card that created nothing (the number is taken) is
// drawn again with what was typed, not with the apostrophe doubled.
//
// The card is drawn and saved through the page itself (support/run_account_card_page.php),
// with the fields a browser posts for the drawn form.
//
// Requires the docker-compose stack - skips cleanly otherwise.
//
// History:
// 20261224 CL/MMR SST-1235 Created.
// 20261224 CL/MMR SST-1235 Codex r1: a Gem without payment days (Kontant, Efterkrav, Forud) raises no deprecation.

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

final class CreditorCardApostropheTest extends CharacterizationTestCase
{
    private const PAGE = 'kreditor/kreditorkort.php';
    private const UNEXPECTED = 'Uforudset hændelse';

    /** One value with an apostrophe per text field on the card, each within the narrowest width a ledger gives the column (15). */
    private const TYPED = [
        'email' => "o'brien@ex.dk",
        'tlf' => "12 34'56",
        'mobile' => "20'30 40",
        'web' => "o'brien.dk",
        'cvrnr' => "DE'123",
        'postnr' => "12'4",
        'bank_navn' => "Bank of St. John's",
        'bank_reg' => "12'3",
        'bank_konto' => "123'4",
        'bank_fi' => "71'123",
        'swift' => "AB'C",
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

    public function test_a_new_creditor_is_created_with_every_field_exactly_as_typed(): void
    {
        $name = "SST1235 O'Brien " . bin2hex(random_bytes(3));
        $mails = self::mailCount();
        $form = $this->draw('');
        $res = $this->request(self::PAGE, $form['query'], $this->typed($form, ['firmanavn' => $name, 'bynavn' => "St. John's"] + self::TYPED));

        $this->assertNoUnexpected($res);
        $row = self::one("SELECT * FROM adresser WHERE firmanavn = $1 AND art = 'K'", [$name]);
        $this->assertNotNull($row, 'the creditor is created');
        $this->accounts[] = (int)$row['id'];
        foreach (self::TYPED + ['bynavn' => "St. John's"] as $field => $value) {
            $this->assertSame($value, $row[$field], "$field is saved as typed");
        }
        $this->assertSame($mails, self::mailCount(), 'no error mail');
    }

    /** @return array<string, array{0:string}> */
    public static function oneField(): array
    {
        $cases = [];
        foreach (self::TYPED as $field => $value) {
            $cases[$field] = [$field];
        }
        return $cases;
    }

    /**
     * Each field on its own, as the ticket's steps: an existing creditor gets the value and keeps every other column.
     */
    #[PHPUnit\Framework\Attributes\DataProvider('oneField')]
    public function test_an_existing_creditor_saves_one_field_with_an_apostrophe_and_keeps_the_rest(string $field): void
    {
        $id = $this->creditor();
        $before = $this->savedAsDrawn($id);
        $form = $this->draw('id=' . $id);
        $res = $this->request(self::PAGE, $form['query'], $this->typed($form, [$field => self::TYPED[$field]]));

        $this->assertNoUnexpected($res);
        $after = self::one('SELECT * FROM adresser WHERE id = $1', [$id]);
        $this->assertSame(self::TYPED[$field], $after[$field], "$field is saved as typed");
        $this->assertSame(self::without($before, [$field]), self::without($after, [$field]), "only $field changes");
    }

    public function test_an_apostrophe_and_a_comma_in_telefon_is_stored_in_telefon_only(): void
    {
        $id = $this->creditor();
        $before = $this->savedAsDrawn($id);
        $typed = "1', iban='X";
        $form = $this->draw('id=' . $id);
        $res = $this->request(self::PAGE, $form['query'], $this->typed($form, ['tlf' => $typed]));

        $this->assertNoUnexpected($res);
        $after = self::one('SELECT * FROM adresser WHERE id = $1', [$id]);
        $this->assertSame($typed, $after['tlf']);
        $this->assertSame($before['iban'], $after['iban'], 'the IBAN column is not touched');
        $this->assertSame(self::without($before, ['tlf']), self::without($after, ['tlf']), 'only Telefon changes');
    }

    public function test_all_fields_at_once_survive_a_second_gem_unchanged(): void
    {
        $id = $this->creditor();
        $mails = self::mailCount();
        $form = $this->draw('id=' . $id);
        $res = $this->request(self::PAGE, $form['query'], $this->typed($form, ['firmanavn' => "St. John's Supply", 'notes' => "Ring til O'Brien"] + self::TYPED));
        $this->assertNoUnexpected($res);
        $first = self::one('SELECT * FROM adresser WHERE id = $1', [$id]);
        foreach (self::TYPED as $field => $value) {
            $this->assertSame($value, $first[$field], "$field is saved as typed");
        }

        // The card drawn after the save shows the values as typed, and Gem without changes stores them again unchanged
        $again = $this->draw('id=' . $id);
        foreach (self::TYPED as $field => $value) {
            $this->assertSame($value, self::field($again, $field), "the card shows $field as saved");
        }
        $res = $this->request(self::PAGE, $again['query'], $again['fields']);
        $this->assertNoUnexpected($res);
        $this->assertSame(self::without($first, []), self::without(self::one('SELECT * FROM adresser WHERE id = $1', [$id]), []));
        $this->assertSame($mails, self::mailCount(), 'no error mail');
    }

    public function test_a_new_card_with_a_taken_number_is_drawn_again_with_what_was_typed(): void
    {
        $taken = self::$fx->creditor();
        $this->accounts[] = $taken['id'];
        $name = "SST1235 dublet " . bin2hex(random_bytes(3));
        $form = $this->draw('');
        $res = $this->request(self::PAGE, $form['query'], $this->typed($form, ['ny_kontonr' => $taken['kontonr'], 'firmanavn' => "O'Brien $name"] + self::TYPED));

        $this->assertContains('Der findes allerede en kreditor med Leverand&oslash;rnr: ' . $taken['kontonr'], $res['alerts']);
        $this->assertSame([], self::rows("SELECT id FROM adresser WHERE firmanavn = $1", ["O'Brien $name"]), 'nothing is created');
        $again = self::formOf($res['html']);
        $this->assertSame("O'Brien $name", self::field($again, 'firmanavn'), 'Navn is shown as typed, not doubled');
        $this->assertSame($taken['kontonr'], self::field($again, 'ny_kontonr'), 'the typed number is shown, to be changed');
        foreach (self::TYPED as $field => $value) {
            $this->assertSame($value, self::field($again, $field), "$field is shown as typed");
        }

        // With a free number the same form creates the creditor with the values as typed
        $free = (string)((int)$taken['kontonr'] + 500);
        $res = $this->request(self::PAGE, $again['query'], $this->typed($again, ['ny_kontonr' => $free]));
        $this->assertNoUnexpected($res);
        $row = self::one("SELECT * FROM adresser WHERE firmanavn = $1 AND art = 'K'", ["O'Brien $name"]);
        $this->assertNotNull($row, 'the corrected card creates the creditor');
        $this->accounts[] = (int)$row['id'];
        $this->assertSame($free, $row['kontonr']);
        foreach (self::TYPED as $field => $value) {
            $this->assertSame($value, $row[$field], "$field is saved as typed");
        }
    }

    /** @return array<string, array{0:string}> */
    public static function termsWithoutDays(): array
    {
        return ['Kontant' => ['Kontant'], 'Efterkrav' => ['Efterkrav'], 'Forud' => ['Forud']];
    }

    /**
     * Kontant, Efterkrav and Forud draw no field for the payment days, so the next Gem posts none. It stores 0 days and
     * the other fields as typed, without a warning or a deprecation (a null passed on to db_escape_string()).
     */
    #[PHPUnit\Framework\Attributes\DataProvider('termsWithoutDays')]
    public function test_a_gem_without_payment_days_stores_zero_days_and_raises_nothing(string $terms): void
    {
        $id = $this->creditor();
        $this->assertSame('14', $this->savedAsDrawn($id)['betalingsdage'], 'Netto with days keeps them');

        $form = $this->draw('id=' . $id);
        $res = $this->request(self::PAGE, $form['query'], $this->typed($form, ['betalingsbet' => $terms]));
        $this->assertNoUnexpected($res);

        $again = $this->draw('id=' . $id);
        $this->assertNull(self::field($again, 'betalingsdage'), "$terms draws no payment days");
        $res = $this->request(self::PAGE, $again['query'], $this->typed($again, ['bank_navn' => self::TYPED['bank_navn']]));
        $this->assertNoUnexpected($res);
        $this->assertSame([], array_values(array_filter($res['warnings'], static fn(string $w): bool => str_contains($w, 'betalingsdage'))), 'no warning for the missing payment days');
        $this->assertSame([], array_values(array_filter($res['deprecations'], static fn(string $w): bool => str_starts_with($w, 'includes/db_query.php:'))), 'nothing passes null to the database functions');
        $this->assertSame(['betalingsbet' => $terms, 'betalingsdage' => '0', 'bank_navn' => self::TYPED['bank_navn']],
            self::one('SELECT betalingsbet, betalingsdage, bank_navn FROM adresser WHERE id = $1', [$id]));
    }

    /** @param array{alerts:list<string>, html:string} $res */
    private function assertNoUnexpected(array $res): void
    {
        foreach ($res['alerts'] as $alert) {
            $this->assertStringNotContainsString(self::UNEXPECTED, $alert, 'Gem does not stop with an unexpected error');
        }
        $this->assertStringNotContainsString(self::UNEXPECTED, $res['html']);
    }

    /**
     * Gem the card once as it is drawn, so the columns every Gem writes (an empty field is stored as '', not NULL)
     * are as a Gem leaves them, and return the row.
     *
     * @return array<string, mixed>
     */
    private function savedAsDrawn(int $id): array
    {
        $form = $this->draw('id=' . $id);
        $this->assertNoUnexpected($this->request(self::PAGE, $form['query'], $form['fields']));
        return self::one('SELECT * FROM adresser WHERE id = $1', [$id]);
    }

    /**
     * The row without the given columns, and without modtime, which every write moves.
     *
     * @param array<string, mixed> $row
     * @param list<string> $changed
     * @return array<string, mixed>
     */
    private static function without(array $row, array $changed): array
    {
        foreach (array_merge($changed, ['modtime']) as $column) {
            unset($row[$column]);
        }
        return $row;
    }

    /** The mails captured so far by the local test mail stand-in (MAILCAPTURE_DIR), or 0 where none is set up. */
    private static function mailCount(): int
    {
        $dir = (string)getenv('MAILCAPTURE_DIR');
        return $dir !== '' && is_dir($dir) ? count(glob($dir . '/*') ?: []) : 0;
    }

    private function creditor(): int
    {
        $creditor = self::$fx->creditor();
        $this->accounts[] = $creditor['id'];
        return $creditor['id'];
    }

    /**
     * Draw the card and return what a browser posts when Gem/opdatér is pressed.
     *
     * @return array{query:string, fields:list<array{0:string, 1:string}>}
     */
    private function draw(string $query): array
    {
        return self::formOf($this->request(self::PAGE, $query)['html']);
    }

    /**
     * One request to the card in a child process; it may not crash or raise a warning from the lines this fix added.
     *
     * @param list<array{0:string, 1:string}> $form the posted fields in form order, [] for a GET
     * @return array{html:string, alerts:list<string>, warnings:list<string>, deprecations:list<string>, posted:list<string>}
     */
    private function request(string $page, string $query, array $form = []): array
    {
        $body = implode('&', array_map(static fn(array $field): string => urlencode($field[0]) . '=' . urlencode($field[1]), $form));
        $err = tmpfile();
        $cmd = [PHP_BINARY, __DIR__ . '/../support/run_account_card_page.php', $page, $query, $body, CharacterizationEnv::sessionId()];
        $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => $err], $pipes);
        $this->assertIsResource($proc, 'the child php starts');
        fclose($pipes[0]);
        $stdout = (string)stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        proc_close($proc);
        rewind($err);
        $stderr = (string)stream_get_contents($err);
        fclose($err);
        $lines = array_values(array_filter(explode("\n", trim($stdout))));
        $res = $lines !== [] ? json_decode(end($lines), true) : null;
        $what = ($form === [] ? 'GET' : 'POST') . " $page?$query";
        $this->assertIsArray($res, "$what answered no JSON line.\nstdout: $stdout\nstderr: $stderr");
        $this->assertStringNotContainsString('Fatal error', $stderr . $res['html'], "$what crashed");
        $this->assertStringNotContainsString('Noget gik galt', $res['html'], "$what ended in the error box");
        $own = array_values(array_filter($res['warnings'], static fn(string $w): bool => str_starts_with($w, 'includes/kreditorCreate.php:')));
        $this->assertSame([], $own, "$what raised warnings in includes/kreditorCreate.php");
        return $res;
    }

    /**
     * The fields of a drawn form with the given fields changed, as the user typed them.
     *
     * @param array{query:string, fields:list<array{0:string, 1:string}>} $form
     * @param array<string, string> $changes
     * @return list<array{0:string, 1:string}>
     */
    private function typed(array $form, array $changes): array
    {
        $fields = $form['fields'];
        foreach ($changes as $name => $value) {
            $found = false;
            foreach ($fields as $i => $field) {
                if ($field[0] === $name) {
                    $fields[$i][1] = $value;
                    $found = true;
                }
            }
            $this->assertTrue($found, "the form has a $name field");
        }
        return $fields;
    }

    /** @param array{query:string, fields:list<array{0:string, 1:string}>} $form */
    private static function field(array $form, string $name): ?string
    {
        foreach ($form['fields'] as $field) {
            if ($field[0] === $name) {
                return $field[1];
            }
        }
        return null;
    }

    /**
     * The fields a browser posts for the card's form (name kreditorkort) as it was drawn, and the query string of its
     * action: as AccountCardStaleSaveTest::formOf(), with the Gem/opdatér button (the first submit named "submit").
     *
     * @return array{query:string, fields:list<array{0:string, 1:string}>}
     */
    private static function formOf(string $html): array
    {
        $html = preg_replace(['#<script\b.*?</script\s*>#is', '#<!--.*?-->#s'], '', $html);
        $attr = '((?:[^>"\']|"[^"]*"|\'[^\']*\')*)';
        preg_match_all("#<form\\b$attr>|</form\\s*>|<input\\b$attr>|<textarea\\b$attr>(.*?)</textarea\\s*>|<select\\b$attr>(.*?)</select\\s*>#is", $html, $tags, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        $current = null;
        $formId = null;
        $action = null;
        $fields = [];
        $pressed = null;
        foreach ($tags as $tag) {
            $start = strtolower(substr($tag[0], 0, 6));
            if (str_starts_with($start, '<form')) {
                $attrs = self::attributes((string)$tag[1]);
                $current = $attrs['name'] ?? '';
                if ($current === 'kreditorkort' && $action === null) {
                    $formId = $attrs['id'] ?? null;
                    $action = $attrs['action'] ?? '';
                }
                continue;
            }
            if (str_starts_with($start, '</form')) {
                $current = null;
                continue;
            }
            $attrs = self::attributes((string)($tag[2] ?? $tag[3] ?? $tag[5]));
            $owner = isset($attrs['form']) ? ($formId !== null && $attrs['form'] === $formId) : ($current === 'kreditorkort');
            $name = $attrs['name'] ?? '';
            if (!$owner || $name === '' || isset($attrs['disabled'])) {
                continue;
            }
            if ($start === '<input') {
                $type = strtolower($attrs['type'] ?? 'text');
                if (in_array($type, ['submit', 'image', 'button', 'reset', 'file'], true)) {
                    if ($type === 'submit' && $name === 'submit' && $pressed === null) {
                        $pressed = [$name, $attrs['value'] ?? ''];
                    }
                    continue;
                }
                if (in_array($type, ['checkbox', 'radio'], true) && !isset($attrs['checked'])) {
                    continue;
                }
                $fields[] = [$name, $attrs['value'] ?? (in_array($type, ['checkbox', 'radio'], true) ? 'on' : '')];
            } elseif (str_starts_with($start, '<texta')) {
                $fields[] = [$name, preg_replace('/^\r?\n/', '', html_entity_decode((string)$tag[4], ENT_QUOTES | ENT_HTML5, 'UTF-8'))];
            } else {
                preg_match_all("#<option\\b$attr>(.*?)(?=<option\\b|</optgroup|$)#is", (string)$tag[6], $options, PREG_SET_ORDER);
                $chosen = null;
                foreach ($options as $option) {
                    $optionAttrs = self::attributes($option[1]);
                    $value = $optionAttrs['value'] ?? trim(html_entity_decode(strip_tags($option[2]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                    if ($chosen === null || isset($optionAttrs['selected'])) {
                        $chosen = $value;
                    }
                }
                if ($chosen !== null) {
                    $fields[] = [$name, $chosen];
                }
            }
        }
        self::assertNotNull($action, 'the page draws the kreditorkort form');
        self::assertNotNull($pressed, 'the kreditorkort form has a Gem/opdatér button');
        $fields[] = $pressed;
        return ['query' => (string)parse_url(html_entity_decode($action, ENT_QUOTES | ENT_HTML5, 'UTF-8'), PHP_URL_QUERY), 'fields' => $fields];
    }

    /** @return array<string, string> a tag's attributes, lower-case names, the first of a repeated name */
    private static function attributes(string $text): array
    {
        preg_match_all('#([^\s=/>"\']+)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+)))?#s', $text, $matches, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        $attrs = [];
        foreach ($matches as $match) {
            $name = strtolower($match[1]);
            if (!array_key_exists($name, $attrs)) {
                $attrs[$name] = html_entity_decode((string)($match[2] ?? $match[3] ?? $match[4] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
        }
        return $attrs;
    }
}
