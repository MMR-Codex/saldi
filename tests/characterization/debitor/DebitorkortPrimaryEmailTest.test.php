<?php
// tests/characterization/debitor/DebitorkortPrimaryEmailTest.test.php
//
// The customer card's «E-mail» field (debitor/debitorkort.php) is the customer's main e-mail: the kontakt_emails row
// of type hoved, or without a type. An extra e-mail of another type (Ordre, Kontoudtog, ...) stays under «Ekstra
// e-mails», keeps its type, and is never copied to adresser.email, which the customer list shows and the invoice
// lookup falls back to. Until SST-1225 the card put whatever row came first in the field, so a customer without a
// main e-mail showed its Ordre address as its e-mail, Gem copied it to adresser.email, and typing the real address
// overwrote the Ordre row and gave the new address the type Ordre.
// Without a main row the field shows adresser.email, so Gem keeps it as the main e-mail (Morten 2026-12-22).
//
// The card is drawn and its form posted as a browser does (support/run_account_card_page.php).
// Requires the docker-compose stack - skips cleanly otherwise.
//
// History:
// 20261222 CL/SS SST-1225 Created.
// 20261222 CL/SS SST-1225 CodeRabbit: an extra e-mail keeps a type stored in capitals or not in the list, and the customer e-mail is encoded in the field.
//                A second main e-mail under «Ekstra e-mails» stays a main e-mail on Gem.
// 20261223 CL/SS SST-1225 «brug mail» stays ticked on a card whose only e-mails are typed rows (momocoder14, ZaynSaul).
//                Clearing the E-mail field does not make an extra with tabs around hoved the main e-mail (CodeRabbit).

declare(strict_types=1);

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

final class DebitorkortPrimaryEmailTest extends CharacterizationTestCase
{
    private const PAGE = 'debitor/debitorkort.php';
    private const ORDRE = 'ordre@lager.test';

    private static bool $warmedUp = false;

    /** @var list<int> adresser.id of the customers a test made */
    private array $customers = [];

    protected function setUp(): void
    {
        if (!self::$warmedUp) {
            // The first debtor card a tenant draws creates its categories row (grupper DebInfo), and that card's Gem
            // stops on the missing status fields; draw one up front, as AccountCardStaleSaveTest does.
            $this->request('id=' . $this->customer(''));
            self::$warmedUp = true;
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->customers as $id) {
            self::rows('DELETE FROM kontakt_emails WHERE konto_id = $1', [$id]);
            self::rows('DELETE FROM delivery_addresses WHERE account_id = $1', [$id]);
            self::rows('DELETE FROM ansatte WHERE konto_id = $1', [$id]);
            self::rows('DELETE FROM adresser WHERE id = $1', [$id]);
        }
        $this->customers = [];
    }

    /**
     * A customer with the given adresser.email and kontakt_emails rows [email, email_type], in id order.
     *
     * @param list<array{0:string, 1:string}> $rows
     */
    private function customer(string $email, array $rows = []): int
    {
        $id = self::$fx->debtor(['email' => $email])['id'];
        $this->customers[] = $id;
        // A card without a type is given Erhverv on its first view and reloads (SD-910), which a form drawn then would see as a colleague's save.
        self::rows("UPDATE adresser SET kontotype = 'erhverv' WHERE id = $1", [$id]);
        foreach ($rows as [$address, $type]) {
            self::rows('INSERT INTO kontakt_emails (konto_id, email, email_type) VALUES ($1, $2, $3)', [$id, $address, $type]);
        }
        return $id;
    }

    /**
     * @param list<array{0:string, 1:string}> $form the posted fields in form order, [] for a GET
     * @return array{html:string, alerts:list<string>, warnings:list<string>, posted:list<string>}
     */
    private function request(string $query, array $form = []): array
    {
        $body = implode('&', array_map(static fn(array $field): string => urlencode($field[0]) . '=' . urlencode($field[1]), $form));
        $res = $this->runChildJson('run_account_card_page.php', [self::PAGE, $query, $body, CharacterizationEnv::sessionId()]);
        $this->assertStringNotContainsString('Fatal error', $res['html']);
        return $res;
    }

    /** @return array{query:string, fields:list<array{0:string, 1:string}>} the card's form as drawn */
    private function draw(int $id): array
    {
        return self::formOf($this->request('id=' . $id)['html'], 'debitorkort', 'submit');
    }

    /** @param array{query:string, fields:list<array{0:string, 1:string}>} $form */
    private static function field(array $form, string $name): ?string
    {
        foreach ($form['fields'] as [$fieldName, $value]) {
            if ($fieldName === $name) {
                return $value;
            }
        }
        return null;
    }

    /**
     * @param array{query:string, fields:list<array{0:string, 1:string}>} $form
     * @return list<array{id:int|string, email:string, type:string}> the extra e-mails the form carries
     */
    private static function extras(array $form): array
    {
        return json_decode((string)self::field($form, 'kontakt_emails_json'), true);
    }

    /**
     * Gem on a drawn form with the main e-mail field set to $email, or as drawn when $email is null.
     *
     * @param array{query:string, fields:list<array{0:string, 1:string}>} $form
     */
    private function gem(array $form, ?string $email = null): void
    {
        $fields = $form['fields'];
        if ($email !== null) {
            foreach ($fields as $i => $field) {
                if ($field[0] === 'kontakt_email_val[1]') {
                    $fields[$i][1] = $email;
                }
            }
        }
        $res = $this->request($form['query'], $fields);
        $this->assertSame([], $res['alerts'], 'Gem raises no alert');
    }

    /**
     * The extra e-mails as the browser posts them on Gem: syncEmailsToJson() reads each row's type select and address.
     *
     * @return list<array{id:string, email:string, type:string}>
     */
    private static function browserExtras(string $html): array
    {
        preg_match_all("#<div class='ekstra-email-row'[^>]*data-db-id='(\\d+)'>(.*?)</div>#s", $html, $rows, PREG_SET_ORDER);
        $out = [];
        foreach ($rows as [, $dbId, $row]) {
            preg_match_all('#<option value=([\'"])(.*?)\\1([^>]*)>#s', $row, $options, PREG_SET_ORDER);
            $type = null;
            foreach ($options as $option) {
                if ($type === null || str_contains($option[3], 'selected')) {
                    $type = html_entity_decode($option[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                }
            }
            preg_match('#class=\'inputbox ke-email\'[^>]*value="([^"]*)"#', $row, $email);
            $out[] = ['id' => $dbId, 'email' => trim(html_entity_decode($email[1], ENT_QUOTES | ENT_HTML5, 'UTF-8')), 'type' => (string)$type];
        }
        return $out;
    }

    public function test_an_extra_e_mail_keeps_a_type_in_capitals_or_not_in_the_list_on_gem(): void
    {
        $id = $this->customer('', [['faktura@kunde.test', 'Faktura'], ['kampagne@kunde.test', 'kampagne']]);

        $html = $this->request('id=' . $id)['html'];
        $form = self::formOf($html, 'debitorkort', 'submit');
        $extras = self::browserExtras($html);
        $this->assertSame(['faktura', 'kampagne'], array_column($extras, 'type'), 'each row\'s select shows its own type (it showed Tilbud)');
        foreach ($form['fields'] as $i => $field) {
            if ($field[0] === 'kontakt_emails_json') {
                $form['fields'][$i][1] = json_encode($extras);
            }
        }
        $this->gem($form);

        $this->assertSame([['faktura@kunde.test', 'faktura'], ['kampagne@kunde.test', 'kampagne']], self::stored($id), 'Gem keeps both types (it saved them as tilbud)');
    }

    public function test_a_second_main_e_mail_under_the_extra_e_mails_stays_a_main_e_mail_on_gem(): void
    {
        $id = $this->customer('kunde@kunde.test', [['kunde@kunde.test', 'hoved'], ['anden@kunde.test', ''], ['tredje@kunde.test', 'hoved']]);

        $html = $this->request('id=' . $id)['html'];
        $form = self::formOf($html, 'debitorkort', 'submit');
        $extras = self::browserExtras($html);
        $this->assertSame(['hoved', 'hoved'], array_column($extras, 'type'), 'the select shows a main e-mail, not Tilbud');
        foreach ($form['fields'] as $i => $field) {
            if ($field[0] === 'kontakt_emails_json') {
                $form['fields'][$i][1] = json_encode($extras);
            }
        }
        $this->gem($form);

        $this->assertSame([['kunde@kunde.test', 'hoved'], ['anden@kunde.test', 'hoved'], ['tredje@kunde.test', 'hoved']], self::stored($id));
    }

    public static function onlyTypedRows(): array
    {
        return ['a Faktura row' => [[['faktura@kunde.test', 'faktura']]], 'Faktura and Ordre rows' => [[['faktura@kunde.test', 'faktura'], [self::ORDRE, 'ordre']]]];
    }

    /** @param list<array{0:string, 1:string}> $rows */
    #[\PHPUnit\Framework\Attributes\DataProvider('onlyTypedRows')]
    public function test_brug_mail_stays_on_for_a_customer_whose_only_e_mails_are_typed_rows(array $rows): void
    {
        $id = $this->customer('', $rows);
        self::rows("UPDATE adresser SET mailfakt = 'on' WHERE id = $1", [$id]);

        $form = $this->draw($id);
        $this->assertSame('on', self::field($form, 'mailfakt'), '«brug mail» is ticked (the empty E-mail field left it unticked)');
        $this->gem($form);

        $this->assertSame('on', (string)self::one('SELECT mailfakt FROM adresser WHERE id = $1', [$id])['mailfakt'], 'Gem keeps «brug mail», so new orders still default to mail');
    }

    public function test_brug_mail_is_not_ticked_for_a_customer_without_any_e_mail(): void
    {
        $id = $this->customer('');
        self::rows("UPDATE adresser SET mailfakt = 'on' WHERE id = $1", [$id]);

        $this->assertNull(self::field($this->draw($id), 'mailfakt'), 'as before: no e-mail, no ticked box');
    }

    public function test_the_customer_e_mail_is_encoded_in_the_e_mail_field(): void
    {
        $email = 'kunde@kunde.test" autofocus onfocus="alert(1)';
        $id = $this->customer($email);

        $html = $this->request('id=' . $id)['html'];

        $this->assertStringNotContainsString('onfocus="alert(1)', $html);
        $this->assertSame($email, self::field(self::formOf($html, 'debitorkort', 'submit'), 'kontakt_email_val[1]'), 'the field holds the whole stored value');
    }

    /** @return list<array{0:string, 1:string}> the customer's kontakt_emails rows [email, email_type] in id order */
    private static function stored(int $id): array
    {
        return array_map(static fn(array $r): array => [$r['email'], $r['email_type']],
            self::rows('SELECT email, email_type FROM kontakt_emails WHERE konto_id = $1 ORDER BY id', [$id]));
    }

    private static function adresserEmail(int $id): string
    {
        return (string)self::one('SELECT email FROM adresser WHERE id = $1', [$id])['email'];
    }

    public function test_a_card_with_only_an_ordre_row_shows_it_as_an_extra_e_mail_and_gem_leaves_it(): void
    {
        $id = $this->customer('', [[self::ORDRE, 'ordre']]);

        $form = $this->draw($id);
        $this->assertSame('', self::field($form, 'kontakt_email_val[1]'), 'the E-mail field is empty');
        $this->assertSame([self::ORDRE], array_column(self::extras($form), 'email'), 'the Ordre address is an extra e-mail');
        $this->assertSame(['ordre'], array_column(self::extras($form), 'type'));

        $this->gem($form);
        $this->assertSame([[self::ORDRE, 'ordre']], self::stored($id), 'the Ordre row is kept as it was');
        $this->assertSame('', self::adresserEmail($id), 'the customer list shows no e-mail');
    }

    public function test_typing_the_real_address_adds_a_main_e_mail_and_keeps_the_ordre_row(): void
    {
        $id = $this->customer('', [[self::ORDRE, 'ordre']]);

        $this->gem($this->draw($id), 'faktura@kunde.test');

        $this->assertSame([[self::ORDRE, 'ordre'], ['faktura@kunde.test', 'hoved']], self::stored($id));
        $this->assertSame('faktura@kunde.test', self::adresserEmail($id));
        $this->assertSame('faktura@kunde.test', self::field($this->draw($id), 'kontakt_email_val[1]'), 'the card shows it as its E-mail');
    }

    public function test_a_main_row_after_the_ordre_row_is_the_e_mail(): void
    {
        $id = $this->customer('', [[self::ORDRE, 'ordre'], ['hoved@kunde.test', 'hoved']]);

        $form = $this->draw($id);
        $this->assertSame('hoved@kunde.test', self::field($form, 'kontakt_email_val[1]'));
        $this->assertSame([self::ORDRE], array_column(self::extras($form), 'email'));

        $this->gem($form, 'ny@kunde.test');
        $this->assertSame([[self::ORDRE, 'ordre'], ['ny@kunde.test', 'hoved']], self::stored($id), 'the main row is changed, the Ordre row is not');
        $this->assertSame('ny@kunde.test', self::adresserEmail($id));
    }

    public function test_clearing_the_e_mail_removes_the_main_row_only(): void
    {
        $id = $this->customer('hoved@kunde.test', [['hoved@kunde.test', 'hoved'], [self::ORDRE, 'ordre']]);

        $this->gem($this->draw($id), '');

        $this->assertSame([[self::ORDRE, 'ordre']], self::stored($id));
        $this->assertSame('', self::adresserEmail($id), 'the Ordre address does not take its place');
    }

    public function test_clearing_the_e_mail_does_not_make_an_extra_with_tabs_around_hoved_the_main_e_mail(): void
    {
        // The old REST API stores email_type as sent; tabs around hoved are not a main e-mail.
        $id = $this->customer('hoved@kunde.test', [['hoved@kunde.test', 'hoved'], ['tab@kunde.test', "\thoved\t"]]);

        $html = $this->request('id=' . $id)['html'];
        $form = self::formOf($html, 'debitorkort', 'submit');
        foreach ($form['fields'] as $i => $field) {
            if ($field[0] === 'kontakt_emails_json') {
                $form['fields'][$i][1] = json_encode(self::browserExtras($html));
            }
        }
        $this->gem($form, '');

        $this->assertSame([['tab@kunde.test', "\thoved\t"]], self::stored($id), 'the extra keeps its stored type');
        $this->assertSame('', self::adresserEmail($id), 'the extra does not take the cleared e-mail\'s place');
    }

    public function test_an_ordre_address_already_in_the_customer_e_mail_is_shown_and_kept_as_the_main_e_mail(): void
    {
        // Morten 2026-12-22: the field shows adresser.email when there is no main row; the six cards whose
        // adresser.email is a copy of a stock address are corrected with SQL after the release.
        $id = $this->customer(self::ORDRE, [[self::ORDRE, 'ordre']]);

        $form = $this->draw($id);
        $this->assertSame(self::ORDRE, self::field($form, 'kontakt_email_val[1]'));
        $this->assertSame([self::ORDRE], array_column(self::extras($form), 'email'));

        $this->gem($form);
        $this->assertSame([[self::ORDRE, 'ordre'], [self::ORDRE, 'hoved']], self::stored($id));
        $this->assertSame(self::ORDRE, self::adresserEmail($id));
    }

    public function test_an_older_customer_with_only_the_customer_e_mail_keeps_it(): void
    {
        $id = $this->customer('gammel@kunde.test');

        $form = $this->draw($id);
        $this->assertSame('gammel@kunde.test', self::field($form, 'kontakt_email_val[1]'));

        $this->gem($form);
        $this->assertSame([['gammel@kunde.test', 'hoved']], self::stored($id));
        $this->assertSame('gammel@kunde.test', self::adresserEmail($id));
    }

    public function test_a_main_row_first_and_typed_rows_after_work_as_before(): void
    {
        $id = $this->customer('hoved@kunde.test', [['hoved@kunde.test', 'hoved'], ['faktura@kunde.test', 'faktura'], [self::ORDRE, 'ordre']]);

        $form = $this->draw($id);
        $this->assertSame('hoved@kunde.test', self::field($form, 'kontakt_email_val[1]'));
        $this->assertSame(['faktura@kunde.test', self::ORDRE], array_column(self::extras($form), 'email'));

        $this->gem($form, 'ny@kunde.test');
        $this->assertSame([['ny@kunde.test', 'hoved'], ['faktura@kunde.test', 'faktura'], [self::ORDRE, 'ordre']], self::stored($id));
        $this->assertSame('ny@kunde.test', self::adresserEmail($id));
    }

    /** @return array<string, array{0:string}> the customer e-mail field of a card that has only an Ordre row */
    public static function customerEmails(): array
    {
        return ['empty' => [''], 'filled' => ['kunde@kunde.test']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('customerEmails')]
    public function test_a_form_drawn_before_this_fix_does_not_turn_the_ordre_row_into_the_main_e_mail(string $customerEmail): void
    {
        // A tab opened before the release posts the Ordre row as the E-mail field, with its id and type, and leaves it out of the extras.
        $id = $this->customer($customerEmail, [[self::ORDRE, 'ordre']]);
        $ordreId = (string)self::one('SELECT id FROM kontakt_emails WHERE konto_id = $1', [$id])['id'];
        $form = $this->draw($id);
        foreach ($form['fields'] as $i => [$name]) {
            $old = ['kontakt_email_val[1]' => self::ORDRE, 'kontakt_email_id[1]' => $ordreId, 'kontakt_email_type[1]' => 'ordre', 'kontakt_emails_json' => '[]'];
            if (isset($old[$name])) {
                $form['fields'][$i][1] = $old[$name];
            }
        }

        $this->gem($form);

        $this->assertSame([[self::ORDRE, 'ordre']], self::stored($id), 'the Ordre row is kept, and no main row is made from it');
        $this->assertSame($customerEmail, self::adresserEmail($id), 'the customer e-mail field is kept');
    }

    /**
     * The fields a browser posts for the form named $formName as it was drawn, and the query string of its action.
     * An element belongs to the form when it comes between the form's start and end tag, or names the form's id in
     * its form attribute, as a browser assigns them. Every named input except buttons, unticked boxes and disabled
     * fields, the selected (or first) option of each select and each textarea, then the first submit button named $button.
     *
     * @return array{query:string, fields:list<array{0:string, 1:string}>}
     */
    private static function formOf(string $html, string $formName, string $button): array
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
                if ($current === $formName && $action === null) {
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
            $owner = isset($attrs['form']) ? ($formId !== null && $attrs['form'] === $formId) : ($current === $formName);
            $name = $attrs['name'] ?? '';
            if (!$owner || $name === '' || isset($attrs['disabled'])) {
                continue;
            }
            if ($start === '<input') {
                $type = strtolower($attrs['type'] ?? 'text');
                if (in_array($type, ['submit', 'image', 'button', 'reset', 'file'], true)) {
                    if ($type === 'submit' && $name === $button && $pressed === null) {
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
        self::assertNotNull($action, "the page draws a form named $formName");
        self::assertNotNull($pressed, "the $formName form has a $button button");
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
