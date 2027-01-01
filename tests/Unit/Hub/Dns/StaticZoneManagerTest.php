<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Hub\Dns;

use PHPUnit\Framework\TestCase;
use Phlix\Hub\Hub\Dns\StaticZoneManager;
use Phlix\Hub\Tests\Support\DecodedJsonAssertions;

/**
 * Unit tests for {@see StaticZoneManager}.
 *
 * @package Phlix\Hub\Tests\Unit\Hub\Dns
 */
final class StaticZoneManagerTest extends TestCase
{
    use DecodedJsonAssertions;

    private string $tmpDir;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpDir = sys_get_temp_dir() . '/phlix-dns-test-' . uniqid();
        mkdir($this->tmpDir, 0700, true);
    }

    #[\Override]
    protected function tearDown(): void
    {
        parent::tearDown();
        // Perms are restored before anything is unlinked: this file's cases
        // deliberately chmod fixtures 0500/0444/0000 to force write and read
        // failures, and a teardown that cannot descend into a 0500 directory
        // leaks an unwritable temp into every later suite run.
        self::deleteTree($this->tmpDir);
    }

    /**
     * Remove a temp tree, re-opening every directory on the way down so no
     * forced-failure fixture can survive the run.
     */
    private static function deleteTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        @chmod($dir, 0700);

        $children = glob($dir . '/*');
        if ($children === false) {
            $children = [];
        }

        foreach ($children as $child) {
            if (is_dir($child)) {
                self::deleteTree($child);

                continue;
            }

            @chmod($child, 0600);
            if (!unlink($child)) {
                // noop: best-effort temp cleanup
            }
        }

        if (!rmdir($dir)) {
            // noop: best-effort temp cleanup
        }
    }

    /**
     * Mode-bit fixtures (0500 dir, 0444 file, 0000 file) do not bind root, so
     * every case below that stages one refuses to run as root rather than
     * passing vacuously — the estate's root-only-skip law.
     */
    private function skipWhenRoot(string $why): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped($why);
        }
    }

    public function testAddRecordCreatesZoneFile(): void
    {
        $manager = new StaticZoneManager($this->tmpDir);

        $manager->addRecord('phlix.media', 'abc123', 'A', '192.0.2.1');

        $zoneFile = $this->tmpDir . '/phlix.media.zone';
        self::assertFileExists($zoneFile);
        self::assertStringContainsString('abc123.phlix.media', self::stringNode(file_get_contents($zoneFile)));
    }

    public function testAddRecordDoesNotDuplicateSameRecord(): void
    {
        $manager = new StaticZoneManager($this->tmpDir);

        $manager->addRecord('phlix.media', 'abc123', 'A', '192.0.2.1');
        $manager->addRecord('phlix.media', 'abc123', 'A', '192.0.2.1');

        $zoneFile = $this->tmpDir . '/phlix.media.zone';
        $content = self::stringNode(file_get_contents($zoneFile));
        self::assertSame(1, substr_count($content, 'abc123.phlix.media'));
    }

    public function testAddRecordHandlesDifferentRecordTypes(): void
    {
        $manager = new StaticZoneManager($this->tmpDir);

        $manager->addRecord('phlix.media', 'abc123', 'A', '192.0.2.1');
        $manager->addRecord('phlix.media', 'abc123', 'AAAA', '2001:db8::1');
        $manager->addRecord('phlix.media', 'abc123', 'TXT', '"v=spf1 include:_spf.example.com ~all"');

        $zoneFile = $this->tmpDir . '/phlix.media.zone';
        $content = self::stringNode(file_get_contents($zoneFile));
        self::assertStringContainsString('IN A 192.0.2.1', $content);
        self::assertStringContainsString('IN AAAA 2001:db8::1', $content);
        self::assertStringContainsString('IN TXT', $content);
    }

    public function testAddRecordThrowsOnInvalidLabel(): void
    {
        $manager = new StaticZoneManager($this->tmpDir);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('DNS label must be 1–63 characters');

        // Empty label
        $manager->addRecord('phlix.media', '', 'A', '192.0.2.1');
    }

    public function testAddRecordThrowsOnLabelTooLong(): void
    {
        $manager = new StaticZoneManager($this->tmpDir);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('DNS label must be 1–63 characters');

        // 64 character label
        $longLabel = str_repeat('a', 64);
        $manager->addRecord('phlix.media', $longLabel, 'A', '192.0.2.1');
    }

    public function testAddRecordThrowsOnLabelWithInvalidCharacters(): void
    {
        $manager = new StaticZoneManager($this->tmpDir);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('DNS label contains invalid characters');

        $manager->addRecord('phlix.media', 'has_underscore', 'A', '192.0.2.1');
    }

    public function testAddRecordThrowsOnLabelStartingWithHyphen(): void
    {
        $manager = new StaticZoneManager($this->tmpDir);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('starts/ends with a hyphen');

        $manager->addRecord('phlix.media', '-starts', 'A', '192.0.2.1');
    }

    public function testAddRecordThrowsOnLabelEndingWithHyphen(): void
    {
        $manager = new StaticZoneManager($this->tmpDir);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('starts/ends with a hyphen');

        $manager->addRecord('phlix.media', 'ends-', 'A', '192.0.2.1');
    }

    public function testAddRecordThrowsOnInvalidRecordType(): void
    {
        $manager = new StaticZoneManager($this->tmpDir);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('not a recognised standard type');

        $manager->addRecord('phlix.media', 'abc123', 'INVALID', 'value');
    }

    public function testAddRecordThrowsOnEmptyRecordType(): void
    {
        $manager = new StaticZoneManager($this->tmpDir);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('must be 1–10 characters');

        $manager->addRecord('phlix.media', 'abc123', '', 'value');
    }

    public function testAddRecordThrowsOnRecordTypeTooLong(): void
    {
        $manager = new StaticZoneManager($this->tmpDir);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('must be 1–10 characters');

        $manager->addRecord('phlix.media', 'abc123', '12345678901', 'value');
    }

    public function testAddRecordThrowsOnValueWithNewline(): void
    {
        $manager = new StaticZoneManager($this->tmpDir);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('must not contain newline characters');

        $manager->addRecord('phlix.media', 'abc123', 'TXT', "value\nwith\nnewlines");
    }

    public function testAddRecordThrowsOnValueWithCarriageReturn(): void
    {
        $manager = new StaticZoneManager($this->tmpDir);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('must not contain newline characters');

        $manager->addRecord('phlix.media', 'abc123', 'TXT', "value\rwith\rnewlines");
    }

    public function testRemoveRecordDeletesMatchingLine(): void
    {
        $manager = new StaticZoneManager($this->tmpDir);

        $manager->addRecord('phlix.media', 'abc123', 'A', '192.0.2.1');
        $manager->removeRecord('phlix.media', 'abc123', 'A');

        $zoneFile = $this->tmpDir . '/phlix.media.zone';
        self::assertStringNotContainsString('abc123.phlix.media', self::stringNode(file_get_contents($zoneFile)));
    }

    public function testRemoveRecordHandlesNonExistentZone(): void
    {
        $manager = new StaticZoneManager($this->tmpDir);

        // Should not throw and should not create any file
        $manager->removeRecord('nonexistent.media', 'abc123', 'A');
        self::assertFalse(file_exists($this->tmpDir . '/nonexistent.media.zone'));
    }

    public function testRemoveRecordHandlesNonExistentRecord(): void
    {
        $manager = new StaticZoneManager($this->tmpDir);

        $manager->addRecord('phlix.media', 'abc123', 'A', '192.0.2.1');
        // Should not throw and should leave the existing record untouched
        $manager->removeRecord('phlix.media', 'nonexistent', 'A');
        self::assertStringContainsString(
            'abc123.phlix.media',
            self::stringNode(file_get_contents($this->tmpDir . '/phlix.media.zone')),
        );
    }

    public function testUpdateSoaUpdatesSerialInExistingZone(): void
    {
        $zoneFile = $this->tmpDir . '/phlix.media.zone';
        $initialContent = <<<ZONE
@ 300 IN SOA ns1.example.com. admin.example.com. 2026010101 3600 900 604800 86400
@ 300 IN NS ns1.example.com.
ZONE;
        file_put_contents($zoneFile, $initialContent);

        $manager = new StaticZoneManager($this->tmpDir);
        $manager->updateSoa('phlix.media');

        $content = self::stringNode(file_get_contents($zoneFile));
        self::assertStringContainsString('IN SOA', $content);
        // The serial should have been updated. updateSoa() stamps
        // date('YmdHis'), so this assertion must not name a year: hardcoding
        // '2026' reddened the whole hub suite at midnight on 2027-01-01 with
        // no code change — the same code was green in the pre-midnight
        // baseline log and red in the post-midnight after log. A 14-digit
        // serial in the SOA slot proves the seeded 10-digit value was
        // replaced (an untouched seed cannot match: it is followed by a
        // space), and the trailing numbers prove nothing else moved.
        self::assertMatchesRegularExpression(
            '/IN SOA ns1\.example\.com\. admin\.example\.com\. \d{14} 3600 900 604800 86400/',
            $content,
            'the refresh must replace the seeded serial with a clock stamp and leave the rest of the SOA line intact'
        );
    }

    public function testUpdateSoaHandlesNonExistentZone(): void
    {
        $manager = new StaticZoneManager($this->tmpDir);

        // Should not throw and should not create any file
        $manager->updateSoa('nonexistent.media');
        self::assertFalse(file_exists($this->tmpDir . '/nonexistent.media.zone'));
    }

    public function testUpdateSoaHandlesZoneWithoutSoa(): void
    {
        $zoneFile = $this->tmpDir . '/phlix.media.zone';
        file_put_contents($zoneFile, "@ 300 IN NS ns1.example.com.\n");

        $manager = new StaticZoneManager($this->tmpDir);
        $manager->updateSoa('phlix.media');

        // Should not throw, just leave content unchanged
        self::assertStringContainsString('NS', self::stringNode(file_get_contents($zoneFile)));
    }

    // --- phlix-hub-once-037: the write law — every filesystem site throws ----
    //
    // DnsAliasManager::allocateSubdomain() reverts its DB row from a `catch`
    // only. A filesystem failure that returns instead of throwing therefore
    // leaves `servers.subdomain` pointing at zone data that was never written,
    // permanently (the existing-subdomain short-circuit makes it unretryable).
    // Each case below forces ONE site to fail and pins the throw by message, so
    // the mutation law can attribute a conviction to each site individually.

    /**
     * Site: ensureZoneDirExists() mkdir. The zone directory does not exist and
     * its parent refuses the create.
     */
    public function testAddRecordThrowsWhenTheZoneDirectoryCannotBeCreated(): void
    {
        $this->skipWhenRoot('a 0500 parent dir does not refuse mkdir to root');

        $parent = $this->tmpDir . '/locked';
        self::assertTrue(mkdir($parent, 0700), 'the unwritable parent must be creatable');
        self::assertTrue(chmod($parent, 0500), 'the parent must be made unwritable');

        $manager = new StaticZoneManager($parent . '/zones');

        try {
            $manager->addRecord('phlix.media', 'abc123', 'A', '192.0.2.1');
            self::fail('a refused mkdir must throw so the caller-side revert can fire');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Failed to create zone directory', $e->getMessage());
        }

        self::assertFalse(is_dir($parent . '/zones'), 'no half-created zone dir may survive the failure');
    }

    /**
     * Site: addRecord() file_put_contents. The zone directory exists but is
     * unwritable, so the mkdir guard passes and the write itself is what fails.
     */
    public function testAddRecordThrowsWhenTheZoneFileCannotBeWritten(): void
    {
        $this->skipWhenRoot('a 0500 zone dir does not refuse writes to root');

        $zoneDir = $this->tmpDir . '/zones';
        self::assertTrue(mkdir($zoneDir, 0700));
        self::assertTrue(chmod($zoneDir, 0500));

        $manager = new StaticZoneManager($zoneDir);

        try {
            $manager->addRecord('phlix.media', 'abc123', 'A', '192.0.2.1');
            self::fail('a refused zone write must throw, never return normally');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Failed to write DNS record to zone file', $e->getMessage());
        }

        self::assertFileDoesNotExist($zoneDir . '/phlix.media.zone');
    }

    /**
     * Site: addRecord() file_get_contents of the existing zone. The write would
     * have succeeded, so an unreadable existing file is a distinct fault — and
     * the one the old `(string)` cast turned into "append to empty content",
     * silently truncating the whole zone down to the single new line.
     */
    public function testAddRecordThrowsWhenTheExistingZoneFileCannotBeRead(): void
    {
        $this->skipWhenRoot('a 0000 file is readable to root, so the fixture would not fail');

        $zoneFile = $this->tmpDir . '/phlix.media.zone';
        $original = "abc123.phlix.media. 300 IN A 192.0.2.1\n";
        self::assertNotFalse(file_put_contents($zoneFile, $original));
        self::assertTrue(chmod($zoneFile, 0000));

        $manager = new StaticZoneManager($this->tmpDir);

        try {
            $manager->addRecord('phlix.media', 'other', 'A', '192.0.2.2');
            self::fail('an unreadable zone must throw instead of being rewritten from empty');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Failed to read existing zone file', $e->getMessage());
        }

        chmod($zoneFile, 0600);
        self::assertSame(
            $original,
            (string) file_get_contents($zoneFile),
            'the untouched zone must still hold its original single record',
        );
    }

    /**
     * Site: removeRecord() file_get_contents.
     */
    public function testRemoveRecordThrowsWhenTheZoneFileCannotBeRead(): void
    {
        $this->skipWhenRoot('a 0000 file is readable to root, so the fixture would not fail');

        $zoneFile = $this->tmpDir . '/phlix.media.zone';
        self::assertNotFalse(file_put_contents($zoneFile, "abc123.phlix.media. 300 IN A 192.0.2.1\n"));
        self::assertTrue(chmod($zoneFile, 0000));

        $manager = new StaticZoneManager($this->tmpDir);

        try {
            $manager->removeRecord('phlix.media', 'abc123', 'A');
            self::fail('a revoke that cannot read its zone must not report success');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Failed to read zone file to remove a record', $e->getMessage());
        }

        chmod($zoneFile, 0600);
        self::assertStringContainsString(
            'abc123.phlix.media',
            (string) file_get_contents($zoneFile),
            'the record stays in place when the read failed — the caller sees the throw',
        );
    }

    /**
     * Site: removeRecord() preg_replace === null. A PCRE backtrack-limit failure
     * is NOT "no match": the old `if ($newContent !== null)` routed it straight
     * to a silent return, so the revoke reported success with the record still
     * in the zone.
     */
    public function testRemoveRecordThrowsWhenThePatternEngineFails(): void
    {
        $zoneFile = $this->tmpDir . '/phlix.media.zone';
        $content = '';
        for ($i = 0; $i < 400; $i++) {
            $content .= 'abc123.phlix.media. 300 IN A 192.0.2.1' . "\n";
        }
        self::assertNotFalse(file_put_contents($zoneFile, $content));

        $manager = new StaticZoneManager($this->tmpDir);

        $previous = ini_set('pcre.backtrack_limit', '1');
        try {
            $manager->removeRecord('phlix.media', 'abc123', 'A');
            self::fail('a PCRE failure must throw instead of skipping the rewrite');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Failed to pattern-match zone file while removing', $e->getMessage());
        } finally {
            ini_set('pcre.backtrack_limit', (string) $previous);
        }

        self::assertStringContainsString(
            'abc123.phlix.media',
            (string) file_get_contents($zoneFile),
            'the zone is left intact and the caller was told — never silently unchanged',
        );
    }

    /**
     * Site: removeRecord() file_put_contents. The file is readable but not
     * writable, so only the rewrite can fail.
     */
    public function testRemoveRecordThrowsWhenTheZoneFileCannotBeWritten(): void
    {
        $this->skipWhenRoot('a 0444 file is writable to root, so the fixture would not fail');

        $zoneFile = $this->tmpDir . '/phlix.media.zone';
        $original = "abc123.phlix.media. 300 IN A 192.0.2.1\n";
        self::assertNotFalse(file_put_contents($zoneFile, $original));
        self::assertTrue(chmod($zoneFile, 0444));

        $manager = new StaticZoneManager($this->tmpDir);

        try {
            $manager->removeRecord('phlix.media', 'abc123', 'A');
            self::fail('a refused rewrite must throw, not return as if the record were gone');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Failed to write zone file after removing a record', $e->getMessage());
        }

        chmod($zoneFile, 0600);
        self::assertSame($original, (string) file_get_contents($zoneFile));
    }

    /**
     * Site: updateSoa() file_get_contents.
     */
    public function testUpdateSoaThrowsWhenTheZoneFileCannotBeRead(): void
    {
        $this->skipWhenRoot('a 0000 file is readable to root, so the fixture would not fail');

        $zoneFile = $this->tmpDir . '/phlix.media.zone';
        self::assertNotFalse(file_put_contents(
            $zoneFile,
            "@ 300 IN SOA ns1.example.com. admin.example.com. 2026010101 3600 900 604800 86400\n",
        ));
        self::assertTrue(chmod($zoneFile, 0000));

        $manager = new StaticZoneManager($this->tmpDir);

        try {
            $manager->updateSoa('phlix.media');
            self::fail('an unreadable SOA zone must throw, not no-op');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Failed to read zone file to refresh its SOA', $e->getMessage());
        }

        chmod($zoneFile, 0600);
    }

    /**
     * Site: updateSoa() preg_match === false. `false` (PCRE failure) and `0`
     * (no SOA line) both fell through the old truthy test into a silent return;
     * this pins the `false` arm and the next case pins that `0` stays a no-op.
     */
    public function testUpdateSoaThrowsWhenThePatternEngineFails(): void
    {
        $zoneFile = $this->tmpDir . '/phlix.media.zone';
        $content = "@ 300 IN SOA ns1.example.com. admin.example.com. 2026010101 3600 900 604800 86400\n";
        for ($i = 0; $i < 400; $i++) {
            $content .= 'abc123.phlix.media. 300 IN A 192.0.2.1' . "\n";
        }
        self::assertNotFalse(file_put_contents($zoneFile, $content));

        $manager = new StaticZoneManager($this->tmpDir);

        $previous = ini_set('pcre.backtrack_limit', '1');
        try {
            $manager->updateSoa('phlix.media');
            self::fail('a PCRE failure must throw instead of skipping the serial refresh');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Failed to pattern-match zone file while refreshing', $e->getMessage());
        } finally {
            ini_set('pcre.backtrack_limit', (string) $previous);
        }

        self::assertStringContainsString(
            '2026010101',
            (string) file_get_contents($zoneFile),
            'the serial is untouched — and the caller was told, instead of believing it refreshed',
        );
    }

    /**
     * Site: updateSoa() file_put_contents.
     */
    public function testUpdateSoaThrowsWhenTheZoneFileCannotBeWritten(): void
    {
        $this->skipWhenRoot('a 0444 file is writable to root, so the fixture would not fail');

        $zoneFile = $this->tmpDir . '/phlix.media.zone';
        $original = "@ 300 IN SOA ns1.example.com. admin.example.com. 2026010101 3600 900 604800 86400\n";
        self::assertNotFalse(file_put_contents($zoneFile, $original));
        self::assertTrue(chmod($zoneFile, 0444));

        $manager = new StaticZoneManager($this->tmpDir);

        try {
            $manager->updateSoa('phlix.media');
            self::fail('a refused SOA write must throw so the allocation reverts');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Failed to write zone file after refreshing its SOA', $e->getMessage());
        }

        chmod($zoneFile, 0600);
        self::assertSame($original, (string) file_get_contents($zoneFile));
    }

    /**
     * The census the seat asks for: not one filesystem native in this class may
     * discard its result. Comments are stripped first so the docblock's own
     * mentions of the natives cannot satisfy (or mask) the count — the point is
     * that every CALL SITE is `@`-suppressed (failOnWarning="true" would turn an
     * unsuppressed warning into a test failure) and every one is checked.
     */
    public function testEveryFilesystemCallSiteIsSuppressedAndChecked(): void
    {
        $src = php_strip_whitespace(__DIR__ . '/../../../../src/Hub/Dns/StaticZoneManager.php');
        self::assertNotFalse($src, 'the class under test must be readable for the census');

        foreach (['file_put_contents', 'file_get_contents', 'mkdir'] as $native) {
            $calls = preg_match_all('/' . $native . '\s*\(/', $src);
            self::assertNotFalse($calls);
            self::assertGreaterThan(0, $calls, $native . ' must still be used at all');

            $suppressed = preg_match_all('/@' . $native . '\s*\(/', $src);
            self::assertNotFalse($suppressed);
            self::assertSame(
                $calls,
                $suppressed,
                $native . ' is called ' . $calls . ' time(s) but only ' . $suppressed
                . ' are @-suppressed: an unchecked-or-loud filesystem result is exactly the '
                . 'swallowed-failure class phlix-hub-once-037 closes',
            );
        }

        // 3 writes + 3 reads + 1 mkdir, each paired with a `=== false` throw.
        $falseGuards = preg_match_all('/===\s*false/', $src);
        self::assertNotFalse($falseGuards);
        self::assertGreaterThanOrEqual(7, $falseGuards, 'every native needs its own throw arm');

        // Both PCRE sites report failure as null/false and must name the engine.
        $pcreReports = preg_match_all('/preg_last_error_msg\(\)/', $src);
        self::assertNotFalse($pcreReports);
        self::assertSame(2, $pcreReports, 'preg_replace and preg_match each need a PCRE-failure throw');
    }
}
