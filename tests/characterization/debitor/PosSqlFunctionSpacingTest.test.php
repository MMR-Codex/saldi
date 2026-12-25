<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The till's SQL with a space between a function name and its parenthesis («select sum (amount+vat) ...»).
 * PostgreSQL accepts it, but MySQL and MariaDB (without the IGNORE_SPACE mode) read «sum (» as a call of a stored
 * function named sum and stop the query («FUNCTION <db>.sum does not exist»). On a MySQL/MariaDB installation
 * «Gavekort status» then showed «Uforudset hændelse» and a balance of 0,00, and the paid amount of a sale
 * (pos_betalinger) was not read when the sale was settled or paid with a gift card.
 *
 * Pins: no SQL line in the till's sale, settlement and gift card files has a space between sum, count, max, min or
 * avg and its parenthesis. The queries themselves are unchanged and give the same result on PostgreSQL; a run of the
 * real voucherstatus() on MySQL 8 is in the ticket.
 *
 * History:
 * 20261225 CL/MMR SST-1332 Created.
 */
final class PosSqlFunctionSpacingTest extends TestCase
{
	private const ROOT = __DIR__ . '/../../..';

	/** @return array<string, array{string}> the till files with SQL aggregates */
	public static function files(): array
	{
		$files = [
			'debitor/pos_ordre.php',
			'debitor/pos_ordre_includes/exitFunc/settlePOS.php',
			'debitor/pos_ordre_includes/gavekortfunk.php',
			'debitor/pos_ordre_includes/voucherFunc/checkVoucher.php',
			'debitor/pos_ordre_includes/voucherFunc/printVoucher.php',
			'debitor/pos_ordre_includes/voucherFunc/setup.php',
			'debitor/pos_ordre_includes/voucherFunc/useVoucher.php',
			'debitor/pos_ordre_includes/voucherFunc/voucherPay.php',
		];
		return array_combine($files, array_map(static fn(string $f) => [$f], $files));
	}

	#[DataProvider('files')]
	public function test_no_sql_function_has_a_space_before_its_parenthesis(string $file): void
	{
		$lines = file(self::ROOT . '/' . $file, FILE_IGNORE_NEW_LINES);
		$this->assertNotFalse($lines, "$file is there");
		$found = [];
		foreach ($lines as $i => $line) {
			$code = ltrim($line);
			if (str_starts_with($code, '//') || str_starts_with($code, '#') || stripos($line, 'select') === false) {
				continue;
			}
			if (preg_match('/\b(sum|count|max|min|avg) \(/i', $line)) {
				$found[] = ($i + 1) . ': ' . trim($line);
			}
		}
		$this->assertSame([], $found, "SQL that MySQL/MariaDB cannot run in $file");
	}
}
