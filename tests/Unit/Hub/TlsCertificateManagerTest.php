<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Hub;

use OpenSSLCertificate;
use OpenSSLAsymmetricKey;
use OpenSSLCertificateSigningRequest;
use PHPUnit\Framework\TestCase;
use Phlix\Hub\Hub\TlsCertificateManager;
use ReflectionProperty;
use RuntimeException;

class TlsCertificateManagerTest extends TestCase
{
    private string $tmpDir;
    private TlsCertificateManager $manager;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpDir = sys_get_temp_dir() . '/phlix-tls-test-' . uniqid();
        mkdir($this->tmpDir, 0755, true);

        $this->manager = new TlsCertificateManager($this->tmpDir);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->recursiveDelete($this->tmpDir);
        parent::tearDown();
    }

    public function testGetCertificatePathReturnsNullWhenNotExists(): void
    {
        $subdomain = 'nonexistent';

        $path = $this->manager->getCertificatePath($subdomain);

        $this->assertNull($path);
    }

    public function testGetPrivateKeyPathReturnsNullWhenNotExists(): void
    {
        $subdomain = 'nonexistent-key';

        $path = $this->manager->getPrivateKeyPath($subdomain);

        $this->assertNull($path);
    }

    public function testCertificateDirectoryStructureCreated(): void
    {
        $subdomain = 'test-dir';
        $fqdn = $subdomain . '.phlix.media';

        $certsDir = $this->tmpDir;
        if (!is_dir($certsDir)) {
            mkdir($certsDir, 0755, true);
        }

        $subdomainDir = $certsDir . '/' . $fqdn;
        if (!is_dir($subdomainDir)) {
            mkdir($subdomainDir, 0755, true);
        }

        $this->assertDirectoryExists($certsDir);
        $this->assertDirectoryExists($subdomainDir);
    }

    public function testIsProvisionedFalseWhenNoFiles(): void
    {
        $this->assertFalse($this->manager->isProvisioned('never-set-up'));
    }

    public function testIsProvisionedTrueWhenBothFilesExist(): void
    {
        $fqdn = 'wired.phlix.media';
        $dir = $this->tmpDir . '/' . $fqdn;
        mkdir($dir, 0755, true);
        file_put_contents($dir . '/fullchain.pem', "-----BEGIN CERTIFICATE-----\nstub\n-----END CERTIFICATE-----\n");
        file_put_contents($dir . '/privkey.pem', "-----BEGIN PRIVATE KEY-----\nstub\n-----END PRIVATE KEY-----\n");

        $this->assertTrue($this->manager->isProvisioned('wired'));
        $this->assertSame($dir . '/fullchain.pem', $this->manager->getCertificatePath('wired'));
        $this->assertSame($dir . '/privkey.pem', $this->manager->getPrivateKeyPath('wired'));
    }

    public function testNeedsRenewalTrueWhenCertAbsent(): void
    {
        $this->assertTrue($this->manager->needsRenewal('absent'));
    }

    public function testExpiryReadsSpawnNoSubprocess(): void
    {
        // S-tunnel-015: the expiry helpers were two blocking `openssl x509`
        // proc_open children per server-detail request. The whole class must
        // now be subprocess-free — the parse is in-process openssl_x509_parse.
        $source = file_get_contents(dirname(__DIR__, 3) . '/src/Hub/TlsCertificateManager.php');
        if (!is_string($source)) {
            $this->fail('TlsCertificateManager.php source is not readable from the test tree.');
        }
        $this->assertStringNotContainsString('proc_open', $source);
        $this->assertStringNotContainsString('exec(', $source);
        $this->assertStringNotContainsString('popen', $source);
    }

    public function testExpiryDaysRemainingMatchesParsedCertificate(): void
    {
        $cert = $this->installSelfSignedCert('fresh', 90);

        $days = $this->manager->getExpiryDaysRemaining('fresh');

        $this->assertIsInt($days);
        $this->assertSame((int) ceil(($cert['expiry'] - time()) / 86400), $days);
    }

    public function testNeedsRenewalFalseWhenCertBeyondRenewalWindow(): void
    {
        $this->installSelfSignedCert('young', 90);

        $this->assertFalse($this->manager->needsRenewal('young'));
    }

    public function testNeedsRenewalTrueWhenCertInsideRenewalWindow(): void
    {
        $this->installSelfSignedCert('aging', 30);

        $this->assertTrue($this->manager->needsRenewal('aging'));
    }

    public function testExpiryMemoServesUnchangedMtimeWithoutReparse(): void
    {
        $cert = $this->installSelfSignedCert('memo', 90);
        $path = $cert['path'];
        $mtime = filemtime($path);
        $this->assertIsInt($mtime);

        $first = $this->manager->getExpiryDaysRemaining('memo');
        $this->assertIsInt($first);

        // A replacement certificate whose bytes differ and whose expiry is
        // 400 days out, installed under a PRESERVED mtime: the mtime-keyed
        // memo must serve the old parse. A re-parse would return ~400.
        $replacement = $this->generateCert(400);
        file_put_contents($path, $replacement['pem']);
        touch($path, $mtime);

        $second = $this->manager->getExpiryDaysRemaining('memo');
        $this->assertSame($first, $second, 'Unchanged mtime must serve the memo, not re-parse.');

        // A fresh mtime — what a real operator install leaves behind —
        // invalidates the memo and the new expiry is picked up.
        touch($path, $mtime + 1);

        $third = $this->manager->getExpiryDaysRemaining('memo');
        $this->assertSame((int) ceil(($replacement['expiry'] - time()) / 86400), $third);
    }

    public function testExpiryReadsOnOneRequestShareAMemoEntry(): void
    {
        $cert = $this->installSelfSignedCert('paired', 90);

        // needsRenewal() and getExpiryDaysRemaining() both run per
        // server-detail request; the second leg must not re-read or re-parse.
        $this->assertFalse($this->manager->needsRenewal('paired'));

        /** @var array<string, array{mtime: int, expiry: int|null}> $memo */
        $memo = (new ReflectionProperty(TlsCertificateManager::class, 'expiryMemo'))
            ->getValue($this->manager);
        $this->assertSame([$cert['path']], array_keys($memo));
        $this->assertSame($cert['expiry'], $memo[$cert['path']]['expiry']);
    }

    /**
     * Install a self-signed certificate at the manager's on-disk layout.
     *
     * @return array{path: string, expiry: int} fullchain path + parsed notAfter.
     */
    private function installSelfSignedCert(string $subdomain, int $daysValid): array
    {
        $dir = $this->tmpDir . '/' . $subdomain . '.phlix.media';
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        $path = $dir . '/fullchain.pem';

        $cert = $this->generateCert($daysValid);
        file_put_contents($path, $cert['pem']);

        return ['path' => $path, 'expiry' => $cert['expiry']];
    }

    /**
     * Generate a throwaway self-signed certificate in-process (no CLI).
     *
     * @return array{pem: string, expiry: int} PEM text + parsed notAfter unix time.
     */
    private function generateCert(int $daysValid): array
    {
        $key = openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);
        if (!$key instanceof OpenSSLAsymmetricKey) {
            throw new RuntimeException('cert fixture: pkey failed: ' . openssl_error_string());
        }

        $csr = openssl_csr_new(['commonName' => 'memo.phlix.media'], $key, ['digest_alg' => 'sha256']);
        if (!$csr instanceof OpenSSLCertificateSigningRequest) {
            throw new RuntimeException('cert fixture: csr failed: ' . openssl_error_string());
        }

        $cert = openssl_csr_sign($csr, null, $key, $daysValid, ['digest_alg' => 'sha256']);
        if (!$cert instanceof OpenSSLCertificate) {
            throw new RuntimeException('cert fixture: sign failed: ' . openssl_error_string());
        }

        $pem = '';
        if (openssl_x509_export($cert, $pem) !== true) {
            throw new RuntimeException('cert fixture: export failed: ' . openssl_error_string());
        }

        $parsed = openssl_x509_parse($pem);
        if (!is_array($parsed) || !is_int($parsed['validTo_time_t'] ?? null)) {
            throw new RuntimeException('cert fixture: generated cert does not parse');
        }

        return ['pem' => $pem, 'expiry' => $parsed['validTo_time_t']];
    }

    private function recursiveDelete(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $files = glob($dir . '/*') ?: [];
        foreach ($files as $file) {
            if (is_dir($file)) {
                $this->recursiveDelete($file);
            } else {
                unlink($file);
            }
        }
        rmdir($dir);
    }
}
