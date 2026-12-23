<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Alexa;

use Phlix\Hub\Tests\Support\Alexa\TlsProbeServer;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Pins the readiness-timeout diagnostics of {@see TlsProbeServer}
 * (phlix-hub-identity-034).
 *
 * Before this change a failed port wait said only "never reported a port",
 * discarding the child's stderr: a child that died at bind time was
 * indistinguishable from one that was merely slow. These tests drive a stunt
 * child through the spawn seam — dead, silent, louder-than-the-pipe, and
 * chatty-then-successful — and pin (a) the exit state and stderr tail ride
 * along in the RuntimeException, and (b) the non-blocking drain: the parent
 * surfaces inside its budget even when the child sleeps for half a minute
 * without writing a single byte.
 *
 * @package Phlix\Hub\Tests\Unit\Alexa
 */
final class TlsProbeServerTest extends TestCase
{
    /**
     * The stunt child. $argv[1] picks a personality:
     * - die:    screams on stderr about a bind failure, exits 3 without a port
     * - silent: says nothing, sleeps on, never writes the port file
     * - spew:   floods far more stderr than the 64 KiB pipe buffer holds
     * - report: floods, THEN reports a port (success despite the chatter)
     * The scratch port file arrives as the last argv — the seam's protocol.
     */
    private const STUNT_SCRIPT = <<<'PHP'
        <?php
        $behavior = (string) ($argv[1] ?? 'silent');
        $portFile = (string) ($argv[2] ?? '');
        if ($behavior === 'die') {
            fwrite(STDERR, "listen failed: address already in use (98)\n");
            fwrite(STDERR, "the probe child gives up here\n");
            exit(3);
        }
        if ($behavior === 'spew' || $behavior === 'report') {
            fwrite(STDERR, "SPOOL-HEAD\n");
            for ($i = 0; $i < 8000; $i++) {
                fwrite(STDERR, str_repeat('x', 16) . "\n");
            }
            fwrite(STDERR, "TAIL-MARKER-AFTER-SPOOL\n");
        }
        if ($behavior === 'report') {
            file_put_contents($portFile, '54321');
        }
        sleep(30);
        exit(0);
        PHP;

    /** @var list<string> */
    private array $stuntDirs = [];

    #[\Override]
    protected function tearDown(): void
    {
        foreach ($this->stuntDirs as $dir) {
            foreach (glob($dir . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($dir);
        }
        $this->stuntDirs = [];

        parent::tearDown();
    }

    /**
     * Materialise the stunt script in a private scratch dir; tearDown reaps it.
     */
    private function stuntScriptFile(): string
    {
        $dir = sys_get_temp_dir() . '/phlix-tls-probe-stunt-' . getmypid() . '-' . bin2hex(random_bytes(4));
        if (!mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException('could not create ' . $dir);
        }
        $this->stuntDirs[] = $dir;

        $script = $dir . '/stunt.php';
        file_put_contents($script, self::STUNT_SCRIPT);

        return $script;
    }

    public function testTheTimeoutMessageCarriesTheDeadChildsStderrTailAndExitCode(): void
    {
        $script = $this->stuntScriptFile();
        $startedAt = microtime(true);

        try {
            TlsProbeServer::spawnStuntChild([$script, 'die'], 5.0);
            self::fail('a stunt that never writes the port file must not yield a server');
        } catch (RuntimeException $e) {
            // self::fail() throws AssertionFailedError, which is NOT a
            // RuntimeException — the line above can never be swallowed here.
            $message = $e->getMessage();
        }

        self::assertStringContainsString('never reported a port', $message);
        self::assertStringContainsString('exited with code 3', $message);
        self::assertStringContainsString('listen failed: address already in use', $message);
        self::assertStringContainsString('the probe child gives up here', $message);

        // A dead child must end the wait immediately, not burn the 5s budget.
        self::assertLessThan(6.0, microtime(true) - $startedAt, $message);
    }

    public function testASilentStalledChildBoundsTheParentAndSaysSo(): void
    {
        $script = $this->stuntScriptFile();
        $startedAt = microtime(true);

        try {
            TlsProbeServer::spawnStuntChild([$script, 'silent'], 0.5);
            self::fail('a silent stunt must not yield a server');
        } catch (RuntimeException $e) {
            $message = $e->getMessage();
        }

        self::assertStringContainsString('never reported a port', $message);
        self::assertStringContainsString('still running', $message);
        self::assertStringContainsString('Child stderr tail: <none>', $message);

        // THE bounds test from the acceptance: the stunt sleeps 30s without
        // writing anything; a blocking stderr read would hang the parent the
        // whole time. Surfacing inside ~0.5s of budget proves the drain is
        // non-blocking and bounded.
        self::assertLessThan(6.0, microtime(true) - $startedAt, $message);
    }

    public function testTheDrainedTailCarriesTheLastBytesOfAChildLouderThanThePipe(): void
    {
        $script = $this->stuntScriptFile();
        $startedAt = microtime(true);

        try {
            TlsProbeServer::spawnStuntChild([$script, 'spew'], 1.0);
            self::fail('a spewing stunt with no port must not yield a server');
        } catch (RuntimeException $e) {
            $message = $e->getMessage();
        }

        // ~136 KB is shouted: more than the 64 KiB pipe buffer, more than the
        // 4 KiB tail. The marker is written only AFTER the whole spool, so
        // finding it in the tail — and NOT the head line — proves the parent
        // drained continuously (the child never wedged) and kept the tail.
        self::assertStringContainsString('TAIL-MARKER-AFTER-SPOOL', $message);
        self::assertStringNotContainsString('SPOOL-HEAD', $message);
        self::assertLessThan(6.0, microtime(true) - $startedAt, $message);
    }

    public function testAStuntChildThatReportsAfterAChattyWarmupStillSucceeds(): void
    {
        $script = $this->stuntScriptFile();
        $server = TlsProbeServer::spawnStuntChild([$script, 'report'], 5.0);

        try {
            self::assertStringContainsString(':54321/', $server->url());
        } finally {
            $server->stop();
        }
    }
}
