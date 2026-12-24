<?php
// tests/characterization/kreditor/CreditorCardFieldTooLongTest.test.php
//
// SST-1211: Gem on the creditor card (kreditor/kreditorkort.php) with a field
// longer than its column in adresser stopped with the database error
// "value too long for type character varying(15)", and the creditor was not
// created. A ledger created with includes/opretfunc.php has varchar(15) for
// FI kreditor nr. (bank_fi), Mobil, Reg. nr., Konto and SWIFT nr.; an updated
// ledger has varchar without a length there (includes/opdat_1.9.php). Seen in
// the error log with a whole FI payment line (28 characters) in FI kreditor nr.
//
// Now such a Gem saves nothing, says which fields are too long and how many
// characters they may have, and the card is drawn again with what was typed,
// so the user can shorten the field and press Gem/opdatér again. An existing
// card keeps the version it was drawn with, so a colleague's save in between is
// still refused at the next Gem (includes/stdFunc/accountCardVersion.php).
// A field within its width is saved as before.
//
// The card is drawn and saved through the page itself (support/run_account_card_page.php),
// with the fields a browser posts for the drawn form.
//
// Requires the docker-compose stack - skips cleanly otherwise.
//
// History:
// 20261224 CL/MMR SST-1211 Created.

use PHPUnit\Framework\Attributes\DataProvider;

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

final class CreditorCardFieldTooLongTest extends CharacterizationTestCase
{
    private const PAGE = 'kreditor/kreditorkort.php';
    /** A whole FI payment line, as in the error log: 28 characters, where the column takes 15. */
    private const FI_LINE = '+71<12345678901234+87654321<';
    private const TOO_LONG = 'Kreditoren er ikke gemt, fordi disse felter er for lange: FI kreditor nr. (højst 15 tegn). Ret dem, og klik Gem/opdatér igen.';
    private const STALE = 'Kortet er blevet gemt af en anden eller i et andet vindue, efter du åbnede det. Dine ændringer er ikke gemt. Kortet vises nu, som det er gemt, så du kan indtaste dem igen.';

    /** @var list<int> adresser.id of the creditors a test made or the card created */
    private array $accounts = [];

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        // The ledger as includes/opretfunc.php creates it, whatever the test tenant's own history gave the column
        self::rows('ALTER TABLE adresser ALTER COLUMN bank_fi TYPE varchar(15)');
    }

    protected function tearDown(): void
    {
        foreach ($this->accounts as $id) {
            self::rows('DELETE FROM adresser WHERE id = $1', [$id]);
        }
        $this->accounts = [];
    }

    public function test_a_new_creditor_with_a_too_long_fi_number_is_not_saved_and_the_card_says_why(): void
    {
        $name = 'SST1211 ny ' . bin2hex(random_bytes(3));
        $form = $this->draw('');
        $res = $this->request(self::PAGE, $form['query'], $this->typed($form, ['firmanavn' => $name, 'bank_fi' => self::FI_LINE, 'tlf' => '12345678']));

        $this->assertContains(self::TOO_LONG, $res['alerts'], 'the card says which field is too long and its width');
        $this->assertStringNotContainsString('value too long', $res['html']);
        $this->assertSame([], self::rows("SELECT id FROM adresser WHERE firmanavn = $1 AND art = 'K'", [$name]), 'nothing is saved');
        foreach ($res['alerts'] as $alert) {
            $this->assertStringNotContainsString('tildelt automatisk', $alert, 'no account number is announced for a creditor that is not created');
        }

        // The card is drawn again with what was typed; shortened to the FI number, the same form saves the creditor
        $again = self::formOf($res['html']);
        $this->assertContains(['firmanavn', $name], $again['fields']);
        $this->assertContains(['bank_fi', self::FI_LINE], $again['fields']);
        $this->assertContains(['tlf', '12345678'], $again['fields']);
        $res = $this->request(self::PAGE, $again['query'], $this->typed($again, ['bank_fi' => '87654321']));
        $this->assertNotContains(self::TOO_LONG, $res['alerts']);
        $row = self::one("SELECT id, bank_fi, tlf FROM adresser WHERE firmanavn = $1 AND art = 'K'", [$name]);
        $this->assertNotNull($row, 'the corrected card creates the creditor');
        $this->accounts[] = (int)$row['id'];
        $this->assertSame('87654321', $row['bank_fi']);
        $this->assertSame('12345678', $row['tlf']);
    }

    /** @return array<string, array{0:string}> */
    public static function fullWidth(): array
    {
        return [
            '15 digits' => ['123456789012345'],
            // 15 characters, 16 bytes in UTF-8: the width is counted in characters, as the database counts it
            '15 characters with a letter of two bytes' => ['12345678901234Ø'],
        ];
    }

    #[DataProvider('fullWidth')]
    public function test_a_new_creditor_with_an_fi_number_of_exactly_the_width_is_created(string $fi): void
    {
        $name = 'SST1211 15 ' . bin2hex(random_bytes(3));
        $form = $this->draw('');
        $res = $this->request(self::PAGE, $form['query'], $this->typed($form, ['firmanavn' => $name, 'bank_fi' => $fi]));

        $this->assertNotContains(self::TOO_LONG, $res['alerts']);
        $row = self::one("SELECT id, bank_fi FROM adresser WHERE firmanavn = $1 AND art = 'K'", [$name]);
        $this->assertNotNull($row, 'the creditor is created');
        $this->accounts[] = (int)$row['id'];
        $this->assertSame($fi, $row['bank_fi']);
    }

    public function test_an_existing_creditor_keeps_what_is_saved_and_the_card_keeps_what_was_typed(): void
    {
        $id = $this->creditor();
        $before = self::one('SELECT * FROM adresser WHERE id = $1', [$id]);
        $form = $this->draw('id=' . $id);
        $res = $this->request(self::PAGE, $form['query'], $this->typed($form, ['bank_fi' => self::FI_LINE, 'tlf' => '87654321', 'notes' => "Første linje\nAnden linje"]));

        $this->assertContains(self::TOO_LONG, $res['alerts']);
        $this->assertSame($before, self::one('SELECT * FROM adresser WHERE id = $1', [$id]), 'nothing of the card is written');

        $again = self::formOf($res['html']);
        $this->assertContains(['bank_fi', self::FI_LINE], $again['fields']);
        $this->assertContains(['tlf', '87654321'], $again['fields']);
        $this->assertContains(['notes', "Første linje\nAnden linje"], $again['fields']);
        $this->assertSame(self::field($form, 'card_version'), self::field($again, 'card_version'), 'the card keeps the version it was drawn with');

        $res = $this->request(self::PAGE, $again['query'], $this->typed($again, ['bank_fi' => '87654321']));
        $this->assertNotContains(self::TOO_LONG, $res['alerts']);
        $this->assertNotContains(self::STALE, $res['alerts']);
        $after = self::one('SELECT bank_fi, tlf, notes FROM adresser WHERE id = $1', [$id]);
        $this->assertSame(['bank_fi' => '87654321', 'tlf' => '87654321', 'notes' => "Første linje\nAnden linje"], $after);
    }

    public function test_a_colleagues_save_between_the_refused_and_the_corrected_gem_is_still_caught(): void
    {
        $id = $this->creditor();
        $form = $this->draw('id=' . $id);
        $res = $this->request(self::PAGE, $form['query'], $this->typed($form, ['bank_fi' => self::FI_LINE, 'tlf' => '87654321']));
        $this->assertContains(self::TOO_LONG, $res['alerts']);

        self::rows("UPDATE adresser SET notes = 'Kollegaens note' WHERE id = $1", [$id]);
        $again = self::formOf($res['html']);
        $res = $this->request(self::PAGE, $again['query'], $this->typed($again, ['bank_fi' => '87654321']));
        $this->assertContains(self::STALE, $res['alerts'], 'the Gem from the card drawn before the colleague\'s save is refused');
        $this->assertSame(['notes' => 'Kollegaens note', 'tlf' => null], self::one('SELECT notes, tlf FROM adresser WHERE id = $1', [$id]));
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
     * @return array{html:string, alerts:list<string>, warnings:list<string>, posted:list<string>}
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
