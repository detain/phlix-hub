<?php

/**
 * Phlix hub component: Relay.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Relay;

use function sprintf;

/**
 * Exception thrown when a {@see FrameDecoder}'s accumulation buffer exceeds the
 * hard ceiling ({@see FrameDecoder::MAX_BUFFER_SIZE}) without ever completing a
 * frame.
 *
 * A malicious or malfunctioning peer can otherwise dribble bytes (or advertise a
 * large payload length and never send the body) to grow the per-connection
 * buffer without bound and exhaust worker memory (finding H-R7). Extends
 * {@see InvalidFrameTypeException} so the SAME tunnel-close path that already
 * handles an undecodable frame tears the connection down cleanly — the overflow
 * is treated as a fatal protocol violation, not an escaping fatal error.
 *
 * hub-tunnel-060: the frame-BATCH cap ({@see FrameDecoder::MAX_FRAMES_PER_MESSAGE})
 * is the same class of violation — a peer crossing a decoder resource cap — so it
 * raises this type too, through {@see forBatchedFrames()}, instead of the old
 * InvalidFrameTypeException with a fake type 0 that made close-reason triage read
 * the breach as peer framing confusion.
 *
 * @package Phlix\Hub\Relay
 */
final class FrameBufferOverflowException extends InvalidFrameTypeException
{
    /**
     * @param int         $bufferSize    The size that tripped the cap (bytes for a
     *                                   buffer breach, batched frame count for
     *                                   {@see forBatchedFrames()}).
     * @param int         $maxBufferSize The configured maximum the cap enforces.
     * @param string|null $reason        Explicit violation wording; defaults to the
     *                                   byte-buffer phrasing. A caller that reports
     *                                   a different quantity must pass its own so
     *                                   the message never claims bytes it did not
     *                                   measure.
     */
    public function __construct(
        public readonly int $bufferSize,
        public readonly int $maxBufferSize,
        ?string $reason = null,
    ) {
        parent::__construct(
            0,
            $reason ?? sprintf('%d bytes buffered without a complete frame (max %d)', $bufferSize, $maxBufferSize),
        );
    }

    /**
     * The batch-cap breach: a peer packed more complete frames into ONE WebSocket
     * message than {@see FrameDecoder::MAX_FRAMES_PER_MESSAGE}.
     *
     * @param int $frameCount Frames observed past the cap.
     * @param int $maxFrames  The cap itself.
     */
    public static function forBatchedFrames(int $frameCount, int $maxFrames): self
    {
        return new self(
            $frameCount,
            $maxFrames,
            sprintf('peer batched more than %d frames into one message', $maxFrames),
        );
    }

    /**
     * @inheritDoc
     */
    #[\Override]
    protected static function formatMessage(int $type, string $reason): string
    {
        return 'Relay frame buffer overflow: ' . $reason;
    }
}
