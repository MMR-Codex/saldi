<?php
// tests/characterization/systemdata/TwoFactorSmsSetupTest.test.php
//
// SST-869: two-factor login by SMS cannot be switched on where the server cannot send text messages (no master
// setting cpsms/apikey). Before, Personlige indstillinger and Brugere & roller accepted Kode på SMS for a user with
// only a phone number, and that user was locked out at the next login: the code step tried SMS, showed the alert
// "SMS network not setup on this server" and could not be passed.
//
// Over HTTP, as a logged-in user without two-factor: the Sikkerhed tab of systemdata/personalSettings.php and the
// user card of systemdata/usersRoles.php. The test stack has no SMS key; the tests skip when the master database has
// one, so no text message is ever sent.
//
// History:
// 20261221 CL/MMR Created for SST-869.
// 20261222 CL/SZ Review of PR #1588: the user card offers and accepts the e-mail login falls back to (a user name that is an address).

require_once __DIR__ . '/../support/CharacterizationTestCase.php';
require_once dirname(__DIR__, 2) . '/TestCredentials.php';

final class TwoFactorSmsSetupTest extends CharacterizationTestCase
{
	private const PHONE = '4512345678';

	private static string $baseUrl;
	private static string $account;
	private static string $password;
	/** @var resource|\PgSql\Connection */
	private static $master;
	/** @var list<string> */
	private static array $jars = [];

	public static function setUpBeforeClass(): void
	{
		parent::setUpBeforeClass();
		self::$baseUrl = rtrim(getenv('SALDI_CHAR_BASE_URL') ?: 'http://localhost/saldi', '/');
		self::$account = 'test_' . CharacterizationEnv::testDb();
		self::$password = TestCredentials::password('twofactor_sms_setup');
		self::$master = CharacterizationEnv::connect(CharacterizationEnv::masterDb());
		$probe = self::http('GET', '/index/index.php', [], null);
		if ($probe['status'] === 0) {
			self::markTestSkipped('Saldi web server not reachable at ' . self::$baseUrl);
		}
		$key = CharacterizationEnv::one(self::$master, "SELECT var_value FROM settings WHERE var_grp = 'cpsms' AND var_name = 'apikey'", []);
		if ($key !== null && (string) $key['var_value'] !== '') {
			self::markTestSkipped('the master database has an SMS key: no real text message is sent from a test');
		}
		self::warmUp();
	}

	/** A new company gets its roles and audit log (includes/betweenUpdates.php) during its first login. */
	private static function warmUp(): void
	{
		$name = 'smswarm' . bin2hex(random_bytes(3));
		self::rows(
			'INSERT INTO brugere (id, brugernavn, kode, rettigheder, regnskabsaar, twofactor) VALUES ($1, $2, $3, $4, $5, $6)',
			[CharacterizationEnv::nextId(self::$tenant, 'brugere'), $name, md5(self::$password), str_repeat('1', 30), self::$regnaar, 'f']
		);
		$jar = tempnam(sys_get_temp_dir(), 'sms-jar-');
		self::$jars[] = $jar;
		self::http('POST', '/index/login.php', ['regnskab' => self::$account, 'brugernavn' => $name, 'password' => self::$password], $jar);
		self::http('GET', '/index/main.php', [], $jar);
	}

	public static function tearDownAfterClass(): void
	{
		if (isset(self::$master) && self::$master) {
			CharacterizationEnv::rows(self::$master, 'DELETE FROM online WHERE db = $1', [CharacterizationEnv::testDb()]);
			pg_close(self::$master);
			self::$master = null;
		}
		foreach (self::$jars as $jar) {
			@unlink($jar);
		}
		self::$jars = [];
		parent::tearDownAfterClass();
	}

	public function testPersonalSettingsRefuseSmsWhenTheServerCannotSendIt(): void
	{
		$user = $this->createUser(self::PHONE, '');
		$jar = $this->login($user['name']);

		$page = self::http('GET', '/systemdata/personalSettings.php?tab=security', [], $jar);
		$save = self::http('POST', '/systemdata/personalSettings.php?tab=security', [
			'csrf_token' => $this->csrf($page['body']), 'tab' => 'security', 'twofactor' => 'sms', 'glkode' => self::$password,
		], $jar);

		$this->assertSame(302, $save['status']);
		$this->assertSame('f', $this->twofactorOf($user['id']), 'two-factor stays off: the user would be locked out');
		$this->assertStringContainsString('tfa=smsoff', $save['location'], 'the page says the server cannot send SMS');
		$this->assertStringContainsString('Denne server kan ikke sende SMS', $page['body'], 'Kode på SMS says why it cannot be chosen');
		$this->assertMatchesRegularExpression('/id="ps-twofactor-sms"[^>]*disabled/', $page['body'], 'Kode på SMS cannot be chosen');
	}

	public function testPersonalSettingsDoNotRemoveTheEmailThatIsTheOnlyWayLeft(): void
	{
		// Two-factor is on with a phone number and an e-mail; on this server the code can only go by e-mail.
		$user = $this->createUser(self::PHONE, 'sms869@example.invalid');
		$jar = $this->login($user['name']);
		self::rows('UPDATE brugere SET twofactor = $1 WHERE id = $2', ['t', $user['id']]);

		$page = self::http('GET', '/systemdata/personalSettings.php?tab=profile', [], $jar);
		$save = self::http('POST', '/systemdata/personalSettings.php?tab=profile', [
			'csrf_token' => $this->csrf($page['body']), 'tab' => 'profile', 'email' => '', 'tlf' => self::PHONE,
			'confirm_kode' => self::$password,
		], $jar);

		$this->assertSame(302, $save['status']);
		$this->assertStringContainsString('tfa=smsoff', $save['location']);
		$row = self::one('SELECT email FROM brugere WHERE id = $1', [$user['id']]);
		$this->assertSame('sms869@example.invalid', $row['email'], 'the e-mail the code goes to is kept');
	}

	public function testPersonalSettingsDoNotLeaveTwoFactorWithNowhereToSendTheCode(): void
	{
		// E-mail removed and the phone number made too short: login could send the code nowhere, so nothing is saved
		// and the next login still gets its code by e-mail.
		$user = $this->createUser(self::PHONE, 'short869@example.invalid');
		$jar = $this->login($user['name']);
		self::rows('UPDATE brugere SET twofactor = $1 WHERE id = $2', ['t', $user['id']]);

		$page = self::http('GET', '/systemdata/personalSettings.php?tab=profile', [], $jar);
		$save = self::http('POST', '/systemdata/personalSettings.php?tab=profile', [
			'csrf_token' => $this->csrf($page['body']), 'tab' => 'profile', 'email' => '', 'tlf' => '1234',
			'confirm_kode' => self::$password,
		], $jar);

		$this->assertSame(302, $save['status']);
		$row = self::one('SELECT email, tlf, twofactor FROM brugere WHERE id = $1', [$user['id']]);
		$this->assertSame(['short869@example.invalid', self::PHONE, 't'], [$row['email'], $row['tlf'], $row['twofactor']], 'contact details kept, two-factor on');
		$this->assertStringContainsString('tfa=missing', $save['location'], 'the page says a way to send the code is needed');

		$login = self::http('POST', '/index/login.php', ['regnskab' => self::$account, 'brugernavn' => $user['name'], 'password' => self::$password], $this->newJar());
		$this->assertStringContainsString('name="tfa_method" value="email"', $login['body'], 'the next login sends its code by e-mail');
	}

	public function testPersonalSettingsStillSwitchOnTwoFactorByEmail(): void
	{
		$user = $this->createUser(self::PHONE, 'mail869@example.invalid');
		$jar = $this->login($user['name']);

		$page = self::http('GET', '/systemdata/personalSettings.php?tab=security', [], $jar);
		$save = self::http('POST', '/systemdata/personalSettings.php?tab=security', [
			'csrf_token' => $this->csrf($page['body']), 'tab' => 'security', 'twofactor' => 'email', 'glkode' => self::$password,
		], $jar);

		$this->assertSame(302, $save['status']);
		$this->assertStringNotContainsString('tfa=', $save['location']);
		$this->assertSame('t', $this->twofactorOf($user['id']), 'two-factor by e-mail is switched on');
	}

	public function testUserCardRefusesSmsWhenTheServerCannotSendIt(): void
	{
		$admin = $this->createUser('', '');
		$target = $this->createUser(self::PHONE, '');
		$jar = $this->login($admin['name']);

		$card = self::http('GET', '/systemdata/usersRoles.php?tab=users&bruger=' . $target['id'], [], $jar);
		$save = self::http('POST', '/systemdata/usersRoles.php', [
			'csrf_token' => $this->csrf($card['body']), 'action' => 'save_user', 'id' => (string) $target['id'],
			'brugernavn' => $target['name'], 'role_id' => (string) $target['role'], 'tlf' => self::PHONE, 'email' => '',
			'twofactor' => 'sms',
		], $jar);

		$this->assertSame(302, $save['status']);
		$this->assertSame('f', $this->twofactorOf($target['id']), 'two-factor stays off: the user would be locked out');
		$this->assertStringContainsString('msg=tfa_nosms', $save['location'], 'Gem says the server cannot send SMS');
		$this->assertStringContainsString('Denne server kan ikke sende SMS', $card['body'], 'the card says the server cannot send SMS');
	}

	/** Review of PR #1588: Personlige indstillinger offers Kode på e-mail for a user name that is an address, as login uses it. */
	public function testPersonalSettingsOfferTheEmailLoginFallsBackTo(): void
	{
		$name = 'sms' . bin2hex(random_bytes(4)) . '@example.com';
		$user = $this->createUser(self::PHONE, '', $name);
		$jar = $this->login($user['name']);

		$page = self::http('GET', '/systemdata/personalSettings.php?tab=security', [], $jar);
		$this->assertMatchesRegularExpression('/id="ps-twofactor-email"(?![^>]*disabled)[^>]*>/', $page['body'], 'Kode på e-mail can be chosen');
		$this->assertStringContainsString($name, $page['body'], 'and says where the code goes');
	}

	/**
	 * Review of PR #1588: a two-factor user without an e-mail of its own, whose user name is an address. Login sends the
	 * code there (twofactor_user()), so the card shows Kode på e-mail, not SMS, and Gem saves without msg=tfa_nosms.
	 */
	public function testUserCardUsesTheEmailLoginFallsBackTo(): void
	{
		$admin = $this->createUser('', '');
		$target = $this->createUser(self::PHONE, '', 'sms' . bin2hex(random_bytes(4)) . '@example.com');
		self::rows("UPDATE brugere SET twofactor = 't' WHERE id = $1", [$target['id']]);
		$jar = $this->login($admin['name']);

		$card = self::http('GET', '/systemdata/usersRoles.php?tab=users&bruger=' . $target['id'], [], $jar);
		$this->assertMatchesRegularExpression('/<option value="email" selected>/', $card['body'], 'the card shows Kode på e-mail, as login sends it');
		$save = self::http('POST', '/systemdata/usersRoles.php', [
			'csrf_token' => $this->csrf($card['body']), 'action' => 'save_user', 'id' => (string) $target['id'],
			'brugernavn' => $target['name'], 'role_id' => (string) $target['role'], 'tlf' => self::PHONE, 'email' => '',
			'twofactor' => 'email',
		], $jar);

		$this->assertSame(302, $save['status']);
		$this->assertStringNotContainsString('msg=tfa_', $save['location'], 'Gem is not refused');
		$this->assertSame('t', $this->twofactorOf($target['id']), 'two-factor stays on');
	}

	/** @return array{id: int, name: string, role: int} A user without two-factor, with the company's first role. */
	private function createUser(string $phone, string $email, ?string $name = null): array
	{
		$name = $name ?? 'sms' . bin2hex(random_bytes(4));
		$id = CharacterizationEnv::nextId(self::$tenant, 'brugere');
		$role = self::one("SELECT to_regclass('roles') IS NOT NULL AS present")['present'] === 't'
			? self::one('SELECT min(id) AS id FROM roles') : null;
		$roleId = ($role !== null && $role['id'] !== null) ? (int) $role['id'] : 0;
		self::rows(
			'INSERT INTO brugere (id, brugernavn, kode, rettigheder, regnskabsaar, email, twofactor, tlf) VALUES ($1, $2, $3, $4, $5, $6, $7, $8)',
			[$id, $name, md5(self::$password), str_repeat('1', 30), self::$regnaar, $email, 'f', $phone]
		);
		if ($roleId > 0) {
			self::rows('UPDATE brugere SET role_id = $1 WHERE id = $2', [$roleId, $id]);
		}
		return ['id' => $id, 'name' => $name, 'role' => $roleId];
	}

	private function newJar(): string
	{
		$jar = tempnam(sys_get_temp_dir(), 'sms-jar-');
		self::$jars[] = $jar;
		return $jar;
	}

	/** @return string Cookie jar of a logged-in session. */
	private function login(string $user): string
	{
		$jar = $this->newJar();
		self::http('POST', '/index/login.php', ['regnskab' => self::$account, 'brugernavn' => $user, 'password' => self::$password], $jar);
		$main = self::http('GET', '/index/main.php', [], $jar);
		$this->assertStringNotContainsString('URL=../index/logud.php', $main['body'], 'the user is logged in');
		return $jar;
	}

	private function csrf(string $body): string
	{
		$this->assertMatchesRegularExpression('/name="csrf_token" value="([0-9a-f]+)"/', $body, 'the form has its CSRF token');
		preg_match('/name="csrf_token" value="([0-9a-f]+)"/', $body, $m);
		return $m[1];
	}

	private function twofactorOf(int $id): string
	{
		$row = self::one('SELECT twofactor FROM brugere WHERE id = $1', [$id]);
		return (string) $row['twofactor'];
	}

	/**
	 * @param array<string, string> $fields
	 * @return array{status: int, body: string, location: string}
	 */
	private static function http(string $method, string $path, array $fields, ?string $jar): array
	{
		$ch = curl_init(self::$baseUrl . $path);
		$options = [
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_TIMEOUT => 60,
			CURLOPT_CONNECTTIMEOUT => 3,
		];
		if ($jar !== null) {
			$options[CURLOPT_COOKIEFILE] = $jar;
			$options[CURLOPT_COOKIEJAR] = $jar;
		}
		if ($method === 'POST') {
			$options[CURLOPT_POST] = true;
			$options[CURLOPT_POSTFIELDS] = http_build_query($fields);
		}
		curl_setopt_array($ch, $options);
		$body = curl_exec($ch);
		$status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
		$location = (string) curl_getinfo($ch, CURLINFO_REDIRECT_URL);
		curl_close($ch);
		return ['status' => $status, 'body' => is_string($body) ? $body : '', 'location' => $location];
	}
}
