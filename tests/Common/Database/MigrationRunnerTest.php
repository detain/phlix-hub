<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Common\Database;

use Phlix\Hub\Common\Database\MigrationRunner;
use PHPUnit\Framework\TestCase;
use Workerman\MySQL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Pure-PHP unit tests for {@see MigrationRunner}.
 *
 * Exercises file discovery, tracking-table SQL emission, idempotency
 * gating, and statement splitting without touching a real database.
 * The MySQL connection is fully mocked; the integration test in
 * `tests/Integration/Migrations/` covers the live-DB scenarios.
 *
 * @package Phlix\Hub\Tests\Common\Database
 */
final class MigrationRunnerTest extends TestCase
{
    private string $migrationsDir;

    #[\Override]
    protected function setUp(): void
    {
        $this->migrationsDir = sys_get_temp_dir() . '/phlix-hub-mig-' . uniqid();
        mkdir($this->migrationsDir, 0o777, true);
    }

    #[\Override]
    protected function tearDown(): void
    {
        if (!is_dir($this->migrationsDir)) {
            return;
        }
        foreach (glob($this->migrationsDir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->migrationsDir);
    }

    public function testDiscoverFilesReturnsSortedSqlFiles(): void
    {
        file_put_contents($this->migrationsDir . '/002_b.sql', 'SELECT 1;');
        file_put_contents($this->migrationsDir . '/001_a.sql', 'SELECT 1;');
        file_put_contents($this->migrationsDir . '/notes.txt', 'ignore me');

        $db = $this->createMock(Connection::class);
        $runner = new MigrationRunner($db, $this->migrationsDir);

        $files = $runner->discoverFiles();
        self::assertCount(2, $files);
        self::assertStringEndsWith('001_a.sql', $files[0]);
        self::assertStringEndsWith('002_b.sql', $files[1]);
    }

    public function testDiscoverFilesEmptyDirectoryReturnsEmptyArray(): void
    {
        $db = $this->createMock(Connection::class);
        $runner = new MigrationRunner($db, $this->migrationsDir);

        self::assertSame([], $runner->discoverFiles());
    }

    public function testEnsureTrackingTableEmitsCreateTableIfNotExists(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects(self::once())
            ->method('query')
            ->with(self::stringContains('CREATE TABLE IF NOT EXISTS `migrations`'));

        $runner = new MigrationRunner($db, $this->migrationsDir);
        $runner->ensureTrackingTable();
    }

    public function testListAppliedHandlesEmptyResult(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([]);

        $runner = new MigrationRunner($db, $this->migrationsDir);
        self::assertSame([], $runner->listApplied());
    }

    public function testListAppliedExtractsFilenames(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([
            ['filename' => '001_users.sql'],
            ['filename' => '002_servers.sql'],
        ]);

        $runner = new MigrationRunner($db, $this->migrationsDir);
        self::assertSame(['001_users.sql', '002_servers.sql'], $runner->listApplied());
    }

    public function testListAppliedSkipsRowsWithoutFilename(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([
            ['filename' => '001_users.sql'],
            ['other_col' => 'noise'],
        ]);

        $runner = new MigrationRunner($db, $this->migrationsDir);
        self::assertSame(['001_users.sql'], $runner->listApplied());
    }

    public function testRunSkipsAlreadyAppliedFiles(): void
    {
        $content001 = 'CREATE TABLE foo (id INT);';
        file_put_contents($this->migrationsDir . '/001_a.sql', $content001);
        file_put_contents($this->migrationsDir . '/002_b.sql', 'CREATE TABLE bar (id INT);');

        $db = $this->createMock(Connection::class);
        // ensureTrackingTable -> 1 query
        // loadLedger          -> 1 query; 001 recorded WITH a matching checksum
        //                        so it is skipped without executing (no backfill)
        // applyFile(002_b)    -> 1 query
        // recordApplied(002_b)-> 1 query
        $callIndex = 0;
        $db->expects(self::exactly(4))
            ->method('query')
            ->willReturnCallback(function ($sql, $params = null) use (&$callIndex, $content001) {
                $callIndex++;
                if ($callIndex === 2) {
                    return [['filename' => '001_a.sql', 'checksum' => MigrationRunner::checksum($content001)]];
                }
                return null;
            });

        $runner = new MigrationRunner($db, $this->migrationsDir);
        $applied = $runner->run();

        self::assertSame(['002_b.sql'], $applied);
    }

    public function testRunReturnsEmptyArrayWhenEverythingAlreadyApplied(): void
    {
        $content001 = 'CREATE TABLE foo (id INT);';
        file_put_contents($this->migrationsDir . '/001_a.sql', $content001);

        $db = $this->createMock(Connection::class);
        $callIndex = 0;
        $db->expects(self::exactly(2))
            ->method('query')
            ->willReturnCallback(function ($sql, $params = null) use (&$callIndex, $content001) {
                $callIndex++;
                if ($callIndex === 2) {
                    return [['filename' => '001_a.sql', 'checksum' => MigrationRunner::checksum($content001)]];
                }
                return null;
            });

        $runner = new MigrationRunner($db, $this->migrationsDir);
        self::assertSame([], $runner->run());
    }

    public function testRunSplitsMultipleStatementsAndStripsComments(): void
    {
        $sql = "-- migration: 001\n"
            . "CREATE TABLE foo (id INT);\n"
            . "-- another comment\n"
            . "CREATE TABLE bar (id INT);\n";
        file_put_contents($this->migrationsDir . '/001_a.sql', $sql);

        $db = $this->createMock(Connection::class);
        $statements = [];
        $callIndex = 0;
        $db->method('query')
            ->willReturnCallback(function ($sql, $params = null) use (&$statements, &$callIndex) {
                $callIndex++;
                if ($callIndex === 2) {
                    // listApplied
                    return [];
                }
                $statements[] = $sql;
                return null;
            });

        $runner = new MigrationRunner($db, $this->migrationsDir);
        $runner->run();

        $exec = array_values(array_filter(
            $statements,
            static fn ($s): bool => is_string($s)
                && (str_contains($s, 'CREATE TABLE foo') || str_contains($s, 'CREATE TABLE bar')),
        ));
        self::assertCount(2, $exec);
        self::assertStringContainsString('CREATE TABLE foo', $exec[0]);
        self::assertStringContainsString('CREATE TABLE bar', $exec[1]);
    }

    public function testRunDoesNotSplitOnSemicolonInsideStringLiteral(): void
    {
        // Regression: a `;` inside a column COMMENT string literal previously
        // shredded the CREATE TABLE into two broken fragments (1064 syntax
        // error). The statement must reach the DB intact, comment and all.
        $sql = "-- migration: 001\n"
            . "CREATE TABLE foo (\n"
            . "    id INT COMMENT 'Hard expiry; the token is invalid once this passes'\n"
            . ");\n";
        file_put_contents($this->migrationsDir . '/001_a.sql', $sql);

        $db = $this->createMock(Connection::class);
        $statements = [];
        $callIndex = 0;
        $db->method('query')
            ->willReturnCallback(function ($sql, $params = null) use (&$statements, &$callIndex) {
                $callIndex++;
                if ($callIndex === 2) {
                    // listApplied
                    return [];
                }
                $statements[] = $sql;
                return null;
            });

        $runner = new MigrationRunner($db, $this->migrationsDir);
        $runner->run();

        $exec = array_values(array_filter(
            $statements,
            static fn ($s): bool => is_string($s) && str_contains($s, 'CREATE TABLE foo'),
        ));
        self::assertCount(1, $exec, 'CREATE TABLE must be a single un-split statement');
        self::assertStringContainsString(
            "COMMENT 'Hard expiry; the token is invalid once this passes'",
            $exec[0],
            'The full COMMENT string (including its embedded semicolon) must survive splitting',
        );
    }

    public function testRunRecordsAppliedFilename(): void
    {
        $content = 'CREATE TABLE foo (id INT);';
        file_put_contents($this->migrationsDir . '/001_users.sql', $content);

        $db = $this->createMock(Connection::class);
        $recordedFilename = null;
        $recordedChecksum = null;
        $callIndex = 0;
        $db->method('query')
            ->willReturnCallback(
                function ($sql, $params = null) use (&$recordedFilename, &$recordedChecksum, &$callIndex) {
                    $callIndex++;
                    if ($callIndex === 2) {
                        return [];
                    }
                    if (is_string($sql) && str_contains($sql, 'INSERT INTO `migrations`')) {
                        $recordedFilename = is_array($params) ? ($params['filename'] ?? null) : null;
                        $recordedChecksum = is_array($params) ? ($params['checksum'] ?? null) : null;
                    }
                    return null;
                },
            );

        $runner = new MigrationRunner($db, $this->migrationsDir);
        $runner->run();

        self::assertSame('001_users.sql', $recordedFilename);
        // HB-4.11: the ledger row is recorded with the comment-normalised md5.
        self::assertSame(MigrationRunner::checksum($content), $recordedChecksum);
    }

    public function testChecksumIsCommentNormalisedMd5(): void
    {
        // Full-line `--`/`#` comments and per-line trailing whitespace are
        // stripped before hashing, so a doc-only edit does not flip the hash…
        $withComment = "-- migration: 001_x\nCREATE TABLE foo (id INT);   \n";
        $docOnlyEdit = "-- migration: 001_x (renamed header)\nCREATE TABLE foo (id INT);\n";
        self::assertSame(
            MigrationRunner::checksum($withComment),
            MigrationRunner::checksum($docOnlyEdit),
            'A documentation-only edit must not change the checksum',
        );

        // …but a real SQL change DOES flip it.
        $realEdit = "-- migration: 001_x\nCREATE TABLE foo (id BIGINT);\n";
        self::assertNotSame(
            MigrationRunner::checksum($withComment),
            MigrationRunner::checksum($realEdit),
            'A real SQL change must change the checksum',
        );

        // Deterministic 32-char md5.
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', MigrationRunner::checksum($withComment));
    }

    public function testRunRecordsChecksumOnCleanApply(): void
    {
        $content = 'CREATE TABLE foo (id INT);';
        file_put_contents($this->migrationsDir . '/001_a.sql', $content);

        $db = $this->createMock(Connection::class);
        $recordedChecksum = null;
        $db->method('query')
            ->willReturnCallback(function ($sql, $params = null) use (&$recordedChecksum) {
                if (is_string($sql) && str_contains($sql, 'SELECT filename')) {
                    return []; // empty ledger — un-recorded
                }
                if (is_string($sql) && str_contains($sql, 'INSERT INTO `migrations`')) {
                    $recordedChecksum = is_array($params) ? ($params['checksum'] ?? null) : null;
                }
                return null;
            });

        $runner = new MigrationRunner($db, $this->migrationsDir);
        self::assertSame(['001_a.sql'], $runner->run());
        self::assertSame(MigrationRunner::checksum($content), $recordedChecksum);
    }

    public function testRunSkipsRecordedFileWithMatchingChecksumWithoutExecuting(): void
    {
        $content = 'CREATE TABLE foo (id INT);';
        file_put_contents($this->migrationsDir . '/001_a.sql', $content);

        $db = $this->createMock(Connection::class);
        $executed = [];
        $db->method('query')
            ->willReturnCallback(function ($sql, $params = null) use (&$executed, $content) {
                if (is_string($sql) && str_contains($sql, 'SELECT filename')) {
                    return [['filename' => '001_a.sql', 'checksum' => MigrationRunner::checksum($content)]];
                }
                $executed[] = is_string($sql) ? $sql : '';
                return null;
            });

        $runner = new MigrationRunner($db, $this->migrationsDir);
        self::assertSame([], $runner->run(), 'A matching-checksum file must not be re-applied');

        $ranCreate = array_filter($executed, static fn (string $s): bool => str_contains($s, 'CREATE TABLE foo'));
        self::assertCount(0, $ranCreate, 'The migration statement must not be executed on a checksum match');
    }

    public function testRunWarnsAndReappliesAndRefreshesOnDivergedChecksum(): void
    {
        $content = 'CREATE TABLE foo (id INT);';
        file_put_contents($this->migrationsDir . '/001_a.sql', $content);

        $db = $this->createMock(Connection::class);
        $executed = [];
        $recordedChecksum = null;
        $db->method('query')
            ->willReturnCallback(function ($sql, $params = null) use (&$executed, &$recordedChecksum) {
                if (is_string($sql) && str_contains($sql, 'SELECT filename')) {
                    // Recorded with a stale (non-matching) checksum → diverged.
                    return [['filename' => '001_a.sql', 'checksum' => str_repeat('0', 32)]];
                }
                if (is_string($sql) && str_contains($sql, 'INSERT INTO `migrations`')) {
                    $recordedChecksum = is_array($params) ? ($params['checksum'] ?? null) : null;
                }
                $executed[] = is_string($sql) ? $sql : '';
                return null;
            });

        // Capture the divergence WARNING (emitted via error_log()).
        $logFile = (string) tempnam(sys_get_temp_dir(), 'phlix-hub-mig-log-');
        $previous = ini_set('error_log', $logFile);

        $runner = new MigrationRunner($db, $this->migrationsDir);
        $applied = $runner->run();

        ini_set('error_log', $previous === false ? '' : $previous);
        $log = (string) @file_get_contents($logFile);
        @unlink($logFile);

        self::assertSame(['001_a.sql'], $applied, 'A diverged file must be re-applied');

        $ranCreate = array_filter($executed, static fn (string $s): bool => str_contains($s, 'CREATE TABLE foo'));
        self::assertCount(1, $ranCreate, 'The migration statement must be executed on divergence');

        // Checksum refreshed to the current on-disk value.
        self::assertSame(MigrationRunner::checksum($content), $recordedChecksum);

        // A warning was emitted naming the file.
        self::assertStringContainsString('diverged', $log);
        self::assertStringContainsString('001_a.sql', $log);
    }

    /**
     * S-edge-029 (phlix-hub-edge-036): a ledger row whose migration file has
     * vanished from disk is an orphan — the tracking table claims a schema
     * state nothing on disk can reproduce. The runner must NAME the orphan on
     * the warning channel, and must still succeed: the database is already in
     * the recorded state, so hard-failing the boot over a bookkeeping gap is
     * worse than surfacing it.
     */
    public function testRunWarnsOnOrphanedLedgerRowWithoutFailing(): void
    {
        $content = 'CREATE TABLE foo (id INT);';
        file_put_contents($this->migrationsDir . '/001_a.sql', $content);
        // 002_gone.sql is deliberately NOT written: recorded, but vanished.

        $db = $this->createMock(Connection::class);
        $executed = [];
        $db->method('query')
            ->willReturnCallback(function ($sql, $params = null) use (&$executed, $content) {
                if (is_string($sql) && str_contains($sql, 'SELECT filename')) {
                    return [
                        ['filename' => '001_a.sql', 'checksum' => MigrationRunner::checksum($content)],
                        ['filename' => '002_gone.sql', 'checksum' => str_repeat('a', 32)],
                    ];
                }
                $executed[] = is_string($sql) ? $sql : '';
                return null;
            });

        $logFile = (string) tempnam(sys_get_temp_dir(), 'phlix-hub-mig-log-');
        $previous = ini_set('error_log', $logFile);

        $runner = new MigrationRunner($db, $this->migrationsDir);
        $applied = $runner->run();

        ini_set('error_log', $previous === false ? '' : $previous);
        $log = (string) @file_get_contents($logFile);
        @unlink($logFile);

        self::assertSame([], $applied, 'An orphaned ledger row must not fail the run or execute anything.');
        self::assertCount(
            0,
            array_filter($executed, static fn (string $s): bool => str_contains($s, 'CREATE TABLE foo')),
            'The orphan warning must not re-apply any migration.',
        );
        self::assertStringContainsString('WARNING', $log, 'The orphan must be warned about.');
        self::assertStringContainsString('002_gone.sql', $log, 'The WARNING must name the orphan.');
        self::assertStringNotContainsString(
            '001_a.sql',
            $log,
            'A recorded file whose .sql is on disk must stay silent.',
        );
    }

    /**
     * S-edge-029: the empty-diff case — every ledger row has its file on disk
     * — emits nothing. The warning channel stays reserved for real drift.
     */
    public function testRunEmitsNoOrphanWarningWhenEveryLedgerRowHasItsFile(): void
    {
        $content = 'CREATE TABLE foo (id INT);';
        file_put_contents($this->migrationsDir . '/001_a.sql', $content);

        $db = $this->createMock(Connection::class);
        $db->method('query')
            ->willReturnCallback(function ($sql, $params = null) use ($content) {
                if (is_string($sql) && str_contains($sql, 'SELECT filename')) {
                    return [['filename' => '001_a.sql', 'checksum' => MigrationRunner::checksum($content)]];
                }
                return null;
            });

        $logFile = (string) tempnam(sys_get_temp_dir(), 'phlix-hub-mig-log-');
        $previous = ini_set('error_log', $logFile);

        $runner = new MigrationRunner($db, $this->migrationsDir);
        $applied = $runner->run();

        ini_set('error_log', $previous === false ? '' : $previous);
        $log = (string) @file_get_contents($logFile);
        @unlink($logFile);

        self::assertSame([], $applied);
        self::assertSame('', trim($log), 'A complete ledger must emit no warnings. Emitted: ' . $log);
    }

    public function testRunBackfillsNullChecksumWithoutReapplying(): void
    {
        // THE backfill-safety scenario: a row recorded before HB-4.11 added the
        // checksum column (checksum IS NULL). It must NOT be re-executed — its
        // mere existence proves it was applied — but its checksum IS backfilled
        // from the current on-disk file for future divergence detection.
        $content = 'CREATE TABLE foo (id INT);';
        file_put_contents($this->migrationsDir . '/001_a.sql', $content);

        $db = $this->createMock(Connection::class);
        $executed = [];
        $backfillHappened = false;
        $backfilledChecksum = null;
        $db->method('query')
            ->willReturnCallback(
                function ($sql, $params = null) use (&$executed, &$backfillHappened, &$backfilledChecksum) {
                    if (is_string($sql) && str_contains($sql, 'SELECT filename')) {
                        return [['filename' => '001_a.sql', 'checksum' => null]];
                    }
                    if (is_string($sql) && str_contains($sql, 'UPDATE `migrations` SET checksum')) {
                        $backfillHappened = true;
                        $backfilledChecksum = is_array($params) ? ($params['checksum'] ?? null) : null;
                    }
                    $executed[] = is_string($sql) ? $sql : '';
                    return null;
                },
            );

        $runner = new MigrationRunner($db, $this->migrationsDir);
        $applied = $runner->run();

        self::assertSame([], $applied, 'A NULL-checksum row must NOT be re-applied (backfill safety)');

        $ranCreate = array_filter($executed, static fn (string $s): bool => str_contains($s, 'CREATE TABLE foo'));
        self::assertCount(0, $ranCreate, 'Backfill must not re-execute the migration statements');

        self::assertTrue($backfillHappened, 'The NULL checksum must be backfilled');
        self::assertSame(
            MigrationRunner::checksum($content),
            $backfilledChecksum,
            'Backfill must stamp the current on-disk checksum',
        );
    }

    public function testRunDoesNotMassReapplyWhenChecksumColumnMissing(): void
    {
        // Pre-041 existing production: the checksum column does not exist yet.
        // The ledger read must degrade to name-only so already-recorded files
        // are recognised and NOT re-applied wholesale.
        $content = 'CREATE TABLE foo (id INT);';
        file_put_contents($this->migrationsDir . '/001_a.sql', $content);

        $db = $this->createMock(Connection::class);
        $executed = [];
        $db->method('query')
            ->willReturnCallback(function ($sql, $params = null) use (&$executed) {
                if (is_string($sql) && str_contains($sql, 'SELECT filename, checksum')) {
                    throw new \RuntimeException("Unknown column 'checksum' in 'field list'");
                }
                if (is_string($sql) && str_contains($sql, 'SELECT filename FROM')) {
                    return [['filename' => '001_a.sql']]; // name-only fallback read
                }
                $executed[] = is_string($sql) ? $sql : '';
                return null;
            });

        $runner = new MigrationRunner($db, $this->migrationsDir);
        self::assertSame([], $runner->run(), 'Pre-041 recorded files must not be re-applied');

        $ranCreate = array_filter($executed, static fn (string $s): bool => str_contains($s, 'CREATE TABLE foo'));
        self::assertCount(0, $ranCreate);
    }

    public function testRecordAppliedFallsBackToNameOnlyWhenChecksumColumnMissing(): void
    {
        // Fresh database: earlier files are recorded before migration 041 adds
        // the checksum column. recordApplied() must degrade to a name-only
        // insert instead of aborting the run — and, S199, run() must then come back
        // after the loop (once 041 has added the column) and stamp the checksum, so
        // the ledger is not left with a NULL that no later run is guaranteed to fix.
        //
        // The thrown message uses the shape `Workerman\MySQL\Connection` really
        // produces (measured against MySQL 8.0.46): the FAILING SQL is prefixed onto
        // the PDOException message, ahead of the SQLSTATE.
        $content = 'CREATE TABLE foo (id INT);';
        file_put_contents($this->migrationsDir . '/001_a.sql', $content);

        $db = $this->createMock(Connection::class);
        $nameOnlyInsertParams = null;
        $deferredBackfill = null;
        $db->method('query')
            ->willReturnCallback(
                function ($sql, $params = null) use (&$nameOnlyInsertParams, &$deferredBackfill) {
                    if (is_string($sql) && str_contains($sql, 'SELECT filename')) {
                        return []; // empty ledger — un-recorded
                    }
                    if (
                        is_string($sql)
                        && str_contains($sql, 'INSERT INTO `migrations`')
                        && str_contains($sql, 'checksum')
                    ) {
                        throw new \RuntimeException(
                            'SQL:' . $sql . " SQLSTATE[42S22]: Column not found: 1054"
                            . " Unknown column 'checksum' in 'field list'",
                        );
                    }
                    if (is_string($sql) && str_contains($sql, 'INSERT INTO `migrations`')) {
                        $nameOnlyInsertParams = is_array($params) ? $params : null;
                    }
                    if (is_string($sql) && str_contains($sql, 'UPDATE `migrations` SET checksum')) {
                        $deferredBackfill = is_array($params) ? $params : null;
                    }
                    return null;
                },
            );

        $runner = new MigrationRunner($db, $this->migrationsDir);
        self::assertSame(['001_a.sql'], $runner->run());

        self::assertIsArray($nameOnlyInsertParams);
        self::assertSame('001_a.sql', $nameOnlyInsertParams['filename'] ?? null);
        self::assertArrayNotHasKey('checksum', $nameOnlyInsertParams);

        // The deferred flush ran, for that file, with that file's checksum.
        self::assertIsArray(
            $deferredBackfill,
            'a name-only record must be followed by a deferred checksum write in the SAME run',
        );
        self::assertSame('001_a.sql', $deferredBackfill['filename'] ?? null);
        self::assertSame(MigrationRunner::checksum($content), $deferredBackfill['checksum'] ?? null);
    }

    /**
     * S199 guard: `isMissingChecksumColumnError()` must not match itself.
     *
     * The driver prefixes the failing SQL onto the exception message, and every
     * statement guarded by that classifier mentions `checksum` in its own SQL. A
     * classifier that looked for "unknown column" plus "checksum" anywhere in the
     * message therefore also matched an unknown-column error about a DIFFERENT
     * column, silently degrading a genuine schema fault to name-only recording
     * instead of surfacing it.
     */
    public function testUnknownColumnErrorAboutAnotherColumnIsNotTreatedAsMissingChecksum(): void
    {
        file_put_contents($this->migrationsDir . '/001_a.sql', 'CREATE TABLE foo (id INT);');

        $db = $this->createMock(Connection::class);
        $nameOnlyInsertAttempted = false;
        $db->method('query')
            ->willReturnCallback(function ($sql, $params = null) use (&$nameOnlyInsertAttempted) {
                if (is_string($sql) && str_contains($sql, 'SELECT filename')) {
                    return [];
                }
                if (is_string($sql) && str_contains($sql, 'INSERT INTO `migrations`')) {
                    if (str_contains($sql, 'checksum')) {
                        // Note the SQL echoed into the message mentions `checksum`
                        // three times, while the unknown column is `filename`.
                        throw new \RuntimeException(
                            'SQL:' . $sql . " SQLSTATE[42S22]: Column not found: 1054"
                            . " Unknown column 'filename' in 'field list'",
                        );
                    }
                    $nameOnlyInsertAttempted = true;
                }
                return null;
            });

        $runner = new MigrationRunner($db, $this->migrationsDir);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("Unknown column 'filename'");
        try {
            $runner->run();
        } finally {
            self::assertFalse(
                $nameOnlyInsertAttempted,
                'an unrelated unknown-column fault must not be degraded to a name-only insert',
            );
        }
    }

    public function testRunWrapsStatementFailureWithFilename(): void
    {
        file_put_contents($this->migrationsDir . '/001_bad.sql', 'NOT VALID SQL;');

        $db = $this->createMock(Connection::class);
        $callIndex = 0;
        $db->method('query')
            ->willReturnCallback(function ($sql, $params = null) use (&$callIndex) {
                $callIndex++;
                if ($callIndex === 2) {
                    return [];
                }
                if ($callIndex >= 3) {
                    throw new \RuntimeException('syntax error');
                }
                return null;
            });

        $runner = new MigrationRunner($db, $this->migrationsDir);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('001_bad.sql');
        $runner->run();
    }

    /**
     * The two paired-guard migrations shipped by the 2026-11-03 review cure.
     *
     * @return list<array{0: string, 1: string, 2: string}>
     */
    public static function pairedGuardMigrationProvider(): array
    {
        return [
            ['008_subdomain_allocation.sql', 'subdomain', 'ix_servers_subdomain'],
            ['046_federation_peer_leaf_hub_id.sql', 'leaf_hub_id', 'uq_federation_peers_leaf_hub_id'],
        ];
    }

    /**
     * Executed-shape proof for the paired replay guards (review minor 2026-11-03).
     *
     * Both files used to wrap "add a column AND add an index" in ONE statement
     * behind a column-only `information_schema.COLUMNS` probe: whichever half the
     * probe looked at decided the whole statement, so a replay facing a schema that
     * kept the column but lost the key skipped the DDL that still applied. The cure
     * splits each ALTER into a column block and an index block, each with its own
     * probe (the 034 STATISTICS idiom).
     *
     * `MigrationFileTest` pins that text pattern statically; this pins what the
     * runner ACTUALLY sends to MySQL — the shape the replay obeys. Driving the real
     * file through the splitter with a recording connection is deliberate: the
     * guard is a multi-statement SQL script, and a `;` inside a string literal or a
     * forgotten `DEALLOCATE` would only ever show up here, not in a regex over the
     * file. No database is touched.
     *
     */
    #[DataProvider('pairedGuardMigrationProvider')]
    public function testPairedGuardsExecuteAsTwoIndependentProbeBlocks(
        string $migrationFile,
        string $columnName,
        string $indexName
    ): void {
        $real = __DIR__ . '/../../../migrations/' . $migrationFile;
        self::assertFileExists($real);
        copy($real, $this->migrationsDir . '/' . $migrationFile);

        $db = $this->createMock(Connection::class);
        $statements = [];
        $callIndex = 0;
        $db->method('query')
            ->willReturnCallback(function ($sql, $params = null) use (&$statements, &$callIndex) {
                $callIndex++;
                if ($callIndex === 2) {
                    // listApplied
                    return [];
                }
                $statements[] = $sql;
                return null;
            });

        $runner = new MigrationRunner($db, $this->migrationsDir);
        self::assertSame([$migrationFile], $runner->run());

        /** @var list<string> $guards */
        $guards = array_values(array_filter(
            $statements,
            static fn ($s): bool => is_string($s) && str_contains($s, 'SET @phlix_guard_sql_'),
        ));
        self::assertCount(
            2,
            $guards,
            $migrationFile . ' must send exactly two guarded blocks (column half, index half)',
        );

        [$columnGuard, $indexGuard] = $guards;

        self::assertStringContainsString('information_schema.COLUMNS', $columnGuard);
        self::assertStringContainsString("COLUMN_NAME = '" . $columnName . "'", $columnGuard);
        self::assertStringContainsString('ADD COLUMN', $columnGuard);
        self::assertStringNotContainsString(
            'information_schema.STATISTICS',
            $columnGuard,
            'the column block must probe only the column it adds',
        );
        self::assertStringNotContainsString(
            'ADD INDEX',
            $columnGuard,
            'the column block must not carry index DDL — that is the pairing the review named',
        );
        self::assertStringNotContainsString(
            'ADD UNIQUE KEY',
            $columnGuard,
            'the column block must not carry key DDL — that is the pairing the review named',
        );

        self::assertStringContainsString('information_schema.STATISTICS', $indexGuard);
        self::assertStringContainsString("INDEX_NAME = '" . $indexName . "'", $indexGuard);
        self::assertStringContainsString(
            $indexName,
            $indexGuard,
            $migrationFile . ': the index block must add ' . $indexName,
        );
        self::assertStringNotContainsString(
            'ADD COLUMN',
            $indexGuard,
            'the index block must not re-add the column: it runs only once the column half exists',
        );

        // The index half has to run AFTER the column half, or a fresh apply would
        // try to key a column that is not there yet.
        $columnPosition = array_search($columnGuard, $statements, true);
        $indexPosition = array_search($indexGuard, $statements, true);
        self::assertIsInt($columnPosition);
        self::assertIsInt($indexPosition);
        self::assertLessThan($indexPosition, $columnPosition);

        // Every guard prepares and deallocates on the shared connection: a dangling
        // prepared statement name would collide with the next block.
        $prepared = array_values(array_filter(
            $statements,
            static fn ($s): bool => is_string($s) && preg_match('/^\s*PREPARE phlix_guard_/', $s) === 1,
        ));
        $released = array_values(array_filter(
            $statements,
            static fn ($s): bool => is_string($s) && str_contains($s, 'DEALLOCATE PREPARE phlix_guard_'),
        ));
        self::assertCount(2, $prepared, $migrationFile . ': both blocks must prepare their statement');
        self::assertCount(2, $released, $migrationFile . ': both blocks must deallocate, leaving nothing dangling');
    }

    public function testTrackingTableConstantIsStable(): void
    {
        self::assertSame('migrations', MigrationRunner::TRACKING_TABLE);
    }

    /**
     * HUB-5.1 (bug #12, red-first): the S159 already-applied law.
     *
     * A recorded file whose checksum DIVERGED is re-applied on purpose
     * (HB-4.11 promises re-run safety). When such a re-apply meets an
     * idempotent schema code — the measured 1060 rendered by
     * `Workerman\MySQL\Connection` for an `ALTER ... ADD COLUMN` whose
     * column already exists — the statement must be classified
     * already-applied, logged loudly, and SKIPPED, so the file completes
     * and its checksum refreshes. Before this law the error threw
     * mid-file: the ledger kept the stale checksum and EVERY subsequent
     * boot re-failed the same migration — a permanently-red hub, the
     * exact opposite of the documented re-run-safe contract.
     */
    public function testDivergedReapplySquelchesIdempotentErrorAndRefreshesChecksum(): void
    {
        $content = 'ALTER TABLE foo ADD COLUMN bar INT;';
        file_put_contents($this->migrationsDir . '/001_a.sql', $content);

        $db = $this->createMock(Connection::class);
        $executed = [];
        $recordedChecksum = null;
        $db->method('query')
            ->willReturnCallback(function ($sql, $params = null) use (&$executed, &$recordedChecksum) {
                if (is_string($sql) && str_contains($sql, 'SELECT filename')) {
                    // Recorded with a stale (non-matching) checksum → diverged.
                    return [['filename' => '001_a.sql', 'checksum' => str_repeat('0', 32)]];
                }
                if (is_string($sql) && str_contains($sql, 'ALTER TABLE foo ADD COLUMN bar')) {
                    // The exact message shape the real connection renders:
                    // 'SQL:' . lastSQL() . ' ' . driver text (measured 1060).
                    throw new \RuntimeException(
                        'SQL:' . $sql . " SQLSTATE[42S21]: Column already exists: 1060 Duplicate column name 'bar'"
                    );
                }
                if (is_string($sql) && str_contains($sql, 'INSERT INTO `migrations`')) {
                    $recordedChecksum = is_array($params) ? ($params['checksum'] ?? null) : null;
                }
                $executed[] = is_string($sql) ? $sql : '';
                return null;
            });

        // The squelch must be VISIBLE, not silent: capture the note via error_log.
        $logFile = (string) tempnam(sys_get_temp_dir(), 'phlix-hub-mig-log-');
        $previous = ini_set('error_log', $logFile);

        $runner = new MigrationRunner($db, $this->migrationsDir);
        $applied = $runner->run();

        ini_set('error_log', $previous === false ? '' : $previous);
        $log = (string) @file_get_contents($logFile);
        @unlink($logFile);

        self::assertSame(['001_a.sql'], $applied, 'A diverged file with a class-(a) statement error still completes.');
        self::assertSame(
            MigrationRunner::checksum($content),
            $recordedChecksum,
            'Completing the file must refresh the recorded checksum, so the next boot skips it clean.'
        );
        self::assertStringContainsString('already applied', $log, 'The skip must be logged, never silent.');
        self::assertStringContainsString('1060', $log, 'The log must carry the driver code it classified.');
    }

    /**
     * HUB-5.1 (bug #12): the squelch is scoped to the CLOSED idempotent code
     * list. A genuine 1064 syntax failure whose echoed SQL text happens to
     * carry the phrase 'already exists' must NOT be swallowed — matching the
     * raw message text is how the server's pre-S159 classifier was convicted.
     */
    public function testNonIdempotentFailureCarryingAlreadyExistsPhraseStillThrows(): void
    {
        $statement = "CREATE TABLE decoy (already exists INT) COMMENT 'this table already exists'";
        file_put_contents($this->migrationsDir . '/001_a.sql', $statement . ';');

        $db = $this->createMock(Connection::class);
        $db->method('query')
            ->willReturnCallback(function ($sql) {
                if (is_string($sql) && str_contains($sql, 'SELECT filename')) {
                    return [];
                }
                if (is_string($sql) && str_contains($sql, 'CREATE TABLE decoy')) {
                    throw new \RuntimeException(
                        'SQL:' . $sql . " SQLSTATE[42000]: Syntax error or access violation: 1064 You have an error in"
                        . " your SQL syntax; check the manual that corresponds to your MySQL server version"
                        . " for the right syntax to use near 'already exists INT) COMMENT"
                        . " 'this table already exists'' at line 1"
                    );
                }
                return null;
            });

        $runner = new MigrationRunner($db, $this->migrationsDir);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('001_a.sql');

        try {
            $runner->run();
        } finally {
            self::assertFalse(
                MigrationRunner::isAlreadyAppliedNote(
                    'SQL:' . $statement . " SQLSTATE[42000]: Syntax error or access violation: 1064"
                    . " You have an error in your SQL syntax near 'already exists INT'",
                    $statement
                ),
                'The closed-list errno verdict must reject a 1064 no matter what the echoed SQL text says.'
            );
        }
    }

    /**
     * @return array<string, array{message: string, statement: string|null, expected: bool}>
     */
    public static function measuredErrorShapes(): array
    {
        $alter = 'ALTER TABLE t ADD COLUMN bar INT';
        $addKey = 'ALTER TABLE t ADD KEY idx_x (x)';
        $dropGone = 'ALTER TABLE t DROP COLUMN gone';
        $insertDup = 'INSERT INTO t (id) VALUES (1)';
        $addPk = 'ALTER TABLE t ADD PRIMARY KEY (a)';
        $addFk = 'ALTER TABLE t ADD CONSTRAINT fk_a FOREIGN KEY (a) REFERENCES u (id)';
        $addCheck = 'ALTER TABLE t ADD CONSTRAINT ck_a CHECK (a > 0)';
        $decoy = 'CREATE TABLE decoy (already exists INT)';

        return [
            '1050 table exists' => [
                'message' => 'SQL:CREATE TABLE t (a INT)'
                    . " SQLSTATE[42S01]: Base table or view already exists: 1050 Table 't' already exists",
                'statement' => 'CREATE TABLE t (a INT)',
                'expected' => true,
            ],
            '1060 duplicate column' => [
                'message' => 'SQL:' . $alter
                    . " SQLSTATE[42S21]: Column already exists: 1060 Duplicate column name 'bar'",
                'statement' => $alter,
                'expected' => true,
            ],
            '1061 duplicate key name' => [
                'message' => 'SQL:' . $addKey
                    . " SQLSTATE[42000]: Syntax error or access violation: 1061 Duplicate key name 'idx_x'",
                'statement' => $addKey,
                'expected' => true,
            ],
            '1091 cant drop' => [
                'message' => 'SQL:' . $dropGone
                    . " SQLSTATE[42000]: Syntax error or access violation: 1091"
                    . " Can't DROP 'gone'; check that column/key exists",
                'statement' => $dropGone,
                'expected' => true,
            ],
            '1062 duplicate entry is a data violation' => [
                'message' => 'SQL:' . $insertDup
                    . " SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry '1' for key 't.PRIMARY'",
                'statement' => $insertDup,
                'expected' => false,
            ],
            '1068 multiple primary keys is indistinguishable' => [
                'message' => 'SQL:' . $addPk
                    . ' SQLSTATE[42000]: Syntax error or access violation: 1068 Multiple primary key defined',
                'statement' => $addPk,
                'expected' => false,
            ],
            '1826 duplicate foreign key constraint name is schema-scoped' => [
                'message' => 'SQL:' . $addFk
                    . " SQLSTATE[HY000]: General error: 1826 Duplicate foreign key constraint name 'fk_a'",
                'statement' => $addFk,
                'expected' => false,
            ],
            '3822 duplicate check constraint name is schema-scoped' => [
                'message' => 'SQL:' . $addCheck
                    . " SQLSTATE[HY000]: General error: 3822 Duplicate check constraint name 'ck_a'",
                'statement' => $addCheck,
                'expected' => false,
            ],
            '1064 decoy: phrase inside echoed SQL is NOT an idempotent code' => [
                'message' => 'SQL:' . $decoy
                    . " SQLSTATE[42000]: Syntax error or access violation: 1064 syntax error near 'already exists INT'",
                'statement' => $decoy,
                'expected' => false,
            ],
            'prefixed message with NO driver segment is never squelched' => [
                'message' => 'SQL:SOME STATEMENT something went wrong with no SQLSTATE at all',
                'statement' => 'SOME STATEMENT',
                'expected' => false,
            ],
            'connect failure (no errno in segment) is not class (a)' => [
                'message' => 'SQLSTATE[HY000] [2002] Connection refused',
                'statement' => null,
                'expected' => false,
            ],
            'unprefixed 1060 (mock/bare shapes) takes the fallback route' => [
                'message' => "SQLSTATE[42S21]: Column already exists: 1060 Duplicate column name 'bar'",
                'statement' => null,
                'expected' => true,
            ],
        ];
    }

    /**
     * HUB-5.1 (bug #12): the classifier, pinned against the measured driver
     * message shapes ported from the server's S159 harness.
     */
    #[DataProvider('measuredErrorShapes')]
    public function testIsAlreadyAppliedNoteClassifiesMeasuredShapes(
        string $message,
        ?string $statement,
        bool $expected
    ): void {
        self::assertSame($expected, MigrationRunner::isAlreadyAppliedNote($message, $statement), $message);
    }

    /**
     * HUB-5.1 (bug #12): the exit verdict is single-sourced — both operator
     * paths (the CLI script and `bin/phlix migrate`) map presence/absence of
     * a failure through the same static, so the two entry points cannot
     * drift apart the way the inline 0/1 mappings did.
     */
    public function testExitVerdictIsSingleSourcedThroughExitCodeFor(): void
    {
        self::assertSame(0, MigrationRunner::EXIT_SUCCESS);
        self::assertSame(1, MigrationRunner::EXIT_FAILURE);
        self::assertSame(MigrationRunner::EXIT_SUCCESS, MigrationRunner::exitCodeFor(null));
        self::assertSame(MigrationRunner::EXIT_FAILURE, MigrationRunner::exitCodeFor(new \RuntimeException('boom')));
    }
}
