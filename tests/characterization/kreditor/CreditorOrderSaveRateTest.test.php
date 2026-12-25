<?php
// tests/characterization/kreditor/CreditorOrderSaveRateTest.test.php
//
// «Gem» on a purchase order in a foreign currency (kreditor/ordre.php) stores the currency's rate on the order
// (ordrer.valutakurs), which the purchase order list (kreditor/ordreliste.php) uses to show the order sum in DKK.
// The rate is the newest one on or before the order date, as Bogfør and a new line use; it took the oldest one.
//
// Requires the test PostgreSQL server - skips cleanly otherwise.
//
// History:
// 20261225 CL/MMR SST-1313 Created.

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

final class CreditorOrderSaveRateTest extends CharacterizationTestCase
{
    private static int $request = 0;

    /**
     * One request to kreditor/ordre.php; returns the page it rendered.
     *
     * @param array<string, mixed> $get
     * @param array<string, mixed> $post
     */
    private static function page(array $get, array $post = []): string
    {
        $dir = sys_get_temp_dir() . '/chartest-sf33rate-' . getmypid();
        if (!is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
        $n = ++self::$request;
        $requestFile = "$dir/request$n.json";
        $pageFile = "$dir/page$n.html";
        file_put_contents($requestFile, json_encode(['get' => $get, 'post' => $post]));
        $res = self::runChild('run_kreditor_ordre_page.php', [$requestFile, CharacterizationEnv::sessionId(), $pageFile]);
        self::assertStringContainsString('CHARTEST_PAGE_DONE', $res['stdout'], "the page did not finish.\nstderr: {$res['stderr']}");
        $page = (string)file_get_contents($pageFile);
        $diagnostics = json_decode((string)file_get_contents("$pageFile.diagnostics.json"), true);
        self::assertIsArray($diagnostics, 'the runner wrote no diagnostics');
        foreach ([$requestFile, $pageFile, "$pageFile.diagnostics.json"] as $file) {
            self::assertTrue(unlink($file), "could not remove $file");
        }
        self::assertTrue(rmdir($dir), "could not remove $dir");

        self::assertStringNotContainsString('db_modify failed', $res['stderr'], "SQL error");
        self::assertStringNotContainsString('db_select failed', $res['stderr'], "SQL error");
        return $page;
    }

    /**
     * The order form of a rendered page as a browser submits it: every successful control in document order, plus the
     * first submit button (implicit submission, i.e. Enter, uses that one too). $set overrides typed values.
     *
     * @param array<string, string> $set
     * @return array<string, mixed> the POST array PHP builds from it
     */
    private static function submitOrderForm(string $page, array $set = []): array
    {
        $dom = new DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="UTF-8">' . $page);
        libxml_clear_errors();
        $xpath = new DOMXPath($dom);
        $form = $xpath->query("//form[@name='ordre']")->item(0);
        self::assertNotNull($form, 'the page has no order form');

        $pairs = [];
        $submitter = false;
        foreach ($xpath->query('.//input | .//select | .//textarea', $form) as $el) {
            /** @var DOMElement $el */
            $name = $el->getAttribute('name');
            if ($name === '' || $el->hasAttribute('disabled')) {
                continue;
            }
            $tag = strtolower($el->tagName);
            if ($tag === 'select') {
                $options = $xpath->query('.//option', $el);
                $chosen = null;
                foreach ($options as $option) {
                    if ($option->hasAttribute('selected')) {
                        $chosen = $option;
                    }
                }
                $chosen = $chosen ?? $options->item(0);
                if ($chosen !== null) {
                    $pairs[] = [$name, $chosen->hasAttribute('value') ? $chosen->getAttribute('value') : trim($chosen->textContent)];
                }
                continue;
            }
            if ($tag === 'textarea') {
                $pairs[] = [$name, $set[$name] ?? $el->textContent];
                continue;
            }
            $type = strtolower($el->getAttribute('type') ?: 'text');
            if ($type === 'submit') {
                if (!$submitter) {
                    $pairs[] = [$name, $el->getAttribute('value')];
                    $submitter = true;
                }
                continue;
            }
            if (in_array($type, ['button', 'reset', 'image', 'file'], true)) {
                continue;
            }
            if ($type === 'checkbox' || $type === 'radio') {
                if (array_key_exists($name, $set) ? $set[$name] !== '' : $el->hasAttribute('checked')) {
                    $pairs[] = [$name, $el->hasAttribute('value') ? $el->getAttribute('value') : 'on'];
                }
                continue;
            }
            $pairs[] = [$name, $set[$name] ?? $el->getAttribute('value')];
        }
        self::assertTrue($submitter, 'the order form has no submit button');
        $query = implode('&', array_map(static fn($p) => urlencode($p[0]) . '=' . urlencode((string)$p[1]), $pairs));
        parse_str($query, $post);
        return $post;
    }

    public function test_save_stores_the_newest_rate_on_or_before_the_order_date(): void
    {
        $vk = (int)self::one("SELECT COALESCE(MAX(kodenr::int), 0) + 1 AS k FROM grupper WHERE art = 'VK'")['k'];
        self::rows("INSERT INTO grupper (beskrivelse, kodenr, art, box1, box2, box3) VALUES ('US dollar', $1, 'VK', 'USD', '', '')", [(string)$vk]);
        self::rows("INSERT INTO valuta (gruppe, valdate, kurs) VALUES ($1, '2019-01-02', 520), ($1, $2, 690)", [$vk, date('Y-m-d', strtotime('-10 days'))]);

        $creditor = self::$fx->creditor();
        $item = self::$fx->item();
        $order = self::$fx->creditorOrder($creditor, [['item' => $item, 'antal' => 2, 'pris' => 100.00]], ['status' => 0, 'valuta' => 'USD']);

        self::page([], self::submitOrderForm(self::page(['id' => $order['id']])));

        $r = self::one('SELECT valuta, valutakurs FROM ordrer WHERE id = $1', [$order['id']]);
        $this->assertSame('USD', $r['valuta']);
        $this->assertSame(690.0, (float)$r['valutakurs'], 'the rate of 10 days ago, not the one from 2019');
    }
}
