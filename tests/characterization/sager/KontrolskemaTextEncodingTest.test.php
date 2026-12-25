<?php
// tests/characterization/sager/KontrolskemaTextEncodingTest.test.php
//
// The Stillads control form (sager/kontrol_sager.php, Kontrolskema) showed its texts wrongly coded:
// - «Opgavens art» on a saved form was HTML-coded twice (when it was read and again in the text box), so «Op & ned» was
//   shown as «Op &amp; ned» in the box, and every Gem/opdatér saved the coded text: the text grew on each save;
// - «Kontrolleret af» on a saved form was coded twice as well («Bo &amp; Co» on the screen);
// - the task menu of the control form and of the work sheet (Arbejdsseddel) wrote the task description into the menu
//   text and its tooltip (title) uncoded, so a description with «"» cut the tooltip and one with «<» was read as HTML.
//
// Pins: the box, the name and the menu show the texts as typed, and Gem/opdatér of the form as the browser posts it keeps
// «Opgavens art» unchanged, also on a second save. Runs the page in a child process (support/run_sager_page.php)
// against the class's own tenant and skips cleanly when the database stack is not reachable.
//
// History:
// 20261225 CL/MMR SST-1331 Created.

declare(strict_types=1);

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

use PHPUnit\Framework\Attributes\DataProvider;

final class KontrolskemaTextEncodingTest extends CharacterizationTestCase
{
    private const ART = 'Op & ned <2> "facade" Kims\'';
    private const CHECKER = 'Bo & Co';
    private const TASK = 'Rør 2" <b>fed</b> & Kims\' facade';

    /** @var list<array{0: string, 1: int}> rows this test created, removed in reverse order */
    private array $made = [];
    private static ?string $oldAnsatId = null;
    private static ?string $oldRevisor = null;
    private static int $employee = 0;
    private static int $group = 0;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        CharacterizationEnv::resyncSequences(self::$tenant);
        // a real login leaves online.revisor empty; the seeded session's false reads as the text 'f', which the pages take as an auditor (revisor) login
        $master = CharacterizationEnv::connect(CharacterizationEnv::masterDb());
        try {
            $row = CharacterizationEnv::one($master, 'SELECT revisor FROM online WHERE session_id = $1', [CharacterizationEnv::sessionId()]);
            self::$oldRevisor = $row['revisor'] ?? null;
            CharacterizationEnv::rows($master, 'UPDATE online SET revisor = NULL WHERE session_id = $1', [CharacterizationEnv::sessionId()]);
        } finally {
            pg_close($master);
        }
        // the logged-in user is an employee in a group with the case rights (grupper.box2), as the menus read $sag_rettigheder
        self::$group = (int)self::one("INSERT INTO grupper (art, kodenr, beskrivelse, box2) VALUES ('PRS', '938301', 'Sagsrettigheder', '1111111') RETURNING id")['id'];
        self::$employee = (int)self::one("INSERT INTO ansatte (navn, initialer, konto_id, gruppe, startdate, trainee) VALUES ('Kontrollant', 'KTR', 1, $1, '2020-01-01', '') RETURNING id", [self::$group])['id'];
        $user = self::one("SELECT id, ansat_id FROM brugere WHERE brugernavn = 'chartest'");
        self::$oldAnsatId = $user['ansat_id'] ?? null;
        self::rows("UPDATE brugere SET ansat_id = $1 WHERE brugernavn = 'chartest'", [self::$employee]);
    }

    public static function tearDownAfterClass(): void
    {
        if (isset(self::$tenant) && self::$tenant) {
            self::rows("UPDATE brugere SET ansat_id = $1 WHERE brugernavn = 'chartest'", [self::$oldAnsatId]);
            self::rows('DELETE FROM ansatte WHERE id = $1', [self::$employee]);
            self::rows('DELETE FROM grupper WHERE id = $1', [self::$group]);
            $master = CharacterizationEnv::connect(CharacterizationEnv::masterDb());
            try {
                CharacterizationEnv::rows($master, 'UPDATE online SET revisor = $1 WHERE session_id = $2', [self::$oldRevisor, CharacterizationEnv::sessionId()]);
            } finally {
                pg_close($master);
            }
        }
        parent::tearDownAfterClass();
    }

    protected function tearDown(): void
    {
        foreach (array_reverse($this->made) as [$table, $id]) {
            if ($table === 'sager') {
                foreach (self::rows("SELECT id FROM tjekskema WHERE sag_id = $1", [$id]) as $form) {
                    self::rows("DELETE FROM tjekpunkter WHERE tjekskema_id = $1", [$form['id']]);
                }
                self::rows("DELETE FROM tjekskema WHERE sag_id = $1", [$id]);
            }
            self::rows("DELETE FROM $table WHERE id = $1", [$id]);
        }
        $this->made = [];
    }

    /** Insert a row and remember it for tearDown(); returns its id. */
    private function insert(string $table, array $values): int
    {
        $cols = array_keys($values);
        $marks = array_map(static fn($i) => '$' . ($i + 1), array_keys($cols));
        $row = self::one(
            "INSERT INTO $table (" . implode(',', $cols) . ') VALUES (' . implode(',', $marks) . ') RETURNING id',
            array_values($values)
        );
        $this->made[] = [$table, (int)$row['id']];
        return (int)$row['id'];
    }

    /**
     * A case with one task described $taskText, a check list point for phase 1 and a saved form with one point, on that
     * task, checked by «Bo & Co» and with «Opgavens art» self::ART.
     *
     * @return array{sag: int, task: int, point: int, form: int}
     */
    private function savedForm(string $taskText): array
    {
        $sag = $this->insert('sager', ['beskrivelse' => 'Kodningssag', 'firmanavn' => 'Testkunde', 'kontakt' => 'Kontakt', 'omfang' => 'Facade', 'udf_addr1' => 'Stilladsvej 1', 'udf_postnr' => '4000', 'udf_bynavn' => 'Roskilde', 'status' => 'Montage']);
        $task = $this->insert('opgaver', ['assign_id' => $sag, 'assign_to' => 'sager', 'nr' => 1, 'beskrivelse' => $taskText]);
        $point = $this->insert('tjekliste', ['tjekpunkt' => 'Rækværk monteret', 'fase' => 1, 'assign_to' => 'sager', 'assign_id' => 0]);
        $form = $this->insert('tjekskema', ['tjekliste_id' => $point, 'sag_id' => $sag, 'datotid' => '1764572400', 'hvem' => self::CHECKER, 'opg_art' => self::ART,
            'opg_navn' => 'Opgave 1', 'opg_beskrivelse' => $taskText, 'sjak' => '', 'sjakid' => '']);
        $this->insert('tjekpunkter', ['assign_id' => $sag, 'tjekliste_id' => $point, 'status' => 1, 'status_tekst' => 'Ok', 'tjekskema_id' => $form]);
        return ['sag' => $sag, 'task' => $task, 'point' => $point, 'form' => $form];
    }

    /** @return array{0: string, 1: bool} the page's HTML and whether it stopped with the database error box */
    private function page(string $funktion, array $f, ?array $fields = null): array
    {
        $query = ['funktion' => $funktion, 'sag_id' => $f['sag'], 'sag_fase' => 1, 'tjek_id' => $f['point'], 'tjekskema_id' => $f['form']];
        $result = $this->runChildJson('run_sager_page.php', [http_build_query($query), CharacterizationEnv::sessionId(), $fields === null ? '' : http_build_query($fields)]);
        return [$result['html'], str_contains($result['html'], 'Uforudset hændelse')];
    }

    private static function xpath(string $html): DOMXPath
    {
        $doc = new DOMDocument();
        @$doc->loadHTML('<?xml encoding="UTF-8">' . $html);
        return new DOMXPath($doc);
    }

    /** The fields the form posts with Gem/opdatér: every named input, select and textarea, as the browser sends them. */
    private static function formFields(string $html): array
    {
        $xpath = self::xpath($html);
        $fields = [];
        foreach ($xpath->query('//form[@name="diverse"]//input[@name] | //form[@name="diverse"]//select[@name] | //form[@name="diverse"]//textarea[@name]') as $el) {
            $name = $el->getAttribute('name');
            $type = strtolower($el->getAttribute('type'));
            if (($type === 'submit' && $name !== 'kontrolskema') || (($type === 'checkbox' || $type === 'radio') && !$el->hasAttribute('checked'))) {
                continue;
            }
            if ($el->nodeName === 'select') {
                $selected = $xpath->query('.//option[@selected]', $el);
                $first = $xpath->query('.//option', $el)->item(0);
                $value = $selected->length ? $selected->item(0)->getAttribute('value') : ($first ? $first->getAttribute('value') : '');
            } elseif ($el->nodeName === 'textarea') {
                $value = $el->textContent;
            } else {
                $value = $el->getAttribute('value');
            }
            parse_str(rawurlencode($name) . '=' . rawurlencode($value), $one);
            $fields = array_replace_recursive($fields, $one);
        }
        return $fields;
    }

    /** The task menu: each option's value, text and tooltip, as the browser reads them. */
    private static function taskMenu(string $html): array
    {
        $xpath = self::xpath($html);
        $menu = [];
        foreach ($xpath->query('//select[@name="opgave"]/option[@value!=""]') as $option) {
            $menu[] = ['value' => $option->getAttribute('value'), 'text' => trim(str_replace("\u{a0}", ' ', $option->textContent)), 'title' => $option->getAttribute('title')];
        }
        return $menu;
    }

    public function testASavedControlFormShowsAndKeepsItsTexts(): void
    {
        // a plain task description, so the task menu (pinned below) does not change what Gem/opdatér posts
        $f = $this->savedForm('Facade');
        [$html] = $this->page('kontrolskema', $f);
        $xpath = self::xpath($html);
        $box = $xpath->query('//textarea[@name="opg_art"]')->item(0);
        $checker = $xpath->query('//input[@name="hvem"]/following-sibling::p[2]')->item(0);
        $shown = ['Opgavens art' => $box ? $box->textContent : null, 'Kontrolleret af' => $checker ? $checker->textContent : null];

        // Gem/opdatér twice, each time with the form as the browser posts it
        [, $error1] = $this->page('kontrolskema', $f, self::formFields($html));
        $after1 = self::one("SELECT opg_art FROM tjekskema WHERE id = $1", [$f['form']])['opg_art'];
        [$html2] = $this->page('kontrolskema', $f);
        [, $error2] = $this->page('kontrolskema', $f, self::formFields($html2));
        $after2 = self::one("SELECT opg_art FROM tjekskema WHERE id = $1", [$f['form']])['opg_art'];

        // one comparison, so a failing run shows what the form shows and what each save stored
        $this->assertSame(
            ['shown' => ['Opgavens art' => self::ART, 'Kontrolleret af' => self::CHECKER], 'database error' => [false, false], 'stored after 1st save' => self::ART, 'stored after 2nd save' => self::ART],
            ['shown' => $shown, 'database error' => [$error1, $error2], 'stored after 1st save' => $after1, 'stored after 2nd save' => $after2],
            'the saved control form shows «Opgavens art» and «Kontrolleret af» as typed and Gem/opdatér keeps the text'
        );
    }

    /** @return array<string, array{0: string}> */
    public static function forms(): array
    {
        return ['control form' => ['kontrolskema'], 'work sheet' => ['arbejdsseddel']];
    }

    #[DataProvider('forms')]
    public function testTheTaskMenuShowsTheTaskDescriptionAsTyped(string $funktion): void
    {
        $f = $this->savedForm(self::TASK);
        [$html] = $this->page($funktion, $f);
        $this->assertSame(
            ['menu' => [['value' => (string)$f['task'], 'text' => 'Opgave 1: ' . self::TASK, 'title' => "Opgave 1\r" . self::TASK]], 'uncoded <b> in the page' => false],
            ['menu' => self::taskMenu($html), 'uncoded <b> in the page' => str_contains($html, '<b>fed</b>')],
            'the task menu carries the task id and shows the description as text, in the menu and its tooltip'
        );
    }
}
