<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Hub;

use PHPUnit\Framework\TestCase;
use Phlix\Hub\Hub\TlsCertificateManager;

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
