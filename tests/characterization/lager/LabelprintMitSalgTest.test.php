<?php
// tests/characterization/lager/LabelprintMitSalgTest.test.php
//
// SST-1165: lager/labelprint.php as a whole page, for a kommission label whose item is missing.
//
// newlabel.php looks the item up from the account and condition (or from a kn/kb item number). When there is no such
// item, it now says so and prints nothing, instead of looking the item up with varer.id = '' (a database error on
// PostgreSQL) or printing the kb item for a kn item number. Mit salg opens the page in a print window with its own
// «mylabel» cookie; the page then adds an online row for its session and removes it at the end, also when the label
// stops (Codex round 2: the first version exited inside newlabel.php and left the row behind).
//
// Controls: a label whose item exists prints (window.print) and also removes the row; a logged-in user's own online
// row is never removed.
//
// History:
// 20261218 CL/MMR Created (SST-1165).
// 20261218 CL/MMR The class makes temp/<db>/ when a fresh checkout has none (Codex).
// 20261224 CL/MMR Navigation files are removed without @, also the seeded user session's when the class made it (Codex r4).
// 20261224 CL/MMR Only the tenant's temp/<db>/ is removed whole; a temp/ the class made goes only when empty (Codex r5).

use PHPUnit\Framework\Attributes\DataProvider;

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

final class LabelprintMitSalgTest extends CharacterizationTestCase
{
    private const ACCOUNT = '2468';
    private const MESSAGE = 'Der findes ingen vare til labelen';

    private int $accountId = 0;
    private int $labelRow = 0;

    /** @var list<string> sessions the test opened the page with, whose online rows it removes */
    private array $sessions = [];

    /** The tenant's temp folder (temp/<db>/), when the test made it; removed again at the end. */
    private static ?string $madeTempDir = null;

    /** temp/ itself, when a fresh checkout had none; removed at the end only if nothing else is in it. */
    private static ?string $madeTempParent = null;

    /** The seeded user session's navigation file, when it did not exist before the class (removed again at the end). */
    private static ?string $madeUserNavFile = null;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        // A Saldi installation has temp/<db>/ (the label file is written there); a fresh checkout has not.
        // Only the tenant's own folder is removed whole; temp/ is shared (other jobs and the page's logs), so a temp/
        // the class made is removed at the end only when it is empty again.
        $temp = CharacterizationEnv::repoRoot() . '/temp';
        $dir = $temp . '/' . CharacterizationEnv::testDb();
        if (!is_dir($dir)) {
            self::$madeTempParent = is_dir($temp) ? null : $temp;
            mkdir($dir, 0777, true);
            self::$madeTempDir = $dir;
        }
        // The logged-in cases open the page with the seeded session, and the page writes its navigation file.
        $userNav = self::navFile(CharacterizationEnv::sessionId());
        self::$madeUserNavFile = is_file($userNav) ? null : $userNav;
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$madeUserNavFile !== null) {
            self::removeFile(self::$madeUserNavFile);
            self::$madeUserNavFile = null;
        }
        if (self::$madeTempDir !== null) {
            $files = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator(self::$madeTempDir, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($files as $file) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir(self::$madeTempDir);
            self::$madeTempDir = null;
        }
        if (self::$madeTempParent !== null) {
            if (is_dir(self::$madeTempParent) && count(scandir(self::$madeTempParent)) === 2) {
                rmdir(self::$madeTempParent);
            }
            self::$madeTempParent = null;
        }
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        self::rows("DELETE FROM adresser WHERE kontonr = $1", [self::ACCOUNT]);
        $this->accountId = self::$fx->debtor(['kontonr' => self::ACCOUNT, 'email' => ''])['id'];
        self::rows("DELETE FROM varer WHERE varenr IN ('knsil" . self::ACCOUNT . "', 'kbsil" . self::ACCOUNT . "')");
        self::rows("INSERT INTO varer (varenr, beskrivelse, gruppe, salgspris, kostpris) VALUES
            ('knsil" . self::ACCOUNT . "', 'Ny jakke', 1, 100, 1), ('kbsil" . self::ACCOUNT . "', 'Brugt jakke', 1, 50, 1)");
        // A fresh installation's mylabel has no condition column; Mit salg's page print selects on it.
        self::rows('ALTER TABLE mylabel ADD COLUMN IF NOT EXISTS condition varchar(10)');
        self::rows("DELETE FROM mylabel WHERE account_id = $1", [$this->accountId]);
        $row = self::one(
            "INSERT INTO mylabel (account_id, page, row, col, price, description, barcode, hidden, created, condition)
             VALUES ($1, 1, 1, 1, 75, 'Mit salg kjole', 'BC2468', FALSE, '010126', 'new') RETURNING id",
            [$this->accountId]
        );
        $this->labelRow = (int)$row['id'];
        self::rows("DELETE FROM labels WHERE labelname = 'Probe' AND account_id = 0");
        self::rows("INSERT INTO labels (account_id, labeltype, labelname, labeltext) VALUES (0, 'label', 'Probe', $1)", [
            "\$cols=1;\n\$rows=1;\n\$txtlen=40;\n<top>\n<div id=\"main\">\n</top>\n\n" .
            "<p>\nVare: \$varenr<br>\nTekst: \$minbeskrivelse<br>\nPris: \$minpris<br>\n</p>\n\n<bottom>\n</div>\n/bottom;",
        ]);
    }

    protected function tearDown(): void
    {
        self::rows("DELETE FROM mylabel WHERE account_id = $1", [$this->accountId]);
        self::rows("DELETE FROM varer WHERE varenr IN ('knsil" . self::ACCOUNT . "', 'kbsil" . self::ACCOUNT . "')");
        self::rows("DELETE FROM adresser WHERE id = $1", [$this->accountId]);
        self::rows("DELETE FROM labels WHERE labelname = 'Probe' AND account_id = 0");
        foreach ($this->sessions as $sid) {
            self::removeFile(self::navFile($sid)); # the page's navigation file for the session
        }
        if ($this->sessions !== []) {
            $master = CharacterizationEnv::connect(CharacterizationEnv::masterDb());
            try {
                CharacterizationEnv::rows($master, 'DELETE FROM online WHERE session_id = ANY($1)', ['{' . implode(',', $this->sessions) . '}']);
            } finally {
                pg_close($master);
            }
        }
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function mitSalgPrints(): array
    {
        return [
            'one label (printIds), item exists'  => ['labelName=Probe&account=2468&condition=new&printIds=ROW&single=1', true],
            'the page, item exists'              => ['labelName=Probe&account=2468&condition=new&page=1', true],
            'one label (printIds), no kn item'   => ['labelName=Probe&account=2468&condition=new&printIds=ROW&single=1', false],
            'the page, no kn item'               => ['labelName=Probe&account=2468&condition=new&page=1', false],
            'an empty page 2, no kn item'        => ['labelName=Probe&account=2468&condition=new&page=2', false],
            'a stale printIds, no kn item'       => ['labelName=Probe&account=2468&condition=new&printIds=999999&single=1', false],
        ];
    }

    /**
     * Mit salg's print window: the label prints when the item exists, and stops with the message when it does not.
     * Either way the online row the page added for its session is gone afterwards.
     */
    #[DataProvider('mitSalgPrints')]
    public function test_a_mit_salg_print_removes_its_session_row_also_when_the_item_is_missing(string $query, bool $itemExists): void
    {
        if (!$itemExists) {
            self::rows("DELETE FROM varer WHERE varenr = 'knsil" . self::ACCOUNT . "'");
        }
        $sid = 'chartest1165' . bin2hex(random_bytes(8));
        $this->sessions[] = $sid;

        $res = $this->runChildJson('run_labelprint_mitsalg_page.php', [
            str_replace('ROW', (string)$this->labelRow, $query), $sid, self::ACCOUNT . '|' . CharacterizationEnv::testDb(),
        ]);

        $html = (string)$res['html'];
        self::assertStringNotContainsString('Uforudset', $html, 'no database error');
        if ($itemExists) {
            self::assertStringContainsString('Vare: knsil' . self::ACCOUNT . '<br>', $html);
            self::assertStringContainsString('window.print()', $html);
        } else {
            self::assertStringContainsString(self::MESSAGE, $html);
            self::assertStringNotContainsString('window.print()', $html, 'nothing is printed');
            self::assertSame([], array_values(preg_grep('#^lager/.*(on false|Undefined array key)#', $res['warnings'])), 'no warning from the missing item');
            $stamp = self::one('SELECT lastprint FROM mylabel WHERE id = $1', [$this->labelRow]);
            self::assertEmpty($stamp['lastprint'], 'the Mit salg row is not stamped as printed');
        }
        self::assertSame([], $this->onlineRows($sid), 'the session row the page added is removed');
    }

    /**
     * A logged-in user (no mylabel cookie) printing a kn item number without id: the kn item prints, not the kb item;
     * without the kn item the label stops with the message. The user's own online row stays.
     */
    #[DataProvider('itemExists')]
    public function test_a_logged_in_user_keeps_the_session_row(bool $itemExists): void
    {
        if (!$itemExists) {
            self::rows("DELETE FROM varer WHERE varenr = 'knsil" . self::ACCOUNT . "'");
        }
        $sid = CharacterizationEnv::sessionId();
        self::assertCount(1, $this->onlineRows($sid), 'the seeded user session');

        $res = $this->runChildJson('run_labelprint_mitsalg_page.php', ['labelName=Probe&varenr=knsil' . self::ACCOUNT, $sid, '']);

        $html = (string)$res['html'];
        self::assertStringNotContainsString('Uforudset', $html, 'no database error');
        if ($itemExists) {
            self::assertStringContainsString('Vare: knsil' . self::ACCOUNT . '<br>', $html);
            self::assertStringContainsString('window.print()', $html);
        } else {
            self::assertStringContainsString(self::MESSAGE, $html);
            self::assertStringNotContainsString('window.print()', $html, 'nothing is printed');
            self::assertStringNotContainsString('kbsil' . self::ACCOUNT, $html, 'not the kb item');
        }
        self::assertCount(1, $this->onlineRows($sid), "the user's session row stays");
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function itemExists(): array
    {
        return ['the kn item exists' => [true], 'only the kb item exists' => [false]];
    }

    /** The navigation file the page writes for a session. */
    private static function navFile(string $sid): string
    {
        return CharacterizationEnv::repoRoot() . "/temp/nav_$sid.json";
    }

    /** Removes a file the test left, if it is there; a failed removal fails the test. */
    private static function removeFile(string $path): void
    {
        if (is_file($path)) {
            self::assertTrue(unlink($path), "could not remove $path");
        }
    }

    /** @return list<array<string, mixed>> */
    private function onlineRows(string $sid): array
    {
        $master = CharacterizationEnv::connect(CharacterizationEnv::masterDb());
        try {
            return CharacterizationEnv::rows($master, 'SELECT session_id FROM online WHERE session_id = $1', [$sid]);
        } finally {
            pg_close($master);
        }
    }
}
