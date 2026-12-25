<?php

/**
 * Phlix hub component: Controllers.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Http\Controllers;

use Phlix\Hub\Federation\FederationConnectionManager;
use Phlix\Hub\Federation\FederationFrameHandler;
use Phlix\Hub\Relay\FrameDecoder;
use Phlix\Hub\Relay\InvalidFrameTypeException;
use Phlix\Shared\Support\Json;
use RuntimeException;
use Throwable;
use Workerman\Connection\ConnectionInterface;
use Workerman\Connection\TcpConnection;
use Workerman\Protocols\Websocket;

use function ord;
use function spl_object_id;

/**
 * Master-side WebSocket handler for hub-to-hub federation connections.
 *
 * Handles inbound WS connections from leaf hubs at `/relay/federation/{hub_id}`.
 * The connection is validated at WS upgrade time by the owning
 * {@see FederationWorker}. Once connected, this controller:
 *   - Stores the connection in {@see FederationConnectionManager}
 *   - Dispatches handshake text frames (inbound `hub_hello` /
 *     `hub_hello_auth`) to {@see FederationFrameHandler::handleTextFrame()}
 *   - Dispatches binary frames (HEARTBEAT, etc.) to {@see FederationFrameHandler::handleBinaryFrame()}
 *
 * @package Phlix\Hub\Http\Controllers
 */
final class FederationRelayController
{
    /**
     * Map of connection ID → hub ID for active federation connections.
     *
     * @var array<int, string>
     */
    private static array $connHubIds = [];

    /**
     * @var array<int, FrameDecoder>
     */
    private static array $connDecoders = [];

    public function __construct(
        private readonly FederationFrameHandler $frameHandler,
        private readonly FederationConnectionManager $connMgr,
    ) {
    }

    /**
     * Handle a new federation WebSocket connection from a leaf hub.
     *
     * Called by {@see FederationWorker::onWebSocketConnect()} after the
     * worker has validated the hub_id is a known peer. Stores the
     * connection and prepares for incoming frames.
     *
     * @param ConnectionInterface $connection Workerman WS connection.
     * @param string              $hubId       Leaf hub UUID from the route path.
     *
     * @return void
     */
    public function onConnect(ConnectionInterface $connection, string $hubId): void
    {
        // M-B (review hub__asphp): pin the BINARY opcode (0x82) at the single
        // master-side registration seam — every later send on this connection
        // (controller, connection manager, frame handler, push dispatcher)
        // reuses the same object, and the vendored Ws/Websocket encoders
        // default to the TEXT opcode while DATA payloads routinely carry bytes
        // that are not valid UTF-8. The raw handshake response bypasses the
        // encoder, and the vendor only `??=`-defaults the type after handshake
        // completion, so this pre-set pin governs every framed send.
        if (!$connection instanceof TcpConnection) {
            throw new RuntimeException(
                'Federation relay controller requires a Workerman TCP connection to pin the binary opcode',
            );
        }

        // The vendored Workerman exposes $websocketType as a magic @property
        // that Psalm does not resolve on this pinned version.
        /** @psalm-suppress UndefinedPropertyAssignment */
        $connection->websocketType = Websocket::BINARY_TYPE_ARRAYBUFFER;

        // S-tunnel-06: registration goes through the manager FIRST because it
        // can REFUSE a newcomer that presents the same hub_id as a
        // verified-live incumbent (flap-DoS law: an unverified socket must
        // never evict proven state). Refusing BEFORE the static maps are
        // touched means a rejected connection leaves no per-connection state
        // behind — its later onClose finds no entry here and is a no-op, and
        // the worker's own map cleanup is its onClose's unwritten routine.
        if (!$this->connMgr->addConnection($hubId, $connection)) {
            $connection->close('verified_incumbent_present');
            return;
        }

        $connId = spl_object_id($connection);

        // Store hubId → connection mapping
        self::$connHubIds[$connId] = $hubId;
        self::$connDecoders[$connId] = new FrameDecoder();
    }

    /**
     * Handle an incoming WebSocket message from a federation peer.
     *
     * Detects text vs binary by checking the first byte (null byte = binary
     * frame prefix per the RelayFrame wire format). Text frames carry the
     * `hub_hello`-family handshake JSON (`hub_hello` / `hub_hello_auth` inbound);
     * binary frames carry relay frames (HEARTBEAT, etc.).
     *
     * @param ConnectionInterface $connection WS connection that received the frame.
     * @param string              $data       Raw frame payload.
     *
     * @return void
     */
    public function onMessage(ConnectionInterface $connection, string $data): void
    {
        $connId = spl_object_id($connection);
        $hubId = self::$connHubIds[$connId] ?? null;

        if ($hubId === null) {
            $connection->close('unknown_connection');
            return;
        }

        // Detect text vs binary frame
        // Text JSON frames: first byte is not \x00
        // Binary relay frames: first byte is \x00 (the encoded seq number starts with 0x00 often)
        // More precisely: check if the payload is valid UTF-8 JSON starting with '{'
        // hub-tunnel-027: the ingress parses ONCE, here, at the handler's
        // own depth-4 ceiling — the leaf seam's out-param idiom
        // (FederationPeerManager::isProtocolShapedFrame). The parsed envelope
        // rides into the handler so the bytes are never re-decoded, and a
        // payload nested past depth 4 dies AT this seam instead of paying a
        // default-depth (512) classification parse that defeated the
        // depth-4 hardening downstream.
        $decodedEnvelope = null;
        if ($this->isTextFrame($data, $decodedEnvelope)) {
            // The arriving connection object rides along: the H-4 `hub_hello_auth`
            // proof is bound to its carrier socket, so the handler can refuse
            // a proof delivered over a superseded connection.
            $error = $this->frameHandler->handleTextFrame($hubId, $data, $connection, $decodedEnvelope);
            if ($error !== null) {
                $connection->close($error);
            }
        } else {
            $this->handleBinaryMessage($connId, $hubId, $connection, $data);
        }
    }

    /**
     * Handle a binary WebSocket message using the frame decoder.
     *
     * @param int                 $connId     Connection ID.
     * @param string             $hubId      Leaf hub UUID.
     * @param ConnectionInterface $connection WS connection.
     * @param string             $data       Raw binary data.
     *
     * @return void
     */
    private function handleBinaryMessage(
        int $connId,
        string $hubId,
        ConnectionInterface $connection,
        string $data,
    ): void {
        $decoder = self::$connDecoders[$connId] ?? null;
        if ($decoder === null) {
            $connection->close('internal_error');
            return;
        }

        try {
            // hub-tunnel-028 (S-tunnel-052): drain EVERY complete frame
            // batched into one WS message — the L-3 law of the relay lanes
            // (ClientConnection/Tunnel), now on the federation master arm and
            // mirrored by its leaf twin (FederationPeerManager::handleBinaryFrame).
            // A single decode() per message left residue stranded in the
            // per-connection buffer until the next message arrived.
            $frames = $decoder->decodeAll($data);
        } catch (InvalidFrameTypeException) {
            // Undecodable frame or a decode-buffer overflow (H-R7) from a leaf
            // hub. Escaping here would fatal out of the Workerman callback; close
            // the federation connection cleanly instead.
            $connection->close('invalid_frame');
            return;
        }

        foreach ($frames as $frame) {
            // hub-tunnel-029: the arriving connection rides along — the binary
            // lane applies the same identity-of-carrier law as the text lane, so
            // the handler can refuse bytes delivered over a superseded socket.
            $this->frameHandler->handleBinaryFrame($hubId, $frame->payload, $frame->type->value, $connection);
        }
    }

    /**
     * Determine whether an incoming frame payload is a text (JSON) frame.
     *
     * Text frames are valid UTF-8 JSON objects/arrays (the handshake
     * messages are all JSON objects). The assoc flag is load-bearing:
     * `json_decode(..., false)` hands back a stdClass for every object and
     * an array-or-scalar acceptance test then silently misroutes EVERY
     * hub_hello into the binary decoder — the master-side twin of the
     * leaf-side defect fixed at 519c0c0 (`FederationPeerManager::isTextFrame`).
     * Acceptance after assoc decoding is `is_array`, which covers both JSON
     * objects and JSON arrays; bare scalars (`123`, `"x"`) are NOT handshake
     * text and fall to the binary decoder, whose refusal is the honest path
     * (the pre-fix `is_scalar` arm invited them into the handshake instead).
     *
     * hub-tunnel-027: the classifier IS the ingress parse — it decodes at
     * the payload sink's own depth-4 ceiling and hands the envelope out by
     * reference (the leaf seam's out-param idiom,
     * {@see \Phlix\Hub\Federation\FederationPeerManager::isProtocolShapedFrame()}).
     * The pre-fix form parsed at the DEFAULT depth (512), so a hostile
     * 512-deep document classified as text here and only died at the
     * handler's depth-4 re-parse: the seam's own budget silently defeated
     * the hardening downstream, and every honest frame paid two parses.
     * Now the depth-4 refusal happens AT this seam (the too-deep payload
     * falls to the binary decoder, whose refusal closes the link) and the
     * envelope is never decoded twice.
     *
     * @param string                    $data     Raw frame payload.
     * @param array<array-key, mixed>|null $decodedEnvelope Out: the parsed
     *        envelope when (and only when) the payload is text-shaped.
     *
     * @return bool True for text/JSON frames, false for binary.
     */
    private function isTextFrame(string $data, ?array &$decodedEnvelope = null): bool
    {
        if ($data === '') {
            return false;
        }

        // Binary frames per the RelayFrame spec start with a 4-byte big-endian
        // sequence number: a 0x00 first byte with at least the 7-byte minimum
        // frame header is a binary RelayFrame (the leaf-side twin keeps this
        // exact guard).
        $firstByte = ord($data[0]);

        // If first byte is 0x00 and data is at least 7 bytes (minimum frame header),
        // it's almost certainly a binary RelayFrame (sequence number starts with 0).
        if ($firstByte === 0x00 && strlen($data) >= 7) {
            return false;
        }

        // Otherwise it must parse as a JSON object/array to be handshake text —
        // at the sink's depth-4 ceiling. Depth exhaustion throws (the seam's
        // documented structural class); a past-depth payload is refused HERE
        // and falls to the binary decoder's honest close, never into the
        // handshake.
        try {
            /** @var mixed $decoded */
            $decoded = Json::decodeInbound($data, 4);
        } catch (Throwable) {
            return false;
        }

        if (!is_array($decoded)) {
            return false;
        }

        /** @var array<array-key, mixed> $decoded JSON-decoded assoc keys. */
        $decodedEnvelope = $decoded;

        return true;
    }

    /**
     * Handle a federation connection close.
     *
     * M-6: removal goes through the frame handler's IDENTITY-checked path
     * (the closing object must still be the registered one) so a late close
     * from a superseded connection neither unmaps the new link nor marks the
     * peer disconnected; live session rows are closed and the peer is marked
     * 'disconnected' so DB state converges with the socket state.
     *
     * @param ConnectionInterface $connection WS connection that closed.
     *
     * @return void
     */
    public function onClose(ConnectionInterface $connection): void
    {
        $connId = spl_object_id($connection);
        $hubId = self::$connHubIds[$connId] ?? null;

        if ($hubId !== null) {
            // Map cleanup must survive a throwing handler (review hub__asphp
            // M-A): handleConnectionClosed does live DB work, and a leak here
            // would alias a recycled spl_object_id onto a dead hub's entry.
            // Containment/logging belongs to the worker's S312 barrier — the
            // throw re-runs from here on purpose, once the invariants hold.
            try {
                $this->frameHandler->handleConnectionClosed($hubId, $connection);
            } finally {
                unset(self::$connHubIds[$connId], self::$connDecoders[$connId]);
            }
        }
    }
}
