<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Support\Alexa;

use OpenSSLCertificateSigningRequest;
use PHPUnit\Framework\Assert;
use RuntimeException;

/**
 * Spawns {@see tls_probe_server.php} in a child process and hands back its URL.
 *
 * A real TLS listener, not a mock, because the property under test —
 * "`CURLOPT_CONNECTTIMEOUT` does not bound a peer that stalls AFTER the
 * handshake" — is a property of libcurl, and no test double has it.
 *
 * The child binds an ephemeral port and writes it to a file; this class waits
 * for that file rather than guessing a port, so two of these can run
 * concurrently and neither can collide with whatever else is listening on the
 * box.
 *
 * When the readiness wait fails, the RuntimeException now carries the child's
 * exit state and the last few KiB of its stderr (phlix-hub-identity-034): a
 * child that died at `stream_socket_server` (port taken, cert unreadable) is
 * distinguishable from a child that is alive but silent, without re-running
 * the suite under a debugger. stderr is drained NON-BLOCKING while the port
 * file is polled — a blocking read would hang the parent on a silent-but-alive
 * child, and never reading would let a chatty child wedge on the 64 KiB pipe
 * buffer before it ever writes the port. {@see spawnStuntChild()} is the test
 * seam that exercises those diagnostics without mutating the probe script.
 */
final class TlsProbeServer
{
    /** Upper bound on waiting for the child to report its port. */
    private const READINESS_TIMEOUT_SECONDS = 10.0;

    /** Poll cadence for the port file and the stderr drain. */
    private const READINESS_POLL_MICROSECONDS = 20_000;

    /** How much of the child's stderr is kept for the failure message. */
    private const STDERR_TAIL_BYTES = 4096;

    /** Hard cap on non-blocking reads per drain pass (never wedges the parent). */
    private const DRAIN_CHUNKS_PER_PASS = 32;

    /** Bytes requested per non-blocking stderr read. */
    private const DRAIN_CHUNK_BYTES = 8_192;

    /** @var resource|null */
    private $process = null;

    /** @var array<int, resource> */
    private array $pipes = [];

    private string $dir;

    private string $portFile;

    private string $stderrTail = '';

    private int $port = 0;

    /**
     * @param list<string> $command the full proc_open argv for the child
     */
    private function __construct(string $dir, array $command, float $readinessTimeoutSeconds)
    {
        $this->dir = $dir;
        $this->portFile = $dir . '/port';

        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $pipes = [];

        $process = proc_open($command, $descriptors, $pipes);

        if (!is_resource($process)) {
            throw new RuntimeException('could not start the TLS probe server');
        }
        $this->process = $process;
        $this->pipes = $pipes;

        $stderr = $this->pipes[2] ?? null;
        if (is_resource($stderr)) {
            stream_set_blocking($stderr, false);
        }

        $this->awaitReadiness($readinessTimeoutSeconds);
    }

    /**
     * Spawn the real probe child in one of its built-in modes.
     *
     * @return list<string>
     */
    private static function probeCommand(string $dir, string $mode, int $stallSeconds, string $body): array
    {
        $certFile = $dir . '/server.pem';
        file_put_contents($certFile, self::selfSignedLocalhostPem());

        $bodyFile = $dir . '/body.pem';
        file_put_contents($bodyFile, $body);

        return [PHP_BINARY, __DIR__ . '/tls_probe_server.php', $certFile, $mode, (string) $stallSeconds,
            $dir . '/port', $bodyFile];
    }

    /**
     * Create the scratch directory shared by every spawn path.
     */
    private static function createScratchDir(): string
    {
        $dir = sys_get_temp_dir() . '/phlix-alexa-tls-' . getmypid() . '-' . bin2hex(random_bytes(4));
        if (!mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException('could not create ' . $dir);
        }

        return $dir;
    }

    /**
     * Boot the real probe child and wait for it to report a port.
     */
    private static function launch(string $mode, int $stallSeconds, string $body): self
    {
        $dir = self::createScratchDir();

        return new self($dir, self::probeCommand($dir, $mode, $stallSeconds, $body), self::READINESS_TIMEOUT_SECONDS);
    }

    /**
     * TEST SEAM (phlix-hub-identity-034): start an arbitrary PHP child exactly
     * like the probe server — same scratch directory, same port-file protocol
     * (passed as the child's LAST argv) — and surface the same readiness
     * diagnostics. This is how the dead/silent/loud child paths are pinned
     * without mutating tls_probe_server.php itself.
     *
     * @param list<string> $childArguments passed to PHP_BINARY verbatim
     */
    public static function spawnStuntChild(array $childArguments, float $readinessTimeoutSeconds): self
    {
        $dir = self::createScratchDir();
        $command = [PHP_BINARY, ...$childArguments, $dir . '/port'];

        return new self($dir, $command, $readinessTimeoutSeconds);
    }

    /**
     * A server that completes the handshake and then sends nothing for
     * `$stallSeconds`.
     */
    public static function stalling(int $stallSeconds): self
    {
        return self::launch('stall', $stallSeconds, '');
    }

    /**
     * A server that completes the handshake and answers 200 with `$body`.
     */
    public static function serving(string $body): self
    {
        return self::launch('serve', 0, $body);
    }

    /**
     * A server that completes the handshake and writes `$rawResponse` to the
     * socket verbatim — status line, headers and all.
     */
    public static function servingRaw(string $rawResponse): self
    {
        return self::launch('raw', 0, $rawResponse);
    }

    /**
     * The same, but over plain TCP with no TLS at all — reachable only via an
     * `http://` URL. Used to show the fetcher's protocol pin refuses plain http
     * even when a server is sitting there ready to answer 200.
     */
    public static function servingRawWithoutTls(string $rawResponse): self
    {
        return self::launch('plain-raw', 0, $rawResponse);
    }

    /**
     * A server that answers the first connection with a 302 pointing at itself
     * (same host, same scheme) and the second with 200 + `$body`. Following the
     * redirect therefore SUCCEEDS, which is what makes
     * `CURLOPT_FOLLOWLOCATION => false` observable: with it, the fetch sees a
     * 302 and returns null; without it, the fetch returns `$body`.
     */
    public static function redirectingTo(string $body): self
    {
        return self::launch('redirect', 0, $body);
    }

    /**
     * Wait (bounded, non-blocking) for the child to write its port file,
     * draining stderr the whole time. On expiry — or as soon as the child is
     * provably dead — the failure message carries the child's state and the
     * tail of its stderr.
     */
    private function awaitReadiness(float $timeoutSeconds): void
    {
        $startedAt = microtime(true);
        $deadline = $startedAt + $timeoutSeconds;

        while (true) {
            if ($this->adoptReportedPort()) {
                return;
            }

            $this->drainStderr();

            if ($this->childHasExited() || microtime(true) >= $deadline) {
                break;
            }

            usleep(self::READINESS_POLL_MICROSECONDS);
        }

        if ($this->adoptReportedPort()) {
            return;
        }

        $this->failWithChildDiagnostics($startedAt);
    }

    /**
     * True once the child has written a usable port to the port file.
     */
    private function adoptReportedPort(): bool
    {
        $raw = @file_get_contents($this->portFile);
        if (!is_string($raw) || trim($raw) === '') {
            return false;
        }

        $this->port = (int) trim($raw);

        return $this->port > 0;
    }

    /**
     * Pump the child's stderr into the bounded tail WITHOUT blocking. A silent
     * child therefore costs one loop pass, never the whole readiness budget.
     */
    private function drainStderr(): void
    {
        $stderr = $this->pipes[2] ?? null;
        if (!is_resource($stderr)) {
            return;
        }

        for ($slice = 0; $slice < self::DRAIN_CHUNKS_PER_PASS; $slice++) {
            $data = fread($stderr, self::DRAIN_CHUNK_BYTES);
            if (!is_string($data) || $data === '') {
                break;
            }

            $this->appendStderrTail($data);
        }
    }

    /**
     * Keep only the last STDERR_TAIL_BYTES of the child's stderr.
     */
    private function appendStderrTail(string $chunk): void
    {
        $this->stderrTail .= $chunk;

        if (strlen($this->stderrTail) > self::STDERR_TAIL_BYTES) {
            $this->stderrTail = substr($this->stderrTail, -self::STDERR_TAIL_BYTES);
        }
    }

    /**
     * A child that already exited cannot report a port any more; stop waiting
     * for it and surface what it said instead.
     */
    private function childHasExited(): bool
    {
        if (!is_resource($this->process)) {
            return true;
        }

        return proc_get_status($this->process)['running'] === false;
    }

    /**
     * Final stderr harvest, then the exception with the child's last words.
     */
    private function failWithChildDiagnostics(float $startedAt): never
    {
        $this->drainStderr();

        $childState = 'still running';
        if (is_resource($this->process)) {
            $status = proc_get_status($this->process);
            if ($status['running'] === false) {
                $childState = 'exited with code ' . $status['exitcode'];
            }
        }

        $tail = $this->stderrTail;
        $this->stop();

        throw new RuntimeException(sprintf(
            'the TLS probe server never reported a port after %.1fs (child %s). Child stderr tail: %s',
            microtime(true) - $startedAt,
            $childState,
            $tail === '' ? '<none>' : $tail,
        ));
    }

    /**
     * The plain-http URL for a server started with
     * {@see servingRawWithoutTls()}.
     */
    public function plainUrl(): string
    {
        return 'http://127.0.0.1:' . $this->port . '/echo.api/probe.pem';
    }

    /**
     * The URL to point a fetcher at. Uses `localhost` (not `127.0.0.1`) so the
     * fetcher's `CURLOPT_SSL_VERIFYHOST => 2` is genuinely exercised against the
     * certificate's `DNS:localhost` SAN.
     */
    public function url(): string
    {
        return 'https://localhost:' . $this->port . '/echo.api/probe.pem';
    }

    /**
     * The CA file to trust for {@see \Phlix\Hub\Alexa\CurlCertChainFetcher}'s
     * `$caInfoPath`. The server certificate is its own root.
     */
    public function caFile(): string
    {
        return $this->dir . '/server.pem';
    }

    public function stop(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process, SIGKILL);
            proc_close($this->process);
            $this->process = null;
        }
        $this->pipes = [];

        foreach (glob($this->dir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->dir);
    }

    /**
     * A throwaway self-signed certificate + key for `localhost`, valid for a
     * day. Generated in-process so the suite does not depend on the `openssl`
     * CLI being installed.
     */
    private static function selfSignedLocalhostPem(): string
    {
        $configPath = tempnam(sys_get_temp_dir(), 'phlix-tls-probe-cnf-');
        Assert::assertIsString($configPath);
        file_put_contents($configPath, <<<'CNF'
            [req]
            distinguished_name = req_dn
            prompt = no

            [req_dn]
            CN = localhost

            [server_ext]
            basicConstraints = critical,CA:TRUE
            keyUsage = critical,digitalSignature,keyCertSign
            extendedKeyUsage = serverAuth
            subjectAltName = DNS:localhost, IP:127.0.0.1
            CNF);

        try {
            $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
            if ($key === false) {
                throw new RuntimeException('could not generate the probe server key');
            }

            $csr = openssl_csr_new(['commonName' => 'localhost'], $key, ['digest_alg' => 'sha256']);
            if (!$csr instanceof OpenSSLCertificateSigningRequest) {
                throw new RuntimeException('could not build the probe server CSR');
            }

            $cert = openssl_csr_sign($csr, null, $key, 1, [
                'digest_alg' => 'sha256',
                'config' => $configPath,
                'x509_extensions' => 'server_ext',
            ], random_int(1, PHP_INT_MAX));
            if ($cert === false) {
                throw new RuntimeException('could not self-sign the probe server certificate');
            }

            $certPem = '';
            openssl_x509_export($cert, $certPem);
            $keyPem = '';
            openssl_pkey_export($key, $keyPem, null, ['config' => $configPath]);

            return $certPem . $keyPem;
        } finally {
            @unlink($configPath);
        }
    }
}
