<?php
// tests/characterization/debitor/OrderAccountNumberLinkTest.test.php
//
// SST-811: an order was posted to another customer than the account number it showed. The order's kontonr said 21,
// but its konto_id still pointed at the customer it was linked to before, and the posting (includes/ordrefunc.php)
// follows konto_id. debitor/ordre.php shows the Kontonr. field as an open text field when the order's kontonr is
// empty or 0, also when the order is already linked to a customer. A number typed there was saved on Gem without
// looking it up, because the lookup only ran for an order without konto_id.
// The Gem block that reads the posted kontonr and konto_id is lifted from the page and run with stubbed database
// functions, so the test shows which customer the order ends up linked to and which kontonr is saved.
//
// History:
// 20261221 CL/MMR SST-811 Created.

declare(strict_types=1);

namespace Saldi\Tests\OrderAccountNumberLink;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Stub: the query is kept as text; db_fetch_array() answers it from the test's small table set. */
function db_select(string $sql, string $location): string
{
	$GLOBALS['accountLinkSelects'][] = $sql;
	return $sql;
}

/** Stub: answers the three lookups the block can make. */
function db_fetch_array(string $sql)
{
	$db = $GLOBALS['accountLinkDb'];
	if (preg_match("/from ordrer where id = '(\\d+)'/", $sql, $m)) {
		return isset($db['ordrer'][(int) $m[1]]) ? $db['ordrer'][(int) $m[1]] : false;
	}
	if (preg_match("/from adresser where id = '(\\d+)'/", $sql, $m)) {
		return isset($db['adresser'][(int) $m[1]]) ? $db['adresser'][(int) $m[1]] : false;
	}
	if (preg_match("/from adresser where kontonr = '((?:[^']|'')*)' and art = 'D'/", $sql, $m)) {
		$wanted = str_replace("''", "'", $m[1]);
		foreach ($db['adresser'] as $id => $row) {
			if ($row['art'] === 'D' && $row['kontonr'] === $wanted) {
				return array('id' => $id);
			}
		}
		return false;
	}
	throw new \RuntimeException("Unexpected query: $sql");
}

/** Stub: records the write instead of running it. */
function db_modify(string $sql, string $location): void
{
	$GLOBALS['accountLinkWrites'][] = $sql;
}

/** Stub: SQL-escapes an apostrophe like pg_escape_string() does. */
function db_escape_string(string $text): string
{
	return str_replace("'", "''", $text);
}

/** Stub: the legacy 3-argument form of includes/std_func.php's if_isset() for an array. */
function if_isset($array, $default = null, $key = null)
{
	return isset($array[$key]) ? $array[$key] : $default;
}

/** Stub: the key lookup of includes/std_func.php's ifset() for an array. */
function ifset($array, $key = null, $default = null)
{
	return isset($array[$key]) ? $array[$key] : $default;
}

final class OrderAccountNumberLinkTest extends TestCase
{
	private const ORDRE = __DIR__ . '/../../../debitor/ordre.php';

	/**
	 * @return array<string, array{string, int, string, int, string, string}>
	 *   stored kontonr, stored konto_id, posted kontonr, konto_id after the block, kontonr after the block (escaped),
	 *   the write the block makes ('' = none)
	 */
	public static function orders(): array
	{
		return [
			// The customer's case: linked to customer 1771 (account 75883739) with kontonr 0, 21 typed in the field.
			'linked order, another existing account typed: the order moves to it' =>
				['0', 1771, '21', 900, '21', "update ordrer set konto_id='900' where id='42'"],
			'linked order, an unknown account typed: the stored number stays' =>
				['0', 1771, '99999', 1771, '0', ''],
			'linked order with an empty kontonr, unknown account typed' =>
				['', 1771, '99999', 1771, '', ''],
			'linked order, its own account typed' =>
				['0', 1771, '75883739', 1771, '75883739', ''],
			'linked order, the shown (read-only) number posted back unchanged' =>
				['75883739', 1771, '75883739', 1771, '75883739', ''],
			'an apostrophe in the typed account is looked up escaped' =>
				['0', 1771, "4'2", 901, "4''2", "update ordrer set konto_id='901' where id='42'"],
			// Unchanged behaviour for an order without konto_id (#20150222).
			'unlinked order, existing account typed: linked to it' =>
				['', 0, '21', 900, '21', "update ordrer set konto_id='900' where id='42'"],
			'unlinked order, unknown account typed: kontonr 0' =>
				['', 0, '99999', 0, '0', ''],
		];
	}

	#[DataProvider('orders')]
	public function testTheSavedAccountNumberAlwaysBelongsToTheLinkedCustomer(
		string $storedKontonr,
		int $storedKontoId,
		string $postedKontonr,
		int $kontoIdAfter,
		string $kontonrAfter,
		string $write
	): void {
		$GLOBALS['accountLinkSelects'] = array();
		$GLOBALS['accountLinkWrites'] = array();
		$GLOBALS['accountLinkDb'] = array(
			'ordrer' => array(42 => array('kontonr' => $storedKontonr, 'konto_id' => $storedKontoId)),
			'adresser' => array(
				1771 => array('kontonr' => '75883739', 'art' => 'D'),
				900 => array('kontonr' => '21', 'art' => 'D'),
				901 => array('kontonr' => "4'2", 'art' => 'D'),
				950 => array('kontonr' => '21', 'art' => 'K'),
			),
		);
		$_POST = array(
			'ordrenr' => '112931',
			'kred_ord_id' => '',
			'art' => 'DO',
			'kontonr' => $postedKontonr,
			'konto_id' => (string) $storedKontoId,
		);
		$id = 42;
		$b_submit = 'Gem';

		eval('namespace ' . __NAMESPACE__ . '; ' . $this->block());

		self::assertSame($kontoIdAfter, $konto_id);
		self::assertSame($kontonrAfter, $kontonr);
		self::assertSame($write === '' ? array() : array($write), $GLOBALS['accountLinkWrites']);
	}

	public function testNoAccountNumberTypedMakesNoLookup(): void
	{
		$GLOBALS['accountLinkSelects'] = array();
		$GLOBALS['accountLinkWrites'] = array();
		$GLOBALS['accountLinkDb'] = array('ordrer' => array(), 'adresser' => array());
		foreach (array('', '0') as $posted) {
			$_POST = array('ordrenr' => '1', 'kred_ord_id' => '', 'art' => 'DO', 'kontonr' => $posted, 'konto_id' => '1771');
			$id = 42;
			$b_submit = 'Gem';
			eval('namespace ' . __NAMESPACE__ . '; ' . $this->block());
			self::assertSame(1771, $konto_id);
		}
		self::assertSame(array(), $GLOBALS['accountLinkSelects']);
		self::assertSame(array(), $GLOBALS['accountLinkWrites']);
	}

	/** The Gem block from the posted art up to the posted firmanavn. */
	private function block(): string
	{
		$source = file_get_contents(self::ORDRE);
		$start = strpos($source, '$art = $_POST[\'art\'];');
		self::assertNotFalse($start);
		$end = strpos($source, '$firmanavn = isset($_POST[\'firmanavn\'])', $start);
		self::assertNotFalse($end);
		return substr($source, $start, $end - $start);
	}
}
