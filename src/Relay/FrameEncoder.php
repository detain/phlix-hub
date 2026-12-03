<?php

/**
 * Phlix hub component: Relay.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Relay;

use InvalidArgumentException;
use Phlix\Shared\Relay\RelayFrame;
use Phlix\Shared\Relay\RelayFrameType;
use Phlix\Shared\Relay\RelayWireCodecInterface;

use function json_encode;

/**
 * Encodes RelayFrame objects into binary WebSocket frames.
 *
 * Provides static factory methods for each frame type to simplify encoding.
 * Uses the shared {@see RelayWireCodecInterface} for the underlying binary format.
 *
 * Wire format (all integers big-endian):
 *   [4-byte sequence (uint32)][1-byte frame type][2-byte payload length (uint16)][N payload bytes]
 *
 * Maximum frame payload: 65535 bytes.
 *
 * FRAME lane (scan finding C-06): every byte this class emits is produced by
 * the single canonical encoder {@see FrameDecoder::encodeFrame()}; the server
 * repo's twin is phlix-server src/Hub/RelayMessageFramer.php::encodeFrame(),
 * and the eventual single home is phlix-shared src/Relay/FrameCodec.php
 * (v0.56.0 adoption). All three are pinned byte-identical by the triple
 * wire-corpus tests; see the FrameDecoder class docblock for the full map.
 *
 * @package Phlix\Hub\Relay
 */
final class FrameEncoder
{
    /**
     * tunnel-052: the federation binary-frame classifier on the receiving side
     * (FederationPeerManager::isProtocolShapedFrame) admits binary frames only
     * when the leading uint32 seq's most-significant head byte is 0x00 — i.e.
     * seq < 2^24. Every federation sender emits seq 0 by convention; this cap
     * makes that convention a LOUD law instead of a silent-drop trap: a frame
     * whose seq would break the receiver's head-byte screen is refused at the
     * sending site, never shaped off the wire.
     */
    public const FEDERATION_SEQ_MAX = 0xFFFFFF;

    /**
     * @var RelayWireCodecInterface
     */
    private RelayWireCodecInterface $codec;

    /**
     * tunnel-039: the one lazily-built encoder shared by every static entry
     * point, replacing the per-call self-construction (each of which also
     * allocated a throwaway FrameDecoder for pure-encode work).
     */
    private static ?self $shared = null;

    /**
     * @param RelayWireCodecInterface|null $codec Optional codec (uses FrameDecoder if null).
     */
    public function __construct(?RelayWireCodecInterface $codec = null)
    {
        $this->codec = $codec ?? new FrameDecoder();
    }

    /**
     * tunnel-039: process-wide shared instance backing the static helpers.
     * Encoding is stateless, so one allocation serves all callers.
     */
    public static function sharedInstance(): self
    {
        return self::$shared ??= new self();
    }

    /**
     * Encode a generic frame.
     *
     * @param RelayFrameType $type    Frame type.
     * @param int            $seq     32-bit unsigned sequence number.
     * @param string         $payload Raw byte payload.
     *
     * @return string Binary-encoded frame.
     *
     * @throws InvalidArgumentException If the sequence number is outside uint32
     *         range, or the payload exceeds 65535 bytes.
     */
    public function encode(RelayFrameType $type, int $seq, string $payload): string
    {
        return $this->codec->encode($type, $seq, $payload);
    }

    /**
     * Encode a frame destined for the federation (:8805) binary channel.
     *
     * tunnel-052: identical bytes to {@see encode()} for every admitted seq,
     * plus the federation head-byte law enforced at the SENDING site: seq must
     * satisfy 0 <= seq <= {@see FEDERATION_SEQ_MAX}, or the call fails loud.
     * The receiving classifier screens binary frames on a 0x00 uint32 head
     * byte; a violating frame is therefore refused here rather than silently
     * dropped (shapeless) at the peer.
     *
     * @param RelayFrameType $type    Frame type.
     * @param int            $seq     Federation sequence number (< 2^24).
     * @param string         $payload Raw byte payload.
     *
     * @return string Binary-encoded frame.
     *
     * @throws InvalidArgumentException If the seq violates the federation law
     *         (or the underlying uint32/payload laws via encode()).
     */
    public function encodeFederation(RelayFrameType $type, int $seq, string $payload): string
    {
        if ($seq < 0 || $seq > self::FEDERATION_SEQ_MAX) {
            throw new InvalidArgumentException(
                sprintf(
                    'Federation frames must carry a sequence in 0..%d to satisfy the receiver '
                    . 'head-byte screen (0x00 uint32 head); got %d — refusing to emit a frame '
                    . 'the peer would silently drop',
                    self::FEDERATION_SEQ_MAX,
                    $seq,
                ),
            );
        }

        return $this->codec->encode($type, $seq, $payload);
    }

    /**
     * Encode a HELLO handshake message (JSON text, sent before binary mode).
     *
     * @param string $enrollmentJwt JWT from stored enrollment.
     * @param string $serverId     Server UUID.
     *
     * @return string JSON text frame (not binary-encoded).
     */
    public function encodeHello(string $enrollmentJwt, string $serverId): string
    {
        return $this->codec->encodeHello($enrollmentJwt, $serverId);
    }

    /**
     * Encode a HELLO_ACK handshake response (JSON text, sent before binary mode).
     *
     * @param string $relaySessionId Relay session UUID assigned by hub.
     * @param string $tunnelId        Tunnel UUID assigned by hub.
     *
     * @return string JSON text frame (not binary-encoded).
     */
    public function encodeHelloAck(string $relaySessionId, string $tunnelId): string
    {
        return $this->codec->encodeHelloAck($relaySessionId, $tunnelId);
    }

    /**
     * Encode a HELLO handshake message statically.
     *
     * @param string $enrollmentJwt JWT from stored enrollment.
     * @param string $serverId     Server UUID.
     *
     * @return string JSON text frame (not binary-encoded).
     */
    public static function encodeHelloStatic(string $enrollmentJwt, string $serverId): string
    {
        return self::sharedInstance()->encodeHello($enrollmentJwt, $serverId);
    }

    /**
     * Encode a HELLO_ACK handshake response statically.
     *
     * @param string $relaySessionId Relay session UUID assigned by hub.
     * @param string $tunnelId        Tunnel UUID assigned by hub.
     *
     * @return string JSON text frame (not binary-encoded).
     */
    public static function encodeHelloAckStatic(string $relaySessionId, string $tunnelId): string
    {
        return self::sharedInstance()->encodeHelloAck($relaySessionId, $tunnelId);
    }

    /**
     * Encode a DATA frame (raw bytes forwarded verbatim).
     *
     * @param int    $seq     32-bit unsigned sequence number.
     * @param string $payload Raw byte payload (max 65535 bytes).
     *
     * @return string Binary-encoded frame.
     *
     * @throws InvalidArgumentException If the payload exceeds 65535 bytes.
     */
    public static function data(int $seq, string $payload): string
    {
        return self::sharedInstance()->encode(RelayFrameType::DATA, $seq, $payload);
    }

    /**
     * Encode a CLIENT_CONNECT frame (notification that a client connected).
     *
     * @param int    $seq      32-bit unsigned sequence number.
     * @param string $clientId Client UUID.
     * @param string $sessionId Relay session UUID.
     *
     * @return string Binary-encoded frame.
     */
    public static function clientConnect(int $seq, string $clientId, string $sessionId): string
    {
        $payload = json_encode([
            'client_id' => $clientId,
            'session_id' => $sessionId,
        ], JSON_THROW_ON_ERROR);

        return self::sharedInstance()->encode(RelayFrameType::CLIENT_CONNECT, $seq, $payload);
    }

    /**
     * Encode a CLIENT_DISCONNECT frame (notification that a client disconnected).
     *
     * @param int    $seq      32-bit unsigned sequence number.
     * @param string $clientId Client UUID.
     *
     * @return string Binary-encoded frame.
     */
    public static function clientDisconnect(int $seq, string $clientId): string
    {
        $payload = json_encode([
            'client_id' => $clientId,
        ], JSON_THROW_ON_ERROR);

        return self::sharedInstance()->encode(RelayFrameType::CLIENT_DISCONNECT, $seq, $payload);
    }

    /**
     * Encode a HEARTBEAT frame (keep-alive probe/ack).
     *
     * @param int $seq 32-bit unsigned sequence number.
     *
     * @return string Binary-encoded frame.
     */
    public static function heartbeat(int $seq): string
    {
        return self::sharedInstance()->encode(RelayFrameType::HEARTBEAT, $seq, '');
    }

    /**
     * Encode a DISCONNECTED frame (server tunnel closed, client should reconnect).
     *
     * @param int    $seq    32-bit unsigned sequence number.
     * @param string $reason Human-readable close reason.
     *
     * @return string Binary-encoded frame.
     */
    public static function disconnected(int $seq, string $reason): string
    {
        $payload = json_encode([
            'reason' => $reason,
        ], JSON_THROW_ON_ERROR);

        return self::sharedInstance()->encode(RelayFrameType::DISCONNECTED, $seq, $payload);
    }

    /**
     * Encode an ERROR frame.
     *
     * @param int    $seq    32-bit unsigned sequence number.
     * @param string $code  Error code.
     * @param string $message Error message.
     *
     * @return string Binary-encoded frame.
     */
    public static function error(int $seq, string $code, string $message): string
    {
        $payload = json_encode([
            'code' => $code,
            'message' => $message,
        ], JSON_THROW_ON_ERROR);

        return self::sharedInstance()->encode(RelayFrameType::ERROR, $seq, $payload);
    }

    /**
     * Create a RelayFrame from encoded bytes.
     *
     * @param string $bytes Raw encoded bytes.
     *
     * @return RelayFrame|null Decoded frame, or null if incomplete.
     */
    public static function decode(string $bytes): ?RelayFrame
    {
        $decoder = new FrameDecoder();
        return $decoder->decode($bytes);
    }
}
