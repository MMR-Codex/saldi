<?php
// tests/characterization/api/ShopImportInvoiceTest.test.php
//
// The old webshop import, api/hent_ordrer.php, with "invoice straight after the import" on (shop_fakt=1 in the
// shop setup, grupper DIV/5 box2).
//
// The shop opens the page with ?prefix=P&nye_ordrer=<shop order ids>; the page reads each order as a file from the
// shop, creates the customer and the order, and with shop_fakt=1 delivers and invoices it at once. That branch
// stopped with two PHP errors in a row (SST-1197): fwrite() to $fp2, a log handle that only exists inside
// overfoer_data(), and levering() called with 2 of its 3 required arguments. So the first order was created but
// not invoiced, and the rest of the orders in the call were not fetched. An order whose customer has no phone
// number stopped the import as well ("" * 1 is a TypeError on PHP 8).
//
// Pins: with shop_fakt=1 every order in the call is imported and invoiced (status 3 or more, an invoice number,
// one payment row), the page runs to its end and the lock file is removed; an order whose invoice is refused is
// rolled back to the imported order, gets no payment row, and the next order in the call is still imported and
// invoiced; a customer with no phone number (or one that is not a number) is imported with an e-mail address, also
// as the very first customer (account numbers 1000, 1001); a shop order id that is not digits is skipped and the
// rest of the call is imported. The invoicing raises no PHP diagnostic in fakturer_ordre() (the runner records the
// page's diagnostics apart from its HTML). The invoice runs inside the page's transaction and opens none of its own
// (temp/<db>/.ht_modify.log, where transaktion() logs every BEGIN, COMMIT and ROLLBACK), and with a shop API set up the
// stock the invoice moved is sent to the shop once the page has committed. A new customer is stored with the phone
// number from the order file.
//
// The "shop" is a local folder with the order files; the runner refuses to start unless every file is there, so
// the page never falls back to wget. The shop API for the stock test is tests/support/shop_sync_mock.py on 127.0.0.1.
// Made-up data only.
//
// Requires the docker-compose stack - skips cleanly otherwise.
//
// History:
// 20261219 CL/MMR SST-1197 Created.
//                 The first customer without a phone number, a shop order id that is not digits, and no diagnostics in fakturer_ordre() (Codex).
// 20261224 CL/MMR SST-1197 Review (PR #1545): the invoice runs in the page's own transaction (transaktion() logs no BEGIN inside it, which on MySQL would commit the delivery before a refusal).
//                 The stock is sent to the shop after the commit (a loopback mock shop), and a new customer keeps the phone number from the order.

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

final class ShopImportInvoiceTest extends CharacterizationTestCase
{
    private const PREFIX = 'sst1197';
    private const CASH_ACCOUNT = 58200;
    private const CARD_ACCOUNT = 58050;

    /** @var list<array<string,mixed>> grupper DIV/5 before the test; restored in tearDown(). */
    private array $shopSettings = [];

    private string $shopDir = '';

    private string $tempDir = '';

    private bool $tempDirCreated = false;

    private static int $nextShopId = 9100;

    /** Debtors moved out of sight (art 'D' -> 'd') for the first-customer test; put back in tearDown(). */
    private bool $debtorsHidden = false;

    /** @var list<array<string,mixed>> grupper API (the shop API addresses) before the test; restored in tearDown(). */
    private array $apiSettings = [];

    /** @var resource|null the loopback mock shop of the stock test */
    private $mockShop = null;

    /** @var list<resource> */
    private array $mockShopPipes = [];

    protected function setUp(): void
    {
        $this->shopSettings = self::rows("SELECT * FROM grupper WHERE art = 'DIV' AND kodenr = '5'");
        $this->apiSettings = self::rows("SELECT * FROM grupper WHERE art = 'API'");
        $this->shopDir = sys_get_temp_dir() . '/sst1197_shop_' . bin2hex(random_bytes(4));
        mkdir($this->shopDir, 0700);
        // The page appends to ../temp/<db>/shop.log; fopen() on a missing folder would give it false, not a log.
        $this->tempDir = CharacterizationEnv::repoRoot() . '/temp/' . CharacterizationEnv::testDb();
        if (!is_dir($this->tempDir)) {
            mkdir($this->tempDir, 0700, true);
            $this->tempDirCreated = true;
        }
    }

    protected function tearDown(): void
    {
        if ($this->debtorsHidden) {
            self::rows("UPDATE adresser SET art = 'D' WHERE art = 'd'");
            $this->debtorsHidden = false;
        }
        if (is_resource($this->mockShop)) {
            proc_terminate($this->mockShop);
            foreach ($this->mockShopPipes as $pipe) {
                fclose($pipe);
            }
            proc_close($this->mockShop);
            $this->mockShop = null;
        }
        self::rows("DELETE FROM grupper WHERE art = 'DIV' AND kodenr = '5'");
        self::rows("DELETE FROM grupper WHERE art = 'API'");
        foreach (array_merge($this->shopSettings, $this->apiSettings) as $row) {
            $columns = array_keys($row);
            $placeholders = array_map(static fn(int $i): string => '$' . ($i + 1), array_keys($columns));
            self::rows(
                'INSERT INTO grupper (' . implode(', ', $columns) . ') VALUES (' . implode(', ', $placeholders) . ')',
                array_values($row)
            );
        }
        foreach (glob($this->shopDir . '/*') ?: [] as $file) {
            unlink($file);
        }
        if (is_dir($this->shopDir)) {
            rmdir($this->shopDir);
        }
        if ($this->tempDirCreated) {
            // shopsync/ is the shop queue folder the stock test's API setup makes the page create.
            foreach ([$this->tempDir . '/shopsync', $this->tempDir] as $dir) {
                foreach (glob($dir . '/{,.}*', GLOB_BRACE) ?: [] as $file) {
                    if (is_file($file)) {
                        unlink($file);
                    }
                }
                if (is_dir($dir)) {
                    rmdir($dir);
                }
            }
        }
        $lock = CharacterizationEnv::repoRoot() . '/api/' . CharacterizationEnv::testDb() . '.lock';
        if (is_file($lock)) {
            unlink($lock);
        }
    }

    /**
     * The till the import books on: overfoer_data() puts every order on kasse 4 (ordrer.felt_5) with the card type
     * in felt_1, so bogfor() posts it as a till sale and reads the till's accounts and VAT code (grupper POS/1).
     * Without a VAT code for the till the invoice is refused, which is the refusal the tests use.
     */
    private function tillSetup(bool $withVatCode): void
    {
        $year = self::$regnaar;
        foreach ([self::CASH_ACCOUNT => 'Kasse', self::CARD_ACCOUNT => 'Visa'] as $account => $name) {
            if (!self::one('SELECT id FROM kontoplan WHERE kontonr = $1 AND regnskabsaar = $2', [$account, $year])) {
                self::rows(
                    "INSERT INTO kontoplan (kontonr, beskrivelse, kontotype, regnskabsaar, moms, saldo) VALUES ($1, $2, 'S', $3, '', 0)",
                    [$account, $name, $year]
                );
            }
        }
        self::rows("DELETE FROM grupper WHERE art = 'POS' AND kodenr IN ('1', '2') AND fiscal_year = $1", [$year]);
        $tills = implode("\t", array_fill(0, 4, (string)self::CASH_ACCOUNT));
        self::rows(
            "INSERT INTO grupper (beskrivelse, art, kodenr, fiscal_year, box1, box2, box4, box5, box6, box7, box9)
             VALUES ('POS', 'POS', '1', $1, '4', $2, '1', 'Visa', $3, $4, 'on')",
            [$year, $tills, (string)self::CARD_ACCOUNT, $withVatCode ? implode("\t", array_fill(0, 4, '1')) : '']
        );
        self::rows("INSERT INTO grupper (beskrivelse, art, kodenr, fiscal_year, box6) VALUES ('POS', 'POS', '2', $1, '')", [$year]);
    }

    /** The shop setup (grupper DIV/5 box2) is the shop's URL with its options, as debitor/ordreliste.php reads it. */
    private function shopSetup(bool $invoice): void
    {
        self::rows("DELETE FROM grupper WHERE art = 'DIV' AND kodenr = '5'");
        $box2 = 'http://shop.invalid/saldi/?shop_db=chartest&opdat_status=0' . ($invoice ? '&shop_fakt=1' : '');
        self::rows(
            "INSERT INTO grupper (beskrivelse, kode, kodenr, art, box2, fiscal_year) VALUES ('Shop', '', '5', 'DIV', $1, $2)",
            [$box2, self::$regnaar]
        );
    }

    /**
     * One order file in the fake shop, in the format overfoer_data() reads: the order head, the customer, the
     * delivery address and one line per item, tab separated.
     *
     * @param list<array{varenr:string, antal:float, pris:float}> $lines
     * @return string the shop order id
     */
    private function shopOrder(array $lines, string $tlf = '12345678', string $email = 'kunde@example.invalid'): string
    {
        $shopId = (string)self::$nextShopId++;
        $customerId = (string)(70000 + (int)$shopId);
        $sum = 0.0;
        foreach ($lines as $line) {
            $sum += $line['antal'] * $line['pris'];
        }
        $rows = [
            [date('Y-m-d'), 'Test', 'Kunde ' . $shopId, $email, (string)$sum, '0', '0', 'DKK', 'Kort', 'Visa'],
            [$customerId, '', 'Test', 'Kunde ' . $shopId, 'Testvej ' . $shopId, '8000', 'Aarhus', 'Danmark', $tlf, '', $email],
            ['', '', '', '', '', '', '', '', '', '', ''],
        ];
        foreach ($lines as $i => $line) {
            $rows[] = [(string)(500 + $i), $line['varenr'], (string)$line['antal'], 'Testvare', (string)$line['pris']];
        }
        file_put_contents(
            $this->shopDir . '/' . self::PREFIX . '_' . $shopId,
            implode("\n", array_map(static fn(array $r): string => implode("\t", $r), $rows)) . "\n"
        );
        return $shopId;
    }

    /** @param list<string> $shopIds */
    private function import(array $shopIds): array
    {
        $html = $this->shopDir . '/page.html';
        $diagnostics = $this->shopDir . '/diagnostics.txt';
        foreach ([$html, $diagnostics] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        $res = self::runChild('run_shop_import_page.php', [
            'prefix=' . self::PREFIX . '&nye_ordrer=' . implode(',', $shopIds),
            CharacterizationEnv::sessionId(),
            $this->shopDir,
            $html,
            $diagnostics,
        ]);
        $res['html'] = is_file($html) ? (string)file_get_contents($html) : '';
        $res['diagnostics'] = [];
        foreach (is_file($diagnostics) ? file($diagnostics, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [] as $entry) {
            [$line, $message] = explode("\t", $entry, 2) + [1 => ''];
            $res['diagnostics'][] = ['line' => (int)$line, 'message' => $message];
        }
        $this->assertStringContainsString('CHARTEST_PAGE_DONE', $res['stdout'], "the page ran to its end.\nstderr: {$res['stderr']}\nhtml: {$res['html']}");
        $this->assertFileDoesNotExist(
            CharacterizationEnv::repoRoot() . '/api/' . CharacterizationEnv::testDb() . '.lock',
            'the lock file is removed, so the next call is not held up'
        );
        return $res;
    }

    /**
     * The diagnostics the page raised inside fakturer_ordre(), the invoicing this ticket made run.
     *
     * @param list<array{line:int, message:string}> $diagnostics
     * @return list<string>
     */
    private static function invoicingDiagnostics(array $diagnostics): array
    {
        $source = file(CharacterizationEnv::repoRoot() . '/api/hent_ordrer.php', FILE_IGNORE_NEW_LINES);
        $first = $last = 0;
        foreach ($source as $i => $text) {
            if (!$first && str_starts_with($text, 'function fakturer_ordre(')) {
                $first = $i + 1;
            } elseif ($first && $text === '}') {
                $last = $i + 1;
                break;
            }
        }
        self::assertGreaterThan($first, $last, 'fakturer_ordre() is found in api/hent_ordrer.php');
        $found = [];
        foreach ($diagnostics as $d) {
            if ($d['line'] >= $first && $d['line'] <= $last) {
                $found[] = $d['line'] . ': ' . $d['message'];
            }
        }
        return $found;
    }

    /** @return array<string,mixed>|null the Saldi order the import made for a shop order */
    private function importedOrder(string $shopId): ?array
    {
        return self::one(
            'SELECT o.id, o.status, o.fakturanr, o.sum, o.moms, o.konto_id, o.kontonr
             FROM shop_ordrer so JOIN ordrer o ON o.id = so.saldi_id WHERE so.shop_id = $1',
            [$shopId]
        );
    }

    /** Where transaktion() logs every BEGIN, COMMIT and ROLLBACK of the page (includes/db_query.php). */
    private function transactionLog(): string
    {
        return $this->tempDir . '/.ht_modify.log';
    }

    private function transactionLogSize(): int
    {
        clearstatcache();
        return is_file($this->transactionLog()) ? (int)filesize($this->transactionLog()) : 0;
    }

    /**
     * The BEGIN, COMMIT and ROLLBACK statements transaktion() logged after $offset, and how deep they nested.
     * On MySQL a BEGIN inside an open transaction commits it, so the delivery levering() wrote would stay
     * even when the invoice is refused; the page's transaction must be the only one.
     *
     * @return array{statements: list<string>, depth: int}
     */
    private function transactions(int $offset): array
    {
        $statements = [];
        $depth = $deepest = 0;
        $log = (string)file_get_contents($this->transactionLog(), false, null, $offset);
        foreach (preg_split('/\R/', $log) as $line) {
            $statement = strtolower(trim($line));
            if ($statement === 'begin;') {
                $deepest = max($deepest, ++$depth);
            } elseif ($statement === 'commit;' || $statement === 'rollback;') {
                $depth = max(0, $depth - 1);
            } else {
                continue;
            }
            $statements[] = rtrim($statement, ';');
        }
        return ['statements' => $statements, 'depth' => $deepest];
    }

    /** Starts tests/support/shop_sync_mock.py on 127.0.0.1 and makes it the shop API (grupper API box4). */
    private function mockShopApi(): void
    {
        $this->mockShop = proc_open(
            ['python3', CharacterizationEnv::repoRoot() . '/tests/support/shop_sync_mock.py'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $this->mockShopPipes
        );
        if (!is_resource($this->mockShop)) {
            $this->markTestSkipped('python3 is needed for the local mock shop');
        }
        $port = (int)trim((string)fgets($this->mockShopPipes[1]));
        $this->assertGreaterThan(0, $port, 'the mock shop listens on a loopback port');
        self::rows("DELETE FROM grupper WHERE art = 'API'");
        self::rows(
            "INSERT INTO grupper (beskrivelse, kode, kodenr, art, box4, fiscal_year) VALUES ('API', '', '1', 'API', $1, $2)",
            ['http://127.0.0.1:' . $port . '/shop', self::$regnaar]
        );
    }

    public function test_shop_fakt_invoices_every_order_in_the_call(): void
    {
        $this->shopSetup(true);
        $this->tillSetup(true);
        $item = self::$fx->item(['stocked' => false]);
        $first = $this->shopOrder([['varenr' => $item['varenr'], 'antal' => 2, 'pris' => 100.0]]);
        $second = $this->shopOrder([['varenr' => $item['varenr'], 'antal' => 1, 'pris' => 100.0]]);

        $res = $this->import([$first, $second]);

        foreach ([$first => 200.0, $second => 100.0] as $shopId => $sum) {
            $order = $this->importedOrder((string)$shopId);
            $this->assertNotNull($order, "shop order $shopId is imported.\nhtml: {$res['html']}");
            $this->assertGreaterThanOrEqual(3, (int)$order['status'], "shop order $shopId is invoiced.\nhtml: {$res['html']}");
            $this->assertNotSame('', trim((string)$order['fakturanr']), "shop order $shopId has an invoice number");
            $this->assertEqualsWithDelta($sum, (float)$order['sum'], 0.001, "shop order $shopId keeps its amount");
            $payments = self::rows('SELECT betalingstype, amount FROM pos_betalinger WHERE ordre_id = $1', [$order['id']]);
            $this->assertCount(1, $payments, "shop order $shopId has one payment row, not one from bogfor() and one from the page");
            $this->assertSame('Visa', $payments[0]['betalingstype'], "shop order $shopId is paid with the shop's card type");
            $this->assertEqualsWithDelta($sum * 1.25, (float)$payments[0]['amount'], 0.001, "shop order $shopId is paid in full, VAT included");
            $ledger = self::rows('SELECT kontonr, debet, kredit FROM transaktioner WHERE ordre_id = $1', [$order['id']]);
            $this->assertNotSame([], $ledger, "shop order $shopId is posted");
            $card = array_values(array_filter($ledger, static fn(array $r): bool => (int)$r['kontonr'] === self::CARD_ACCOUNT));
            $this->assertEqualsWithDelta($sum * 1.25, self::sumOf($card, 'debet') - self::sumOf($card, 'kredit'), 0.001, "the card account receives what shop order $shopId cost");
            $this->assertEqualsWithDelta(self::sumOf($ledger, 'debet'), self::sumOf($ledger, 'kredit'), 0.001, "shop order $shopId balances");
        }
        $this->assertSame([], self::invoicingDiagnostics($res['diagnostics']), 'the invoicing raises no PHP diagnostic');
    }

    public function test_a_refused_invoice_is_rolled_back_and_the_next_order_is_still_fetched(): void
    {
        $this->shopSetup(true);
        $this->tillSetup(false); // the till has no VAT code: bogfor() refuses "Fejl i momskode for kasse 4!"
        $item = self::$fx->item(['stocked' => false]);
        $first = $this->shopOrder([['varenr' => $item['varenr'], 'antal' => 2, 'pris' => 100.0]]);
        $second = $this->shopOrder([['varenr' => $item['varenr'], 'antal' => 1, 'pris' => 100.0]]);

        $res = $this->import([$first, $second]);

        $this->assertStringContainsString('Fejl i momskode for kasse 4!', $res['html'], 'the shop window shows why the invoice was refused');
        foreach ([$first, $second] as $shopId) {
            $order = $this->importedOrder($shopId);
            $this->assertNotNull($order, "shop order $shopId is imported.\nhtml: {$res['html']}");
            $this->assertSame('0', (string)$order['status'], "shop order $shopId stays the imported order");
            $this->assertSame('', trim((string)$order['fakturanr']), "shop order $shopId has no invoice number");
            $this->assertSame(
                [['leveres' => 0.0]],
                array_map(static fn(array $r): array => ['leveres' => (float)$r['leveres']], self::rows('SELECT leveres FROM ordrelinjer WHERE ordre_id = $1', [$order['id']])),
                "the delivery marked for shop order $shopId is rolled back"
            );
            $this->assertSame([], self::rows('SELECT id FROM pos_betalinger WHERE ordre_id = $1', [$order['id']]), "shop order $shopId has no payment row");
            $this->assertSame([], self::rows('SELECT id FROM transaktioner WHERE ordre_id = $1', [$order['id']]), "nothing of shop order $shopId is posted");
        }
        $this->assertSame([], self::invoicingDiagnostics($res['diagnostics']), 'the refused invoicing raises no PHP diagnostic');
    }

    public function test_a_customer_without_a_phone_number_is_imported(): void
    {
        $this->shopSetup(false);
        $item = self::$fx->item(['stocked' => false]);
        $noPhone = $this->shopOrder([['varenr' => $item['varenr'], 'antal' => 1, 'pris' => 100.0]], '', 'ingen.telefon@example.invalid');
        $textPhone = $this->shopOrder([['varenr' => $item['varenr'], 'antal' => 1, 'pris' => 100.0]], 'ring-efter-kl-16', 'tekst.telefon@example.invalid');

        $res = $this->import([$noPhone, $textPhone]);

        foreach ([$noPhone => ['ingen.telefon@example.invalid', ''], $textPhone => ['tekst.telefon@example.invalid', 'ring-efter-kl-16']] as $shopId => [$email, $tlf]) {
            $order = $this->importedOrder((string)$shopId);
            $this->assertNotNull($order, "shop order $shopId is imported.\nhtml: {$res['html']}");
            $customer = self::one('SELECT kontonr, email, tlf FROM adresser WHERE id = $1', [$order['konto_id']]);
            $this->assertSame($email, $customer['email'] ?? null, "shop order $shopId has its own customer, found by e-mail");
            $this->assertSame($tlf, trim((string)($customer['tlf'] ?? '')), "shop order $shopId's customer keeps the phone text from the order");
            $this->assertGreaterThanOrEqual(1000, (int)$customer['kontonr'], "shop order $shopId's customer gets the next free account number");
            $this->assertSame('1', (string)self::one('SELECT count(*) AS n FROM ordrelinjer WHERE ordre_id = $1 AND vare_id = $2', [$order['id'], $item['id']])['n'], "shop order $shopId has its line");
        }
    }

    public function test_the_first_customer_without_a_phone_number_gets_account_1000(): void
    {
        $this->shopSetup(false);
        $item = self::$fx->item(['stocked' => false]);
        // No debtor yet, as in a new ledger: the account number search starts on an empty list.
        self::rows("UPDATE adresser SET art = 'd' WHERE art = 'D'");
        $this->debtorsHidden = true;
        $noPhone = $this->shopOrder([['varenr' => $item['varenr'], 'antal' => 1, 'pris' => 100.0]], '', 'foerste.kunde@example.invalid');
        $textPhone = $this->shopOrder([['varenr' => $item['varenr'], 'antal' => 1, 'pris' => 100.0]], 'ring-efter-kl-16', 'anden.kunde@example.invalid');

        $res = $this->import([$noPhone, $textPhone]);

        foreach ([$noPhone => ['foerste.kunde@example.invalid', '1000'], $textPhone => ['anden.kunde@example.invalid', '1001']] as $shopId => [$email, $kontonr]) {
            $order = $this->importedOrder((string)$shopId);
            $this->assertNotNull($order, "shop order $shopId is imported.\nhtml: {$res['html']}");
            $customer = self::one('SELECT kontonr, email FROM adresser WHERE id = $1', [$order['konto_id']]);
            $this->assertSame([$email, $kontonr], [$customer['email'] ?? null, (string)($customer['kontonr'] ?? '')], "shop order $shopId's customer gets the next free account number");
        }
        $this->assertSame(
            [],
            array_values(array_filter($res['diagnostics'], static fn(array $d): bool => str_contains($d['message'], 'ktonr') || str_contains($d['message'], 'in_array'))),
            'the account number search has a list to search, also when it is empty'
        );
    }

    public function test_a_shop_order_id_that_is_not_digits_is_skipped(): void
    {
        $this->shopSetup(false);
        $item = self::$fx->item(['stocked' => false]);
        $valid = $this->shopOrder([['varenr' => $item['varenr'], 'antal' => 1, 'pris' => 100.0]]);
        $bad = "1'or'1";
        // The runner only starts when every order has a file, so the page never falls back to wget.
        copy($this->shopDir . '/' . self::PREFIX . '_' . $valid, $this->shopDir . '/' . self::PREFIX . '_' . $bad);
        $before = (int)self::one('SELECT count(*) AS n FROM shop_ordrer')['n'];

        $res = $this->import([$bad, $valid]);

        $this->assertNotNull($this->importedOrder($valid), "the valid shop order after it is imported.\nhtml: {$res['html']}");
        $this->assertSame($before + 1, (int)self::one('SELECT count(*) AS n FROM shop_ordrer')['n'], 'only the valid shop order is recorded');
    }

    public function test_a_new_customer_keeps_the_phone_number_from_the_order(): void
    {
        $this->shopSetup(false);
        $item = self::$fx->item(['stocked' => false]);
        $phone = (string)random_int(20000000, 29999999);
        $shopId = $this->shopOrder([['varenr' => $item['varenr'], 'antal' => 1, 'pris' => 100.0]], '+45 ' . substr($phone, 0, 4) . ' ' . substr($phone, 4), 'telefon.' . $phone . '@example.invalid');

        $res = $this->import([$shopId]);

        $order = $this->importedOrder($shopId);
        $this->assertNotNull($order, "shop order $shopId is imported.\nhtml: {$res['html']}");
        $customer = self::one('SELECT kontonr, tlf FROM adresser WHERE id = $1', [$order['konto_id']]);
        $this->assertSame('+45' . $phone, trim((string)($customer['tlf'] ?? '')), 'the new customer is stored with the phone number, without spaces');
        $this->assertSame('45' . $phone, (string)($customer['kontonr'] ?? ''), 'the account number is still the phone number without +');
    }

    public function test_the_invoice_runs_in_the_page_transaction(): void
    {
        $this->shopSetup(true);
        $this->tillSetup(false); // bogfor() refuses after levering() has written the delivery
        $item = self::$fx->item(['stocked' => false]);
        $first = $this->shopOrder([['varenr' => $item['varenr'], 'antal' => 2, 'pris' => 100.0]]);
        $second = $this->shopOrder([['varenr' => $item['varenr'], 'antal' => 1, 'pris' => 100.0]]);
        $offset = $this->transactionLogSize();

        $res = $this->import([$first, $second]);

        $transactions = $this->transactions($offset);
        $this->assertSame(1, $transactions['depth'], "no BEGIN inside the page's transaction (on MySQL it would commit the delivery of the refused invoice).\nhtml: {$res['html']}");
        $this->assertSame(['begin', 'rollback', 'begin', 'rollback'], $transactions['statements'], "each refused invoice is one transaction, and the page's rollback ends it");
        foreach ([$first, $second] as $shopId) {
            $order = $this->importedOrder($shopId);
            $this->assertNotNull($order, "shop order $shopId is imported");
            $this->assertSame('0', (string)$order['status'], "shop order $shopId stays the imported order");
        }
    }

    public function test_the_stock_is_sent_to_the_shop_after_the_commit(): void
    {
        $this->shopSetup(true);
        $this->tillSetup(true);
        $this->mockShopApi();
        $item = self::$fx->item(['stocked' => true]);
        $shopId = $this->shopOrder([['varenr' => $item['varenr'], 'antal' => 1, 'pris' => 100.0]]);
        $apiLog = $this->tempDir . '/rest_api.log';
        clearstatcache();
        $apiOffset = is_file($apiLog) ? (int)filesize($apiLog) : 0;
        $offset = $this->transactionLogSize();

        $res = $this->import([$shopId]);

        $order = $this->importedOrder($shopId);
        $this->assertNotNull($order, "shop order $shopId is imported.\nhtml: {$res['html']}");
        $this->assertGreaterThanOrEqual(3, (int)$order['status'], "shop order $shopId is invoiced.\nhtml: {$res['html']}");
        $transactions = $this->transactions($offset);
        $this->assertSame(['begin', 'commit'], $transactions['statements'], 'the invoice is one transaction, committed by the page');
        clearstatcache();
        $sent = is_file($apiLog) ? (string)file_get_contents($apiLog, false, null, $apiOffset) : '';
        $this->assertStringContainsString(
            'shop sync ok sync_shop_vare update_stock vare_id ' . $item['id'] . ' ',
            $sent,
            'the stock of the invoiced item is sent to the shop in the same call, after the commit'
        );
        $this->assertSame([], glob($this->tempDir . '/shopsync/v' . (int)$item['id'] . '-x*') ?: [], 'nothing of the item is left on the shop queue for a later request');
    }
}
