<?php
// tests/characterization/debitor/CrmLegacyRouteBackChipTest.test.php
//
// SST-1151: the customer card's «Historik» opens debitor/historikkort.php, which only redirects to the CRM
// (includes/crmLegacyRoute.php). online.php recorded that redirect in the navigation history, so the CRM's
// came-from chip in the topbar («‹ Luk» / «‹ Tilbage») pointed at historikkort.php, which sent the user straight
// back to the CRM: the button seemed to do nothing. With an earlier CRM visit in the history the CRM visit cut the
// history back to that old visit and no chip was shown at all.
//
// The test sends real HTTP requests to the entry scripts behind PHP's built-in web server with a given navigation
// history, checks the status and Location header, then records the CRM visit the browser makes after the redirect
// and asks for the chip (support/run_crm_legacy_route.php is the server's router).
//
// Requires the docker-compose stack - skips cleanly otherwise.
//
// History:
// 20261217 CL/MMR Created (SST-1151).
// 20261217 CL/MMR Codex round 1: the card's pop-up window and background requests (fetch, XHR) leave the history as before.
// 20261223 CL/MMR Review (PR #1440): a return to the CRM through historikkort.php (Tilbage on a document page) cuts back to the CRM visit, as before.
// 20261224 CL/MMR Review (PR #1440): the pages run behind PHP's built-in web server, and every visit checks the real status and Location header.
//                 The pop-up's CRM visit keeps the history.
//                 A retired write action (handling=slet) keeps the entry online.php recorded.

use PHPUnit\Framework\Attributes\DataProvider;

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

final class CrmLegacyRouteBackChipTest extends CharacterizationTestCase
{
    /** @var resource|null PHP's built-in web server with support/run_crm_legacy_route.php as router */
    private static $server = null;
    private static string $base = '';
    private static string $serverLog = '';

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        if (!$probe) {
            return;
        }
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);
        self::$serverLog = (string) tempnam(sys_get_temp_dir(), 'crm-legacy-route-');
        self::$server = proc_open(
            [PHP_BINARY, '-d', 'session.save_path=' . sys_get_temp_dir(), '-d', 'session.use_strict_mode=0',
                '-S', '127.0.0.1:' . $port, '-t', CharacterizationEnv::repoRoot(),
                dirname(__DIR__) . '/support/run_crm_legacy_route.php'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', self::$serverLog, 'w']],
            $pipes,
            CharacterizationEnv::repoRoot()
        ) ?: null;
        self::$base = 'http://127.0.0.1:' . $port;
        for ($i = 0; $i < 50; $i++) {
            $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
            if ($socket) {
                fclose($socket);
                return;
            }
            usleep(100000);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$server) {
            proc_terminate(self::$server);
            proc_close(self::$server);
            self::$server = null;
        }
        if (self::$serverLog !== '' && is_file(self::$serverLog)) {
            unlink(self::$serverLog);
        }
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        $this->assertNotNull(self::$server, 'php -S could not be started');
    }

    /**
     * Runs the page and checks that it answered with a real 302 to $crm before the CRM visit is recorded.
     *
     * @param list<string> $history
     * @param string $crm the CRM address the page must redirect to, from the repository root
     * @return array{status: int, location: ?string, after: list<string>, crm: list<string>, back: array{label: string, href: string}|false}
     */
    private function route(string $page, string $query, array $history, string $crm, array $headers = []): array
    {
        $res = $this->runRoute($page, $query, $history, $headers);
        $this->assertSame(302, $res['status'], 'the page redirects');
        $this->assertSame('../' . $crm, $res['location'], 'to the CRM address (the Location header the browser gets)');
        return $res;
    }

    /**
     * A real HTTP GET to the page behind the router, without following the redirect.
     *
     * @param list<string> $history
     * @param array<string, string> $headers extra request headers, e.g. ['X-Requested-With' => 'XMLHttpRequest']
     * @return array{status: int, location: ?string, after: list<string>, crm: ?list<string>, back: array{label: string, href: string}|false}
     */
    private function runRoute(string $page, string $query, array $history, array $headers = []): array
    {
        $lines = ['Cookie: PHPSESSID=' . CharacterizationEnv::sessionId(), 'X-Chartest-History: ' . json_encode($history)];
        foreach ($headers as $name => $value) {
            $lines[] = "$name: $value";
        }
        $context = stream_context_create(['http' => [
            'method' => 'GET',
            'header' => implode("\r\n", $lines) . "\r\n",
            'follow_location' => 0,
            'ignore_errors' => true,
            'timeout' => 60,
        ]]);
        $body = (string) file_get_contents(self::$base . '/saldi/' . $page . ($query === '' ? '' : '?' . $query), false, $context);
        $responseHeaders = $http_response_header ?? [];
        $this->assertMatchesRegularExpression('/^HTTP\/\S+ \d{3}/', $responseHeaders[0] ?? '', 'the server answered');
        $location = null;
        foreach ($responseHeaders as $line) {
            if (stripos($line, 'Location:') === 0) {
                $location = trim(substr($line, strlen('Location:')));
            }
        }
        $lastLine = trim((string) strrchr("\n" . rtrim($body), "\n"));
        $res = json_decode($lastLine, true);
        $this->assertIsArray($res, "the router's JSON line; body: $body; server log: " . (string) file_get_contents(self::$serverLog));
        $this->assertSame($location, $res['location'], 'the router followed the Location header the client got');
        $res['status'] = (int) explode(' ', $responseHeaders[0])[1];
        return $res;
    }

    /** @return array<string, array{list<string>}> the history before Historik is clicked on the card */
    public static function histories(): array
    {
        return [
            'a fresh session' => [['/saldi/debitor/debitor.php', '/saldi/debitor/debitorkort.php?id=7']],
            'the CRM was visited earlier' => [['/saldi/debitor/crm.php?tab=follow', '/saldi/debitor/debitor.php', '/saldi/debitor/debitorkort.php?id=7']],
        ];
    }

    /** @param list<string> $history */
    #[DataProvider('histories')]
    public function test_historik_on_the_card_leads_back_to_the_card(array $history): void
    {
        $res = $this->route('debitor/historikkort.php', 'id=7&returside=' . rawurlencode('debitorkort.php?id=7'), $history, 'debitor/crm.php?tab=cust&drawer=7');

        $this->assertSame(['/saldi/debitor/debitor.php', '/saldi/debitor/debitorkort.php?id=7'], $res['after'],
            'the redirect is not recorded, and an earlier CRM visit is left out');
        $this->assertSame(['/saldi/debitor/debitor.php', '/saldi/debitor/debitorkort.php?id=7', '/saldi/debitor/crm.php?tab=cust&drawer=7'], $res['crm']);
        $this->assertIsArray($res['back'], 'the CRM shows the came-from chip');
        $this->assertSame('/debitor/debitorkort.php?id=7', $res['back']['href'], 'and it leads to the same customer card');
    }

    public function test_historik_on_a_card_without_returside_also_leads_back_to_the_card(): void
    {
        // A direct request without a returside (an old link or bookmark to historikkort.php?id=…) right after the card:
        // the card is the last page in the history, so it counts as a visit from the card.
        $history = ['/saldi/debitor/crm.php?tab=follow', '/saldi/debitor/debitor.php', '/saldi/debitor/debitorkort.php?id=7'];
        $res = $this->route('debitor/historikkort.php', 'id=7', $history, 'debitor/crm.php?tab=cust&drawer=7');

        $this->assertSame(['/saldi/debitor/debitor.php', '/saldi/debitor/debitorkort.php?id=7'], $res['after']);
        $this->assertIsArray($res['back']);
        $this->assertSame('/debitor/debitorkort.php?id=7', $res['back']['href']);
    }

    public function test_tilbage_from_a_document_returns_to_the_crm_visit(): void
    {
        // CRM → a document (includes/documents.php) → Tilbage, which links to historikkort.php?id=…&fokus=…: a return,
        // not a new visit. The earlier CRM visit stays, and the CRM visit cuts the history back to it, as before
        // SST-1151 (no chip to the document page just left, and no growing history on every round trip).
        $history = ['/saldi/debitor/crm.php?tab=cust&drawer=7', '/saldi/includes/documents.php?source=debitor&sourceId=7'];
        $res = $this->route('debitor/historikkort.php', 'id=7&fokus=', $history, 'debitor/crm.php?tab=cust&drawer=7');

        $this->assertSame($history, $res['after'], 'the redirect is not recorded, the earlier CRM visit stays');
        $this->assertSame(['/saldi/debitor/crm.php?tab=cust&drawer=7'], $res['crm'], 'the CRM visit cuts back to it');
        $this->assertFalse($res['back'], 'no chip to the document page');
    }

    public function test_the_history_list_route_keeps_the_list_with_its_filter(): void
    {
        $res = $this->route('debitor/debitor.php', 'valg=historik', ['/saldi/debitor/debitor.php?sort=firmanavn'], 'debitor/crm.php?tab=act');

        $this->assertSame(['/saldi/debitor/debitor.php?sort=firmanavn'], $res['after'], 'the list keeps its own address in the history');
        $this->assertIsArray($res['back']);
        $this->assertSame('/debitor/debitor.php?sort=firmanavn', $res['back']['href']);
    }

    public function test_the_cards_popup_window_keeps_todays_history(): void
    {
        // A user with pop-ups: the card opens window.open('historikkort.php?id=7&returside=../includes/luk.php').
        // Unchanged on purpose (SST-1151 leaves pop-ups as they are): the redirect is not recorded (its address holds
        // luk.php, which the history never records), the earlier CRM visit stays, and the CRM visit in the window cuts
        // the shared history back to it, exactly as before.
        $history = ['/saldi/debitor/crm.php?tab=follow', '/saldi/debitor/debitorkort.php?id=7'];
        $res = $this->route('debitor/historikkort.php', 'id=7&returside=' . rawurlencode('../includes/luk.php'), $history,
            'debitor/crm.php?tab=cust&drawer=7');

        $this->assertSame($history, $res['after'], 'the earlier CRM visit is not removed');
        $this->assertSame(['/saldi/debitor/crm.php?tab=cust&drawer=7'], $res['crm'], 'the CRM visit cuts back to it, as before');
    }

    /** @return array<string, array{array<string, string>}> */
    public static function backgroundRequests(): array
    {
        return [
            'fetch' => [['Sec-Fetch-Dest' => 'empty']],
            'XHR' => [['X-Requested-With' => 'XMLHttpRequest']],
        ];
    }

    /** @param array<string, string> $headers */
    #[DataProvider('backgroundRequests')]
    public function test_a_background_request_leaves_the_history_alone(array $headers): void
    {
        $history = ['/saldi/debitor/crm.php?tab=follow', '/saldi/debitor/debitorkort.php?id=7'];
        $res = $this->route('debitor/historikkort.php', 'id=7', $history, 'debitor/crm.php?tab=cust&drawer=7', $headers);

        $this->assertSame($history, $res['after'], 'not a page visit: nothing recorded, the earlier CRM visit stays');
        $this->assertSame($history, $res['crm'], 'the CRM request with the same headers records nothing either');
    }

    public function test_a_popup_window_does_not_touch_the_history(): void
    {
        $history = ['/saldi/debitor/crm.php?tab=follow', '/saldi/debitor/debitorkort.php?id=7'];
        $res = $this->route('debitor/historikkort.php', 'id=7&popup=1', $history, 'debitor/crm.php?tab=cust&drawer=7&popup=1');

        $this->assertSame($history, $res['after'], 'a popup=1 window is not recorded and leaves earlier visits alone');
        $this->assertSame($history, $res['crm'], 'and the CRM visit in the pop-up window records nothing either');
    }

    public function test_a_retired_write_action_keeps_the_history_online_php_recorded(): void
    {
        // handling=slet is a retired write action: the page answers 405 with a link to the CRM, and the history is
        // left as online.php recorded it (the SST-1151 change only applies to the read redirect).
        $history = ['/saldi/debitor/debitor.php', '/saldi/debitor/debitorkort.php?id=7'];
        $res = $this->runRoute('debitor/historikkort.php', 'id=7&handling=slet', $history);

        $this->assertSame(405, $res['status'], 'no redirect for a write action');
        $this->assertNull($res['location'], 'and no Location header');
        $this->assertNull($res['crm'], 'so no CRM visit');
        $this->assertSame([...$history, '/saldi/debitor/historikkort.php?id=7&handling=slet'], $res['after'],
            'the request stays in the history as online.php recorded it');
    }
}
