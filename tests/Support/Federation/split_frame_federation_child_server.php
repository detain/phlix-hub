<?php

/**
 * A throwaway PLAINTEXT WebSocket listener standing in for the MASTER side of
 * the :8805 federation link: it reassembles byte-sliced federation frames with
 * the PRODUCTION decoder and reports every frame it dispatches.
 *
 * argv: <port> <markerDir> start
 *
 * S-tunnel-036 (finding hub-tunnel-055) — the federation twin of
 * ../Relay/split_frame_relay_child_server.php. The relay twin can prove
 * reassembly by echoing the wire slice back; the federation lane has no
 * pass-through to echo, because its law is decode-then-DISPATCH. So this child
 * reports each dispatched frame's identity (type, sequence, payload digest) back
 * over the real socket and the parent asserts those reports against ground
 * truth it generated itself — a report naming a frame that was never sent, or
 * missing one that was, fails in the parent rather than going unnoticed.
 *
 * ## Which production seam is mirrored
 *
 * FederationRelayController is the master-side :8805 handler this harness
 * replaces the tail of:
 *
 *  - `onConnect()` registers one fresh {@see FrameDecoder} per connection in a
 *    static `$connDecoders` map keyed by `spl_object_id` — replicated here, so
 *    the per-connection-buffered-tail law the test measures is the law
 *    production runs;
 *  - `handleBinaryMessage()` calls `$decoder->decodeAll($data)` (hub-tunnel-028:
 *    drain EVERY frame batched into one WS message, since a single decode() left
 *    residue stranded until the next message) and closes with `invalid_frame` on
 *    an InvalidFrameTypeException instead of letting it escape the Workerman
 *    callback — both replicated;
 *  - what follows in production is `FederationFrameHandler::handleBinaryFrame()`
 *    (identity-of-carrier checks, share rows, DB writes). That is downstream of
 *    reassembly and is not this seat's claim, so it is replaced by the report.
 *
 * The leaf-side twin of the same drain is
 * {@see \Phlix\Hub\Federation\FederationPeerManager::handleBinaryFrame()}, which
 * calls the same decodeAll() on the same class; a pass here is a pass for both
 * arms of the link.
 *
 * Frames are expected on the BINARY seam only: the controller's text/binary
 * classifier runs upstream of the code mirrored here and is not part of a
 * reassembly claim, so the parent sends genuine binary messages.
 *
 * All Workerman scratch is pinned into the marker dir and a 90 s watchdog exits
 * the child whatever happens.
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
    fwrite(STDERR, "usage: split_frame_federation_child_server.php <port> <markerDir> start\n");
    exit(1);
}

require __DIR__ . '/../../../vendor/autoload.php';

// Keep every workerman artifact inside the test-owned marker dir: defaults
// derive from the START SCRIPT's directory and would dirty tests/Support/.
Worker::$logFile = $markerDir . '/workerman.log';
Worker::$pidFile = $markerDir . '/workerman.pid';
Worker::$statusFile = $markerDir . '/workerman.status';

/**
 * Per-connection stateful decoders, the same map shape
 * FederationRelayController::$connDecoders holds — one decoder per socket, so a
 * partial tail buffered for peer A can never be completed by peer B's bytes.
 *
 * @var array<int, FrameDecoder> $decoders
 */
$decoders = [];

/**
 * Push one dispatch report to the parent as a WS TEXT message.
 *
 * @param array<string, mixed> $fields
 */
$report = static function (TcpConnection $connection, string $kind, array $fields): void {
    /** @psalm-suppress UndefinedPropertyAssignment */
    $connection->websocketType = Websocket::BINARY_TYPE_BLOB;

    $connection->send(json_encode(array_merge(['kind' => $kind], $fields), JSON_THROW_ON_ERROR));
};

/**
 * Append the same record to the marker file: diagnostics for a failure, never
 * the thing asserted.
 *
 * @param array<string, mixed> $fields
 */
$record = static function (string $kind, array $fields) use ($markerDir): void {
    file_put_contents(
        $markerDir . '/dispatch.jsonl',
        json_encode(array_merge(['kind' => $kind], $fields), JSON_THROW_ON_ERROR) . "\n",
        FILE_APPEND,
    );
};

$worker = new Worker('websocket://127.0.0.1:' . $port);
$worker->name = 'phlix-hub-split-frame-federation-child';
$worker->count = 1;

$worker->onWorkerStart = static function () use ($markerDir): void {
    file_put_contents($markerDir . '/ready', '1');
    Timer::add(90.0, static function (): void {
        exit(0);
    }, [], false);
};

// FederationRelayController::onConnect() registers the decoder here, before any
// frame can arrive — the shape mirrored, not invented.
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
    $report,
    $record,
): void {
    $id = spl_object_id($connection);
    $decoder = $decoders[$id] ?? null;

    if ($decoder === null) {
        // The controller's own answer to a connection it has no decoder for.
        $connection->close('internal_error');

        return;
    }

    try {
        // hub-tunnel-028: drain EVERY frame batched into this WS message. A
        // single decode() per message left every later frame stranded in the
        // per-connection buffer until the next message arrived.
        $frames = $decoder->decodeAll($data);
    } catch (FrameBufferOverflowException | InvalidFrameTypeException $e) {
        $report($connection, 'throw', ['conn' => $id, 'class' => get_class($e), 'error' => $e->getMessage()]);
        $record('throw', ['conn' => $id, 'class' => get_class($e), 'error' => $e->getMessage()]);
        $connection->close('invalid_frame');

        return;
    }

    foreach ($frames as $frame) {
        // The decoder hands back a validated enum case, so the label is always
        // available: RelayFrameType::isValid() already screened the type byte on
        // the way in.
        $fields = [
            'conn' => $id,
            'seq' => $frame->seq,
            'type' => $frame->type->value,
            'label' => $frame->type->label(),
            'payloadLen' => strlen($frame->payload),
            'payloadSha256' => hash('sha256', $frame->payload),
            'residual' => $decoder->getBufferSize(),
        ];

        $report($connection, 'dispatch', $fields);
        $record('dispatch', $fields);
    }
};

$worker->onClose = static function (TcpConnection $connection) use (
    &$decoders,
    $record,
): void {
    $id = spl_object_id($connection);
    $decoder = $decoders[$id] ?? null;
    $record('close', ['conn' => $id, 'residual' => $decoder === null ? -1 : $decoder->getBufferSize()]);
    unset($decoders[$id]);
};

Worker::runAll();
