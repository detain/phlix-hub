<?php

/**
 * Phlix hub component: Relay.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Relay;

use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Relay\FrameDecoder;
use Phlix\Hub\Relay\FrameEncoder;
use Phlix\Shared\Relay\RelayFrame;
use Phlix\Shared\Relay\RelayFrameType;
use Workerman\Connection\TcpConnection;

use function time;

/**
 * Represents a single client WebSocket connection multiplexed through a tunnel.
 *
 * Each remote client connects to the hub via WSS and is tracked as a
 * ClientConnection attached to a specific server Tunnel.
 *
 * @package Phlix\Hub\Relay
 */
final class ClientConnection
{
    /**
     * Burst window, in seconds, used to size the per-connection throttle token
     * bucket ({@see $throttleBucket}). Capacity = rate × this, i.e. a
     * freshly-mounted stream may burst up to ~1 second of data immediately for a
     * snappy start, then settle to the sustained per-user cap.
     *
     * ⚠ S191 — this is an ALIAS, not a second copy. It previously repeated the
     * literal `1.0` alongside {@see TokenBucket::THROTTLE_BURST_SECONDS} with only
     * a docblock asking the two to "stay identical" and nothing enforcing it, so
     * the WS relay path (S42) and the HTTP-over-relay proxy path (S43) could drift
     * to different effective caps silently. Deriving the value makes that drift
     * unrepresentable rather than merely detectable: TokenBucket owns the window,
     * and this constant is retained because it is the public name the WS path and
     * its tests refer to. Do NOT re-inline a literal here.
     */
    public const float THROTTLE_BURST_SECONDS = TokenBucket::THROTTLE_BURST_SECONDS;

    /**
     * @param TcpConnection        $clientWs   Workerman connection to the client.
     * @param string               $serverId   Server UUID this client is connected through.
     * @param string               $clientId   Client UUID (assigned by the hub).
     * @param StructuredLogger     $logger     Structured logger for relay events.
     * @param string               $sessionId  Optional relay session ID for this client.
     * @param int                  $throttleBps Per-user sustained relay rate cap in BITS/sec
     *                                          (S41/S42, phlix-docs docs/old/updates.md #50). `0` = Unlimited: no
     *                                          bucket is built and {@see Tunnel::sendToClient()}
     *                                          takes the unthrottled fast path. Resolved from the
     *                                          owning user's `throttle_bps` at mount time
     *                                          ({@see \Phlix\Hub\Relay\TunnelManager::acceptClient()}).
     */
    public function __construct(
        public readonly TcpConnection $clientWs,
        public readonly string $serverId,
        public readonly string $clientId,
        StructuredLogger $logger,
        public readonly string $sessionId = '',
        public readonly int $throttleBps = 0,
    ) {
        $this->lastFrameAt = time();
        $this->tunnel = null;
        $this->logger = $logger;

        // Build the per-connection token bucket only when a real cap applies.
        // 0 = Unlimited leaves $throttleBucket null so the send path is bypassed
        // entirely (no bucket, no queue, no timer overhead).
        if ($throttleBps > 0) {
            $ratePerSecond = (float) $throttleBps / 8.0; // bits/sec → bytes/sec
            $this->throttleBucket = new TokenBucket(
                $ratePerSecond,
                $ratePerSecond * self::THROTTLE_BURST_SECONDS,
            );
        }
    }

    /**
     * @var Tunnel|null Tunnel this client is attached to.
     */
    public ?Tunnel $tunnel;

    /**
     * @var int Per-client channel id assigned by the tunnel at register time
     *          (1, 2, 3, …). 0 means "not yet assigned". Travels in the `seq`
     *          field of this client's CLIENT_CONNECT / DATA / CLIENT_DISCONNECT
     *          frames so the server can demultiplex per client.
     */
    public int $channelId = 0;

    /**
     * @var StructuredLogger Logger for relay events.
     */
    private readonly StructuredLogger $logger;

    /**
     * @var int Timestamp of the last frame received from the client.
     */
    public int $lastFrameAt;

    /**
     * @var TokenBucket|null Per-connection byte-rate token bucket enforcing this
     *          user's relay throttle (S42, phlix-docs docs/old/updates.md #50). Null when the user is
     *          Unlimited ({@see $throttleBps} `=== 0`). Public so the owning
     *          {@see Tunnel} can consult/debit it on the server→client data path
     *          (and so tests can inject a bucket seeded at a known clock base for
     *          deterministic rate assertions); it is otherwise mutated only by
     *          {@see Tunnel::drainThrottled()}.
     */
    public ?TokenBucket $throttleBucket = null;

    /**
     * @var int|null Workerman timer id of the throttle drain timer for this
     *          connection (S42). Armed by {@see Tunnel::armThrottleDrain()} when a
     *          throttled frame is queued and cancelled once the queue drains, so a
     *          stream that keeps up never carries idle timer overhead. Null when no
     *          drain is currently scheduled.
     */
    public ?int $throttleDrainTimerId = null;

    /**
     * Whether this connection is bandwidth-throttled (a finite per-user cap
     * applies). `false` means Unlimited ({@see $throttleBps} `=== 0`), in which
     * case the send path bypasses the token bucket entirely.
     *
     * @return bool
     */
    public function isThrottled(): bool
    {
        return $this->throttleBps > 0;
    }

    /**
     * Handle an incoming message from the client.
     *
     * Only TYPE_DATA frames are forwarded to the server.
     * Other frame types are logged and discarded.
     *
     * @param string            $data   Raw bytes from the client WebSocket.
     * @param FrameDecoder      $decoder Frame decoder for parsing binary frames.
     *
     * @return void
     */
    public function onMessage(string $data, FrameDecoder $decoder): void
    {
        $this->lastFrameAt = time();

        try {
            // L-3: drain every complete frame batched into this WS message —
            // a single decode() per message left residual frames stranded in
            // the buffer until the next one arrived.
            $frames = $decoder->decodeAll($data);
        } catch (InvalidFrameTypeException $e) {
            // Undecodable frame or a buffer-overflow attack from the client
            // (H-R7: a dribbling / oversized-length client can otherwise grow the
            // decode buffer without bound). Left unhandled this escapes the
            // Workerman message callback and stops the client relay worker. Close
            // this client's connection cleanly instead.
            $this->logger->warning('Relay: undecodable frame from client, closing connection', [
                'server_id' => $this->serverId,
                'client_id' => $this->clientId,
                'error' => $e->getMessage(),
            ]);
            $this->close();
            return;
        }

        foreach ($frames as $frame) {
            // Only TYPE_DATA frames are forwarded to the server
            if ($frame->type !== RelayFrameType::DATA) {
                $this->onNonDataFrame($frame);
                continue;
            }

            // Forward DATA frames to the server via the tunnel, tagged with this
            // client's channel id so the server routes them to the right local conn.
            if ($this->tunnel !== null) {
                $this->tunnel->sendClientData($this, $frame);
            }
        }
    }

    /**
     * Handle a non-DATA frame from the client.
     *
     * Logs a warning and sends TYPE_ERROR back to the client.
     * Only DATA frames are forwarded through the tunnel.
     *
     * @param RelayFrame $frame The non-DATA frame.
     *
     * @return void
     */
    private function onNonDataFrame(RelayFrame $frame): void
    {
        // Log warning about unexpected frame type
        $this->logger->warning('Relay: unexpected frame type from client, sending error', [
            'server_id' => $this->serverId,
            'client_id' => $this->clientId,
            'frame_type' => $frame->type->label(),
            'seq' => $frame->seq,
        ]);

        // Send TYPE_ERROR back to the client. L-3: use FrameEncoder::error so
        // the payload carries the wire-standard {code,message} shape — the old
        // ad-hoc {"error": msg} shape desynced any client parsing error frames
        // uniformly across the relay protocol.
        //
        // Wire law: `code` must be a REGISTERED @phlix/contracts code; the
        // human condition rides `message`. Chosen: the registered generic
        // `invalid_request` (contracts src/errors.ts common.INVALID_REQUEST —
        // "srv QuickConnectController.php:258,301 · hub InviteLinkController.php:110"),
        // same re-anchoring family as FederationController::badRequest at
        // f30e8a7. Rejected siblings by meaning: `relay.encode_error` is
        // registered for the hub's OWN frame-encode failures (contracts entry:
        // "hub RelayProxyManager.php:278") — this site's encoder succeeded, the
        // CLIENT's frame was unacceptable; `hub.protocol_unsupported` is
        // registered for `protocol`-header negotiation refusals (contracts
        // entry: "400 when the `protocol` header is absent or not `phlix-hub`")
        // — this connection already negotiated and the failure is per-request,
        // not per-protocol. The old fad2f2a-era literal 'invalid_frame_type'
        // was never registered; the full condition remains in `message`.
        $this->sendRaw(FrameEncoder::error(0, 'invalid_request', 'Unexpected frame type: ' . $frame->type->label()));
    }

    /**
     * Handle client WebSocket close event.
     *
     * Notifies the tunnel to send TYPE_CLIENT_DISCONNECT upstream.
     *
     * @return void
     */
    public function onClose(): void
    {
        if ($this->tunnel !== null) {
            $this->tunnel->removeClient($this);
        }
    }

    /**
     * Send a raw encoded frame to the client.
     *
     * @param string $encodedFrame Already-encoded binary frame.
     *
     * @return bool True if the frame was placed in the send buffer, false if
     *              the send buffer is full (caller should apply backpressure).
     */
    public function sendRaw(string $encodedFrame): bool
    {
        $result = $this->clientWs->send($encodedFrame);
        return $result !== false;
    }

    /**
     * Send a frame to the client.
     *
     * @param RelayFrame $frame Frame to send.
     * @param FrameEncoder $encoder Encoder to use.
     *
     * @return bool True if the frame was placed in the send buffer, false if
     *              the send buffer is full (caller should apply backpressure).
     */
    public function send(RelayFrame $frame, FrameEncoder $encoder): bool
    {
        $encoded = $encoder->encode($frame->type, $frame->seq, $frame->payload);
        $result = $this->clientWs->send($encoded);
        return $result !== false;
    }

    /**
     * Close the client connection.
     *
     * @return void
     */
    public function close(): void
    {
        $this->clientWs->close();
    }

    /**
     * Touch the last frame timestamp (called on any activity).
     *
     * @return void
     */
    public function touchLastFrame(): void
    {
        $this->lastFrameAt = time();
    }
}
