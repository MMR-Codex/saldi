<?php
// tests/characterization/debitor/ProductLookupSellerApostropheTest.test.php
//
// Sales order > item lookup (debitor/productLookup.php): the order's «Vor ref» (the seller) may hold an apostrophe,
// e.g. «Anne O'Hara». The lookup lists the items with no error. The seller's name
// went into the department lookups unescaped, so the lookup showed «Uforudset hændelse» twice and stopped before the
// item list.
//
// The page runs in a child process with the test tenant's session (support/run_product_lookup_page.php).
//
// Requires the docker-compose stack - skips cleanly otherwise.
//
// History:
// 20261225 CL/MMR SST-1309 Created.

declare(strict_types=1);

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

final class ProductLookupSellerApostropheTest extends CharacterizationTestCase
{
    private const SELLER = "Anne O'Hara";

    /** @return array{status:int|false, html:string, warnings:list<string>} */
    private function lookup(int $orderId, string $ref): array
    {
        $query = http_build_query(['id' => $orderId, 'art' => 'DO', 'fokus' => 'varenr', 'ref' => $ref]);
        return $this->runChildJson('run_product_lookup_page.php', [$query, CharacterizationEnv::sessionId()]);
    }

    /** @return array{order:int, item:string} an open sales order with «Vor ref» set to $seller */
    private function orderWithSeller(string $seller): array
    {
        $debtor = self::$fx->debtor();
        $item = self::$fx->item();
        $order = self::$fx->order($debtor, [['item' => $item, 'antal' => 1]]);
        self::rows('UPDATE ordrer SET ref = $1 WHERE id = $2', [$seller, $order['id']]);
        return ['order' => $order['id'], 'item' => (string) $item['varenr']];
    }

    public function testASellerWithAnApostropheListsTheItemsWithoutAnError(): void
    {
        ['order' => $orderId, 'item' => $itemNo] = $this->orderWithSeller(self::SELLER);

        $res = $this->lookup($orderId, self::SELLER);

        $this->assertStringNotContainsString('Uforudset', $res['html'], 'no error for a seller with an apostrophe');
        $this->assertStringNotContainsString('syntax error', $res['html']);
        $this->assertStringNotContainsString('Noget gik galt', $res['html'], 'nor the error box a browser session gets');
        $this->assertStringContainsString('datatable-productLookup', $res['html'], 'the item list is drawn');
        $this->assertStringContainsString($itemNo, $res['html'], 'the order\'s item is in the list');
    }
}
