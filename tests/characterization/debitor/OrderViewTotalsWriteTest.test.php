<?php
// tests/characterization/debitor/OrderViewTotalsWriteTest.test.php
//
// SST-1081: the sales order page (debitor/ordre.php) and the totals of an open order (ordrer.sum, kostpris, moms).
//  - The link parameter updateOrderCost=1 stopped the page: it called updateOrderCost('$id') with the literal text,
//    and the function read an undefined $orderId, reused $id as its result array and counted a string (a fatal
//    TypeError on PHP 8). It now sets each item line's cost price to the item's cost price.
//  - Every view of an open order wrote sum, kostpris and moms, also when they were already right and also for a
//    user whose role only reads sales orders. A view now writes them only when they differ from the stored ones,
//    and not for a session that may not change the order once role enforcement is 'deny'.
//
// Opens the order as a browser does, through support/run_debitor_order_page.php. A trigger in the test tenant
// records every UPDATE that sets one of the three columns, so a write with unchanged values is seen too.
//
// Requires the docker-compose stack - skips cleanly otherwise.
//
// History:
// 20261220 CL/MMR SST-1081 Created.
//                 Codex round 1: the test user's password comes from TestCredentials.
//                 Codex round 2: the role tests use their own user (the installer's chartest user stays), and each checks the session finds exactly that user with that role.
//                 Each test removes only the rows it made.
//                 A read-only role is refused the updateOrderCost link, and a writer's second view writes nothing.

declare(strict_types=1);

require_once __DIR__ . '/../support/CharacterizationTestCase.php';
require_once __DIR__ . '/../../TestCredentials.php';

final class OrderViewTotalsWriteTest extends CharacterizationTestCase
{
    /** The role tests' own user, apart from the installer's chartest user. */
    private const ROLE_USER = 'sst1081_role';

    /** @var list<int> roles rows this class made, removed (with their permissions) after each test. */
    private static array $ownedRoles = array();

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::rows('CREATE TABLE chartest_total_writes (ordre_id integer, sum numeric, kostpris numeric, moms numeric)');
        self::rows('CREATE FUNCTION chartest_log_total_write() RETURNS trigger LANGUAGE plpgsql AS $f$
            BEGIN
                INSERT INTO chartest_total_writes VALUES (NEW.id, NEW.sum, NEW.kostpris, NEW.moms);
                RETURN NEW;
            END $f$');
        self::rows('CREATE TRIGGER chartest_total_writes AFTER UPDATE OF sum, kostpris, moms ON ordrer
            FOR EACH ROW EXECUTE FUNCTION chartest_log_total_write()');
        // The role tables come from includes/betweenUpdates.php at the first login; create them the same way if the
        // installer has not.
        self::rows('CREATE TABLE IF NOT EXISTS roles (id serial PRIMARY KEY, role_key varchar(30), navn varchar(80) NOT NULL,
            beskrivelse text, is_built_in boolean DEFAULT false, oprettet timestamp DEFAULT now())');
        self::rows('CREATE TABLE IF NOT EXISTS role_permissions (role_id integer NOT NULL, permission_key varchar(60) NOT NULL,
            level varchar(5) NOT NULL, PRIMARY KEY (role_id, permission_key))');
        self::rows('ALTER TABLE brugere ADD COLUMN IF NOT EXISTS role_id integer');
    }

    protected function tearDown(): void
    {
        // Removes only what the test made: the role user's session, brugere row and roles, and the enforcement setting.
        $master = CharacterizationEnv::connect(CharacterizationEnv::masterDb());
        try {
            CharacterizationEnv::rows($master, 'DELETE FROM online WHERE session_id = $1', [self::userSession()]);
        } finally {
            pg_close($master);
        }
        self::rows('DELETE FROM brugere WHERE brugernavn = $1', [self::ROLE_USER]);
        foreach (self::$ownedRoles as $role) {
            self::rows('DELETE FROM role_permissions WHERE role_id = $1', [$role]);
            self::rows('DELETE FROM roles WHERE id = $1', [$role]);
        }
        self::$ownedRoles = array();
        self::rows("DELETE FROM settings WHERE var_grp = 'permissions' AND var_name = 'enforce' AND var_description = 'SST-1081 test'");
        self::rows('DELETE FROM chartest_total_writes');
    }

    /**
     * An open order for one item sold at 100,00 with the item's cost price 40,00 and 25 % VAT. The line's own cost
     * price is given apart, so a test can make it differ from the item's.
     *
     * @return array{id:int, line:int}
     */
    private function order(float $lineCost = 40.00): array
    {
        $debtor = self::$fx->debtor();
        $item = self::$fx->item(['salgspris' => 100.00, 'kostpris' => 40.00]);
        $order = self::$fx->order($debtor, [['item' => $item, 'antal' => 1, 'kostpris' => $lineCost]]);
        $line = self::one('SELECT id FROM ordrelinjer WHERE ordre_id = $1', [$order['id']]);
        return ['id' => $order['id'], 'line' => (int) $line['id']];
    }

    /**
     * The order page as a GET, checked to have been drawn to its totals without a crash.
     *
     * @return array{status:int, html:string, warnings:list<string>}
     */
    private function view(string $query, ?string $session = null): array
    {
        $res = $this->runChildJson('run_debitor_order_page.php', [$query, $session ?? CharacterizationEnv::sessionId()]);
        $this->assertStringNotContainsString('Fatal error', $res['html'], "debitor/ordre.php?$query crashed");
        $this->assertStringContainsString('name="sum"', $res['html'], "debitor/ordre.php?$query is drawn to the order's totals");
        return $res;
    }

    /** @return array{sum:float, kostpris:float, moms:float} The order's stored totals. */
    private static function totals(int $orderId): array
    {
        $r = self::one('SELECT sum, kostpris, moms FROM ordrer WHERE id = $1', [$orderId]);
        return ['sum' => (float) $r['sum'], 'kostpris' => (float) $r['kostpris'], 'moms' => (float) $r['moms']];
    }

    private static function writes(int $orderId): int
    {
        return (int) self::one('SELECT count(*) AS n FROM chartest_total_writes WHERE ordre_id = $1', [$orderId])['n'];
    }

    /** Wrong totals on the order, written past the trigger's log. */
    private static function spoilTotals(int $orderId): void
    {
        self::rows('UPDATE ordrer SET sum = 1, kostpris = 1, moms = 1 WHERE id = $1', [$orderId]);
        self::rows('DELETE FROM chartest_total_writes');
    }

    /**
     * A user's session, with enforcement 'deny': the test's own user (ROLE_USER) as a brugere row with a role that has
     * $level on sales orders. The seeded session's online row has revisor = false, which pgsql returns as 'f', so
     * online.php takes it for an auditor (bruger_id -1, the Revisor role under 'deny'); this session has revisor NULL,
     * as a user's own login, so the role decides. online.php finds the user by name, so the test checks there is
     * exactly one brugere row with that name and the role.
     *
     * @return string The session id.
     */
    private static function roleUser(string $level): string
    {
        $role = (int) self::one('INSERT INTO roles (role_key, navn) VALUES (NULL, $1) RETURNING id', ["SST-1081 $level"])['id'];
        self::$ownedRoles[] = $role;
        self::rows('INSERT INTO role_permissions (role_id, permission_key, level) VALUES ($1, $2, $3)', [$role, 'debitor.ordre', $level]);
        self::rows('INSERT INTO brugere (brugernavn, kode, rettigheder, role_id) VALUES ($1, $2, $3, $4)',
            [self::ROLE_USER, md5(TestCredentials::password('order_view_totals')), str_repeat('1', 16), $role]);
        self::denyMode();
        $master = CharacterizationEnv::connect(CharacterizationEnv::masterDb());
        try {
            CharacterizationEnv::rows($master,
                'INSERT INTO online (session_id, brugernavn, db, dbuser, rettigheder, regnskabsaar, logtime, revisor, language_id)
                 SELECT $1, $2, db, dbuser, rettigheder, regnskabsaar, $3, NULL, language_id FROM online WHERE session_id = $4',
                [self::userSession(), self::ROLE_USER, (string) time(), CharacterizationEnv::sessionId()]);
        } finally {
            pg_close($master);
        }
        $users = self::rows('SELECT role_id FROM brugere WHERE brugernavn = $1', [self::ROLE_USER]);
        self::assertSame([['role_id' => (string) $role]], $users, 'the session finds exactly one user, with the test role');
        return self::userSession();
    }

    /** Role enforcement 'deny' for this test (the tenant has no enforce setting of its own). */
    private static function denyMode(): void
    {
        self::assertNull(self::one("SELECT id FROM settings WHERE var_grp = 'permissions' AND var_name = 'enforce'"), 'no enforce setting left over');
        self::rows("INSERT INTO settings (var_grp, var_name, var_value, var_description) VALUES ('permissions', 'enforce', 'deny', 'SST-1081 test')");
    }

    /** @return string The user session's id: 32 hex characters derived from the class's own session. */
    private static function userSession(): string
    {
        return md5(CharacterizationEnv::sessionId() . ':user');
    }

    /** updateOrderCost=1 gives every item line the item's cost price, without an SQL error or a fatal error. */
    public function test_the_update_order_cost_link_takes_the_items_cost_price(): void
    {
        $order = $this->order(10.00);

        $res = $this->view("id={$order['id']}&updateOrderCost=1");

        $costWarnings = array_filter($res['warnings'], static fn ($w) => str_contains($w, 'updateOrderCost'));
        $this->assertSame([], array_values($costWarnings), 'updateOrderCost.php raised no warnings');
        $line = self::one('SELECT kostpris FROM ordrelinjer WHERE id = $1', [$order['line']]);
        $this->assertEqualsWithDelta(40.0, (float) $line['kostpris'], 0.0001, "the line has the item's cost price");
        $this->assertEqualsWithDelta(40.0, self::totals($order['id'])['kostpris'], 0.0001, "the order's cost follows the line");
    }

    /** A line whose cost price is already the item's is not written again. */
    public function test_the_update_order_cost_link_leaves_a_right_line_alone(): void
    {
        $order = $this->order(40.00);
        self::rows('CREATE TABLE chartest_line_writes (id integer)');
        self::rows('CREATE FUNCTION chartest_log_line_write() RETURNS trigger LANGUAGE plpgsql AS $f$
            BEGIN INSERT INTO chartest_line_writes VALUES (NEW.id); RETURN NEW; END $f$');
        self::rows('CREATE TRIGGER chartest_line_writes AFTER UPDATE OF kostpris ON ordrelinjer FOR EACH ROW EXECUTE FUNCTION chartest_log_line_write()');
        try {
            $this->view("id={$order['id']}&updateOrderCost=1");
            $this->assertSame('0', self::one('SELECT count(*) AS n FROM chartest_line_writes')['n']);
        } finally {
            self::rows('DROP TRIGGER chartest_line_writes ON ordrelinjer');
            self::rows('DROP FUNCTION chartest_log_line_write()');
            self::rows('DROP TABLE chartest_line_writes');
        }
    }

    /** A view of an order whose stored totals are right writes nothing. */
    public function test_a_view_writes_nothing_when_the_totals_are_right(): void
    {
        $order = $this->order();
        $this->view("id={$order['id']}");
        self::rows('DELETE FROM chartest_total_writes');

        $this->view("id={$order['id']}");

        $this->assertSame(0, self::writes($order['id']), 'the second view wrote the same totals again');
        $this->assertEqualsWithDelta(['sum' => 100.0, 'kostpris' => 40.0, 'moms' => 25.0], self::totals($order['id']), 0.0001);
    }

    /** Stale totals are still put right by a view, as before (the order list reads them). */
    public function test_a_view_puts_stale_totals_right(): void
    {
        $order = $this->order();
        self::spoilTotals($order['id']);

        $this->view("id={$order['id']}");

        $this->assertSame(1, self::writes($order['id']));
        $this->assertEqualsWithDelta(['sum' => 100.0, 'kostpris' => 40.0, 'moms' => 25.0], self::totals($order['id']), 0.0001);
    }

    /** With enforcement 'deny', a user whose role only reads sales orders sees the order, and the view writes nothing. */
    public function test_a_view_by_a_read_only_user_writes_nothing(): void
    {
        $order = $this->order();
        self::spoilTotals($order['id']);
        $session = self::roleUser('read');

        $res = $this->view("id={$order['id']}", $session);

        $this->assertNotSame(403, $res['status'], 'a read-only user may see the order');
        $this->assertSame(0, self::writes($order['id']), 'the view wrote the totals for a read-only user');
        $this->assertEqualsWithDelta(['sum' => 1.0, 'kostpris' => 1.0, 'moms' => 1.0], self::totals($order['id']), 0.0001);
    }

    /** With enforcement 'deny', a user whose role writes sales orders still gets stale totals put right. */
    public function test_a_view_by_a_writing_user_puts_stale_totals_right_under_deny(): void
    {
        $order = $this->order();
        self::spoilTotals($order['id']);
        $session = self::roleUser('write');

        $this->view("id={$order['id']}", $session);

        $this->assertEqualsWithDelta(['sum' => 100.0, 'kostpris' => 40.0, 'moms' => 25.0], self::totals($order['id']), 0.0001);
        $this->assertSame(1, self::writes($order['id']));

        $this->view("id={$order['id']}", $session);

        $this->assertSame(1, self::writes($order['id']), "the writer's second view wrote the same totals again");
    }

    /** With enforcement 'deny', a user whose role only reads sales orders is refused the updateOrderCost link, and nothing changes. */
    public function test_the_update_order_cost_link_is_refused_to_a_read_only_user(): void
    {
        $order = $this->order(10.00);
        self::spoilTotals($order['id']);
        $session = self::roleUser('read');

        $res = $this->runChildJson('run_debitor_order_page.php', ["id={$order['id']}&updateOrderCost=1", $session]);

        $this->assertSame(403, $res['status'], 'the link changes the order, so it needs write (MB-178)');
        $line = self::one('SELECT kostpris FROM ordrelinjer WHERE id = $1', [$order['line']]);
        $this->assertEqualsWithDelta(10.0, (float) $line['kostpris'], 0.0001, "the line's cost is unchanged");
        $this->assertSame(0, self::writes($order['id']));
        $this->assertEqualsWithDelta(['sum' => 1.0, 'kostpris' => 1.0, 'moms' => 1.0], self::totals($order['id']), 0.0001);
    }

    /** With enforcement 'deny', an auditor session (the read-only Revisor role) sees the order, and the view writes nothing. */
    public function test_a_view_by_an_auditor_under_deny_writes_nothing(): void
    {
        $order = $this->order();
        self::spoilTotals($order['id']);
        self::denyMode();
        // The installer may not have made the built-in Revisor role; make one that reads sales orders if so.
        if (self::one("SELECT id FROM roles WHERE role_key = 'revisor'") === null) {
            $revisor = (int) self::one("INSERT INTO roles (role_key, navn) VALUES ('revisor', 'SST-1081 Revisor') RETURNING id")['id'];
            self::$ownedRoles[] = $revisor;
            self::rows("INSERT INTO role_permissions (role_id, permission_key, level) VALUES ($1, 'debitor.ordre', 'read')", [$revisor]);
        }

        $res = $this->view("id={$order['id']}");

        $this->assertNotSame(403, $res['status'], 'an auditor may see the order');
        $this->assertSame(0, self::writes($order['id']), 'the view wrote the totals for an auditor');
    }
}
