<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Hub;

use Phlix\Hub\Hub\Ed25519KeyManager;
use Phlix\Hub\Tests\Support\DecodedJsonAssertions;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Unit tests for {@see Ed25519KeyManager}.
 *
 * @package Phlix\Hub\Tests\Unit\Hub
 */
final class Ed25519KeyManagerTest extends TestCase
{
    use DecodedJsonAssertions;

    private string $tmpDir;
    private string $keyPath;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpDir = sys_get_temp_dir() . '/phlix-hub-test-' . uniqid();
        mkdir($this->tmpDir, 0700, true);
        $this->keyPath = $this->tmpDir . '/test-signing-key.pem';
    }

    #[\Override]
    protected function tearDown(): void
    {
        parent::tearDown();
        foreach (glob($this->tmpDir . '/*') ?: [] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        if (is_dir($this->tmpDir)) {
            rmdir($this->tmpDir);
        }
    }

    public function testGeneratesKeyPairOnFirstCall(): void
    {
        $manager = new Ed25519KeyManager($this->keyPath);
        $pair = $manager->getOrCreateKeyPair();

        self::assertArrayHasKey('private', $pair);
        self::assertArrayHasKey('public', $pair);
        self::assertSame(64, strlen($pair['private']));
        self::assertSame(32, strlen($pair['public']));
    }

    public function testLoadsExistingKeyOnSubsequentCalls(): void
    {
        $manager1 = new Ed25519KeyManager($this->keyPath);
        $pair1 = $manager1->getOrCreateKeyPair();

        $manager2 = new Ed25519KeyManager($this->keyPath);
        $pair2 = $manager2->getOrCreateKeyPair();

        self::assertSame($pair1['private'], $pair2['private']);
        self::assertSame($pair1['public'], $pair2['public']);
    }

    public function testGetPublicKeyJwkReturnsValidStructure(): void
    {
        $manager = new Ed25519KeyManager($this->keyPath);
        $jwk = $manager->getPublicKeyJwk();

        self::assertSame('OKP', $jwk['kty']);
        self::assertSame('Ed25519', $jwk['crv']);
        self::assertSame(32, strlen(base64_decode(strtr(self::stringNode($jwk['x']), '-_', '+/'))));
        self::assertSame('sig', $jwk['use']);
        self::assertSame('EdDSA', $jwk['alg']);
        self::assertNotEmpty($jwk['kid']);
    }

    public function testGetKidReturnsNonEmptyString(): void
    {
        $manager = new Ed25519KeyManager($this->keyPath);
        self::assertNotEmpty($manager->getKid());
    }

    public function testRotateGeneratesNewKey(): void
    {
        $manager = new Ed25519KeyManager($this->keyPath);
        $pair1 = $manager->getOrCreateKeyPair();

        $manager->rotate();
        $pair2 = $manager->getOrCreateKeyPair();

        self::assertNotSame($pair1['private'], $pair2['private']);
        self::assertNotSame($pair1['public'], $pair2['public']);
    }

    public function testKeyFileHasCorrectPermissions(): void
    {
        $manager = new Ed25519KeyManager($this->keyPath);
        $manager->getOrCreateKeyPair();

        $perms = fileperms($this->keyPath) & 0777;
        self::assertSame(0600, $perms);
    }

    /**
     * Minor 36 — a RESTORED/rotated-in key may land world-readable from outside
     * this class. Adoption stays permissive (the documented recovery path must
     * not brick), but it must announce itself: the private half readable by
     * any local user forges every enrollment JWT and federation proof.
     */
    public function testLooseModeKeyFileLoudlyWarnsOnAdoption(): void
    {
        (new Ed25519KeyManager($this->keyPath))->getOrCreateKeyPair();
        chmod($this->keyPath, 0644);

        $logFile = $this->tmpDir . '/error_log.capture';
        $previous = ini_set('error_log', $logFile);
        try {
            (new Ed25519KeyManager($this->keyPath))->getOrCreateKeyPair();
        } finally {
            ini_set('error_log', (string) $previous);
        }

        $logged = (string) file_get_contents($logFile);
        self::assertStringContainsString('SECURITY: Ed25519 signing key', $logged);
        self::assertStringContainsString('mode 644', $logged);
        self::assertStringContainsString($this->keyPath, $logged);
    }

    public function testStrictModeKeyFileLogsNoSecurityWarning(): void
    {
        (new Ed25519KeyManager($this->keyPath))->getOrCreateKeyPair();

        $logFile = $this->tmpDir . '/error_log.capture';
        $previous = ini_set('error_log', $logFile);
        try {
            (new Ed25519KeyManager($this->keyPath))->getOrCreateKeyPair();
        } finally {
            ini_set('error_log', (string) $previous);
        }

        // A clean 0600 adoption writes nothing at all — the capture file is
        // then never created; absence IS the assertion.
        $logged = is_file($logFile) ? (string) file_get_contents($logFile) : '';
        self::assertStringNotContainsString('SECURITY: Ed25519 signing key', $logged);
    }

    /**
     * S7: a never-rotated manager exposes exactly one active key (and one JWK)
     * and no previous-key sidecar — the single-key path is unchanged.
     */
    public function testSingleKeyManagerExposesOnlyCurrentKey(): void
    {
        $manager = new Ed25519KeyManager($this->keyPath);
        $manager->getOrCreateKeyPair();

        self::assertCount(1, $manager->getActivePublicKeys());
        self::assertCount(1, $manager->getPublicKeyJwks());
        self::assertFalse(
            is_file($this->keyPath . '.previous.json'),
            'never-rotated manager must not create a previous-key sidecar',
        );
    }

    /**
     * S7: during the overlap window the rotated-out key is still active for
     * verification AND published in the JWKS alongside the new current key.
     */
    public function testRotateRetainsPreviousKeyDuringOverlap(): void
    {
        $now = 1_000_000;
        $manager = new Ed25519KeyManager($this->keyPath, static fn (): int => $now);
        $oldPublic = $manager->getOrCreateKeyPair()['public'];
        $oldKid = $manager->getKid();

        $manager->rotate();
        $newKid = $manager->getKid();

        self::assertNotSame($oldKid, $newKid);

        // Previous key resolvable for verification.
        self::assertSame($oldPublic, $manager->getPublicKeyForKid($oldKid));
        self::assertNotNull($manager->getPublicKeyForKid($newKid));

        // Both kids present in active keys + JWKS.
        $activeKids = array_map(static fn (array $k): string => $k['kid'], $manager->getActivePublicKeys());
        self::assertEqualsCanonicalizing([$newKid, $oldKid], $activeKids);

        $jwkKids = array_map(static fn (array $k): string => self::stringNode($k['kid']), $manager->getPublicKeyJwks());
        self::assertEqualsCanonicalizing([$newKid, $oldKid], $jwkKids);

        // The current key is always first / listed.
        self::assertContains($newKid, $jwkKids);
    }

    /**
     * S7: once the overlap window lapses the previous key is dropped — gone from
     * active keys, the JWKS, and unresolvable by kid. The sidecar is NOT pruned
     * on the hot path (no unlink during verification) — it is left on disk and
     * can be cleaned up via {@see Ed25519KeyManager::purgeExpiredPreviousKey()}.
     */
    public function testPreviousKeyDroppedAfterOverlapExpiry(): void
    {
        $now = 2_000_000;
        $clock = static function () use (&$now): int {
            return $now;
        };
        $manager = new Ed25519KeyManager($this->keyPath, $clock);
        $manager->getOrCreateKeyPair();
        $oldKid = $manager->getKid();

        $manager->rotate();
        $newKid = $manager->getKid();

        // Still inside the window.
        self::assertNotNull($manager->getPublicKeyForKid($oldKid));

        // Advance past the 24h overlap window.
        $now += Ed25519KeyManager::OVERLAP_TTL_SECONDS + 1;

        self::assertNull($manager->getPublicKeyForKid($oldKid), 'previous kid must be rejected after overlap');
        self::assertNotNull($manager->getPublicKeyForKid($newKid), 'current kid must still resolve');

        $activeKids = array_map(static fn (array $k): string => $k['kid'], $manager->getActivePublicKeys());
        self::assertSame([$newKid], $activeKids);
        self::assertCount(1, $manager->getPublicKeyJwks());

        // Sidecar is NOT deleted on the verification path (no I/O on hot path).
        self::assertTrue(
            is_file($this->keyPath . '.previous.json'),
            'expired previous-key sidecar must NOT be pruned on verification path — use purgeExpiredPreviousKey()',
        );
    }

    /**
     * S7: {@see Ed25519KeyManager::purgeExpiredPreviousKey()} removes the sidecar
     * when the overlap window has lapsed.
     */
    public function testPurgeExpiredPreviousKeyRemovesSidecar(): void
    {
        $now = 2_000_000;
        $clock = static function () use (&$now): int {
            return $now;
        };
        $manager = new Ed25519KeyManager($this->keyPath, $clock);
        $manager->getOrCreateKeyPair();
        $oldKid = $manager->getKid();
        $manager->rotate();
        $newKid = $manager->getKid();

        // Advance past the 24h overlap window.
        $now += Ed25519KeyManager::OVERLAP_TTL_SECONDS + 1;

        // Before purge: old kid not served but file still exists.
        self::assertNull($manager->getPublicKeyForKid($oldKid), 'previous kid must not be served after expiry');
        self::assertNotNull($manager->getPublicKeyForKid($newKid), 'current kid must still be served');
        self::assertTrue(is_file($this->keyPath . '.previous.json'));

        // Purge removes the sidecar.
        $manager->purgeExpiredPreviousKey();
        self::assertFalse(
            is_file($this->keyPath . '.previous.json'),
            'purgeExpiredPreviousKey() must remove the expired sidecar',
        );
    }

    /**
     * S7: the retained previous key survives a process restart (a fresh manager
     * loading the same key file + sidecar still honours the overlap window).
     */
    public function testPreviousKeySurvivesManagerReloadDuringOverlap(): void
    {
        $now = 3_000_000;
        $manager = new Ed25519KeyManager($this->keyPath, static fn (): int => $now);
        $manager->getOrCreateKeyPair();
        $oldKid = $manager->getKid();
        $manager->rotate();
        $newKid = $manager->getKid();

        // Simulate a restart: new manager, same files, same wall clock.
        $reloaded = new Ed25519KeyManager($this->keyPath, static fn (): int => $now);

        self::assertSame($newKid, $reloaded->getKid(), 'current kid stable across reload');
        self::assertNotNull($reloaded->getPublicKeyForKid($oldKid), 'previous kid still valid after reload');
        self::assertCount(2, $reloaded->getActivePublicKeys());

        // A reload AFTER the window must drop the previous key.
        $afterExpiry = $now + Ed25519KeyManager::OVERLAP_TTL_SECONDS + 1;
        $expired = new Ed25519KeyManager($this->keyPath, static fn (): int => $afterExpiry);
        self::assertNull($expired->getPublicKeyForKid($oldKid));
        self::assertCount(1, $expired->getActivePublicKeys());
    }

    /**
     * Sign-seam differential pins (S2 cure, srv ee9f1c4c WebAuthn-parity
     * precedent): stored key files reach the parser with ZERO upstream
     * validation and their secrets feed every federation sign, so accept/
     * reject semantics here ARE signing security. These cases pin the legacy
     * hub dialect byte-for-byte against the shared kernel's differing posture
     * (oversized bodies fail loud — the kernel would truncate; marker-less
     * files load — the kernel would reject) while the additive modern writer
     * dialect keeps round-tripping.
     */
    public function testSignSeamDifferentialOversizedLegacyBodyFailsLoud(): void
    {
        // 65-byte decoded body in a marked standard-base64 file: the
        // pre-delegation parser threw 'Ed25519 private key must be exactly 64
        // bytes.'; the delegated one silently truncated to the first 64 bytes
        // (kernel `strlen >= 64` posture) and let a corrupted key sign anyway.
        $oversized = base64_encode(str_repeat('A', 65));
        file_put_contents(
            $this->keyPath,
            "-----BEGIN ED25519 PRIVATE KEY-----\n{$oversized}\n-----END ED25519 PRIVATE KEY-----\n",
        );
        chmod($this->keyPath, 0600);

        $manager = new Ed25519KeyManager($this->keyPath);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Ed25519 private key must be exactly 64 bytes.');
        $manager->getOrCreateKeyPair();
    }

    public function testSignSeamDifferentialMarkerLessLegacyBodyStillLoads(): void
    {
        // The historical parser never required the PEM markers; the kernel's
        // native arm does, so a kernel-only delegation REJECTED files the hub
        // had always accepted. Legacy parity = these keep loading intact.
        $keyPair = sodium_crypto_sign_keypair();
        $secret = substr($keyPair, 0, 64);
        file_put_contents($this->keyPath, base64_encode($secret));
        chmod($this->keyPath, 0600);

        $pair = (new Ed25519KeyManager($this->keyPath))->getOrCreateKeyPair();

        self::assertSame($secret, $pair['private']);
        self::assertSame(substr($secret, 32), $pair['public']);
    }

    /**
     * H1 differential (S2-KEYFILE-r1 MAJOR): a standard-base64 body corrupted
     * to contain a `-` at mid-body still carries the `==` padding of the
     * 88-char standard shape — legacy threw ('must be exactly 64 bytes', its
     * strict decode rejects the url char) while the character-only detector
     * routed it to the kernel, which strtr-mapped the char and silently signed
     * with a WRONG secret. Grammar routing must restore the loud reject.
     */
    public function testSignSeamDifferentialStandardBodyWithUrlCharFailsLoud(): void
    {
        $body = base64_encode(random_bytes(\SODIUM_CRYPTO_SIGN_SECRETKEYBYTES));
        self::assertStringContainsString('=', $body, 'standard shape carries padding');
        $body = substr($body, 0, 10) . '-' . substr($body, 11);
        $pem = "-----BEGIN ED25519 PRIVATE KEY-----\n" . $body . "\n-----END ED25519 PRIVATE KEY-----\n";

        file_put_contents($this->keyPath, $pem);
        chmod($this->keyPath, 0600);
        $manager = new Ed25519KeyManager($this->keyPath);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Ed25519 private key must be exactly 64 bytes.');
        $manager->getKid();
    }

    /**
     * L6 differential (S2-KEYFILE-r1): trailing junk after the END marker
     * containing a `-`. Legacy kept the junk in its body view and threw on the
     * strict decode; the kernel's regex captures only between markers and
     * silently accepted. Same legacy message expected.
     */
    public function testSignSeamDifferentialJunkAfterEndWithUrlCharFailsLoud(): void
    {
        $body = base64_encode(random_bytes(\SODIUM_CRYPTO_SIGN_SECRETKEYBYTES));
        $pem = "-----BEGIN ED25519 PRIVATE KEY-----\n" . $body
            . "\n-----END ED25519 PRIVATE KEY-----\n" . "corrupt-tail\n";

        file_put_contents($this->keyPath, $pem);
        chmod($this->keyPath, 0600);
        $manager = new Ed25519KeyManager($this->keyPath);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Ed25519 private key must be exactly 64 bytes.');
        $manager->getKid();
    }

    /**
     * Characterization pin for the IRREDUCIBLE residual (MINOR-1, known debt):
     * a corruption landing on EXACTLY the kernel grammar — 86-char unpadded
     * base64url, the writer's exact output shape — is by construction
     * indistinguishable from a key this writer minted, so it loads silently
     * with whatever secret it decodes to. Pinned so the class is documented
     * behavior, not an accident; the loud-fail cure (seed/public consistency
     * check at load via sodium_crypto_sign_seed_keypair round-trip) is banked
     * for the v0.57 charter.
     */
    public function testSignSeamDifferentialGrammarLookalikeIsKnownDebt(): void
    {
        // A secret whose url-encoding actually contains a url-only char, in
        // the writer's exact 64-fold shape.
        $raw = null;
        $url = null;
        foreach (range(0, 255) as $b0) {
            $candidate = chr($b0) . str_repeat("\x00", 63);
            $encoded = rtrim(strtr(base64_encode($candidate), '+/', '-_'), '=');
            if (strpbrk($encoded, '-_') !== false && strlen($encoded) === 86) {
                $raw = $candidate;
                $url = $encoded;
                break;
            }
        }
        self::assertNotNull($raw, 'testbed premise: a url-char-bearing key must exist');

        $pem = "-----BEGIN ED25519 PRIVATE KEY-----\n"
            . substr($url, 0, 64) . "\n" . substr($url, 64)
            . "\n-----END ED25519 PRIVATE KEY-----\n";

        file_put_contents($this->keyPath, $pem);
        chmod($this->keyPath, 0600);
        $manager = new Ed25519KeyManager($this->keyPath);
        $jwk = $manager->getPublicKeyJwk();

        self::assertSame(
            rtrim(strtr(base64_encode(substr($raw, 32, 32)), '+/', '-_'), '='),
            $jwk['x'],
            'debt: grammar-lookalike loads its decoded secret silently (v0.57 consistency check closes this)',
        );
    }

    public function testSignSeamDifferentialKernelFoldedWriterFileRoundTrips(): void
    {
        // Additive modern arm (banked v0.57 modernization): the file THIS
        // writer emits is kernel-folded base64url — the legacy arm cannot read
        // it, so the modern discriminator must keep catching it or fresh
        // installs break on the first reload.
        $first = new Ed25519KeyManager($this->keyPath);
        $kid = $first->getKid();

        $reloaded = new Ed25519KeyManager($this->keyPath);

        self::assertSame($kid, $reloaded->getKid(), 'writer-emitted file reloads via the modern arm');
        self::assertStringNotContainsString("\n\n", (string) file_get_contents($this->keyPath));
    }

    /**
     * phlix-hub-tunnel-022 — a group/world-readable private PEM that this uid
     * owns must be REPAIRED to 0600 on adoption, not merely warned about: the
     * warning told the operator to run chmod, but the fix is one syscall when
     * we hold the ownership.
     */
    public function testLooseModeKeyFileIsRepairedWhenUidMatches(): void
    {
        (new Ed25519KeyManager($this->keyPath))->getOrCreateKeyPair();
        chmod($this->keyPath, 0644);

        $logFile = $this->tmpDir . '/error_log.capture';
        $previous = ini_set('error_log', $logFile);
        try {
            (new Ed25519KeyManager($this->keyPath))->getOrCreateKeyPair();
        } finally {
            ini_set('error_log', (string) $previous);
        }

        $logged = (string) file_get_contents($logFile);
        self::assertStringContainsString('SECURITY: Ed25519 signing key', $logged);
        self::assertStringContainsString('mode 644', $logged);
        self::assertSame(
            0600,
            fileperms($this->keyPath) & 0777,
            'owner-uid match must repair the adopted key file to 0600 in place'
        );
    }

    /**
     * HUB_STRICT_KEY_FILE_MODE is the zero-tolerance ADD-ON, not a downgrade:
     * a loose key we can secure must still be secured and adopted (refusing a
     * repairable key would brick the documented recovery path for no gain).
     */
    public function testStrictKeyFileModeStillRepairsOwnedLooseKey(): void
    {
        (new Ed25519KeyManager($this->keyPath))->getOrCreateKeyPair();
        chmod($this->keyPath, 0644);

        $logFile = $this->tmpDir . '/error_log.capture';
        $previous = ini_set('error_log', $logFile);
        putenv('HUB_STRICT_KEY_FILE_MODE=1');
        try {
            (new Ed25519KeyManager($this->keyPath))->getOrCreateKeyPair();
            self::assertSame(
                0600,
                fileperms($this->keyPath) & 0777,
                'strict mode must not prevent repairing a key this uid owns'
            );
        } finally {
            putenv('HUB_STRICT_KEY_FILE_MODE');
            ini_set('error_log', (string) $previous);
        }
    }

    /**
     * With HUB_STRICT_KEY_FILE_MODE set, a loose key this process cannot
     * secure (foreign owner) must REFUSE adoption — fail loud at boot instead
     * of signing with a key any local reader can copy. Without strict mode the
     * historical warn-and-continue recovery path stays open.
     */
    public function testStrictKeyFileModeRefusesAdoptionWhenRepairImpossible(): void
    {
        if (!function_exists('posix_geteuid') || posix_geteuid() !== 0) {
            self::markTestSkipped('staging a non-owned key file needs root');
        }

        (new Ed25519KeyManager($this->keyPath))->getOrCreateKeyPair();
        chmod($this->keyPath, 0644);
        self::assertTrue(@chown($this->keyPath, 1), 'test needs to hand the file to uid 1');

        putenv('HUB_STRICT_KEY_FILE_MODE=1');
        try {
            $thrown = null;
            try {
                (new Ed25519KeyManager($this->keyPath))->getOrCreateKeyPair();
            } catch (RuntimeException $error) {
                $thrown = $error;
            }

            self::assertNotNull($thrown, 'strict mode must refuse a loose key it cannot secure');
            self::assertStringContainsString('HUB_STRICT_KEY_FILE_MODE', $thrown->getMessage());
            self::assertSame(
                0644,
                fileperms($this->keyPath) & 0777,
                'refusal must not mutate a foreign-owned file'
            );
        } finally {
            putenv('HUB_STRICT_KEY_FILE_MODE');
            @chmod($this->keyPath, 0600);
            @chown($this->keyPath, posix_geteuid());
        }
    }

    /**
     * phlix-hub-tunnel-026 — the previous-key memo must be bound to the
     * sidecar's mtime, not pinned for the worker's lifetime: a sibling
     * process's rotation writes the sidecar this worker must then serve from
     * its JWKS/verification view.
     */
    public function testPreviousKeyMemoRefreshesOnSidecarMtimeChange(): void
    {
        $now = 4_000_000;
        $manager = new Ed25519KeyManager($this->keyPath, static fn (): int => $now);
        $manager->getOrCreateKeyPair();
        $currentKid = $manager->getKid();

        self::assertCount(
            1,
            $manager->getActivePublicKeys(),
            'never-rotated hub publishes only the current key'
        );

        // A sibling process rotates and persists the sidecar behind our back.
        $public = random_bytes(32);
        $sidecar = $this->keyPath . '.previous.json';
        file_put_contents(
            $sidecar,
            json_encode(
                ['kid' => 'sibling-key', 'public' => base64_encode($public), 'expiresAt' => $now + 60],
                JSON_THROW_ON_ERROR
            )
        );

        $active = $manager->getActivePublicKeys();
        self::assertCount(
            2,
            $active,
            'a sidecar appearing on disk must refresh the memoized previous key'
        );
        self::assertSame($currentKid, $active[0]['kid'], 'current key stays first');
        self::assertSame($public, $manager->getPublicKeyForKid('sibling-key'));

        // The sibling's purge removes it again — this worker must notice.
        unlink($sidecar);
        self::assertCount(
            1,
            $manager->getActivePublicKeys(),
            'a sidecar removed on disk must drop from the memo'
        );
    }

    /**
     * phlix-hub-tunnel-047 — rotate() must persist the previous-key sidecar
     * BEFORE regenerating the keypair: a crash between the two used to leave
     * the old key neither current nor retained, voiding the promised 24h
     * overlap for every enrollment JWT minted under it.
     */
    public function testRotatePersistsPreviousKeySidecarBeforeGeneratingNewKey(): void
    {
        $now = 5_000_000;
        $manager = new Ed25519KeyManager($this->keyPath, static fn (): int => $now);
        $pair = $manager->getOrCreateKeyPair();
        $oldKid = $manager->getKid();

        // Hide the on-disk key behind the in-memory cache, then make the final
        // rename impossible (non-empty directory) — rotate() must fail while
        // the outgoing key is still untouched on disk.
        unlink($this->keyPath);
        mkdir($this->keyPath, 0700, true);
        file_put_contents($this->keyPath . '/blocker', 'x');

        $sidecar = $this->keyPath . '.previous.json';
        try {
            $thrown = null;
            try {
                $manager->rotate();
            } catch (RuntimeException $error) {
                $thrown = $error;
            }

            self::assertNotNull($thrown, 'rotate must fail while the key path is blocked');
            self::assertFileExists(
                $sidecar,
                'the previous-key sidecar must be persisted before key regeneration'
            );

            /** @var array{kid: mixed, public: mixed, expiresAt: mixed} $record */
            $record = json_decode((string) file_get_contents($sidecar), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame($oldKid, $record['kid']);
            self::assertSame(base64_encode($pair['public']), $record['public']);
            self::assertSame(
                $now + Ed25519KeyManager::OVERLAP_TTL_SECONDS,
                $record['expiresAt'],
                'the crash-surviving sidecar already carries the overlap expiry'
            );
        } finally {
            @unlink($this->keyPath . '/blocker');
            @rmdir($this->keyPath);
            @unlink($sidecar);
        }
    }

    /**
     * phlix-hub-tunnel-041 — strict is the DEFAULT now: a loose key this uid
     * cannot secure (foreign owner) must refuse adoption with NO env set at
     * all. The historical opt-in env keeps its name; its absence no longer
     * means warn-and-continue.
     */
    public function testStrictDefaultRefusesAdoptionWhenRepairImpossible(): void
    {
        if (!function_exists('posix_geteuid') || posix_geteuid() !== 0) {
            self::markTestSkipped('staging a non-owned key file needs root');
        }

        putenv('HUB_STRICT_KEY_FILE_MODE');
        (new Ed25519KeyManager($this->keyPath))->getOrCreateKeyPair();
        chmod($this->keyPath, 0644);
        self::assertTrue(@chown($this->keyPath, 1), 'test needs to hand the file to uid 1');

        try {
            $thrown = null;
            try {
                (new Ed25519KeyManager($this->keyPath))->getOrCreateKeyPair();
            } catch (RuntimeException $error) {
                $thrown = $error;
            }

            self::assertNotNull($thrown, 'strict-by-default must refuse a loose key it cannot secure with no env set');
            self::assertStringContainsString('HUB_STRICT_KEY_FILE_MODE=0', $thrown->getMessage());
            self::assertSame(
                0644,
                fileperms($this->keyPath) & 0777,
                'refusal must not mutate a foreign-owned file'
            );
        } finally {
            @chmod($this->keyPath, 0600);
            @chown($this->keyPath, posix_geteuid());
        }
    }

    /**
     * phlix-hub-tunnel-041 — the opt-out is explicit: HUB_STRICT_KEY_FILE_MODE=0
     * resumes the historical warn-and-continue recovery path, announced by
     * one loud DATED line (never silent).
     */
    public function testOptOutResumesWarnAndContinueWithLoudDatedLine(): void
    {
        if (!function_exists('posix_geteuid') || posix_geteuid() !== 0) {
            self::markTestSkipped('staging a non-owned key file needs root');
        }

        putenv('HUB_STRICT_KEY_FILE_MODE=0');
        (new Ed25519KeyManager($this->keyPath))->getOrCreateKeyPair();
        chmod($this->keyPath, 0644);
        self::assertTrue(@chown($this->keyPath, 1), 'test needs to hand the file to uid 1');

        $logFile = $this->tmpDir . '/error_log.capture';
        $previous = ini_set('error_log', $logFile);
        try {
            $pair = (new Ed25519KeyManager($this->keyPath))->getOrCreateKeyPair();
            self::assertSame(64, strlen($pair['private']), 'opt-out adoption continues');

            $logged = (string) file_get_contents($logFile);
            self::assertStringContainsString('SECURITY: Ed25519 signing key', $logged);
            self::assertStringContainsString('opt-out is in effect', $logged);
            self::assertMatchesRegularExpression(
                '/\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}/',
                $logged,
                'the loud line carries its own date (the seat requires a DATED line)'
            );
        } finally {
            ini_set('error_log', (string) $previous);
            putenv('HUB_STRICT_KEY_FILE_MODE');
            @chmod($this->keyPath, 0600);
            @chown($this->keyPath, posix_geteuid());
        }
    }

    /**
     * phlix-hub-tunnel-041 — strict-by-default must not downgrade the repair
     * path: a loose key this uid owns is still secured in place and adopted
     * (refusing a repairable key would brick the recovery path for no gain).
     */
    public function testStrictDefaultStillRepairsOwnedLooseKey(): void
    {
        putenv('HUB_STRICT_KEY_FILE_MODE');
        (new Ed25519KeyManager($this->keyPath))->getOrCreateKeyPair();
        chmod($this->keyPath, 0644);

        $logFile = $this->tmpDir . '/error_log.capture';
        $previous = ini_set('error_log', $logFile);
        try {
            (new Ed25519KeyManager($this->keyPath))->getOrCreateKeyPair();
        } finally {
            ini_set('error_log', (string) $previous);
        }

        self::assertSame(
            0600,
            fileperms($this->keyPath) & 0777,
            'the strict default must still repair a key this uid owns'
        );
    }

    /**
     * phlix-hub-tunnel-041 — the polarity flip itself, provable without root:
     * an UNSET env is now strict (refuse), and only an explicit 0/false/no/off
     * opts out. Anything else (including junk) keeps the safe posture.
     */
    public function testStrictKeyFileModeIsDefaultOnWithExplicitOptOutOnly(): void
    {
        $refuses = new \ReflectionMethod(Ed25519KeyManager::class, 'strictKeyFileModeRefusesAdoption');
        $refuses->setAccessible(true);

        $previous = getenv('HUB_STRICT_KEY_FILE_MODE');
        try {
            putenv('HUB_STRICT_KEY_FILE_MODE');
            self::assertTrue((bool) $refuses->invoke(null), 'unset env must be strict (refuse adoption)');

            putenv('HUB_STRICT_KEY_FILE_MODE=');
            self::assertTrue(
                (bool) $refuses->invoke(null),
                'an empty env value must not silently downgrade to lenient'
            );

            foreach (['0', 'false', 'NO', ' off '] as $optOut) {
                putenv('HUB_STRICT_KEY_FILE_MODE=' . $optOut);
                self::assertFalse(
                    (bool) $refuses->invoke(null),
                    "HUB_STRICT_KEY_FILE_MODE={$optOut} must opt out to warn-and-continue"
                );
            }

            foreach (['1', 'true', 'yes', 'on', 'banana'] as $strict) {
                putenv('HUB_STRICT_KEY_FILE_MODE=' . $strict);
                self::assertTrue(
                    (bool) $refuses->invoke(null),
                    "HUB_STRICT_KEY_FILE_MODE={$strict} must stay strict"
                );
            }
        } finally {
            if ($previous === false) {
                putenv('HUB_STRICT_KEY_FILE_MODE');
            } else {
                putenv('HUB_STRICT_KEY_FILE_MODE=' . $previous);
            }
        }
    }

    /**
     * phlix-hub-tunnel-058 — a previous-key sidecar that exists but cannot be
     * read must warn (rate-limited), not drop the retained old key silently:
     * pre-rotation enrollment JWTs stop verifying with zero signal otherwise.
     */
    public function testUnreadablePreviousKeySidecarWarnsRateLimited(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('root reads a 0000 file, so the unreadable fixture needs a non-root uid');
        }

        $now = 6_000_000;
        $manager = new Ed25519KeyManager($this->keyPath, static function () use (&$now): int {
            return $now;
        });
        $manager->getOrCreateKeyPair();
        $manager->rotate();

        $sidecar = $this->keyPath . '.previous.json';
        self::assertTrue(is_file($sidecar), 'rotate() must leave a sidecar to make unreadable');
        chmod($sidecar, 0000);

        $logFile = $this->tmpDir . '/error_log.capture';
        $previous = ini_set('error_log', $logFile);
        try {
            // First direct read of the unreadable sidecar warns.
            $manager->purgeExpiredPreviousKey();
            self::assertSame(
                1,
                substr_count((string) file_get_contents($logFile), 'previous-key sidecar'),
                'the unreadable sidecar must announce itself once'
            );

            // Immediate re-read inside the window stays silent (rate-limited).
            $manager->purgeExpiredPreviousKey();
            $manager->purgeExpiredPreviousKey();
            self::assertSame(
                1,
                substr_count((string) file_get_contents($logFile), 'previous-key sidecar'),
                'warnings must be rate-limited, not per-call'
            );

            // Past the window the signal may fire again.
            $now += Ed25519KeyManager::PREVIOUS_KEY_WARN_INTERVAL_SECONDS + 1;
            $manager->purgeExpiredPreviousKey();
            self::assertSame(
                2,
                substr_count((string) file_get_contents($logFile), 'previous-key sidecar'),
                'the rate limit must lapse after the window'
            );

            // Fail-soft: a fresh boot against the unreadable sidecar serves the
            // current key (never a hard failure) — the old key is simply
            // unverifiable, which the warning above now says out loud.
            $reloaded = new Ed25519KeyManager($this->keyPath, static fn (): int => $now);
            self::assertCount(1, $reloaded->getActivePublicKeys());
            self::assertNotNull($reloaded->getPublicKeyForKid($reloaded->getKid()));
        } finally {
            ini_set('error_log', (string) $previous);
            chmod($sidecar, 0600);
        }
    }
}
