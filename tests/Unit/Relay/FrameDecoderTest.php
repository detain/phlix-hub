<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Relay;

use InvalidArgumentException;
use Phlix\Hub\Relay\FrameBufferOverflowException;
use Phlix\Hub\Relay\FrameDecoder;
use Phlix\Hub\Relay\FrameEncoder;
use Phlix\Hub\Relay\InvalidFrameTypeException;
use Phlix\Hub\Tests\Support\DecodedJsonAssertions;
use Phlix\Shared\Relay\RelayFrame;
use Phlix\Shared\Relay\RelayFrameType;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

class FrameDecoderTest extends TestCase
{
    use DecodedJsonAssertions;

    private FrameDecoder $decoder;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->decoder = new FrameDecoder();
    }

    /**
     * Helper: encode a frame manually for testing.
     */
    private function encodeFrame(RelayFrameType $type, int $seq, string $payload): string
    {
        return pack('N', $seq)
            . chr($type->value)
            . pack('n', strlen($payload))
            . $payload;
    }

    public function testEncodeDecodeRoundtripDataFrame(): void
    {
        $payload = 'Hello, World!';
        $seq = 42;
        $type = RelayFrameType::DATA;

        $encoded = $this->decoder->encode($type, $seq, $payload);
        $decoded = $this->decoder->decode($encoded);

        $this->assertInstanceOf(RelayFrame::class, $decoded);
        $this->assertSame($type, $decoded->type);
        $this->assertSame($seq, $decoded->seq);
        $this->assertSame($payload, $decoded->payload);
    }

    public function testEncodeDecodeRoundtripAllFrameTypes(): void
    {
        $payload = 'test payload';
        $seq = 100;

        foreach (RelayFrameType::cases() as $type) {
            // Skip HELLO and HELLO_ACK - they use JSON text encoding
            if ($type === RelayFrameType::HELLO || $type === RelayFrameType::HELLO_ACK) {
                continue;
            }

            $encoded = $this->decoder->encode($type, $seq, $payload);
            $decoded = $this->decoder->decode($encoded);

            $this->assertInstanceOf(RelayFrame::class, $decoded, "Failed for type: {$type->label()}");
            $this->assertSame($type, $decoded->type);
            $this->assertSame($seq, $decoded->seq);
            $this->assertSame($payload, $decoded->payload);
        }
    }

    public function testDecodeReturnsNullForIncompleteHeader(): void
    {
        // Only 5 bytes (not enough for 7-byte header)
        $partial = pack('N', 123) . chr(0x05);

        $result = $this->decoder->decode($partial);

        $this->assertNull($result);
        $this->assertSame(5, $this->decoder->getBufferSize());
    }

    public function testDecodeReturnsNullForIncompletePayload(): void
    {
        // Header only (7 bytes): seq=1, type=DATA(0x05), len=100
        $header = pack('N', 1) . chr(0x05) . pack('n', 100);

        $result = $this->decoder->decode($header);

        $this->assertNull($result);
        $this->assertSame(7, $this->decoder->getBufferSize());
    }

    public function testDecodeExtractsCompleteFrameFromBuffer(): void
    {
        $payload = 'test';
        $seq = 1;
        $type = RelayFrameType::DATA;

        $frame = $this->encodeFrame($type, $seq, $payload);
        $extra = 'extra bytes';

        $result = $this->decoder->decode($frame . $extra);

        $this->assertInstanceOf(RelayFrame::class, $result);
        $this->assertSame($type, $result->type);
        $this->assertSame($seq, $result->seq);
        $this->assertSame($payload, $result->payload);
        $this->assertSame(strlen($extra), $this->decoder->getBufferSize());
    }

    public function testDecodeMultipleFramesInOneChunk(): void
    {
        $frame1 = $this->encodeFrame(RelayFrameType::DATA, 1, 'A');
        $frame2 = $this->encodeFrame(RelayFrameType::DATA, 2, 'B');
        $frame3 = $this->encodeFrame(RelayFrameType::DATA, 3, 'C');

        // Decode first frame
        $result1 = $this->decoder->decode($frame1);
        $this->assertInstanceOf(RelayFrame::class, $result1);
        $this->assertSame(1, $result1->seq);

        // Decode second frame
        $result2 = $this->decoder->decode($frame2);
        $this->assertInstanceOf(RelayFrame::class, $result2);
        $this->assertSame(2, $result2->seq);

        // Decode third frame
        $result3 = $this->decoder->decode($frame3);
        $this->assertInstanceOf(RelayFrame::class, $result3);
        $this->assertSame(3, $result3->seq);
    }

    public function testDecodeEmptyPayload(): void
    {
        $frame = $this->encodeFrame(RelayFrameType::HEARTBEAT, 1, '');

        $result = $this->decoder->decode($frame);

        $this->assertInstanceOf(RelayFrame::class, $result);
        $this->assertSame('', $result->payload);
    }

    public function testDecodeMaxPayloadSize(): void
    {
        $payload = str_repeat('x', 65535);
        $frame = $this->encodeFrame(RelayFrameType::DATA, 1, $payload);

        $result = $this->decoder->decode($frame);

        $this->assertInstanceOf(RelayFrame::class, $result);
        $this->assertSame($payload, $result->payload);
    }

    public function testEncodeThrowsForPayloadExceedingMax(): void
    {
        $payload = str_repeat('x', 65536);

        $this->expectException(InvalidArgumentException::class);
        $this->decoder->encode(RelayFrameType::DATA, 1, $payload);
    }

    public function testEncodeHelloJson(): void
    {
        $jwt = 'eyJhbGciOiJFUzI1NiJ9.test.test';
        $serverId = 'server-123';

        $result = $this->decoder->encodeHello($jwt, $serverId);

        $decoded = self::arrayNode(json_decode($result, true, 2, JSON_THROW_ON_ERROR));
        $this->assertSame('hello', $decoded['type']);
        $this->assertSame($jwt, $decoded['enrollment_jwt']);
        $this->assertSame($serverId, $decoded['server_id']);
    }

    public function testEncodeHelloAckJson(): void
    {
        $sessionId = 'session-456';
        $tunnelId = 'tunnel-789';

        $result = $this->decoder->encodeHelloAck($sessionId, $tunnelId);

        $decoded = self::arrayNode(json_decode($result, true, 2, JSON_THROW_ON_ERROR));
        $this->assertSame('hello_ack', $decoded['type']);
        $this->assertSame($sessionId, $decoded['relay_session_id']);
        $this->assertSame($tunnelId, $decoded['tunnel_id']);
    }

    public function testResetClearsBuffer(): void
    {
        // Add partial data (5 bytes - not enough for 7-byte header)
        $partial = pack('N', 123) . chr(0x05);
        $this->decoder->decode($partial);
        $this->assertSame(5, $this->decoder->getBufferSize());

        // Reset
        $this->decoder->reset();
        $this->assertSame(0, $this->decoder->getBufferSize());
    }

    public function testGetBufferSizeInitiallyZero(): void
    {
        $decoder = new FrameDecoder();
        $this->assertSame(0, $decoder->getBufferSize());
    }

    public function testDecodeBoundarySize0(): void
    {
        $frame = $this->encodeFrame(RelayFrameType::DATA, 1, '');
        $result = $this->decoder->decode($frame);

        $this->assertInstanceOf(RelayFrame::class, $result);
        $this->assertSame('', $result->payload);
    }

    public function testDecodeBoundarySize1(): void
    {
        $frame = $this->encodeFrame(RelayFrameType::DATA, 1, 'x');
        $result = $this->decoder->decode($frame);

        $this->assertInstanceOf(RelayFrame::class, $result);
        $this->assertSame('x', $result->payload);
    }

    public function testDecodeBoundarySize255(): void
    {
        $payload = str_repeat('x', 255);
        $frame = $this->encodeFrame(RelayFrameType::DATA, 1, $payload);
        $result = $this->decoder->decode($frame);

        $this->assertInstanceOf(RelayFrame::class, $result);
        $this->assertSame($payload, $result->payload);
    }

    public function testDecodeBoundarySize256(): void
    {
        $payload = str_repeat('x', 256);
        $frame = $this->encodeFrame(RelayFrameType::DATA, 1, $payload);
        $result = $this->decoder->decode($frame);

        $this->assertInstanceOf(RelayFrame::class, $result);
        $this->assertSame($payload, $result->payload);
    }

    public function testDecodeBoundarySize65534(): void
    {
        $payload = str_repeat('x', 65534);
        $frame = $this->encodeFrame(RelayFrameType::DATA, 1, $payload);
        $result = $this->decoder->decode($frame);

        $this->assertInstanceOf(RelayFrame::class, $result);
        $this->assertSame($payload, $result->payload);
    }

    public function testDecodeBoundarySize65535(): void
    {
        $payload = str_repeat('x', 65535);
        $frame = $this->encodeFrame(RelayFrameType::DATA, 1, $payload);
        $result = $this->decoder->decode($frame);

        $this->assertInstanceOf(RelayFrame::class, $result);
        $this->assertSame($payload, $result->payload);
    }

    public function testDecodeInvalidFrameTypeThrows(): void
    {
        // 4-byte seq (0x00000001) + invalid type (0xFF) + 2-byte len (0x0000)
        $invalidFrame = pack('N', 1) . chr(0xFF) . pack('n', 0);

        $this->expectException(InvalidFrameTypeException::class);
        $this->expectExceptionCode(1011);

        $this->decoder->decode($invalidFrame);
    }

    /**
     * Low-level guard: the decoder itself raises a typed overflow exception (a
     * subclass of {@see InvalidFrameTypeException}, so every existing tunnel
     * catch handles it) once the accumulation buffer passes the 128 KB cap
     * without completing a frame, and it drops the oversized buffer.
     */
    public function testBufferOverflowThrowsTypedException(): void
    {
        $decoder = new FrameDecoder();

        // Each decode() call extracts at most ONE frame and keeps the remainder
        // buffered. An attacker that packs many complete frames into every
        // message therefore grows the backlog faster than it is drained
        // (H-R7 unbounded accumulation). Each chunk is 700 complete 7-byte
        // empty DATA frames (4900 bytes); one frame is consumed per call, so the
        // buffer climbs ~4893 bytes/call and crosses the 128 KB cap.
        $emptyFrame = pack('N', 1) . chr(RelayFrameType::DATA->value) . pack('n', 0);
        $chunk = str_repeat($emptyFrame, 700);

        $caught = null;
        try {
            // MAX_BUFFER_SIZE = 131072; ~27 chunks overflow the accumulation.
            for ($i = 0; $i < 40; $i++) {
                $decoder->decode($chunk);
            }
        } catch (FrameBufferOverflowException $e) {
            $caught = $e;
        }

        $this->assertInstanceOf(
            FrameBufferOverflowException::class,
            $caught,
            'Decoder must throw FrameBufferOverflowException once the buffer passes the cap',
        );
        $this->assertInstanceOf(
            InvalidFrameTypeException::class,
            $caught,
            'Overflow must be an InvalidFrameTypeException so existing tunnel catches handle it',
        );
        $this->assertSame(1011, $caught->getCode());
        $this->assertGreaterThan(131072, $caught->bufferSize);
        $this->assertSame(131072, $caught->maxBufferSize);
        // Oversized buffer is dropped rather than kept resident.
        $this->assertSame(0, $decoder->getBufferSize());
    }

    public function testDecodeAllReturnsEveryCompleteFrameFromOneMessage(): void
    {
        // L-3 regression: the old one-frame-per-message behaviour silently left
        // every frame after the first stuck in the buffer. decodeAll() must
        // drain ALL complete frames.
        $batch = $this->encodeFrame(RelayFrameType::DATA, 1, 'one')
            . $this->encodeFrame(RelayFrameType::HEARTBEAT, 2, '')
            . $this->encodeFrame(RelayFrameType::DATA, 3, 'three');

        $frames = $this->decoder->decodeAll($batch);

        $this->assertCount(3, $frames);
        $this->assertSame(RelayFrameType::DATA, $frames[0]->type);
        $this->assertSame('one', $frames[0]->payload);
        $this->assertSame(RelayFrameType::HEARTBEAT, $frames[1]->type);
        $this->assertSame(RelayFrameType::DATA, $frames[2]->type);
        $this->assertSame('three', $frames[2]->payload);
        $this->assertSame(0, $this->decoder->getBufferSize(), 'buffer fully drained');
    }

    public function testDecodeAllKeepsPartialTailBufferedForNextMessage(): void
    {
        $complete = $this->encodeFrame(RelayFrameType::DATA, 1, 'a');
        $tail = $this->encodeFrame(RelayFrameType::DATA, 2, 'b');

        $frames = $this->decoder->decodeAll($complete . substr($tail, 0, 5));
        $this->assertCount(1, $frames);
        $this->assertGreaterThan(0, $this->decoder->getBufferSize());

        $rest = $this->decoder->decodeAll(substr($tail, 5));
        $this->assertCount(1, $rest);
        $this->assertSame('b', $rest[0]->payload);
        $this->assertSame(0, $this->decoder->getBufferSize());
    }

    public function testDecodeAllThrowsWhenPeerBatchesBeyondTheFrameCap(): void
    {
        // L-3: a peer packing more complete frames into ONE message than
        // MAX_FRAMES_PER_MESSAGE violates the encoder's one-frame-per-message
        // invariant — fail loud.
        //
        // hub-tunnel-060: the breach is a decoder RESOURCE cap crossed, so it
        // now surfaces as FrameBufferOverflowException instead of an
        // InvalidFrameTypeException carrying a fake type 0 (which made
        // close-reason triage read a resource breach as peer framing
        // confusion). Caller policy is preserved: the overflow type extends
        // InvalidFrameTypeException, so every tunnel/connection catch that
        // closed on the old type closes identically on the new one.
        $emptyFrame = pack('N', 1) . chr(RelayFrameType::DATA->value) . pack('n', 0);
        $batch = str_repeat($emptyFrame, FrameDecoder::MAX_FRAMES_PER_MESSAGE + 1);

        $this->expectException(FrameBufferOverflowException::class);
        $this->expectExceptionMessageMatches('/batched/i');

        $this->decoder->decodeAll($batch);
    }

    public function testDecodeAllWithRawThrowsTypedExceptionOnBatchCapBreach(): void
    {
        // Same typed law as decodeAll(): the pass-through drain path must not
        // keep the old fake-type-0 shape.
        $emptyFrame = pack('N', 1) . chr(RelayFrameType::DATA->value) . pack('n', 0);
        $batch = str_repeat($emptyFrame, FrameDecoder::MAX_FRAMES_PER_MESSAGE + 1);

        $caught = null;
        try {
            $this->decoder->decodeAllWithRaw($batch);
        } catch (FrameBufferOverflowException $e) {
            $caught = $e;
        }

        $this->assertInstanceOf(
            FrameBufferOverflowException::class,
            $caught,
            'decodeAllWithRaw must raise the typed overflow on a batch-cap breach',
        );
        $cap = FrameDecoder::MAX_FRAMES_PER_MESSAGE;
        $this->assertMatchesRegularExpression("/batched more than {$cap} frames/i", $caught->getMessage());
        $this->assertSame(1011, $caught->getCode(), 'close semantics unchanged for existing catchers');
    }

    public function testBatchCapFakeTypeThrowIsExtinct(): void
    {
        // hub-tunnel-060 grep extinction pin: the batch-cap breach used to be
        // thrown as `new InvalidFrameTypeException(0, 'peer batched more than
        // %d frames ...')` from BOTH drain loops. The fake-type-0 throw site is
        // gone from the decoder source — the message now has exactly one home,
        // the FrameBufferOverflowException::forBatchedFrames() factory, and
        // both loops call it.
        $file = (new ReflectionClass(FrameDecoder::class))->getFileName();
        if ($file === false) {
            self::fail('the FrameDecoder source path must resolve');
        }
        $source = file_get_contents($file);
        if ($source === false) {
            self::fail('the FrameDecoder source must be readable');
        }

        $this->assertSame(
            0,
            substr_count($source, 'peer batched more than'),
            'the batch-cap message literal must not be constructed in the decoder anymore',
        );
        $this->assertSame(
            2,
            substr_count($source, 'FrameBufferOverflowException::forBatchedFrames('),
            'exactly the two drain loops (decodeAll, decodeAllWithRaw) may raise the batch-cap breach',
        );
    }

    public function testDecodeAllAllowsExactlyTheFrameCap(): void
    {
        // The cap is exclusive: exactly MAX_FRAMES_PER_MESSAGE complete frames
        // (with nothing further buffered) must decode cleanly, not throw.
        $emptyFrame = pack('N', 1) . chr(RelayFrameType::DATA->value) . pack('n', 0);
        $batch = str_repeat($emptyFrame, FrameDecoder::MAX_FRAMES_PER_MESSAGE);

        $frames = $this->decoder->decodeAll($batch);

        $this->assertCount(FrameDecoder::MAX_FRAMES_PER_MESSAGE, $frames);
        $this->assertSame(0, $this->decoder->getBufferSize());
    }

    // ---------------------------------------------------------------
    // S-tunnel-15 (phlix-hub-tunnel-038 / tunnel-014): cursor decode,
    // at-most-one compaction per call, and byte-identical raw slices.
    // ---------------------------------------------------------------

    public function testDecodeAllWithRawReturnsByteIdenticalFrameSlices(): void
    {
        // tunnel-014: every raw slice handed back must equal the EXACT input
        // bytes of that frame — the relay forwards them verbatim, so slice
        // fidelity is the pass-through contract itself.
        $ramp = '';
        for ($byte = 0; $byte <= 255; $byte++) {
            $ramp .= chr($byte);
        }

        /** @var list<array{RelayFrameType, int, string}> $specs */
        $specs = [
            [RelayFrameType::DATA, 1, 'alpha'],
            [RelayFrameType::DATA, 0x01000000, substr($ramp, 0, 17)], // head byte non-zero
            [RelayFrameType::HEARTBEAT, 0, ''],
            [RelayFrameType::DATA, 0xFFFFFFFF, substr($ramp, 0, 256)],
            [RelayFrameType::ERROR, 42, '{"code":"x","message":"y"}'],
        ];

        $input = '';
        $spans = [];
        foreach ($specs as [$type, $seq, $payload]) {
            $wire = $this->decoder->encode($type, $seq, $payload);
            $spans[] = [strlen($input), strlen($wire)];
            $input .= $wire;
        }

        $pairs = $this->decoder->decodeAllWithRaw($input);

        $this->assertCount(count($specs), $pairs);
        foreach ($pairs as $i => [$frame, $raw]) {
            [$start, $length] = $spans[$i];
            $this->assertSame($specs[$i][0], $frame->type);
            $this->assertSame($specs[$i][1], $frame->seq);
            $this->assertSame($specs[$i][2], $frame->payload);
            $this->assertSame(substr($input, $start, $length), $raw, 'raw slice #' . $i);
        }
        $this->assertSame(0, $this->decoder->getBufferSize(), 'a full batch drains to zero');
    }

    public function testDecodeAllWithRawBuffersPartialTailAcrossCalls(): void
    {
        $first = $this->decoder->encode(RelayFrameType::DATA, 7, 'complete-frame');
        $second = $this->decoder->encode(RelayFrameType::DATA, 8, 'tail-split-here');

        $wire = $first . $second;
        $cut = strlen($first) + 4; // splits the second frame mid-header

        $pairs = $this->decoder->decodeAllWithRaw(substr($wire, 0, $cut));
        $this->assertCount(1, $pairs);
        $this->assertSame($first, $pairs[0][1]);
        $this->assertSame($cut - strlen($first), $this->decoder->getBufferSize());

        $rest = $this->decoder->decodeAllWithRaw(substr($wire, $cut));
        $this->assertCount(1, $rest);
        // The raw slice spans the previously buffered head plus the new bytes:
        // pass-through still hands the client the frame's complete original wire.
        $this->assertSame($second, $rest[0][1]);
        $this->assertSame(0, $this->decoder->getBufferSize());
    }

    public function testBatchedDecodeCompactsAtMostOncePerCall(): void
    {
        // tunnel-038 structural pin: the old per-frame shape re-sliced the
        // WHOLE buffer on every consumed frame (O(N^2) across a batch). Now
        // exactly ONE buffer re-slice exists in the class — inside compactTail,
        // reached at most once per public call.
        $file = (new ReflectionClass(FrameDecoder::class))->getFileName();
        if ($file === false) {
            self::fail('the FrameDecoder source path must resolve');
        }
        $source = file_get_contents($file);
        if ($source === false) {
            self::fail('the FrameDecoder source must be readable');
        }

        $this->assertSame(
            1,
            substr_count($source, '$this->buffer = substr('),
            'exactly one buffer compaction site may exist (compactTail)',
        );

        $compactFrom = strpos($source, 'function compactTail');
        $this->assertIsInt($compactFrom);
        $this->assertStringContainsString('$this->buffer = substr(', substr($source, $compactFrom));

        $consumeFrom = strpos($source, 'function consumeFrame');
        $this->assertIsInt($consumeFrom);
        $this->assertStringNotContainsString(
            '$this->buffer = substr(',
            substr($source, $consumeFrom, $compactFrom - $consumeFrom),
            'the consume loop must advance a cursor, not re-slice the buffer',
        );
    }

    public function testCursorAccountingAcrossPartialDrainAndReset(): void
    {
        $wire = $this->decoder->encode(RelayFrameType::DATA, 9, 'reset-me');

        $frame = $this->decoder->decode($wire); // full drain: buffer freed outright
        $this->assertInstanceOf(RelayFrame::class, $frame);
        $this->assertSame(0, $this->decoder->getBufferSize());

        $this->decoder->decode(substr($wire, 0, 3)); // partial header buffers
        $this->assertSame(3, $this->decoder->getBufferSize());

        $this->decoder->reset();
        $this->assertSame(0, $this->decoder->getBufferSize());

        // A fresh append after reset must decode cleanly (the cursor is zeroed too).
        $replay = $this->decoder->decode($wire);
        $this->assertInstanceOf(RelayFrame::class, $replay);
        $this->assertSame('reset-me', $replay->payload);
    }

    // ---------------------------------------------------------------
    // S-tunnel-037 (hub-tunnel-056): the one-shot static decode
    // convenience now lives here, on the decoder that owns the wire
    // format (it used to sit on FrameEncoder).
    // ---------------------------------------------------------------

    public function testStaticDecodeHelperRoundtrip(): void
    {
        $payload = 'test payload';
        $seq = 42;

        $encoded = FrameEncoder::data($seq, $payload);
        $decoded = FrameDecoder::decodeStatic($encoded);

        $this->assertInstanceOf(RelayFrame::class, $decoded);
        $this->assertSame($payload, $decoded->payload);
        $this->assertSame($seq, $decoded->seq);
    }

    public function testStaticDecodeReturnsNullForIncomplete(): void
    {
        // Only 3 bytes — not enough for 7-byte header (4 seq + 1 type + 2 len minimum)
        $this->assertNull(FrameDecoder::decodeStatic('abc'));
    }

    public function testRedundantSameNamespaceImportsAreExtinct(): void
    {
        // hub-tunnel-061 grep extinction pin: FrameDecoder and Tunnel each
        // carried `use Phlix\Hub\Relay\...` statements for classes inside
        // their OWN namespace — imports that resolve identically without them
        // and only add PSR-12 lint noise. Zero may remain in either file.
        $targets = [
            'FrameDecoder' => [FrameDecoder::class, ['InvalidFrameTypeException']],
            'Tunnel' => [\Phlix\Hub\Relay\Tunnel::class, ['FrameDecoder']],
        ];

        foreach ($targets as $name => [$class, $ownNamespaceClasses]) {
            $file = (new ReflectionClass($class))->getFileName();
            if ($file === false) {
                self::fail($name . ': source path must resolve');
            }
            $source = file_get_contents($file);
            if ($source === false) {
                self::fail($name . ': source must be readable');
            }

            foreach ($ownNamespaceClasses as $fqcn) {
                $this->assertSame(
                    0,
                    preg_match('/^use\s+Phlix\\\\Hub\\\\Relay\\\\' . preg_quote($fqcn, '/') . '\s*;/m', $source),
                    $name . ' must not import ' . $fqcn . ' from its own namespace',
                );
            }
        }
    }
}
