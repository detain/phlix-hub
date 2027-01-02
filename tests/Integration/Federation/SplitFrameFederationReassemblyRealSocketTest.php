<?php

/**
 * Phlix hub component: Federation tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Integration\Federation;

use Phlix\Hub\Relay\FrameEncoder;
use Phlix\Hub\Tests\Support\Federation\FederationTlsMaterial;
use Phlix\Hub\Tests\Support\Narrow;
use Phlix\Hub\Tests\Support\SplitFrameSocketClient;
use Phlix\Shared\Relay\RelayFrameType;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Split-frame writes across a REAL socket reassemble on the federation lane.
 *
 * phlix-hub__tunnel::S-tunnel-036, finding hub-tunnel-055 — the federation twin
 * of tests/Integration/Relay/SplitFrameRelayReassemblyRealSocketTest.php. The
 * relay lane could prove reassembly by echoing each frame's original wire slice
 * back verbatim, because forwarding bytes IS its law (tunnel-014). Federation
 * has no such echo: its law is decode-then-DISPATCH, so this harness reports
 * every frame it dispatched — type, sequence, payload length and payload digest —
 * back over the same real socket, and the parent asserts those reports against
 * ground truth it generated itself. A report naming a frame that was never sent,
 * or omitting one that was, fails in the parent.
 *
 * ## Which seam is under test
 *
 * The child (tests/Support/Federation/split_frame_federation_child_server.php)
 * replicates the master-side :8805 binary ingress exactly:
 * {@see \Phlix\Hub\Http\Controllers\FederationRelayController} registers one
 * fresh {@see \Phlix\Hub\Relay\FrameDecoder} per connection at connect time and
 * `handleBinaryMessage()` drains each message with `decodeAll()` (hub-tunnel-028:
 * a single `decode()` per message left every later frame stranded in the
 * per-connection buffer until the next one arrived). The leaf arm —
 * {@see \Phlix\Hub\Federation\FederationPeerManager::handleBinaryFrame()} — calls
 * the same method on the same class, so one pass here is a pass for both ends of
 * the link.
 *
 * Frames are emitted through {@see FrameEncoder::encodeFederation()}, the sender
 * that enforces the head-byte law (seq must stay under 2^24 or the frame is
 * refused at the sending site rather than silently dropped by the peer), so what
 * crosses the socket is a genuine federation frame, not a generic relay frame
 * wearing the name.
 *
 * ## What the in-process legs already own, and this does not re-pin
 *
 * tests/Unit/Federation/FederationPeerManagerDecoderGenerationTest.php pins
 * per-generation decoder reset and partial-frame accumulation INSIDE the peer
 * manager, and tests/Unit/Relay/FrameDecoderTest.php pins the byte-level
 * reassembly. Those stay. What was missing, and is what this file adds, is the
 * same behaviour observed across a process boundary over sockets the vendor
 * actually deframed.
 *
 * Dials use the literal 127.0.0.1, never 'localhost' (estate venue law, e5f5dd9
 * class). Process-level and blocking on purpose: raw client streams only, no
 * Worker/Timer statics touched in the parent.
 *
 * @package Phlix\Hub\Tests\Integration\Federation
 */
final class SplitFrameFederationReassemblyRealSocketTest extends TestCase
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

        $this->dir = sys_get_temp_dir() . '/phlix-hub-split-frame-fed-' . bin2hex(random_bytes(6));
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

    public function testOneFederationFrameDribbledOneBytePerSocketWriteDispatchesExactlyOnce(): void
    {
        $client = $this->dial();

        $specs = [
            ['type' => RelayFrameType::DATA, 'seq' => 0, 'payload' => $this->jsonPayload(160, 13)],
        ];

        $this->emit($client, $specs, [], self::HEAD_DRIBBLE_BYTES * 999);
        $records = $this->collectRecords($client, 1);

        $this->assertDispatched($specs, $records);
    }

    public function testCutsOnTheFederationHeaderBoundaryReassembleInWireOrder(): void
    {
        $client = $this->dial();

        $specs = [
            ['type' => RelayFrameType::DATA, 'seq' => 0, 'payload' => $this->jsonPayload(30, 1)],
            ['type' => RelayFrameType::HEARTBEAT, 'seq' => 1, 'payload' => ''],
            ['type' => RelayFrameType::LIBRARY_SHARE_UPDATE, 'seq' => 0xFFFF, 'payload' => $this->jsonPayload(300, 2)],
            // The federation encoder's own ceiling: 0xFFFFFF keeps the uint32
            // head byte at 0x00, which is what makes a frame binary-shaped to the
            // master's classifier at all.
            [
                'type' => RelayFrameType::ADMIN_DELEGATION,
                'seq' => FrameEncoder::FEDERATION_SEQ_MAX,
                'payload' => $this->jsonPayload(3000, 3),
            ],
        ];

        $this->emit($client, $specs, [1, 4, 5, 6, 36, 37, 38, 44, 344, 345, 346]);
        $records = $this->collectRecords($client, 4);

        $this->assertDispatched($specs, $records);
    }

    public function testBatchedFederationMessageDrainsEveryFrameAndBuffersThePartialTail(): void
    {
        $client = $this->dial();

        $specs = [
            ['type' => RelayFrameType::DATA, 'seq' => 1, 'payload' => $this->jsonPayload(100, 31)],
            ['type' => RelayFrameType::DISCONNECTED, 'seq' => 2, 'payload' => $this->jsonPayload(100, 32)],
            ['type' => RelayFrameType::DATA, 'seq' => 3, 'payload' => $this->jsonPayload(100, 33)],
            ['type' => RelayFrameType::HUB_HEARTBEAT, 'seq' => 4, 'payload' => $this->jsonPayload(100, 34)],
            ['type' => RelayFrameType::LIBRARY_SHARE_REVOKED, 'seq' => 5, 'payload' => $this->jsonPayload(100, 35)],
        ];

        $wire = $this->encodeAll($specs);
        $frameSize = self::FRAME_HEADER_BYTES + 100;

        // Three whole frames plus five bytes of the fourth's header in ONE socket
        // write; the remainder of frame 4 and all of frame 5 in the next.
        $client->sendBinary(substr($wire, 0, 3 * $frameSize + 5));
        $first = $this->collectRecords($client, 3);

        $this->assertDispatched(array_slice($specs, 0, 3), $first);

        // The residue law, stated as the decoder's own measurement: the five
        // header bytes that could not form a frame are STILL BUFFERED, not
        // discarded and not mistaken for a frame. This is the hub-tunnel-028
        // failure shape — a stranded tail used to be the bug; a DROPPED tail is
        // the equally wrong cure.
        foreach ($first as $record) {
            self::assertSame(
                5,
                Narrow::castInt($record['residual']),
                'the partial tail must stay buffered on the connection: ' . $this->diagnostics(),
            );
        }

        $client->sendBinary(substr($wire, 3 * $frameSize + 5));
        $rest = $this->collectRecords($client, 2);

        $this->assertDispatched(array_slice($specs, 3), $rest);

        foreach ($rest as $record) {
            self::assertSame(
                0,
                Narrow::castInt($record['residual']),
                'once the tail completed, the connection buffer must be empty — a leftover is a '
                . 'frame that will be assembled out of the NEXT peer\'s bytes: ' . $this->diagnostics(),
            );
        }
    }

    public function testTwoPeerSocketsKeepSeparateFederationDecoderState(): void
    {
        $port = $this->spawnChild();

        $leafA = $this->dialPort($port);
        $leafB = $this->dialPort($port);

        $specsA = [
            ['type' => RelayFrameType::DATA, 'seq' => 500, 'payload' => $this->jsonPayload(140, 70)],
            ['type' => RelayFrameType::DATA, 'seq' => 501, 'payload' => $this->jsonPayload(140, 71)],
        ];
        $specsB = [
            ['type' => RelayFrameType::DATA, 'seq' => 600, 'payload' => $this->jsonPayload(140, 80)],
            ['type' => RelayFrameType::DATA, 'seq' => 601, 'payload' => $this->jsonPayload(140, 81)],
        ];

        $wireA = $this->encodeAll($specsA);
        $wireB = $this->encodeAll($specsB);

        // Two peers streaming at once is the normal shape of :8805 — the master
        // holds one decoder per connection precisely so a half-frame from leaf A
        // can never be completed by leaf B's bytes.
        for ($index = 0; $index < strlen($wireA); $index++) {
            $leafA->sendBinary(substr($wireA, $index, 1));

            if ($index < strlen($wireB)) {
                $leafB->sendBinary(substr($wireB, $index, 1));
            }
        }

        $this->assertDispatched($specsA, $this->collectRecords($leafA, 2));
        $this->assertDispatched($specsB, $this->collectRecords($leafB, 2));
    }

    // ------------------------------------------------------------------ assertions

    /**
     * Every frame put on the socket came back as exactly one dispatch record, in
     * order, naming the right type, sequence and payload digest.
     *
     * @param list<array{type: RelayFrameType, seq: int, payload: string}> $specs
     * @param list<array<array-key, mixed>>                                $records
     */
    private function assertDispatched(array $specs, array $records): void
    {
        self::assertCount(
            count($specs),
            $records,
            'each frame split across the socket must be dispatched exactly once: ' . $this->diagnostics(),
        );

        foreach ($specs as $index => $spec) {
            $record = $records[$index];

            self::assertSame(
                'dispatch',
                Narrow::castString($record['kind']),
                "record $index is not a dispatch: " . $this->diagnostics(),
            );
            self::assertSame(
                $spec['type']->value,
                Narrow::castInt($record['type']),
                "frame $index was dispatched with a different type byte: " . $this->diagnostics(),
            );
            self::assertSame(
                $spec['seq'],
                Narrow::castInt($record['seq']),
                "frame $index was dispatched with a different sequence: " . $this->diagnostics(),
            );
            self::assertSame(
                strlen($spec['payload']),
                Narrow::castInt($record['payloadLen']),
                "frame $index was dispatched with a different payload length: " . $this->diagnostics(),
            );
            self::assertSame(
                hash('sha256', $spec['payload']),
                Narrow::castString($record['payloadSha256']),
                "frame $index was dispatched with a different payload — the bytes reassembled across "
                . 'the socket are not the bytes that were written: ' . $this->diagnostics(),
            );
        }
    }

    // ------------------------------------------------------------------ wire helpers

    /**
     * Encode $specs as federation bytes, cut at $cutOffsets plus a one-byte
     * dribble of the first $dribbleBytes, and write each slice as its own socket
     * message.
     *
     * @param list<array{type: RelayFrameType, seq: int, payload: string}> $specs
     * @param list<int> $cutOffsets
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
            // encodeFederation, not encode: the head-byte screen is part of the
            // wire contract this lane is being tested against.
            $wire .= $encoder->encodeFederation($spec['type'], $spec['seq'], $spec['payload']);
        }

        return $wire;
    }

    /**
     * Read dispatch records off the socket until $expected have arrived.
     *
     * @return list<array<array-key, mixed>>
     */
    private function collectRecords(SplitFrameSocketClient $client, int $expected): array
    {
        $records = [];

        while (count($records) < $expected) {
            try {
                $records[] = $client->receiveRecord(self::READ_SECONDS);
            } catch (RuntimeException $e) {
                self::fail('only ' . count($records) . " of $expected federation dispatch(es) came back "
                    . 'across the real socket: ' . $e->getMessage() . ' — ' . $this->diagnostics());
            }
        }

        return $records;
    }

    /**
     * Deterministic binary payload — federation DATA bodies are JSON, but the
     * wire is byte-transparent, so these carry every value in 0x00..0xFF
     * including NULs: a text layer that "helped" would show up as a digest
     * mismatch, and a red stays reproducible from the test name alone.
     */
    private function jsonPayload(int $length, int $salt): string
    {
        $bytes = '';
        for ($index = 0; $index < $length; $index++) {
            $bytes .= chr(($index * 37 + $salt * 11) % 256);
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
            $client = SplitFrameSocketClient::connect($port, '/relay/federation/test-hub', self::READ_SECONDS);
        } catch (RuntimeException $e) {
            self::fail($e->getMessage() . ': ' . $this->diagnostics());
        }

        $this->clients[] = $client;

        return $client;
    }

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
        $script = dirname(__DIR__, 2) . '/Support/Federation/split_frame_federation_child_server.php';
        if (!is_file($script)) {
            throw new RuntimeException("split-frame federation child script missing at $script");
        }

        $logFile = $this->dir . '/child.log';
        $proc = proc_open(
            ['setsid', PHP_BINARY, $script, (string) $port, $this->dir, 'start'],
            [1 => ['file', $logFile, 'a'], 2 => ['file', $logFile, 'a']],
            $pipes,
        );

        if (!is_resource($proc)) {
            throw new RuntimeException('could not spawn the split-frame federation child process');
        }

        return $proc;
    }

    /**
     * @param resource $proc a handle from launchChild()
     */
    private function killChildProcess($proc): void
    {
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
            "\nmarkers: %s\n--- child.log ---\n%s\n--- workerman.log ---\n%s\n--- dispatch.jsonl ---\n%s",
            json_encode($markers),
            $read($this->dir . '/child.log'),
            $read($this->dir . '/workerman.log'),
            $read($this->dir . '/dispatch.jsonl'),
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
