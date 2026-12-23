<?php
// tests/characterization/kreditor/CreditorCardInvoiceListLinkTest.test.php
//
// The creditor card's Fakturaliste link opens Kreditor > Ordrer with the Kontonr search pre-filled. That search is
// exact (SST-1190), so the link passes the stored account number as it is, URL-encoded: a supplier whose account is
// stored as ' 1500 ' gets its own invoices, not those of supplier '1500'. A new card (no id) has no account yet, so
// its link passes an empty search and the page raises no warning.
// The card is drawn by the real page in a child process (support/run_account_card_page.php) in the three layouts that
// print the link: menu S (footer), the classic menu and the classic menu with popups.
//
// Requires the docker-compose stack - skips cleanly otherwise.
//
// History:
// 20261223 CL/MMR SST-1190 Created (Codex r7: a new card logged «Undefined variable $kontonrSearch»).

use PHPUnit\Framework\Attributes\DataProvider;

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

final class CreditorCardInvoiceListLinkTest extends CharacterizationTestCase
{
    private const PAGE = 'kreditor/kreditorkort.php';
    private const LINK = 'search[kredorliste_faktura][kontonr]=';

    /** @var list<int> adresser.id of the creditors a test made */
    private array $accounts = [];
    /** @var string|null the session's rights in the master's online row before setUp gave it the order-list right */
    private ?string $rights = null;
    /** @var list<array{id:string, box2:?string, box3:?string}> the tenant's user layouts (grupper USET) before a test set them */
    private array $layouts = [];

    /** The session row in the master database's online table, which holds the test session's rights. */
    private static function online(string $sql, array $params): array
    {
        $master = CharacterizationEnv::connect(CharacterizationEnv::masterDb());
        try {
            return CharacterizationEnv::rows($master, $sql, $params);
        } finally {
            pg_close($master);
        }
    }

    protected function setUp(): void
    {
        // The test session is an administrator's (bruger_id -1): its rights are the online row's, and position 5, the
        // right to the order lists, must be 1 for the card to print the link.
        $online = self::online('SELECT rettigheder FROM online WHERE session_id = $1', [CharacterizationEnv::sessionId()]);
        $this->assertCount(1, $online, 'the test session has its online row');
        $this->rights = (string)$online[0]['rettigheder'];
        $rights = str_pad($this->rights, 6, '0');
        $rights[5] = '1';
        self::online('UPDATE online SET rettigheder = $1 WHERE session_id = $2', [$rights, CharacterizationEnv::sessionId()]);
        $this->layouts = self::rows("SELECT id, box2, box3 FROM grupper WHERE art = 'USET'");
        if (!self::one("SELECT id FROM grupper WHERE art = 'USET' AND kodenr = '-1'")) {
            self::rows("INSERT INTO grupper (beskrivelse, art, kodenr, box1, box2, box3, box4, box5) VALUES ('Usersettings', 'USET', '-1', '', '', 'S', '#eeeef0', '')");
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->accounts as $id) {
            self::rows('DELETE FROM adresser WHERE id = $1', [$id]);
        }
        $this->accounts = [];
        if ($this->rights !== null) {
            self::online('UPDATE online SET rettigheder = $1 WHERE session_id = $2', [$this->rights, CharacterizationEnv::sessionId()]);
            $kept = array_map('intval', array_column($this->layouts, 'id'));
            foreach (self::rows("SELECT id FROM grupper WHERE art = 'USET'") as $row) {
                if (!in_array((int)$row['id'], $kept, true)) {
                    self::rows('DELETE FROM grupper WHERE id = $1', [(int)$row['id']]);
                }
            }
            foreach ($this->layouts as $layout) {
                self::rows('UPDATE grupper SET box2 = $1, box3 = $2 WHERE id = $3', [$layout['box2'], $layout['box3'], (int)$layout['id']]);
            }
        }
        $this->rights = null;
        $this->layouts = [];
    }

    /**
     * The layouts that print the Fakturaliste link: grupper USET box3 (menu) and box2 (popup).
     *
     * @return array<string, array{0:string, 1:string}>
     */
    public static function layouts(): array
    {
        return [
            'menu S, footer link' => ['S', ''],
            'classic menu' => ['', ''],
            'classic menu with popups' => ['', 'on'],
        ];
    }

    /**
     * Draw the card in a layout.
     *
     * @return array{html:string, alerts:list<string>, warnings:list<string>, posted:list<string>}
     */
    private function draw(string $menu, string $popup, string $query): array
    {
        self::rows("UPDATE grupper SET box2 = $1, box3 = $2 WHERE art = 'USET'", [$popup, $menu]);
        $res = $this->runChildJson('run_account_card_page.php', [self::PAGE, $query, '', CharacterizationEnv::sessionId()]);
        $this->assertStringNotContainsString('Fatal error', $res['html'], "GET " . self::PAGE . "?$query crashed");
        return $res;
    }

    /** @return list<string> what each Fakturaliste link passes as the Kontonr search */
    private static function searches(string $html): array
    {
        preg_match_all('/' . preg_quote(self::LINK, '/') . '([^&\'" >]*)&/', $html, $matches);
        return $matches[1];
    }

    /**
     * The warnings about the links' search value. The card raises older warnings on every draw (e.g. $erh), before this change too.
     *
     * @param list<string> $warnings
     * @return list<string>
     */
    private static function linkWarnings(array $warnings): array
    {
        return array_values(array_filter($warnings, static fn(string $warning): bool => str_contains($warning, 'kontonrSearch')));
    }

    #[DataProvider('layouts')]
    public function test_a_padded_account_passes_its_stored_value(string $menu, string $popup): void
    {
        $id = self::$fx->creditor(['kontonr' => ' 1500 '])['id'];
        $this->accounts[] = $id;
        $res = $this->draw($menu, $popup, "id=$id");
        $this->assertSame(['+1500+'], self::searches($res['html']), 'the link passes the stored account with its spaces');
        $this->assertSame([], self::linkWarnings($res['warnings']));
    }

    #[DataProvider('layouts')]
    public function test_a_plain_account_passes_its_number(string $menu, string $popup): void
    {
        $id = self::$fx->creditor(['kontonr' => '1500'])['id'];
        $this->accounts[] = $id;
        $res = $this->draw($menu, $popup, "id=$id");
        $this->assertSame(['1500'], self::searches($res['html']));
        $this->assertSame([], self::linkWarnings($res['warnings']));
    }

    #[DataProvider('layouts')]
    public function test_a_new_card_passes_an_empty_search_without_a_warning(string $menu, string $popup): void
    {
        $res = $this->draw($menu, $popup, 'returside=kreditor.php');
        $this->assertSame([''], self::searches($res['html']), 'the new card prints the link with an empty Kontonr search');
        $this->assertSame([], self::linkWarnings($res['warnings']));
    }
}
