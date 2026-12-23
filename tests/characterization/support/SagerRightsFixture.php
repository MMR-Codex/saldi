<?php
// tests/characterization/support/SagerRightsFixture.php
//
// Gives the test session's user ('chartest') a Sager user group, the way a Stillads user has one: brugere.ansat_id
// points at an employee (ansatte) whose gruppe is a grupper row of art 'brgrp', and online.php loads that row's box2
// into $sag_rettigheder. The employee belongs to no company (konto_id 0), so it shows in no employee list or picker.
// The seeded session row says revisor = false, which online.php reads as the string 'f' and so as an auditor session
// that skips the brugere lookup; the fixture clears it to NULL, as index/login.php leaves it for a user's own login.
//
// History:
// 20261223 CL/MMR SST-945 Created for SagerPageRightsTest and DagbogFindPersonTest.

final class SagerRightsFixture
{
    /** @var resource|\PgSql\Connection */
    private $tenant;
    private int $groupId;
    private int $employeeId;
    private ?string $previousEmployee;

    /**
     * Link the session user to a new employee in a new user group with the given rights.
     *
     * @param resource|\PgSql\Connection $tenant The test tenant.
     * @param string                     $rights The group's eight-character Sager rights string (grupper.box2).
     */
    public function __construct($tenant, string $rights)
    {
        $this->tenant = $tenant;
        $group = CharacterizationEnv::one($tenant, "INSERT INTO grupper (beskrivelse, kodenr, art, box2) VALUES ('Gruppe SST945', 945, 'brgrp', $1) RETURNING id", [$rights]);
        $this->groupId = (int)$group['id'];
        $employee = CharacterizationEnv::one($tenant, "INSERT INTO ansatte (konto_id, navn, gruppe, lukket, slutdate) VALUES (0, 'Bruger SST945', $1, '', '9999-12-31') RETURNING id", [$this->groupId]);
        $this->employeeId = (int)$employee['id'];
        $user = CharacterizationEnv::one($tenant, "SELECT ansat_id FROM brugere WHERE brugernavn = 'chartest'");
        if ($user === null) {
            throw new RuntimeException('the tenant has no chartest user');
        }
        $this->previousEmployee = $user['ansat_id'];
        CharacterizationEnv::rows($tenant, "UPDATE brugere SET ansat_id = $1 WHERE brugernavn = 'chartest'", [$this->employeeId]);
        self::session('UPDATE online SET revisor = NULL WHERE session_id = $1');
    }

    /** Run a statement on the test session's online row in the master database. */
    private static function session(string $sql): void
    {
        $master = CharacterizationEnv::connect(CharacterizationEnv::masterDb());
        try {
            CharacterizationEnv::rows($master, $sql, [CharacterizationEnv::sessionId()]);
        } finally {
            pg_close($master);
        }
    }

    /**
     * Give the group other rights.
     *
     * @param string|null $rights The new rights string, or null for a group row without one.
     */
    public function set(?string $rights): void
    {
        CharacterizationEnv::rows($this->tenant, 'UPDATE grupper SET box2 = $1 WHERE id = $2', [$rights, $this->groupId]);
    }

    /** Put the session user back as it was and remove the employee and the group. */
    public function remove(): void
    {
        self::session('UPDATE online SET revisor = false WHERE session_id = $1');
        CharacterizationEnv::rows($this->tenant, "UPDATE brugere SET ansat_id = $1 WHERE brugernavn = 'chartest'", [$this->previousEmployee]);
        CharacterizationEnv::rows($this->tenant, 'DELETE FROM ansatte WHERE id = $1', [$this->employeeId]);
        CharacterizationEnv::rows($this->tenant, 'DELETE FROM grupper WHERE id = $1', [$this->groupId]);
    }
}
