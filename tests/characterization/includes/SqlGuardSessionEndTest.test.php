<?php
// tests/characterization/includes/SqlGuardSessionEndTest.test.php
//
// The SQL guard in includes/db_query.php (injecttjek()) refuses a query with a semicolon outside quotes. It shows
// «SQL injection registreret», logs the query, ends the session (its row in the master database's online table)
// and sends the browser to the login page. The session was never ended: the guard called $db_modify(), a
// variable that does not exist, and the request stopped there with a fatal error.
//
// Requires the docker-compose stack - skips cleanly otherwise.
//
// History:
// 20261225 CL/MMR SST-1294 Created; also from a page two folders down (Codex round 1).

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

final class SqlGuardSessionEndTest extends CharacterizationTestCase
{
    private const SESSION = 'chartestsqlguard0000000000000001';

    /** @var resource|\PgSql\Connection */
    private static $master;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$master = CharacterizationEnv::connect(CharacterizationEnv::masterDb());
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$master) {
            CharacterizationEnv::rows(self::$master, 'DELETE FROM online WHERE session_id = $1', [self::SESSION]);
            pg_close(self::$master);
        }
        parent::tearDownAfterClass();
    }

    /** A second login to the test regnskab, a copy of the class's own, so the guard can end it. */
    private static function seedSession(): void
    {
        CharacterizationEnv::rows(self::$master, 'DELETE FROM online WHERE session_id = $1', [self::SESSION]);
        CharacterizationEnv::rows(
            self::$master,
            'INSERT INTO online (session_id,brugernavn,db,dbuser,rettigheder,regnskabsaar,logtime,revisor,language_id)
             SELECT $1,brugernavn,db,dbuser,rettigheder,regnskabsaar,logtime,revisor,language_id
             FROM online WHERE session_id = $2',
            [self::SESSION, CharacterizationEnv::sessionId()]
        );
    }

    private static function sessionRows(string $sessionId): int
    {
        $row = CharacterizationEnv::one(self::$master, 'SELECT count(*) AS n FROM online WHERE session_id = $1', [$sessionId]);
        return (int)$row['n'];
    }

    /** @return array<string, array{0:string}> the page's folder below the installation */
    public static function folders(): array
    {
        return [
            'a page one folder down' => ['debitor'],
            'a page two folders down' => ['debitor/pos_ordre_includes'],
        ];
    }

    /** The path a relative URL in a page at $requestPath leads to. */
    private static function resolve(string $requestPath, string $url): string
    {
        $parts = explode('/', trim(dirname($requestPath), '/'));
        foreach (explode('/', $url) as $segment) {
            if ($segment === '..') {
                array_pop($parts);
            } elseif ($segment !== '.' && $segment !== '') {
                $parts[] = $segment;
            }
        }
        return '/' . implode('/', $parts);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('folders')]
    public function test_a_refused_query_ends_the_session_and_goes_to_the_login_page(string $folder): void
    {
        self::seedSession();
        $this->assertSame(1, self::sessionRows(self::SESSION), 'precondition: the second login exists');

        $result = self::runChild('run_sql_guard.php', [self::SESSION, $folder]);

        $this->assertSame(0, $result['exit'], 'the request ends without a fatal error: ' . $result['stderr'] . substr($result['stdout'], -400));
        $this->assertStringContainsString('SQL injection registreret', $result['stdout']);
        $this->assertStringNotContainsString('CHARTEST_GUARD_PASSED', $result['stdout'], 'the refused query does not continue');
        $this->assertSame(1, preg_match('/http-equiv="refresh" content="0;URL=([^"]+)"/', $result['stdout'], $m), 'the browser is sent on');
        $this->assertSame('/saldi/index/index.php', self::resolve("/saldi/$folder/page.php", $m[1]), 'the login page');
        $this->assertSame(0, self::sessionRows(self::SESSION), 'the session is ended');
        $this->assertSame(1, self::sessionRows(CharacterizationEnv::sessionId()), 'other sessions stay');
    }
}
