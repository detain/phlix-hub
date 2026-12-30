<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Hub;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\MockObject\MockObject;
use Phlix\Hub\Hub\DnsAliasManager;
use Phlix\Hub\Hub\Dns\StaticZoneManager;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Workerman\MySQL\Connection;

class DnsAliasManagerTest extends TestCase
{
    private string $tmpDir;
    private Connection&MockObject $db;
    private StaticZoneManager $zoneManager;
    private StructuredLogger $logger;
    private DnsAliasManager $manager;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpDir = sys_get_temp_dir() . '/phlix-dns-test-' . uniqid();
        mkdir($this->tmpDir, 0755, true);

        $this->db = $this->createMock(Connection::class);
        $this->zoneManager = new StaticZoneManager($this->tmpDir . '/zones');
        $this->logger = new StructuredLogger('test', []);

        $this->manager = new DnsAliasManager(
            $this->db,
            $this->zoneManager,
            $this->logger,
        );
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->recursiveDelete($this->tmpDir);
        parent::tearDown();
    }

    public function testGetFqdnReturnsFullDomain(): void
    {
        $subdomain = 'abc12345';

        $fqdn = $this->manager->getFqdn($subdomain);

        $this->assertSame('abc12345.phlix.media', $fqdn);
    }

    public function testAllocateSubdomainGenerates8CharSubdomain(): void
    {
        $serverId = 'server-123-uuid';

        $this->db->method('query')
            ->willReturnCallback(function (string $sql, array $params) {
                if (str_contains($sql, 'UPDATE servers SET subdomain')) {
                    return [];
                }
                if (str_contains($sql, 'SELECT subdomain FROM servers')) {
                    return [];
                }
                if (str_contains($sql, 'SELECT id FROM servers WHERE subdomain')) {
                    return [];
                }
                return [];
            });

        // TLS provisioning is not part of allocation (and not part of this
        // build at all since S-hub-once-11): operators install certs
        // out-of-band, see docs/phlix-media-subdomains.md.
        $subdomain = $this->manager->allocateSubdomain($serverId);

        $this->assertSame(8, strlen($subdomain));
        // phlix-hub-tunnel-024: the label is the first 8 chars of the
        // lowercase hex sha256 digest verbatim — [0-9a-f]{8}, never a
        // base62/alphanumeric encoding (docblock now tells the truth).
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}$/', $subdomain);
    }

    public function testGetSubdomainReturnsNullWhenNotAllocated(): void
    {
        $serverId = 'server-unallocated';

        $this->db->method('query')
            ->willReturnCallback(function (string $sql, array $params) {
                if (str_contains($sql, 'SELECT subdomain FROM servers')) {
                    return [];
                }
                return [];
            });

        $subdomain = $this->manager->getSubdomain($serverId);

        $this->assertNull($subdomain);
    }

    // --- review hub Minor 43: DB-then-DNS drift on provider failure -----------

    public function testDnsRecordFailureRevertsTheSubdomainRowAndRethrows(): void
    {
        $serverId = 'server-dns-fail';

        /** @var list<string> $sqlSequence */
        $sqlSequence = [];
        $this->db->method('query')
            ->willReturnCallback(function (string $sql) use (&$sqlSequence): array {
                $sqlSequence[] = $sql;
                return [];
            });

        $dns = $this->createMock(StaticZoneManager::class);
        $dns->method('addRecord')->willThrowException(new \RuntimeException('provider down'));
        $dns->expects($this->never())->method('updateSoa');

        $manager = new DnsAliasManager($this->db, $dns, $this->logger);

        try {
            $manager->allocateSubdomain($serverId);
            $this->fail('the provider failure must surface to the caller unchanged');
        } catch (\RuntimeException $e) {
            $this->assertSame('provider down', $e->getMessage());
        }

        // Exact statement sequence: existence probe, allocation UPDATE, then
        // the REVERT. Without the cure the third statement never happens and
        // the row permanently claims an alias DNS never got (the short-circuit
        // on the next call would return this phantom label forever).
        $this->assertSame([
            'SELECT subdomain FROM servers WHERE id = :id AND subdomain IS NOT NULL LIMIT 1',
            'SELECT id FROM servers WHERE subdomain = :subdomain LIMIT 1',
            'UPDATE servers SET subdomain = :subdomain WHERE id = :id',
            'UPDATE servers SET subdomain = NULL WHERE id = :id',
        ], $sqlSequence);
    }

    public function testUpdateSoaFailureAlsoRevertsTheSubdomainRow(): void
    {
        // The disclosed partial window: the A-record write can succeed while
        // the SOA refresh throws. The revert still runs — the orphan zone line
        // is inert and the deterministic label re-adds idempotently on retry.
        $serverId = 'server-soa-fail';

        /** @var list<string> $sqlSequence */
        $sqlSequence = [];
        $this->db->method('query')
            ->willReturnCallback(function (string $sql) use (&$sqlSequence): array {
                $sqlSequence[] = $sql;
                return [];
            });

        $dns = $this->createMock(StaticZoneManager::class);
        $dns->expects($this->once())->method('addRecord');
        $dns->method('updateSoa')->willThrowException(new \RuntimeException('soa write failed'));

        $manager = new DnsAliasManager($this->db, $dns, $this->logger);

        try {
            $manager->allocateSubdomain($serverId);
            $this->fail('the provider failure must surface to the caller unchanged');
        } catch (\RuntimeException $e) {
            $this->assertSame('soa write failed', $e->getMessage());
        }

        $this->assertSame([
            'SELECT subdomain FROM servers WHERE id = :id AND subdomain IS NOT NULL LIMIT 1',
            'SELECT id FROM servers WHERE subdomain = :subdomain LIMIT 1',
            'UPDATE servers SET subdomain = :subdomain WHERE id = :id',
            'UPDATE servers SET subdomain = NULL WHERE id = :id',
        ], $sqlSequence);
    }

    public function testSuccessfulAllocationNeverIssuesTheRevert(): void
    {
        // Anti-mutation for the cure itself: the happy path (real file-backed
        // zone manager from setUp) must NOT touch the NULL revert statement.
        $serverId = 'server-happy';

        /** @var list<string> $sqlSequence */
        $sqlSequence = [];
        $this->db->method('query')
            ->willReturnCallback(function (string $sql) use (&$sqlSequence): array {
                $sqlSequence[] = $sql;
                return [];
            });

        $subdomain = $this->manager->allocateSubdomain($serverId);

        $this->assertSame(8, strlen($subdomain));
        $this->assertSame([
            'SELECT subdomain FROM servers WHERE id = :id AND subdomain IS NOT NULL LIMIT 1',
            'SELECT id FROM servers WHERE subdomain = :subdomain LIMIT 1',
            'UPDATE servers SET subdomain = :subdomain WHERE id = :id',
        ], $sqlSequence);
    }

    // --- phlix-hub-tunnel-031: DB-enforced uniqueness (migration 059) -------

    public function testUnderTheUniqueLawLookupsKeepTheirBeltAndBracesLimitOne(): void
    {
        $src = file_get_contents(__DIR__ . '/../../../src/Hub/DnsAliasManager.php');
        $this->assertNotFalse($src);

        // The constraint makes single-row lookups a database guarantee, but
        // the queries stay defensively LIMIT 1 — the law they cite lives in
        // migration 059, pinned via the docblock anchor.
        // S-hub-once-11 measured rotation 2->1 for both counts: the host
        // routing lookup in resolve() was removed with the dead phlix.media
        // consuming half, leaving one existence-probe site and one anchor.
        $this->assertSame(1, substr_count($src, "'SELECT id FROM servers WHERE subdomain = :subdomain LIMIT 1'"));
        $this->assertStringContainsString(
            "'SELECT subdomain FROM servers WHERE id = :id AND subdomain IS NOT NULL LIMIT 1'",
            $src
        );
        $this->assertSame(1, substr_count($src, '059_servers_subdomain_unique'));
    }

    public function testCollisionAtTheConstraintPropagatesLoudlyBeforeAnyDnsWrite(): void
    {
        // A racing allocation that wins the constraint first turns this row's
        // UPDATE into error 1062 naming uk_servers_subdomain. The UPDATE sits
        // OUTSIDE the DNS-failure revert block, so the failure surfaces with
        // no revert statement issued (the DB never wrote) and — critically —
        // no DNS record ever created for a label the database refused.
        $serverId = 'server-uniq-race';

        /** @var list<string> $sqlSequence */
        $sqlSequence = [];
        $this->db->method('query')
            ->willReturnCallback(function (string $sql) use (&$sqlSequence): array {
                $sqlSequence[] = $sql;
                if (str_starts_with($sql, 'UPDATE servers SET subdomain = :subdomain')) {
                    throw new \RuntimeException(
                        'SQLSTATE[23000]: Integrity constraint violation: 1062 '
                        . "Duplicate entry 'abc12345' for key 'servers.uk_servers_subdomain'"
                    );
                }
                return [];
            });

        $dns = $this->createMock(StaticZoneManager::class);
        $dns->expects($this->never())->method('addRecord');
        $dns->expects($this->never())->method('updateSoa');

        $manager = new DnsAliasManager($this->db, $dns, $this->logger);

        try {
            $manager->allocateSubdomain($serverId);
            $this->fail('a constraint collision must surface to the caller, never silently retry');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('1062', $e->getMessage());
            $this->assertStringContainsString('uk_servers_subdomain', $e->getMessage());
        }

        $this->assertSame([
            'SELECT subdomain FROM servers WHERE id = :id AND subdomain IS NOT NULL LIMIT 1',
            'SELECT id FROM servers WHERE subdomain = :subdomain LIMIT 1',
            'UPDATE servers SET subdomain = :subdomain WHERE id = :id',
        ], $sqlSequence);
    }

    // --- phlix-hub-once-037: the revert is reachable through a REAL provider -
    //
    // The two Minor-43 pins above drive the revert with a MOCKED provider that
    // is told to throw. That proves DnsAliasManager reacts to a throw, but it
    // cannot prove a filesystem failure PRODUCES one — the exact gap that let
    // file_put_contents()/mkdir() return false, skip the catch, and leave the
    // row pointing at zone data never written. These cases use the real
    // file-backed StaticZoneManager from setUp() and force the underlying
    // syscall to fail with an unwritable directory, so the whole DB-then-DNS
    // path is exercised end to end: throw -> revert -> rethrow -> no orphan.

    /**
     * Mode-bit fixtures do not bind root, so a 0500 dir would let these pass
     * vacuously when run as uid 0 — refuse instead (the estate root-only-skip
     * law, mirroring StaticZoneManagerTest).
     */
    private function skipWhenRoot(string $why): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped($why);
        }
    }

    public function testUnwritableZoneDirRevertsTheRowThroughTheRealProvider(): void
    {
        // Site: ensureZoneDirExists() mkdir. The zones dir does not exist and
        // its parent (tmpDir) refuses the create, so the real provider throws
        // at the very first filesystem step.
        $this->skipWhenRoot('a 0500 parent dir does not refuse mkdir to root');

        $serverId = 'server-real-mkdir-fail';

        /** @var list<string> $sqlSequence */
        $sqlSequence = [];
        $this->db->method('query')
            ->willReturnCallback(function (string $sql) use (&$sqlSequence): array {
                $sqlSequence[] = $sql;
                return [];
            });

        self::assertTrue(chmod($this->tmpDir, 0500), 'tmpDir must refuse the zones/ create');

        try {
            $this->manager->allocateSubdomain($serverId);
            $this->fail('a real unwritable zone dir must surface as a throw, not a phantom success');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Failed to create zone directory', $e->getMessage());
        }

        // The load-bearing claim: the row is reverted, not left claiming an
        // alias whose zone file was never created.
        $this->assertSame([
            'SELECT subdomain FROM servers WHERE id = :id AND subdomain IS NOT NULL LIMIT 1',
            'SELECT id FROM servers WHERE subdomain = :subdomain LIMIT 1',
            'UPDATE servers SET subdomain = :subdomain WHERE id = :id',
            'UPDATE servers SET subdomain = NULL WHERE id = :id',
        ], $sqlSequence);
        $this->assertFileDoesNotExist($this->tmpDir . '/zones/phlix.media.zone');
    }

    public function testUnwritableZoneFileRevertsTheRowThroughTheRealProvider(): void
    {
        // Site: addRecord() file_put_contents. The zones dir EXISTS (mkdir
        // guard passes) but is unwritable, so the provider fails at the write
        // itself — the shape the acceptance names.
        $this->skipWhenRoot('a 0500 zone dir does not refuse writes to root');

        $serverId = 'server-real-write-fail';

        /** @var list<string> $sqlSequence */
        $sqlSequence = [];
        $this->db->method('query')
            ->willReturnCallback(function (string $sql) use (&$sqlSequence): array {
                $sqlSequence[] = $sql;
                return [];
            });

        $zonesDir = $this->tmpDir . '/zones';
        self::assertTrue(mkdir($zonesDir, 0700), 'the zone dir must exist so only the write can fail');
        self::assertTrue(chmod($zonesDir, 0500), 'the zone dir must refuse the record write');

        try {
            $this->manager->allocateSubdomain($serverId);
            $this->fail('a refused zone write must throw so the revert fires');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Failed to write DNS record to zone file', $e->getMessage());
        }

        $this->assertSame([
            'SELECT subdomain FROM servers WHERE id = :id AND subdomain IS NOT NULL LIMIT 1',
            'SELECT id FROM servers WHERE subdomain = :subdomain LIMIT 1',
            'UPDATE servers SET subdomain = :subdomain WHERE id = :id',
            'UPDATE servers SET subdomain = NULL WHERE id = :id',
        ], $sqlSequence);
        $this->assertFileDoesNotExist($zonesDir . '/phlix.media.zone');
    }

    private function recursiveDelete(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        // The phlix-hub-once-037 cases below stage deliberately UNWRITABLE
        // directories (0500) to force the provider failure, and a directory
        // that refuses writes also refuses the unlink of its children. Open the
        // mode on the way down so no forced-failure fixture can leak an
        // unwritable temp into a later suite run.
        @chmod($dir, 0700);

        $files = glob($dir . '/*');
        if ($files === false) {
            $files = [];
        }
        foreach ($files as $file) {
            if (is_dir($file)) {
                $this->recursiveDelete($file);
            } else {
                @chmod($file, 0600);
                // Suppression intentionally avoided: production code
                // removed `@unlink` for shell-safety, and reintroducing
                // the silenced form here would undermine that fix.
                // Ignore the boolean return — best-effort cleanup is
                // fine for a temp dir teardown.
                if (!unlink($file)) {
                    // noop: best-effort temp cleanup
                }
            }
        }
        if (!rmdir($dir)) {
            // noop: best-effort temp cleanup
        }
    }
}
