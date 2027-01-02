<?php

/**
 * Phlix hub component: Relay tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Integration\Relay;

use Phlix\Hub\Relay\FrameDecoder;
use Phlix\Hub\Relay\FrameEncoder;
use Phlix\Hub\Tests\Support\Federation\FederationTlsMaterial;
use Phlix\Hub\Tests\Support\SplitFrameSocketClient;
use Phlix\Shared\Relay\RelayFrame;
use Phlix\Shared\Relay\RelayFrameType;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Split-frame writes across a REAL socket reassemble into whole relay frames.
 *
 * phlix-hub__tunnel::S-tunnel-036, finding hub-tunnel-055 ("No cross-process
 * two-socket reassembly tests"): "frame-splitting across real sockets is only
 * proven by in-process doubles". That is precisely what the unit legs are, and
 * they stay: tests/Unit/Relay/FrameDecoderTest.php cuts PHP strings and calls
 * decodeAll() in the same address space that owns the decoder, and
 * tests/Unit/Federation/FederationPeerManagerDecoderGenerationTest.php does the
 * same through the peer manager. Nothing here re-pins those byte-level claims —
 * what they cannot say is that reassembly survives a process boundary and a real
 * protocol stack, because in them there is no boundary to cross.
 *
 * ## The shape of the proof
 *
 * A child process boots a genuine Workerman `websocket://` listener
 * (tests/Support/Relay/split_frame_relay_child_server.php). Its onMessage feeds
 * every inbound payload into the ONE stateful {@see FrameDecoder} that
 * {@see \Phlix\Hub\Relay\Tunnel} holds per tunnel, through the exact call
 * `Tunnel::onServerData()` makes — `decodeAllWithRaw()` — and forwards each
 * decoded frame's ORIGINAL wire slice back down the socket verbatim (the
 * tunnel-014 pass-through law: never a re-encode).
 *
 * The parent dials that listener with a raw RFC 6455 client
 * ({@see SplitFrameSocketClient}), writes a frame corpus in byte slices — one
 * socket write, one WebSocket message each — and decodes what comes BACK with an
 * INDEPENDENT fresh decoder of its own. The assertion therefore never rests on
 * the child's account of itself: it rests on bytes that crossed the socket twice,
 * between two processes, through the vendor's real deframer.
 *
 * ## Why four legs and not one
 *
 * Each cuts the wire where a reassembly bug is specific to the cut, so a single
 * "split it somewhere" case would pass while these fail one at a time:
 *
 *  - one byte per write: every header field arrives in pieces and the 7-byte
 *    minimum is crossed one unread byte at a time;
 *  - cuts on the header/payload boundary and inside the payload: the two
 *    arithmetic errors this decoder can actually make — `unpack()` at the wrong
 *    cursor, and `available < totalFrameSize` off by one (tunnel-038 moved the
 *    read to a cursor, which is exactly where such an error would live);
 *  - whole frames batched into ONE message plus a partial tail: the L-3 drain
 *    and the residue law together — the pre-fix single `decode()` per message
 *    stalled every frame after the first;
 *  - two sockets at once, interleaved byte-for-byte: per-connection buffer
 *    isolation, which no single-socket test can observe at all.
 *
 * Dials use the literal 127.0.0.1, never 'localhost' (estate venue law, e5f5dd9
 * class). Process-level and blocking on purpose, like the sibling wire tripwires:
 * raw client streams only, no Worker/Timer statics touched in the parent.
 *
 * @package Phlix\Hub\Tests\Integration\Relay
 */
final class SplitFrameRelayReassemblyRealSocketTest extends TestCase
{
    /** Per-message read budget: generous — a loopback hop is microseconds. */
    private const READ_SECONDS = 15.0;

    /** Bytes dribbled one-per-write when a leg names explicit cut points. */
    private const HEAD_DRIBBLE_BYTES = 24;

    /** Header size of every frame on this wire: 4 seq + 1 type + 2 length. */
    private const FRAME_HEADER_BYTES = 7;

    private string $dir = '';

    /** @var resource|null */
    private $childProcess = null;

    /** @var list<SplitFrameSocketClient> sockets opened by this test, closed in tearDown */
    private array $clients = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir() . '/phlix-hub-split-frame-relay-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700, true);
    }

    #[\Override]
    protected function tearDown(): void
    {
        foreach ($this->clients as $client) {
            $client->close();
        }

        $this->clients = [];
        $this->stopChild();
        self::removeDir($this->dir);

        parent::tearDown();
    }

    public function testOneFrameDribbledOntoTheSocketOneBytePerWriteReassemblesToOneFrame(): void
    {
        $client = $this->dial();

        $specs = [
            ['type' => RelayFrameType::DATA, 'seq' => 7, 'payload' => $this->pattern(180, 11)],
        ];

        // The maximal split: 187 separate socket writes for one 187-byte frame,
        // so the decoder sees 6 partial headers before it has a header at all.
        $wire = $this->emit($client, $specs, [], self::HEAD_DRIBBLE_BYTES * 999);
        $received = $this->collect($client, 1);

        $this->assertReassembled($specs, $received['frames'], $wire, $received['echo']);
    }

    public function testCutsOnTheHeaderBoundaryAndInsideThePayloadReassembleInWireOrder(): void
    {
        $client = $this->dial();

        $specs = [
            ['type' => RelayFrameType::DATA, 'seq' => 0, 'payload' => $this->pattern(40, 1)],
            // A zero-length payload: the 7-byte header IS the whole frame, so a
            // cut at byte 54 lands exactly on a frame boundary.
            ['type' => RelayFrameType::HEARTBEAT, 'seq' => 1, 'payload' => ''],
            ['type' => RelayFrameType::CLIENT_CONNECT, 'seq' => 4096, 'payload' => $this->pattern(400, 2)],
            // The wire's own ceiling is a 65535-byte payload; 20000 crosses the
            // WebSocket 7-bit and 16-bit length tiers in both directions while
            // staying far under the decoder's 128 KB buffer cap.
            ['type' => RelayFrameType::HTTP_RESPONSE, 'seq' => 0xFFFFFFFF, 'payload' => $this->pattern(20000, 3)],
        ];

        // Frame spans are 0..47, 47..54, 54..461, 461..20468. The cuts below land
        // inside frame 1's sequence field, on its last header byte, at the
        // seq/type boundary, at the type/length boundary, inside frame 1's
        // payload, on the frame-2/frame-3 boundary, and twice inside frame 3.
        $wire = $this->emit($client, $specs, [1, 4, 5, 6, 46, 47, 53, 54, 55, 200, 460, 461, 462]);
        $received = $this->collect($client, 4);

        $this->assertReassembled($specs, $received['frames'], $wire, $received['echo']);
    }

    public function testBatchedMessageDrainsEveryWholeFrameAndBuffersThePartialTail(): void
    {
        $client = $this->dial();

        $specs = [
            ['type' => RelayFrameType::DATA, 'seq' => 1, 'payload' => $this->pattern(120, 21)],
            ['type' => RelayFrameType::DATA, 'seq' => 2, 'payload' => $this->pattern(120, 22)],
            ['type' => RelayFrameType::DISCONNECTED, 'seq' => 3, 'payload' => $this->pattern(120, 23)],
            ['type' => RelayFrameType::DATA, 'seq' => 4, 'payload' => $this->pattern(120, 24)],
            ['type' => RelayFrameType::ERROR, 'seq' => 5, 'payload' => $this->pattern(120, 25)],
        ];

        $wire = $this->encodeAll($specs);
        $frameSize = self::FRAME_HEADER_BYTES + 120;

        // Message 1 carries frames 1-3 whole plus the first 5 bytes of frame 4 —
        // a header split mid-sequence. Message 2 carries the rest of frame 4 and
        // frame 5 whole.
        $first = substr($wire, 0, 3 * $frameSize + 5);
        $second = substr($wire, strlen($first));

        $client->sendBinary($first);
        $received = $this->collect($client, 3);

        // The partial tail must not have produced a frame, and the three whole
        // ones must already be complete: the hub-tunnel-028 residue law read from
        // the far end of a real socket instead of from buffer internals. The echo
        // to compare against is the three whole frames only — the 5 stray header
        // bytes are still buffered on the child by design and must not appear.
        $this->assertReassembled(
            array_slice($specs, 0, 3),
            $received['frames'],
            substr($wire, 0, 3 * $frameSize),
            $received['echo'],
        );

        $client->sendBinary($second);
        $rest = $this->collect($client, 2);

        // The echoed bytes are the FULL wire of frames 4-5 — frame 4's first 5
        // bytes rode in on the previous message, so the comparison target is
        // those frames' complete wire span, not the second socket write alone.
        $this->assertReassembled(
            array_slice($specs, 3),
            $rest['frames'],
            substr($wire, 3 * $frameSize),
            $rest['echo'],
        );
    }

    public function testTwoRealSocketsNeverShareADecodeBuffer(): void
    {
        $port = $this->spawnChild();

        $alpha = $this->dialPort($port);
        $beta = $this->dialPort($port);

        $alphaSpecs = [
            ['type' => RelayFrameType::DATA, 'seq' => 100, 'payload' => $this->pattern(150, 90)],
            ['type' => RelayFrameType::DATA, 'seq' => 101, 'payload' => $this->pattern(150, 91)],
        ];
        $betaSpecs = [
            ['type' => RelayFrameType::DATA, 'seq' => 200, 'payload' => $this->pattern(150, 60)],
            ['type' => RelayFrameType::DATA, 'seq' => 201, 'payload' => $this->pattern(150, 61)],
        ];

        $alphaWire = $this->encodeAll($alphaSpecs);
        $betaWire = $this->encodeAll($betaSpecs);

        // Interleave the two streams one byte per write. One decoder shared across
        // the connections would consume the other peer's bytes as its own payload
        // and BOTH legs would come back wrong; per-connection state keeps both.
        for ($index = 0; $index < strlen($alphaWire); $index++) {
            $alpha->sendBinary(substr($alphaWire, $index, 1));

            if ($index < strlen($betaWire)) {
                $beta->sendBinary(substr($betaWire, $index, 1));
            }
        }

        $alphaReceived = $this->collect($alpha, 2);
        $betaReceived = $this->collect($beta, 2);

        $this->assertReassembled($alphaSpecs, $alphaReceived['frames'], $alphaWire, $alphaReceived['echo']);
        $this->assertReassembled($betaSpecs, $betaReceived['frames'], $betaWire, $betaReceived['echo']);

        // Cross-stream absence, named for the failure a reader would care about:
        // equality above already excludes it, this says WHY it matters.
        self::assertStringNotContainsString(
            $this->pattern(40, 90),
            $betaReceived['echo'],
            "alpha's payload leaked onto beta's socket: " . $this->diagnostics(),
        );
    }

    // ------------------------------------------------------------------ assertions

    /**
     * The seat's whole claim in one place: the frames that came back over the
     * socket are exactly the frames that went in, in order, and the bytes that
     * crossed the wire are byte-identical to the bytes that were written.
     *
     * @param list<array{type: RelayFrameType, seq: int, payload: string}> $specs
     * @param list<RelayFrame> $frames     decoded by the PARENT's own decoder
     * @param string           $expectWire the exact bytes these frames occupy
     */
    private function assertReassembled(array $specs, array $frames, string $expectWire, string $echo): void
    {
        self::assertCount(
            count($specs),
            $frames,
            'every frame fed across the socket in pieces must come back whole, and nothing else may '
            . 'come back at all: ' . $this->diagnostics(),
        );

        foreach ($specs as $index => $spec) {
            self::assertSame(
                $spec['type']->value,
                $frames[$index]->type->value,
                "frame $index came back with a different type byte: " . $this->diagnostics(),
            );
            self::assertSame(
                $spec['seq'],
                $frames[$index]->seq,
                "frame $index came back with a different sequence: " . $this->diagnostics(),
            );
            self::assertSame(
                $spec['payload'],
                $frames[$index]->payload,
                "frame $index came back with a different payload: " . $this->diagnostics(),
            );
        }

        // The tunnel-014 pass-through law, measured rather than reported: what
        // left the relay is exactly what the far end decoded.
        self::assertSame(
            strlen($expectWire),
            strlen($echo),
            'the pass-through neither added nor dropped a byte across the socket pair: '
            . $this->diagnostics(),
        );
        self::assertSame(
            hash('sha256', $expectWire),
            hash('sha256', $echo),
            'the echoed bytes are not the bytes that were written, so the far end received a '
            . 're-encode or a corrupted copy rather than the original wire slice: ' . $this->diagnostics(),
        );
    }

    // ------------------------------------------------------------------ wire helpers

    /**
     * Encode $specs into one byte stream, cut it at $cutOffsets plus a one-byte
     * dribble of the first $dribbleBytes, write each slice as its own socket
     * message, and hand back the whole stream.
     *
     * @param list<array{type: RelayFrameType, seq: int, payload: string}> $specs
     * @param list<int> $cutOffsets byte positions to slice at (0 and length implied)
     * @param int       $dribbleBytes how many leading bytes go out one per write
     *
     * @return string the exact bytes put on the socket, in order
     */
    private function emit(
        SplitFrameSocketClient $client,
        array $specs,
        array $cutOffsets,
        int $dribbleBytes = self::HEAD_DRIBBLE_BYTES,
    ): string {
        $wire = $this->encodeAll($specs);
        $length = strlen($wire);

        /** @var array<int, true> $cuts */
        $cuts = [];
        foreach ($cutOffsets as $offset) {
            if ($offset > 0 && $offset < $length) {
                $cuts[$offset] = true;
            }
        }

        // Even an explicit cut set is dribbled at the head: a frame whose first
        // bytes arrive alone is where a length-field bug lives.
        $head = min($dribbleBytes, $length);
        for ($index = 1; $index < $head; $index++) {
            $cuts[$index] = true;
        }

        ksort($cuts);

        $slices = [];
        $previous = 0;
        foreach (array_keys($cuts) as $offset) {
            $slices[] = substr($wire, $previous, (int) $offset - $previous);
            $previous = (int) $offset;
        }

        $slices[] = substr($wire, $previous);

        foreach ($slices as $slice) {
            if ($slice === '') {
                continue;
            }

            $client->sendBinary($slice);
        }

        return $wire;
    }

    /**
     * @param list<array{type: RelayFrameType, seq: int, payload: string}> $specs
     */
    private function encodeAll(array $specs): string
    {
        $encoder = new FrameEncoder();
        $wire = '';

        foreach ($specs as $spec) {
            $wire .= $encoder->encode($spec['type'], $spec['seq'], $spec['payload']);
        }

        return $wire;
    }

    /**
     * Read socket messages until $expected frames have decoded, feeding each
     * message into ONE independent stateful decoder owned by the parent.
     *
     * @return array{frames: list<RelayFrame>, echo: string}
     */
    private function collect(SplitFrameSocketClient $client, int $expected): array
    {
        $decoder = new FrameDecoder();
        $frames = [];
        $echo = '';

        while (count($frames) < $expected) {
            try {
                $message = $client->receiveMessage(self::READ_SECONDS)['payload'];
                $echo .= $message;

                foreach ($decoder->decodeAll($message) as $frame) {
                    $frames[] = $frame;
                }
            } catch (RuntimeException $e) {
                self::fail('the echoed bytes never decoded into ' . $expected . ' whole frame(s): '
                    . $e->getMessage() . ' — ' . $this->diagnostics());
            }
        }

        return ['frames' => $frames, 'echo' => $echo];
    }

    /**
     * Deterministic binary payload covering every byte value 0x00..0xFF, NULs
     * included, so nothing can survive a text-layer substitution unnoticed — and
     * a red is reproducible from the test name alone, with no RNG in the picture.
     */
    private function pattern(int $length, int $salt): string
    {
        $bytes = '';
        for ($index = 0; $index < $length; $index++) {
            $bytes .= chr(($index * 31 + $salt * 7) % 256);
        }

        return $bytes;
    }

    // ------------------------------------------------------------------ harness

    private function dial(): SplitFrameSocketClient
    {
        return $this->dialPort($this->spawnChild());
    }

    private function dialPort(int $port): SplitFrameSocketClient
    {
        try {
            $client = SplitFrameSocketClient::connect($port, '/', self::READ_SECONDS);
        } catch (RuntimeException $e) {
            self::fail($e->getMessage() . ': ' . $this->diagnostics());
        }

        $this->clients[] = $client;

        return $client;
    }

    /**
     * Launch the child and hand back the port it ACTUALLY claimed: the child's
     * bind is the claim (finding phlix-hub-tunnel-020), so there is no
     * probe-and-release window for a concurrent lane to steal the port.
     */
    private function spawnChild(): int
    {
        try {
            $claim = FederationTlsMaterial::claimPortThroughChild(
                fn (int $port) => $this->launchChild($port),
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
     * @return resource the proc_open handle
     */
    private function launchChild(int $port)
    {
        $script = dirname(__DIR__, 2) . '/Support/Relay/split_frame_relay_child_server.php';
        if (!is_file($script)) {
            throw new RuntimeException("split-frame relay child script missing at $script");
        }

        $logFile = $this->dir . '/child.log';
        $proc = proc_open(
            ['setsid', PHP_BINARY, $script, (string) $port, $this->dir, 'start'],
            [1 => ['file', $logFile, 'a'], 2 => ['file', $logFile, 'a']],
            $pipes,
        );

        if (!is_resource($proc)) {
            throw new RuntimeException('could not spawn the split-frame relay child process');
        }

        return $proc;
    }

    /**
     * @param resource $proc a handle from launchChild()
     */
    private function killChildProcess($proc): void
    {
        // setsid: the child pid doubles as the process-group id, so one signal
        // covers the Workerman master AND its forked worker.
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
        $read = static fn (string $path): string => is_file($path)
            ? substr((string) file_get_contents($path), -1500)
            : '(absent)';

        return sprintf(
            "\nmarkers: %s\n--- child.log ---\n%s\n--- workerman.log ---\n%s\n--- decode.jsonl ---\n%s",
            json_encode($markers),
            $read($this->dir . '/child.log'),
            $read($this->dir . '/workerman.log'),
            $read($this->dir . '/decode.jsonl'),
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
