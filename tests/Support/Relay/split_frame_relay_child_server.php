<?php

/**
 * A throwaway PLAINTEXT WebSocket listener that reassembles byte-sliced relay
 * frames with the PRODUCTION decoder and echoes each decoded frame's ORIGINAL
 * wire slice back verbatim — the tunnel-014 pass-through law, put over a real
 * socket pair.
 *
 * argv: <port> <markerDir> start
 *
 * S-tunnel-036 (finding hub-tunnel-055). The finding is that frame-splitting was
 * only ever proven by in-process doubles: FrameDecoderTest cuts PHP strings and
 * calls decodeAll() in the same address space, so the claim "a peer that writes
 * a frame in pieces still gets one whole frame" was never observed across a
 * process boundary. This child makes it observable.
 *
 * ## What is real here and what is replaced
 *
 * REAL: the OS socket, the TCP segmentation, Workerman's `websocket://` protocol
 * (HTTP Upgrade, inbound deframing, per-message onMessage dispatch, outbound
 * framing), and the stateful {@see FrameDecoder} — the very class
 * {@see \Phlix\Hub\Relay\Tunnel} holds as its one `$serverDecoder`, driven
 * through the very call Tunnel::onServerData makes, `decodeAllWithRaw()`.
 *
 * REPLACED: everything downstream of the decode. Tunnel's next act is
 * `handleBinaryFrame()`, which routes by channel id into a ClientConnection and
 * pays a RelaySessionManager (a database) for byte accounting. None of that is
 * part of a reassembly claim, and dragging it in would make this a DB test
 * wearing a socket costume. So the child applies Tunnel's forwarding law — send
 * the raw slice, never a re-encode — back down the SAME socket it arrived on,
 * and the parent decodes that echo with an INDEPENDENT fresh decoder. The
 * assertion therefore rests on bytes that crossed the socket twice, not on this
 * child's own report about itself. The marker file below is diagnostics only.
 *
 * Per-connection state is keyed by `spl_object_id` exactly as production keys
 * its own (Tunnel holds one decoder per tunnel; FederationRelayController keeps
 * a `$connDecoders` map), so two sockets to this one child can never share a
 * decode buffer — the isolation leg of the sibling test proves that.
 *
 * All Workerman scratch (log/pid/status) is pinned into the marker dir so
 * tests/ stays clean, and a 90 s watchdog exits the child whatever happens.
 *
 * @copyright 2026 Phlix
 * @license   MPL-2.0
 */

declare(strict_types=1);

use Phlix\Hub\Relay\FrameBufferOverflowException;
use Phlix\Hub\Relay\FrameDecoder;
use Phlix\Hub\Relay\InvalidFrameTypeException;
use Workerman\Connection\TcpConnection;
use Workerman\Protocols\Http\Request;
use Workerman\Protocols\Websocket;
use Workerman\Timer;
use Workerman\Worker;

$port = (int) ($argv[1] ?? 0);
$markerDir = (string) ($argv[2] ?? '');

if ($port <= 0 || $markerDir === '') {
    fwrite(STDERR, "usage: split_frame_relay_child_server.php <port> <markerDir> start\n");
    exit(1);
}

require __DIR__ . '/../../../vendor/autoload.php';

// Keep every workerman artifact inside the test-owned marker dir: defaults
// derive from the START SCRIPT's directory and would dirty tests/Support/.
Worker::$logFile = $markerDir . '/workerman.log';
Worker::$pidFile = $markerDir . '/workerman.pid';
Worker::$statusFile = $markerDir . '/workerman.status';

/**
 * One stateful decoder per live connection — the shape Tunnel::$serverDecoder
 * has, held for the life of the connection so a partial frame survives between
 * onMessage calls. This is the entire subject of the test.
 *
 * @var array<int, FrameDecoder> $decoders
 */
$decoders = [];

/**
 * Append one diagnostic line. Never an assertion source: the parent proves
 * reassembly from the echoed bytes, and reads this only to explain a failure.
 *
 * @param array<string, mixed> $fields
 */
$record = static function (string $kind, array $fields) use ($markerDir): void {
    file_put_contents(
        $markerDir . '/decode.jsonl',
        json_encode(array_merge(['kind' => $kind], $fields), JSON_THROW_ON_ERROR) . "\n",
        FILE_APPEND,
    );
};

$worker = new Worker('websocket://127.0.0.1:' . $port);
$worker->name = 'phlix-hub-split-frame-relay-child';
$worker->count = 1;

$worker->onWorkerStart = static function () use ($markerDir): void {
    file_put_contents($markerDir . '/ready', '1');
    Timer::add(90.0, static function (): void {
        exit(0);
    }, [], false);
};

$worker->onWebSocketConnect = static function (
    TcpConnection $connection,
    Request $request,
) use (
    &$decoders,
    $record,
): void {
    $id = spl_object_id($connection);
    $decoders[$id] = new FrameDecoder();
    $record('connect', ['conn' => $id, 'path' => $request->path()]);
};

$worker->onMessage = static function (
    TcpConnection $connection,
    string $data,
) use (
    &$decoders,
    $record,
): void {
    $id = spl_object_id($connection);

    // Tunnel lazily constructs this seam too rather than trusting the upgrade
    // hook to have run: a message that arrives without a registered decoder
    // gets its own, never a shared one.
    $decoder = $decoders[$id] ?? new FrameDecoder();
    $decoders[$id] = $decoder;

    try {
        // The exact call Tunnel::onServerData makes: drain EVERY complete frame
        // batched into this message and keep each one's byte-identical wire
        // slice, while any partial tail stays buffered for the next message.
        $frames = $decoder->decodeAllWithRaw($data);
    } catch (FrameBufferOverflowException | InvalidFrameTypeException $e) {
        // Tunnel's law: a decode fault is contained, named and the connection
        // closed — never allowed to escape the message callback.
        $record('throw', [
            'conn' => $id,
            'class' => get_class($e),
            'error' => $e->getMessage(),
            'bytes' => strlen($data),
        ]);
        $connection->close();

        return;
    }

    // The vendor defaults sends to the TEXT opcode; relay payloads routinely
    // carry bytes that are not valid UTF-8, so pin BINARY the way both
    // production lanes do before any framed write.
    /** @psalm-suppress UndefinedPropertyAssignment */
    $connection->websocketType = Websocket::BINARY_TYPE_ARRAYBUFFER;

    /** @var list<array{seq: int, type: int, len: int}> $echoed */
    $echoed = [];
    foreach ($frames as [$frame, $rawFrameBytes]) {
        // tunnel-014: forward the ORIGINAL slice. Re-encoding here would make the
        // parent's round trip prove only that the encoder and decoder agree with
        // each other, which is what the in-process doubles already say.
        $connection->send($rawFrameBytes);
        $echoed[] = ['seq' => $frame->seq, 'type' => $frame->type->value, 'len' => strlen($frame->payload)];
    }

    $record('message', [
        'conn' => $id,
        'bytes' => strlen($data),
        'frames' => count($frames),
        'residual' => $decoder->getBufferSize(),
        'echoed' => $echoed,
    ]);
};

$worker->onClose = static function (
    TcpConnection $connection,
) use (
    &$decoders,
    $record,
): void {
    $id = spl_object_id($connection);
    $decoder = $decoders[$id] ?? null;
    $record('close', [
        'conn' => $id,
        'residual' => $decoder === null ? -1 : $decoder->getBufferSize(),
    ]);
    unset($decoders[$id]);
};

Worker::runAll();
