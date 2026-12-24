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
use function pack;
use function strlen;
use function unpack;

/**
 * Decodes binary WebSocket frames into RelayFrame objects.
 *
 * Implements {@see RelayWireCodecInterface} for the multiplexed relay protocol.
 *
 * Wire format (all integers big-endian):
 *   [4-byte sequence (uint32)][1-byte frame type][2-byte payload length (uint16)][N payload bytes]
 *
 * Maximum frame payload: 65535 bytes.
 *
 * @package Phlix\Hub\Relay
 */
final class FrameDecoder implements RelayWireCodecInterface
{
    /**
     * Maximum buffer size (128 KB = 2× max frame size).
     */
    public const MAX_BUFFER_SIZE = 131072;

    /**
     * L-3: sanity cap on how many complete frames one {@see decodeAll()} call
     * will drain. A WS message carrying more batched frames than this is
     * treated as a protocol violation (no legitimate peer packs thousands of
     * frames into a single message; the cap bounds per-message CPU work).
     */
    public const MAX_FRAMES_PER_MESSAGE = 4096;

    /**
     * Internal buffer for accumulating incoming bytes.
     *
     * @var string
     */
    private string $buffer = '';

    /**
     * tunnel-038: read cursor into {@see $buffer}. Consumed frames only
     * advance this offset; the buffer is re-sliced (compacted) at most once
     * per public call, so draining a batched message of N frames costs O(N)
     * instead of the old per-frame {@code substr} re-slice which was O(N²)
     * across a 4096-frame batch.
     */
    private int $offset = 0;

    /**
     * @inheritDoc
     *
     * @throws InvalidArgumentException If the sequence number is outside uint32 range,
     *         or the payload exceeds 65535 bytes.
     */
    #[\Override]
    public function encode(RelayFrameType $type, int $seq, string $payload): string
    {
        return self::encodeFrame($type, $seq, $payload);
    }

    /**
     * The single byte-emitting frame encoder of this repo.
     *
     * FRAME lane (scan finding C-06): the server repo carries the twin of
     * this encoder at phlix-server src/Hub/RelayMessageFramer.php::encodeFrame().
     * Both are pinned byte-identical by the triple corpus tests (hub
     * tests/Unit/Relay/FrameWireCorpusTest.php, server
     * tests/Unit/Hub/RelayMessageFramerWireCorpusTest.php and shared
     * tests/Relay/FrameCodecTest.php all pin the same wire digest literal).
     * The eventual single home is phlix-shared src/Relay/FrameCodec.php —
     * added by the FRAME lane, adoption scheduled for the v0.56.0 release;
     * until then each repo keeps its own copy and the corpus pins keep the
     * twins honest. The body now mirrors the server's byte-for-byte
     * (pack('C') replacing the former chr() leg — identical bytes for every
     * valid enum value); exception wording stays per-repo until adoption
     * harmonizes it (that harmonization is the release lane's disclosed job).
     *
     * @param RelayFrameType $type    Frame type.
     * @param int            $seq     32-bit unsigned sequence number.
     * @param string         $payload Raw byte payload.
     *
     * @return string Binary-encoded frame.
     *
     * @throws InvalidArgumentException If the sequence number is outside uint32
     *         range (tunnel-052: pack('N') silently masked out-of-range values,
     *         so a seq crossing 2^32 used to emit a shapeless wrapped frame),
     *         or the payload exceeds 65535 bytes.
     */
    private static function encodeFrame(RelayFrameType $type, int $seq, string $payload): string
    {
        // tunnel-052: the leading 4-byte field is a uint32 on the wire. Refuse
        // anything the wire cannot represent instead of letting pack('N') wrap
        // it silently — an encoder must never emit bytes its own decoder would
        // attribute to a different sequence. Vendored RelayFrame enforces the
        // same range on the decode side; keep the twins honest.
        if ($seq < 0 || $seq > 0xFFFFFFFF) {
            throw new InvalidArgumentException(
                sprintf('Sequence number must be a uint32 in 0..4294967295 (got %d)', $seq),
            );
        }

        $len = strlen($payload);

        if ($len > 65535) {
            throw new InvalidArgumentException(
                sprintf('Payload exceeds maximum size of 65535 bytes (got %d)', $len),
            );
        }

        // [4-byte seq (big-endian uint32)][1-byte type][2-byte len (big-endian uint16)][payload]
        return pack('N', $seq)
            . pack('C', $type->value)
            . pack('n', $len)
            . $payload;
    }

    /**
     * @inheritDoc
     *
     * @see phlix-server src/Hub/RelayMessageFramer.php::encodeHello() — wire
     *      twin; shared home phlix-shared src/Relay/FrameCodec.php (v0.56.0 adoption).
     */
    #[\Override]
    public function encodeHello(string $enrollmentJwt, string $serverId): string
    {
        $payload = [
            'type' => 'hello',
            'enrollment_jwt' => $enrollmentJwt,
            'server_id' => $serverId,
        ];

        return json_encode($payload, JSON_THROW_ON_ERROR);
    }

    /**
     * @inheritDoc
     *
     * @see phlix-server src/Hub/RelayMessageFramer.php::encodeHelloAck() — wire
     *      twin; shared home phlix-shared src/Relay/FrameCodec.php (v0.56.0 adoption).
     */
    #[\Override]
    public function encodeHelloAck(string $relaySessionId, string $tunnelId): string
    {
        $payload = [
            'type' => 'hello_ack',
            'relay_session_id' => $relaySessionId,
            'tunnel_id' => $tunnelId,
        ];

        return json_encode($payload, JSON_THROW_ON_ERROR);
    }

    /**
     * @inheritDoc
     *
     * Returns null if the data is incomplete (less than 7 bytes for the header).
     *
     * @throws FrameBufferOverflowException If the accumulation buffer exceeds
     *         {@see MAX_BUFFER_SIZE} without a complete frame (H-R7).
     * @throws InvalidFrameTypeException If the frame type byte is unrecognized.
     */
    #[\Override]
    public function decode(string $bytes): ?RelayFrame
    {
        // Append new data to buffer
        $this->buffer .= $bytes;

        $frame = $this->consumeFrame();
        // tunnel-038: one tail compaction per public call (no-op when the
        // frame fully drained the buffer or nothing was consumed).
        $this->compactTail();

        return $frame;
    }

    /**
     * Decode a single frame from a complete byte string.
     *
     * hub-tunnel-056: this one-shot convenience lives with the decoder that
     * owns the wire format — it used to sit on {@see FrameEncoder}, where it
     * blurred codec responsibilities and allocated a throwaway decoder on every
     * call. A fresh instance is still built per call here because the decoder is
     * STATEFUL ({@see decode()} buffers a partial frame until its tail lands);
     * a caller that decodes a stream must hold one instance itself, as
     * {@see Tunnel} does, rather than reach for this helper.
     *
     * @param string $bytes Raw encoded bytes.
     *
     * @return RelayFrame|null Decoded frame, or null if incomplete.
     *
     * @throws FrameBufferOverflowException See {@see decode()}.
     * @throws InvalidFrameTypeException    See {@see decode()}.
     */
    public static function decodeStatic(string $bytes): ?RelayFrame
    {
        $decoder = new self();

        return $decoder->decode($bytes);
    }

    /**
     * Consume one complete frame from the cursor position, advancing the
     * offset instead of re-slicing the buffer (tunnel-038). A full drain
     * resets buffer and offset for free; partial tails stay buffered until
     * the enclosing public call compacts once.
     *
     * @param string|null $raw Out-param: when given, receives the exact raw
     *        wire bytes of the consumed frame (tunnel-014 pass-through slice).
     *
     * @return RelayFrame|null The next complete frame, or null when the
     *         buffered bytes do not (yet) hold one.
     *
     * @throws FrameBufferOverflowException (H-R7 — see {@see decode()}).
     * @throws InvalidFrameTypeException (see {@see decode()}).
     */
    private function consumeFrame(?string &$raw = null): ?RelayFrame
    {
        $available = strlen($this->buffer) - $this->offset;

        if ($available > self::MAX_BUFFER_SIZE) {
            // A dribbling / oversized-length peer grew the unread buffer past
            // the hard ceiling without ever completing a frame (H-R7). Drop it
            // immediately so we don't keep it resident, and raise a fatal
            // protocol violation — the consumer's existing InvalidFrameType
            // catch closes the tunnel/connection cleanly.
            $this->buffer = '';
            $this->offset = 0;
            throw new FrameBufferOverflowException($available, self::MAX_BUFFER_SIZE);
        }

        // Minimum frame is 7 bytes: 4 (seq) + 1 (type) + 2 (len) = 7
        if ($available < 7) {
            return null;
        }

        // Parse header: [4-byte seq][1-byte type][2-byte len] — read at the
        // cursor, no substr for the fixed-size header (tunnel-038).
        /** @var array{seq: int, type: int, len: int} $header */
        $header = unpack('Nseq/Ctype/nlen', $this->buffer, $this->offset);

        $seq = $header['seq'];
        $typeValue = $header['type'];
        $len = $header['len'];

        // Validate frame type
        if (!RelayFrameType::isValid($typeValue)) {
            $this->buffer = '';
            $this->offset = 0;
            throw new InvalidFrameTypeException($typeValue, 'Unrecognized frame type');
        }

        // Total frame size = 7 bytes header + payload len
        $totalFrameSize = 7 + $len;

        if ($available < $totalFrameSize) {
            // Incomplete frame - keep buffering
            return null;
        }

        $frameStart = $this->offset;

        // Extract payload (the one unavoidable per-frame copy: bytes handed out)
        $payload = substr($this->buffer, $frameStart + 7, $len);

        if ($raw !== null) {
            // tunnel-014: byte-identical slice of the whole frame, for verbatim
            // re-emission by the relay pass-through path (no re-encode).
            $raw = substr($this->buffer, $frameStart, $totalFrameSize);
        }

        // Advance the cursor over the consumed frame
        $this->offset += $totalFrameSize;
        if ($this->offset === strlen($this->buffer)) {
            // Fully drained: release the buffer outright rather than compacting.
            $this->buffer = '';
            $this->offset = 0;
        }

        return new RelayFrame(
            RelayFrameType::fromValue($typeValue),
            $seq,
            $payload,
        );
    }

    /**
     * Compact the unconsumed tail to the front of the buffer exactly once per
     * public call (tunnel-038). No-op when nothing was consumed or the buffer
     * was already fully drained.
     *
     * @return void
     */
    private function compactTail(): void
    {
        if ($this->offset === 0) {
            return;
        }

        $this->buffer = substr($this->buffer, $this->offset);
        $this->offset = 0;
    }

    /**
     * Decode every complete frame carried by one WebSocket message.
     *
     * L-3: {@see decode()} returns at most one frame per call, which was safe
     * only under the undocumented invariant "the encoder emits one frame per WS
     * message" (FrameEncoder::encode calls are never batched today). Any peer —
     * or future batching encoder — that concatenates frames into a single WS
     * message would silently stall every frame after the first, because the
     * residual stays in the internal buffer until the next message arrives.
     * This loop drains all complete frames (partial trailing bytes stay
     * buffered for the next call, exactly as with {@see decode()}).
     *
     * @param string $bytes Raw WS message payload.
     *
     * @return list<RelayFrame> Decoded frames in wire order; possibly empty
     *         (incomplete data still buffering).
     *
     * @throws FrameBufferOverflowException Propagated from consumption, or raised
     *         when the message batches more than {@see MAX_FRAMES_PER_MESSAGE}
     *         frames (hub-tunnel-060: a decoder resource cap crossed, so it is
     *         typed as an overflow — consumers close cleanly either way).
     * @throws InvalidFrameTypeException If a frame type is unrecognized.
     *
     * @since 0.12.0
     */
    public function decodeAll(string $bytes): array
    {
        /** @var list<RelayFrame> $frames */
        $frames = [];
        $this->buffer .= $bytes;

        while (true) {
            $frame = $this->consumeFrame();

            if ($frame === null) {
                $this->compactTail();
                return $frames;
            }

            $frames[] = $frame;

            if (count($frames) >= self::MAX_FRAMES_PER_MESSAGE) {
                // Probe once more: if another complete frame is already
                // buffered, the peer batched past the sanity cap.
                if ($this->consumeFrame() !== null) {
                    // hub-tunnel-060: a batch-cap breach is a decoder RESOURCE
                    // cap crossed, not an unrecognized frame type, so it raises
                    // the overflow type rather than an InvalidFrameTypeException
                    // carrying a fake type 0. Caller policy is unchanged:
                    // FrameBufferOverflowException extends InvalidFrameTypeException,
                    // so every existing catch still closes exactly as before.
                    throw FrameBufferOverflowException::forBatchedFrames(
                        count($frames) + 1,
                        self::MAX_FRAMES_PER_MESSAGE,
                    );
                }
                $this->compactTail();
                return $frames;
            }
        }
    }

    /**
     * Decode every complete frame carried by one WebSocket message, pairing
     * each frame with the exact raw wire bytes it was decoded from.
     *
     * tunnel-014: the relay's server→client direction forwards DATA frames
     * byte-identically; re-encoding them duplicated ~4 copies of every frame
     * per hop. This shape lets {@see Tunnel} hand the ORIGINAL frame slice to
     * the client socket verbatim — the pass-through never re-encodes, so what
     * left the server is exactly what reaches the client.
     *
     * @param string $bytes Raw WS message payload.
     *
     * @return list<array{0: RelayFrame, 1: string}> Frames in wire order,
     *         each paired with its byte-identical raw slice; possibly empty
     *         (incomplete data still buffering).
     *
     * @throws FrameBufferOverflowException Propagated from consumption, and
     *         raised on the batch-cap breach as with {@see decodeAll()}.
     * @throws InvalidFrameTypeException If a frame type is unrecognized.
     *
     * @since 0.12.0
     */
    public function decodeAllWithRaw(string $bytes): array
    {
        /** @var list<array{0: RelayFrame, 1: string}> $frames */
        $frames = [];
        $this->buffer .= $bytes;

        while (true) {
            $raw = '';
            $frame = $this->consumeFrame($raw);

            if ($frame === null) {
                $this->compactTail();
                return $frames;
            }

            // By-ref contract of consumeFrame(): a non-null frame is only ever
            // produced together with its raw byte slice (the in-out param is
            // written on exactly that path). The guard makes the slice's
            // stringness load-bearing for the returned pair type instead of
            // merely asserted; reaching it would be a decoder bug, so it
            // fails loud.
            if (!is_string($raw)) {
                throw new InvalidFrameTypeException(
                    0,
                    sprintf(
                        'decoder invariant violated: frame consumed without its raw slice (%s)',
                        get_debug_type($raw),
                    ),
                );
            }

            $frames[] = [$frame, $raw];

            if (count($frames) >= self::MAX_FRAMES_PER_MESSAGE) {
                // Same sanity-cap probe as decodeAll(); the raw slices of the
                // returned frames are moot once the protocol violation closes
                // the tunnel, so the probe frame is consumed and discarded.
                if ($this->consumeFrame() !== null) {
                    // hub-tunnel-060: same typed overflow as decodeAll() — a
                    // resource cap crossed, not a bogus frame type.
                    throw FrameBufferOverflowException::forBatchedFrames(
                        count($frames) + 1,
                        self::MAX_FRAMES_PER_MESSAGE,
                    );
                }
                $this->compactTail();
                return $frames;
            }
        }
    }

    /**
     * Reset the internal buffer.
     *
     * Useful when a session ends and we want to start fresh.
     *
     * @return void
     */
    public function reset(): void
    {
        $this->buffer = '';
        $this->offset = 0;
    }

    /**
     * Returns the number of bytes currently buffered.
     *
     * @return int
     */
    public function getBufferSize(): int
    {
        return strlen($this->buffer) - $this->offset;
    }
}
