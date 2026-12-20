<?php
// tests/characterization/includes/docsIncludes/PoolUploadDuplicateArchiveColumnsTest.test.php
// A company made at 5.1 gets pool_files from includes/opretfunc.php, without the archive columns (archived,
// archived_by) that the 5.0 update adds to older companies. Uploading a document the pool already holds then
// stopped with «column "archived" does not exist» (includes/docsIncludes/poolUpload.php, poolUploadRestoreIfArchived())
// instead of saying the document is already in the pool.
// Pins: without the archive columns the second upload of the same content is refused as a duplicate, naming the pool
// document, without a database error; with the columns an archived document still comes back to the list (SD-727).
// The upload runs poolUploadIngest() against the class's own tenant (run_pool_upload.php), AI scan off.
// Requires the docker-compose stack - skips cleanly otherwise.
// History:
// 20261220 CL/MMR Created.

require_once __DIR__ . '/../../support/CharacterizationTestCase.php';

final class PoolUploadDuplicateArchiveColumnsTest extends CharacterizationTestCase
{
    private string $poolDir = '';
    private string $content = '';

    /** @var list<string> */
    private array $files = [];

    protected function setUp(): void
    {
        $base = sys_get_temp_dir() . '/chartest_pool_' . bin2hex(random_bytes(6));
        $this->poolDir = $base . '/pulje';
        mkdir($base, 0700, true);
        $this->content = $base . '/kontoudtog.pdf';
        file_put_contents($this->content, "%PDF-1.4\n% chartest " . bin2hex(random_bytes(16)) . "\n%%EOF\n");
    }

    protected function tearDown(): void
    {
        if ($this->files !== []) {
            self::rows('DELETE FROM pool_files WHERE filename = ANY($1)', ['{' . implode(',', array_map(static fn($f) => '"' . $f . '"', $this->files)) . '}']);
        }
        exec('rm -rf ' . escapeshellarg(dirname($this->poolDir)));
    }

    /** @return array{result: array<string, mixed>, row: ?array<string, mixed>, all: string} */
    private function upload(string $name): array
    {
        $res = self::runChild('run_pool_upload.php', [CharacterizationEnv::testDb(), $name, $this->poolDir, 'off', 'form', $this->content]);
        $all = $res['stdout'] . "\n" . $res['stderr'];
        $this->assertDoesNotMatchRegularExpression('/does not exist|db_select failed|Query failed|Fatal error/', $all, 'no database error');
        $lines = array_values(array_filter(explode("\n", trim($res['stdout']))));
        $json = json_decode((string) end($lines), true);
        $this->assertIsArray($json, 'the runner printed its JSON line: ' . $all);
        return $json + ['all' => $all];
    }

    private function hasArchiveColumns(): bool
    {
        return self::one("SELECT column_name FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = 'pool_files' AND column_name = 'archived_by'") !== null;
    }

    public function testADuplicateIsRefusedWithoutTheArchiveColumns(): void
    {
        $first = $this->upload('Danske_Bank_A_S_2026-03-31.pdf');
        $this->assertTrue($first['result']['success'] ?? false, 'the first upload is saved');
        $this->files[] = $first['result']['filename'];

        // as a company made by includes/opretfunc.php at 5.1
        self::rows('ALTER TABLE pool_files DROP COLUMN IF EXISTS archived_by');
        self::rows('ALTER TABLE pool_files DROP COLUMN IF EXISTS archived');
        $this->assertFalse($this->hasArchiveColumns());

        $again = $this->upload('Danske_Bank_A_S_2026-03-31 (1).pdf');
        $this->assertFalse($again['result']['success'] ?? true);
        $this->assertTrue($again['result']['duplicate'] ?? false, 'refused as a duplicate');
        $this->assertSame($first['result']['filename'], $again['result']['existing'] ?? null, 'naming the document already in the pool');
    }

    public function testAnArchivedDocumentStillComesBackWithTheColumns(): void
    {
        self::rows('ALTER TABLE pool_files ADD COLUMN IF NOT EXISTS archived timestamp');
        self::rows('ALTER TABLE pool_files ADD COLUMN IF NOT EXISTS archived_by integer');
        $first = $this->upload('Faktura_marts.pdf');
        $this->assertTrue($first['result']['success'] ?? false, 'the first upload is saved');
        $this->files[] = $first['result']['filename'];
        self::rows('UPDATE pool_files SET archived = CURRENT_TIMESTAMP, archived_by = 1 WHERE filename = $1', [$first['result']['filename']]);

        $again = $this->upload('Faktura_marts_igen.pdf');
        $this->assertTrue($again['result']['duplicate'] ?? false, 'refused as a duplicate');
        $row = self::one('SELECT archived FROM pool_files WHERE filename = $1', [$first['result']['filename']]);
        $this->assertNull($row['archived'], 'the archived document is back in the list');
    }
}
