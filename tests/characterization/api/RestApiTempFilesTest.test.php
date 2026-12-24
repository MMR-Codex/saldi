<?php
// tests/characterization/api/RestApiTempFilesTest.test.php
//
// MB-96: two REST calls wrote what they were sent into files with a fixed name in temp/, the folder the web
// server serves. insert_shop_order wrote the order's address line into temp/addr1.php as a PHP assignment
// (nothing reads the file), and chk4utf8(), which createDebitor runs on its insert,
// appended the whole statement (name, address, e-mail, phone) to temp/tekst.txt. Both files were shared by every
// ledger on the installation. The calls now write neither file and answer as before.
//
// Called the way a shop calls the API (support/run_rest_api.php), against the test group's own tenant, with the
// tenant's own API key. Made-up data only.
//
// Requires the docker-compose stack - skips cleanly otherwise.
//
// History:
// 20261224 CL/MMR MB-96 Created.

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

final class RestApiTempFilesTest extends CharacterizationTestCase
{
    private const ACCOUNT_NO = '880196';
    private const SHOP_ORDER_ID = '9600196';

    private static string $key;
    /** ordrer.id before the test: everything above it is the test's own */
    private int $lastOrderId = 0;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$key = bin2hex(random_bytes(16));
        self::rows("DELETE FROM grupper WHERE art = 'API'");
        self::rows(
            "INSERT INTO grupper (beskrivelse, art, kodenr, box1, box2) VALUES ($1, 'API', '1', $2, '*')",
            [Fixtures::TAG, self::$key]
        );
    }

    protected function setUp(): void
    {
        $max = self::one('SELECT COALESCE(max(id), 0) AS id FROM ordrer');
        $this->lastOrderId = (int)$max['id'];
        $this->cleanUp();
    }

    protected function tearDown(): void
    {
        self::rows('DELETE FROM ordrelinjer WHERE ordre_id > $1', [$this->lastOrderId]);
        self::rows('DELETE FROM ordrer WHERE id > $1', [$this->lastOrderId]);
        $this->cleanUp();
    }

    private function cleanUp(): void
    {
        self::rows("DELETE FROM adresser WHERE kontonr = $1 AND art = 'D'", [self::ACCOUNT_NO]);
        self::rows("DELETE FROM adresser WHERE firmanavn = 'MB96 Webshopkunde' AND art = 'D'");
    }

    /** One API call; the page's answer, decoded. */
    private function call(array $get)
    {
        $res = self::runChild('run_rest_api.php', [json_encode([
            'db' => CharacterizationEnv::testDb(),
            'saldiuser' => 'chartest',
            'key' => self::$key,
        ] + $get)]);
        return json_decode(trim($res['stdout']), true);
    }

    /** The size of temp/<name>, -1 when there is no such file. */
    private static function fileSize(string $name): int
    {
        $file = CharacterizationEnv::repoRoot() . '/temp/' . $name;
        clearstatcache(true, $file);
        return is_file($file) ? (int)filesize($file) : -1;
    }

    /**
     * The files directly in temp/, without the hidden .ht_* logs the database layer keeps there (not reachable from
     * the web). The ledger's own folder temp/<db>/ is not looked at: rest_api.log is written there by design.
     *
     * @return list<string>
     */
    private static function tempFiles(): array
    {
        $dir = CharacterizationEnv::repoRoot() . '/temp';
        clearstatcache();
        $names = array_values(array_filter(scandir($dir) ?: [], static fn(string $n): bool => is_file("$dir/$n") && !str_starts_with($n, '.ht_')));
        sort($names);
        return $names;
    }

    public function test_create_debitor_creates_the_debtor_and_writes_no_file_in_temp(): void
    {
        $before = self::fileSize('tekst.txt');
        $files = self::tempFiles();

        $answer = $this->call([
            'action' => 'createDebitor', 'kontonr' => self::ACCOUNT_NO, 'firmanavn' => 'MB96 Kunde ApS',
            'addr1' => 'Testvej 1', 'postnr' => '9999', 'bynavn' => 'Testby', 'email' => 'mb96@example.invalid',
            'tlf' => '00000000', 'gruppe' => '1',
        ]);

        $row = self::one("SELECT id, firmanavn, addr1, email FROM adresser WHERE kontonr = $1 AND art = 'D'", [self::ACCOUNT_NO]);
        $this->assertNotNull($row, 'the debtor is created; answer: ' . json_encode($answer));
        $this->assertSame(['MB96 Kunde ApS', 'Testvej 1', 'mb96@example.invalid'], [$row['firmanavn'], $row['addr1'], $row['email']]);
        $this->assertSame($before, self::fileSize('tekst.txt'), 'temp/tekst.txt is not written (-1 = no file)');
        $this->assertSame([], array_values(array_diff(self::tempFiles(), $files)), 'no new file directly in temp/');
    }

    public function test_insert_shop_order_creates_the_order_and_writes_no_file_in_temp(): void
    {
        $before = self::fileSize('addr1.php');
        $files = self::tempFiles();

        $answer = $this->call([
            'action' => 'insert_shop_order', 'shop_ordre_id' => self::SHOP_ORDER_ID, 'firmanavn' => 'MB96 Webshopkunde',
            'addr1' => "Kong's Vej 1", 'postnr' => '9999', 'bynavn' => 'Testby', 'email' => 'mb96shop@example.invalid',
            'ordredate' => date('Y-m-d'), 'momssats' => '25', 'valuta' => 'DKK', 'valutakurs' => '100',
            'nettosum' => '100', 'momssum' => '25',
        ]);

        $order = self::one('SELECT id, addr1 FROM ordrer WHERE id > $1 ORDER BY id DESC LIMIT 1', [$this->lastOrderId]);
        $this->assertNotNull($order, 'the order is created; answer: ' . json_encode($answer));
        $this->assertSame("Kong's Vej 1", $order['addr1']);
        $this->assertSame($before, self::fileSize('addr1.php'), 'temp/addr1.php is not written (-1 = no file)');
        $this->assertSame([], array_values(array_diff(self::tempFiles(), $files)), 'no new file directly in temp/');
    }
}
