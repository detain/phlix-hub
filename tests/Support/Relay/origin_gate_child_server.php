<?php

/**
 * A throwaway PLAINTEXT :8802 relay listener with a configured Origin allowlist,
 * for the S-tunnel-044 vendor-ordering tripwire
 * ({@see \Phlix\Hub\Tests\Unit\Relay\RelayOriginGateWireTripwireTest}).
 *
 * argv: <port> <markerDir> <allowedOriginsCsv> start
 *
 * Why process-level: the whole S-tunnel-044 refusal rests on THREE Workerman
 * internals the reviewer verified by hand at the installed 5.2.4 — (1) the
 * `onWebSocketConnect` hook fires BEFORE the `101 Switching Protocol` is built
 * and sent, (2) `TcpConnection::close($bytes, true)` writes those bytes before
 * flipping `STATUS_CLOSING`, and (3) `send()` no-ops (so the `101` is swallowed)
 * once the status is CLOSING, with frame dispatch skipped on a CLOSING socket.
 * None of that is observable from a mocked `TcpConnection`: a unit test can pin
 * that the hook CALLS close() with the 403, but only a real socket can prove
 * the peer's answer is the 403 and NOT a 101. A vendor bump that reordered the
 * hook against the handshake send would keep every mock-level pin green while
 * silently turning this pre-auth gate into a post-auth close — the exact drift
 * this harness exists to catch, so the proof is made against the INSTALLED
 * vendor over the wire, not a source line-number grep that breaks on any
 * refactor.
 *
 * The worker is the genuine `RelayWorker` on its plaintext bind path (useTls
 * false → the 'advisory' posture, one boot warning, ws:// socket), with the
 * Origin gate the caller names on the command line. `start()` is the production
 * construction site; ONLY `onWorkerStart` is replaced (the channel broker /
 * reapers / metrics are container+DB machinery outside this proof), so
 * `onWebSocketConnect` runs the real gate → real rate-limit ladder (the stub
 * container throws on get() → the documented best-effort null path → unlimited)
 * → real upgrade. `ready` is written in onWorkerStart after the listener is
 * bound; a watchdog exits the child after 90 s whatever happens. All Workerman
 * scratch (log/pid/status) is pinned into the marker dir — tests/ stays clean.
 *
 * @copyright 2026 Phlix
 * @license   MPL-2.0
 */

declare(strict_types=1);

use Phlix\Hub\Common\Logger\LoggerFactory;
use Phlix\Hub\Relay\RelayOriginGate;
use Phlix\Hub\Relay\RelayProxyProtocol;
use Phlix\Hub\Relay\RelayWorker;
use Psr\Container\ContainerInterface;
use Workerman\Timer;
use Workerman\Worker;

$port = (int) ($argv[1] ?? 0);
$markerDir = (string) ($argv[2] ?? '');
$allowedCsv = (string) ($argv[3] ?? '');

if ($port <= 0 || $markerDir === '') {
    fwrite(STDERR, "usage: origin_gate_child_server.php <port> <markerDir> <allowedOriginsCsv> start\n");
    exit(1);
}

require __DIR__ . '/../../../vendor/autoload.php';

// Keep every workerman artifact inside the test-owned marker dir: defaults
// derive from the START SCRIPT's directory and would dirty tests/Support/.
Worker::$logFile = $markerDir . '/workerman.log';
Worker::$pidFile = $markerDir . '/workerman.pid';
Worker::$statusFile = $markerDir . '/workerman.status';

// The refusal the gate emits is a real log line; give it somewhere real to
// land (S345 law) exactly as the TLS sibling harness does.
$relayLoggerConfig = $markerDir . '/logger.php';
file_put_contents(
    $relayLoggerConfig,
    "<?php return ['default' => 'relay_e2e', 'handlers' => ['relay_e2e' => "
    . "['type' => 'stream', 'path' => '" . $markerDir . "/relay.log', 'level' => 'debug']]];",
);
LoggerFactory::init($relayLoggerConfig);

/**
 * PSR-11 stub with no bindings: the connect hook resolves the rate limiter
 * best-effort (Throwable → null → unlimited), so the Origin gate's verdict and
 * the 101/403 bytes are decided by the gate alone, never by a limiter bucket.
 */
$container = new class implements ContainerInterface {
    #[\Override]
    public function get(string $id): mixed
    {
        throw new RuntimeException('Origin-gate E2E stub container has no bindings: ' . $id);
    }

    #[\Override]
    public function has(string $id): bool
    {
        return false;
    }
};

$entries = [];
if ($allowedCsv !== '') {
    foreach (explode(',', $allowedCsv) as $entry) {
        $entry = trim($entry);
        if ($entry !== '') {
            $entries[] = $entry;
        }
    }
}

$relay = new RelayWorker(
    container: $container,
    port: $port,
    count: 1,
    channelPort: RelayProxyProtocol::DEFAULT_CHANNEL_PORT,
    useTls: false,
    bindHost: '127.0.0.1',
    originGate: new RelayOriginGate($entries),
);

$worker = $relay->start();

$worker->onWorkerStart = static function () use ($markerDir): void {
    file_put_contents($markerDir . '/ready', '1');
    Timer::add(90.0, static function (): void {
        exit(0);
    }, [], false);
};

Worker::runAll();
