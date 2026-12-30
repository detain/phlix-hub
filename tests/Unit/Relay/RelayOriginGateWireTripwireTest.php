<?php

/**
 * Phlix hub component: Relay tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Relay;

use Phlix\Hub\Tests\Support\Federation\FederationTlsMaterial;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * S-tunnel-044 r1 info cure — the vendor-ordering tripwire, made durable as an
 * executable pin over a REAL socket.
 *
 * The entire pre-101 refusal rests on three Workerman internals the reviewer
 * verified by hand at the installed 5.2.4:
 *
 *   1. `onWebSocketConnect` fires BEFORE the `101 Switching Protocol` is built
 *      and sent (vendor `Protocols/Websocket.php`: hook dispatch, then
 *      `$connection->send($handshakeMessage, true)`, then
 *      `websocketHandshake = true`);
 *   2. `TcpConnection::close($bytes, true)` writes the buffer BEFORE flipping
 *      `STATUS_CLOSING` — the 403 is a complete write, not a truncated one;
 *   3. `send()` no-ops once the status is CLOSING, so the `101` the protocol
 *      tries to send AFTER the hook is swallowed, and frame dispatch is skipped
 *      on a CLOSING socket.
 *
 * A mocked `TcpConnection` (what the sibling worker tests use) can prove the
 * hook CALLS close() with the 403, but it cannot prove the PEER's answer is the
 * 403 and NOT a 101 — that is a property of the ordering inside the installed
 * vendor. A bump that reordered hook-vs-handshake would keep every mock pin
 * green while silently turning this pre-auth security gate into a post-auth
 * close that hands the refused browser a live WebSocket. So this test boots the
 * genuine `RelayWorker` on its plaintext bind (tests/Support/Relay/
 * origin_gate_child_server.php, produced by `RelayWorker::start()` itself) and
 * dials it with a raw client stream, asserting observable wire bytes:
 *
 *   - a DISALLOWED Origin receives `HTTP/1.1 403` and NEVER `101` — the gate
 *     refused the upgrade before it completed;
 *   - an ALLOWED Origin receives `101` — proof the harness dials a genuinely
 *     upgrade-capable listener, so the 403 leg is the gate biting, not a broken
 *     socket that answers nothing with a 101.
 *
 * Dials use the LITERAL 127.0.0.1, never 'localhost' — estate venue law
 * (e5f5dd9 class): CI/Docker map localhost ::1-first and an IPv4-wildcard
 * listener never sees that SYN.
 *
 * Process-level and blocking on purpose (same posture as
 * {@see RelayWorkerTlsHandshakeE2ETest}): raw client streams only, no
 * Worker/Timer statics touched in the parent, nothing cross-talking with the
 * suite.
 *
 * @package Phlix\Hub\Tests\Unit\Relay
 */
final class RelayOriginGateWireTripwireTest extends TestCase
{
    private const ALLOWED_ORIGIN = 'https://hub.example.test';

    private const DISALLOWED_ORIGIN = 'https://evil.attacker.test';

    private string $dir = '';

    /** @var resource|null */
    private $childProcess = null;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir() . '/phlix-hub-origin-gate-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700, true);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->stopChild();
        self::removeDir($this->dir);

        parent::tearDown();
    }

    public function testDisallowedOriginGetsRawHttp403AndNeverA101(): void
    {
        $port = $this->spawnChild(self::ALLOWED_ORIGIN);

        $socket = $this->dial($port);
        $this->writeUpgrade($socket, $port, self::DISALLOWED_ORIGIN);

        // The refused peer's ONLY handshake answer is the 403. Read to EOF: the
        // gate's close() writes the 403 then tears the socket down, so the
        // stream must END with the 403 and no 101 anywhere in it — the exact
        // invariant a hook-vs-send reorder would break.
        $response = $this->readAll($socket);
        fclose($socket);

        self::assertStringStartsWith(
            'HTTP/1.1 403',
            $response,
            'a present-but-unlisted Origin must be refused with the raw 403 pre-101: ' . $this->diagnostics(),
        );
        self::assertStringNotContainsString(
            '101',
            $response,
            'the Switching Protocol response must NEVER reach a refused upgrade — its presence means '
            . 'onWebSocketConnect fired AFTER the 101 was sent (vendor ordering drifted): '
            . $this->diagnostics(),
        );
        self::assertStringNotContainsString(
            'Sec-WebSocket-Accept',
            $response,
            'no accept header either — the socket never became a WebSocket',
        );
    }

    public function testAllowedOriginCompletesTheUpgradeWithA101(): void
    {
        // The positive control that gives the 403 leg its teeth: the SAME
        // booted listener, dialed the SAME way, DOES answer a listed Origin with
        // a real 101. Without this, a listener that never emits a 101 (broken
        // bind, wrong protocol) would make the refusal leg pass vacuously.
        $port = $this->spawnChild(self::ALLOWED_ORIGIN);

        $socket = $this->dial($port);
        $this->writeUpgrade($socket, $port, self::ALLOWED_ORIGIN);

        $headers = $this->readHttpHeaders($socket);
        fclose($socket);

        self::assertStringContainsString(
            '101',
            $headers,
            'a listed Origin must still complete the WebSocket upgrade: ' . $this->diagnostics(),
        );
        self::assertStringStartsWith(
            'HTTP/1.1 101',
            $headers,
            'the allowlist match must ride the genuine handshake: ' . $this->diagnostics(),
        );
    }

    public function testAbsentOriginPassesTheGateAndCompletesTheUpgrade(): void
    {
        // The native-client passthrough, proven on the wire: an upgrade with NO
        // Origin header (phlix-server's RelayConsumer, CLI, native apps) is not
        // gated and reaches the 101 — the release-breaking regression the seat
        // exists to avoid would show here as a 403 to a header-less dial.
        $port = $this->spawnChild(self::ALLOWED_ORIGIN);

        $socket = $this->dial($port);
        $this->writeUpgrade($socket, $port, null);

        $headers = $this->readHttpHeaders($socket);
        fclose($socket);

        self::assertStringStartsWith(
            'HTTP/1.1 101',
            $headers,
            'an ABSENT Origin must pass the gate untouched: ' . $this->diagnostics(),
        );
    }

    // ------------------------------------------------------------------ harness

    /**
     * @return resource a plaintext stream to the child's literal 127.0.0.1 port
     */
    private function dial(int $port)
    {
        $socket = @stream_socket_client("tcp://127.0.0.1:$port", $errno, $errstr, 10.0);

        if ($socket === false) {
            self::fail("dial to 127.0.0.1:$port failed ($errno: $errstr): " . $this->diagnostics());
        }

        stream_set_timeout($socket, 10);

        return $socket;
    }

    /**
     * Send a WebSocket upgrade. A null $origin omits the Origin header entirely
     * (the native-client shape); a string puts it on the wire verbatim.
     *
     * @param resource    $socket
     * @param string|null $origin
     */
    private function writeUpgrade($socket, int $port, ?string $origin): void
    {
        $key = base64_encode(random_bytes(16));
        $request = "GET / HTTP/1.1\r\n"
            . "Host: 127.0.0.1:$port\r\n"
            . "Upgrade: websocket\r\n"
            . "Connection: Upgrade\r\n"
            . "Sec-WebSocket-Key: $key\r\n"
            . "Sec-WebSocket-Version: 13\r\n";

        if ($origin !== null) {
            $request .= "Origin: $origin\r\n";
        }

        $request .= "\r\n";

        $written = 0;
        $bytes = strlen($request);
        while ($written < $bytes) {
            $chunk = fwrite($socket, substr($request, $written));
            if ($chunk === false || $chunk === 0) {
                self::fail('write stalled on the relay socket: ' . $this->diagnostics());
            }
            $written += $chunk;
        }
    }

    /**
     * Read the HTTP header block (up to the blank line). Used by the legs that
     * expect a completed 101 — there the socket stays open, so read to the
     * header terminator rather than EOF.
     *
     * @param resource $socket
     */
    private function readHttpHeaders($socket): string
    {
        $response = '';
        while (!str_contains($response, "\r\n\r\n")) {
            $chunk = fread($socket, 1024);
            if ($chunk === false || $chunk === '' || $this->timedOut($socket)) {
                self::fail('no complete upgrade response: ' . $this->diagnostics());
            }
            $response .= $chunk;
        }

        return $response;
    }

    /**
     * Read until the peer closes (EOF) or the deadline. Used by the refusal leg:
     * the gate's close() tears the socket down after the 403, so EOF is the
     * expected terminator and any trailing bytes are part of the proof.
     *
     * @param resource $socket
     */
    private function readAll($socket): string
    {
        $response = '';
        while (true) {
            $chunk = fread($socket, 1024);
            if ($chunk === false || $chunk === '') {
                break;
            }
            $response .= $chunk;
            if ($this->timedOut($socket)) {
                break;
            }
        }

        return $response;
    }

    /**
     * @param resource $socket
     */
    private function timedOut($socket): bool
    {
        return (bool) stream_get_meta_data($socket)['timed_out'];
    }

    /**
     * Launch the plaintext relay child with $allowedCsv as its allowlist and
     * hand back the port it ACTUALLY claimed (the child's bind is the claim —
     * finding phlix-hub-tunnel-020, no parent probe-and-release window).
     */
    private function spawnChild(string $allowedCsv): int
    {
        try {
            $claim = FederationTlsMaterial::claimPortThroughChild(
                fn (int $port) => $this->launchOriginGateChild($port, $allowedCsv),
                $this->dir . '/ready',
                $this->dir . '/child.log',
                fn ($proc) => $this->killChildProcess($proc),
                fn (): string => $this->diagnostics(),
            );
        } catch (RuntimeException $e) {
            self::fail($e->getMessage());
        }

        $this->childProcess = $claim['process'];

        return $claim['port'];
    }

    /**
     * One launch of the plaintext origin-gate child on one candidate port.
     *
     * @return resource the proc_open handle
     */
    private function launchOriginGateChild(int $port, string $allowedCsv)
    {
        $script = dirname(__DIR__, 2) . '/Support/Relay/origin_gate_child_server.php';
        if (!is_file($script)) {
            throw new RuntimeException("origin-gate child script missing at $script");
        }

        $logFile = $this->dir . '/child.log';
        $proc = proc_open(
            [
                'setsid',
                PHP_BINARY,
                $script,
                (string) $port,
                $this->dir,
                $allowedCsv,
                'start',
            ],
            [
                1 => ['file', $logFile, 'a'],
                2 => ['file', $logFile, 'a'],
            ],
            $pipes,
        );

        if (!is_resource($proc)) {
            throw new RuntimeException('could not spawn the origin-gate relay child process');
        }

        return $proc;
    }

    /**
     * @param resource $proc a handle from launchOriginGateChild()
     */
    private function killChildProcess($proc): void
    {
        // setsid: the child pid doubles as the process-group id — one signal
        // covers the workerman master AND its forked worker.
        $status = proc_get_status($proc);
        if ($status['running']) {
            posix_kill(-(int) $status['pid'], SIGTERM);

            $deadline = microtime(true) + 5.0;
            while (microtime(true) < $deadline) {
                clearstatcache();
                $recheck = proc_get_status($proc);
                if (!$recheck['running']) {
                    break;
                }

                usleep(50_000);
            }

            $recheck = proc_get_status($proc);
            if ($recheck['running']) {
                posix_kill(-(int) $recheck['pid'], SIGKILL);
            }
        }

        proc_close($proc);
    }

    private function stopChild(): void
    {
        if (!is_resource($this->childProcess)) {
            return;
        }

        $this->killChildProcess($this->childProcess);
        $this->childProcess = null;
    }

    private function diagnostics(): string
    {
        $markers = array_map('basename', glob($this->dir . '/*') ?: []);
        $read = static fn (string $p): string => is_file($p)
            ? substr((string) file_get_contents($p), -1500)
            : '(absent)';

        return sprintf(
            "\nmarkers: %s\n--- child.log ---\n%s\n--- workerman.log ---\n%s\n--- relay.log ---\n%s",
            json_encode($markers),
            $read($this->dir . '/child.log'),
            $read($this->dir . '/workerman.log'),
            $read($this->dir . '/relay.log'),
        );
    }

    private static function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        foreach (glob($dir . '/*') ?: [] as $entry) {
            if (is_dir($entry)) {
                self::removeDir($entry);
            } else {
                @unlink($entry);
            }
        }

        @rmdir($dir);
    }
}
