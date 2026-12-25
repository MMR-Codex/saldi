<?php
// tests/characterization/sager/SagerApostropheTextTest.test.php
//
// SST-1321: text with an apostrophe («Lars' facade») stopped the Stillads control form, work sheet and employee folders with a
// database error, and the save was not done:
// - a new control form (sager/kontrol_sager.php, Kontrolskema) for a task whose description has an apostrophe;
// - a saved control form with an apostrophe in «Opgavens art»;
// - a new work sheet (Arbejdsseddel) by an employee whose name has an apostrophe, or with one in the crew (Sjak);
// - «Ret mappetekst», «Ret bilagtekst» and the texts of an employee's own folder and its attachments in
//   sager/medarbejdermappe.php (a new folder was already escaped, so a folder could be created with a name it could not be
//   edited to).
// The control form's hidden «Kontrolleret af» field put the name in single quotes, so a name with an apostrophe was cut.
//
// Pins: each of these saves keeps the text as typed, and the control form carries the whole name; saves without a task,
// a crew, or the fields the work sheet's form does not have, raise no notice from a missing value. Runs the pages in a
// child process (support/run_sager_page.php) against the class's own tenant and skips cleanly when the database stack is
// not reachable.
//
// History:
// 20261225 CL/MMR SST-1321 Created.

declare(strict_types=1);

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

use PHPUnit\Framework\Attributes\DataProvider;

final class SagerApostropheTextTest extends CharacterizationTestCase
{
    private const EMPLOYEE = "Kim O'Neil";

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
        // the logged-in user is an employee whose name has an apostrophe (online.php reads it into $ansat_navn)
        // ... in a group with the case rights (grupper.box2), as the menus read $sag_rettigheder
        self::$group = (int)self::one("INSERT INTO grupper (art, kodenr, beskrivelse, box2) VALUES ('PRS', '934301', 'Sagsrettigheder', '1111111') RETURNING id")['id'];
        self::$employee = (int)self::one("INSERT INTO ansatte (navn, initialer, konto_id, gruppe, startdate, trainee) VALUES ($1, 'KON', 1, $2, '2020-01-01', '') RETURNING id", [self::EMPLOYEE, self::$group])['id'];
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
     * Run a page; returns its HTML, whether it stopped with the database error box, and the deprecations raised in the
     * page or in includes/db_query.php (e.g. a missing value passed on to db_escape_string()).
     *
     * @return array{0: string, 1: bool, 2: list<string>}
     */
    private function open(string $page, array $query, ?array $fields = null): array
    {
        $result = $this->runChildJson('run_sager_page.php', [http_build_query($query), CharacterizationEnv::sessionId(), $fields === null ? '' : http_build_query($fields), $page]);
        $own = array_values(array_filter($result['deprecations'] ?? [], static fn(string $d): bool => str_starts_with($d, $page . ':') || str_starts_with($d, 'includes/db_query.php:')));
        return [$result['html'], str_contains($result['html'], 'Uforudset hændelse'), $own];
    }

    /**
     * A case, its task and a check list point for phase 1.
     *
     * @return array{0: int, 1: int, 2: int}
     */
    private function caseWithTask(string $taskText): array
    {
        $sag = $this->insert('sager', ['beskrivelse' => 'Apostrofsag', 'firmanavn' => 'Testkunde', 'kontakt' => 'Kontakt', 'omfang' => 'Facade', 'udf_addr1' => 'Stilladsvej 1', 'udf_postnr' => '4000', 'udf_bynavn' => 'Roskilde', 'status' => 'Montage']);
        $task = $this->insert('opgaver', ['assign_id' => $sag, 'assign_to' => 'sager', 'nr' => 1, 'beskrivelse' => $taskText]);
        $point = $this->insert('tjekliste', ['tjekpunkt' => 'Rækværk monteret', 'fase' => 1, 'assign_to' => 'sager', 'assign_id' => 0]);
        return [$sag, $task, $point];
    }

    /** The fields the control form posts for one check point. */
    private static function formFields(int $task, int $point, array $more = []): array
    {
        return $more + [
            'kontrolskema' => 'Gem', 'opgave' => $task, 'tjekantal' => 1, 'tjekliste_id' => [1 => $point], 'kontrolpunkt' => [1 => 1],
            'status_tekst' => [1 => 'Ok'], 'opg_art' => 'Opstilling', 'sjak' => '', 'sjakid' => '', 'hvem' => 'Kontrollant',
        ];
    }

    public function testANewControlFormForATaskWithAnApostropheIsSaved(): void
    {
        [$sag, $task, $point] = $this->caseWithTask("Lars' facade");
        [, $error, $deprecations] = $this->open('sager/kontrol_sager.php', ['funktion' => 'kontrolskema', 'sag_id' => $sag, 'sag_fase' => 1, 'tjek_id' => $point], self::formFields($task, $point));
        $form = self::one("SELECT id, opg_navn, opg_beskrivelse FROM tjekskema WHERE sag_id = $1", [$sag]);
        $points = $form ? count(self::rows("SELECT id FROM tjekpunkter WHERE tjekskema_id = $1", [$form['id']])) : 0;
        $this->assertSame(['database error' => false, 'deprecations' => [], 'task' => 'Opgave 1', 'description' => "Lars' facade", 'check points' => 1],
            ['database error' => $error, 'deprecations' => $deprecations, 'task' => $form['opg_navn'] ?? null, 'description' => $form['opg_beskrivelse'] ?? null, 'check points' => $points],
            'the control form is saved with the task and its check point');
    }

    public function testASavedControlFormKeepsOpgavensArtWithAnApostrophe(): void
    {
        [$sag, $task, $point] = $this->caseWithTask('Facade');
        $form = $this->insert('tjekskema', ['tjekliste_id' => $point, 'sag_id' => $sag, 'datotid' => '1764572400', 'hvem' => 'Kontrollant', 'opg_art' => 'Opstilling', 'opg_navn' => 'Opgave 1']);
        $saved = $this->insert('tjekpunkter', ['assign_id' => $sag, 'tjekliste_id' => $point, 'status' => 1, 'status_tekst' => 'Ok', 'tjekskema_id' => $form]);
        [, $error, $deprecations] = $this->open('sager/kontrol_sager.php', ['funktion' => 'kontrolskema', 'sag_id' => $sag, 'sag_fase' => 1, 'tjek_id' => $point, 'tjekskema_id' => $form],
            self::formFields($task, $point, ['opg_art' => "Kims' nedtagning", 'tjekpunkter_id' => [1 => $saved]]));
        $this->assertSame(['database error' => false, 'deprecations' => [], 'opg_art' => "Kims' nedtagning"],
            ['database error' => $error, 'deprecations' => $deprecations, 'opg_art' => self::one("SELECT opg_art FROM tjekskema WHERE id = $1", [$form])['opg_art']], 'the saved form keeps «Opgavens art»');
    }

    public function testTheControlFormCarriesTheWholeNameOfWhoChecksIt(): void
    {
        [$sag, , $point] = $this->caseWithTask('Facade');
        [$html] = $this->open('sager/kontrol_sager.php', ['funktion' => 'kontrolskema', 'sag_id' => $sag, 'sag_fase' => 1, 'tjek_id' => $point]);
        $doc = new DOMDocument();
        @$doc->loadHTML('<?xml encoding="UTF-8">' . $html);
        $field = (new DOMXPath($doc))->query('//input[@name="hvem"]')->item(0);
        $this->assertNotNull($field, 'the form has the hidden «Kontrolleret af» field');
        $this->assertSame(self::EMPLOYEE, $field->getAttribute('value'), 'the field carries the whole name');
    }

    /** @return array<string, array{0: array<string, string>}> */
    public static function workSheets(): array
    {
        return [
            'by an employee with an apostrophe in the name' => [[]],
            'with an apostrophe in Sjak' => [['sjak' => "Lars' sjak"]],
        ];
    }

    #[DataProvider('workSheets')]
    public function testANewWorkSheetWithAnApostropheIsSaved(array $more): void
    {
        [$sag, $task, $point] = $this->caseWithTask('Facade');
        [, $error, $deprecations] = $this->open('sager/kontrol_sager.php', ['funktion' => 'arbejdsseddel', 'sag_id' => $sag, 'sag_fase' => 1, 'tjek_id' => $point],
            self::formFields($task, $point, $more + ['udf_dato' => '01-12-2025', 'man_trans' => '', 'stillads_til' => 'Kran']));
        $sheet = self::one("SELECT id, hvem, sjak FROM tjekskema WHERE sag_id = $1", [$sag]);
        $points = $sheet ? count(self::rows("SELECT id FROM tjekpunkter WHERE tjekskema_id = $1", [$sheet['id']])) : 0;
        $this->assertSame(['database error' => false, 'deprecations' => [], 'hvem' => self::EMPLOYEE, 'sjak' => $more['sjak'] ?? '', 'check points' => 1],
            ['database error' => $error, 'deprecations' => $deprecations, 'hvem' => $sheet['hvem'] ?? null, 'sjak' => $sheet['sjak'] ?? null, 'check points' => $points],
            'the work sheet is saved with who made it, the crew and its check point');
    }

    public function testAControlFormWithoutATaskOrCrewIsSavedWithoutNotices(): void
    {
        [$sag, , $point] = $this->caseWithTask('Facade');
        // the browser posts an empty task choice and an empty crew
        [, $error, $deprecations] = $this->open('sager/kontrol_sager.php', ['funktion' => 'kontrolskema', 'sag_id' => $sag, 'sag_fase' => 1, 'tjek_id' => $point],
            ['kontrolskema' => 'Gem', 'opgave' => '', 'tjekantal' => 1, 'tjekliste_id' => [1 => $point], 'kontrolpunkt' => [1 => 1],
             'status_tekst' => [1 => ''], 'opg_art' => '', 'sjak' => '', 'sjakid' => '', 'hvem' => 'Kontrollant']);
        $form = self::one("SELECT id, opg_navn, opg_beskrivelse FROM tjekskema WHERE sag_id = $1", [$sag]);
        $this->assertSame(['database error' => false, 'deprecations' => [], 'task' => '', 'description' => ''],
            ['database error' => $error, 'deprecations' => $deprecations, 'task' => $form['opg_navn'] ?? null, 'description' => $form['opg_beskrivelse'] ?? null],
            'a control form without a task is saved with empty task texts and no notice');
    }

    public function testAWorkSheetWithoutTheFieldsItsFormLacksIsSavedWithoutNotices(): void
    {
        [$sag, , $point] = $this->caseWithTask('Facade');
        // the work sheet's form has no «Opgavens art» and no remark fields, and here no task and no crew
        $fields = ['kontrolskema' => 'Gem', 'opgave' => '', 'tjekantal' => 1, 'tjekliste_id' => [1 => $point], 'kontrolpunkt' => [1 => 1],
            'sjak' => '', 'sjakid' => '', 'udf_dato' => '01-12-2025', 'man_trans' => '', 'stillads_til' => 'Kran'];
        [, $error, $deprecations] = $this->open('sager/kontrol_sager.php', ['funktion' => 'arbejdsseddel', 'sag_id' => $sag, 'sag_fase' => 1, 'tjek_id' => $point], $fields);
        $sheet = self::one("SELECT id, opg_art, opg_navn FROM tjekskema WHERE sag_id = $1", [$sag]);
        $saved = $sheet ? self::one("SELECT id, status_tekst FROM tjekpunkter WHERE tjekskema_id = $1", [$sheet['id']]) : null;
        $this->assertSame(['database error' => false, 'deprecations' => [], 'opg_art' => '', 'task' => '', 'remark' => ''],
            ['database error' => $error, 'deprecations' => $deprecations, 'opg_art' => $sheet['opg_art'] ?? null, 'task' => $sheet['opg_navn'] ?? null, 'remark' => $saved['status_tekst'] ?? null],
            'a new work sheet is saved with empty texts and no notice');

        // saved again with a new check point: the saved sheet keeps its empty remark, as before
        $second = $this->insert('tjekliste', ['tjekpunkt' => 'Fodplader', 'fase' => 1, 'assign_to' => 'sager', 'assign_id' => 0]);
        [, $error, $deprecations] = $this->open('sager/kontrol_sager.php', ['funktion' => 'arbejdsseddel', 'sag_id' => $sag, 'sag_fase' => 1, 'tjek_id' => $point, 'tjekskema_id' => $sheet['id']],
            ['tjekantal' => 2, 'tjekliste_id' => [1 => $point, 2 => $second], 'tjekpunkter_id' => [1 => $saved['id'], 2 => ''], 'kontrolpunkt' => [1 => 1, 2 => 1]] + $fields);
        $new = self::one("SELECT status_tekst FROM tjekpunkter WHERE tjekskema_id = $1 AND tjekliste_id = $2", [$sheet['id'], $second]);
        $this->assertSame(['database error' => false, 'deprecations' => [], 'new point remark' => ''],
            ['database error' => $error, 'deprecations' => $deprecations, 'new point remark' => $new['status_tekst'] ?? null],
            'the saved sheet is saved again with its new check point and no notice');
    }

    /** @return array<string, array{0: string, 1: string, 2: string, 3: string}> */
    public static function folderTexts(): array
    {
        return [
            'Ret mappetekst' => ['ret_mappe', 'mappe', 'mappetekst', "Lars' mappe"],
            'Ret bilagtekst' => ['ret_bilag', 'mappebilag', 'bilagtekst', "Kims' tegning"],
            'employee folder' => ['ret_ansatmappe', 'ansatmappe', 'ansatmappetekst', "Jens' kurser"],
            'employee folder attachment' => ['ret_ansatbilag', 'ansatmappebilag', 'ansatbilagtekst', "Jens' kursusbevis"],
        ];
    }

    #[DataProvider('folderTexts')]
    public function testAFolderTextWithAnApostropheCanBeSaved(string $funktion, string $table, string $field, string $text): void
    {
        $folder = $this->insert('mappe', ['beskrivelse' => 'Fælles']);
        $employeeFolder = $this->insert('ansatmappe', ['beskrivelse' => 'Kurser', 'ans_id' => self::$employee]);
        $ids = [
            'mappe' => $folder,
            'mappebilag' => fn() => $this->insert('mappebilag', ['assign_id' => $folder, 'beskrivelse' => 'Bilag', 'navn' => 'bilag.pdf']),
            'ansatmappe' => $employeeFolder,
            'ansatmappebilag' => fn() => $this->insert('ansatmappebilag', ['assign_id' => $employeeFolder, 'beskrivelse' => 'Bilag', 'navn' => 'bevis.pdf']),
        ];
        $id = is_callable($ids[$table]) ? $ids[$table]() : $ids[$table];
        $query = [
            'ret_mappe' => ['mappe_id' => $id],
            'ret_bilag' => ['mappe_id' => $folder, 'bilag_id' => $id],
            'ret_ansatmappe' => ['ansatmappe_id' => $id],
            'ret_ansatbilag' => ['ansatmappe_id' => $employeeFolder, 'ansatbilag_id' => $id],
        ][$funktion];
        [, $error, $deprecations] = $this->open('sager/medarbejdermappe.php', ['funktion' => $funktion] + $query, ['opdater' => 'Gem/opdatér', $field => $text]);
        $this->assertSame(['database error' => false, 'deprecations' => [], 'text' => $text],
            ['database error' => $error, 'deprecations' => $deprecations, 'text' => self::one("SELECT beskrivelse FROM $table WHERE id = $1", [$id])['beskrivelse']], 'the text is saved as typed');
    }
}
