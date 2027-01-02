<?php

/**
 * Phlix hub component: Support.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Support;

use PHPUnit\Framework\Assert;
use RuntimeException;

use function base64_encode;
use function chr;
use function fclose;
use function feof;
use function fread;
use function fwrite;
use function is_resource;
use function json_decode;
use function microtime;
use function ord;
use function pack;
use function random_bytes;
use function sha1;
use function strlen;
use function strtolower;
use function strpos;
use function stream_set_timeout;
use function stream_socket_client;
use function substr;

/**
 * S-tunnel-036 (finding hub-tunnel-055) — a blocking RAW RFC 6455 client over a
 * real TCP socket, shared by the two-socket split-frame reassembly tests.
 *
 * ## Why this exists at all
 *
 * The finding's whole claim is that frame-splitting is proven only by in-process
 * doubles: tests/Unit/Relay/FrameDecoderTest.php and
 * tests/Unit/Federation/FederationPeerManagerDecoderGenerationTest.php call
 * decode()/decodeAll() with hand-cut PHP strings inside ONE process, so every
 * byte of the "split" already sits in the address space the decoder reads it
 * from. What is unproven is the property a real peer exercises: bytes written in
 * separate socket writes, delivered as separate WebSocket messages across a
 * process boundary, still reassemble into whole frames. That needs a genuine
 * socket pair, and a genuine socket pair needs a client that speaks RFC 6455 by
 * hand.
 *
 * It deliberately does NOT reuse a vendor client. Workerman's async client would
 * mean running an event loop inside PHPUnit, which every process-level harness
 * in this repo refuses for the reason RelayOriginGateWireTripwireTest states:
 * "raw client streams only, no Worker/Timer statics touched in the parent,
 * nothing cross-talking with the suite". A raw stream has no statics to poison.
 *
 * ## The two laws this class keeps
 *
 *  1. Client frames are masked, server frames are not (RFC 6455 5.3).
 *     sendBinary() sets MASK and XORs; takeFrame() REFUSES a masked inbound
 *     frame rather than quietly unmasking it, so a peer that stopped being the
 *     server half of the pair fails here instead of passing.
 *  2. Dials use the literal 127.0.0.1, never 'localhost' — estate venue law
 *     (e5f5dd9 class): CI/Docker map localhost ::1-first and an IPv4-wildcard
 *     listener never sees that SYN.
 *
 * Lengths above 16 bits are supported because a relay DATA frame carries up to
 * 65535 payload bytes plus its 7-byte header. The sibling maskedTextFrame() in
 * the TLS E2E test throws above 125, which suits a HELLO and cannot carry a
 * frame corpus.
 *
 * @package Phlix\Hub\Tests\Support
 */
final class SplitFrameSocketClient
{
    /** RFC 6455 1.3 guide string appended to the key before hashing. */
    private const WS_GUIDE = '258EAFA5-E914-47DA-95CA-C5AB0DC85B11';

    /** RFC 6455 opcode: binary — the relay/federation frame carrier. */
    public const OPCODE_BINARY = 0x2;

    /** RFC 6455 opcode: text — what the harnesses report their verdicts in. */
    public const OPCODE_TEXT = 0x1;

    /** RFC 6455 opcode: close. */
    public const OPCODE_CLOSE = 0x8;

    /** RFC 6455 opcode: ping (skipped, never handed to the caller). */
    public const OPCODE_PING = 0x9;

    /** RFC 6455 opcode: pong (skipped, never handed to the caller). */
    public const OPCODE_PONG = 0xA;

    /** @var resource|null the live client stream; null once close() has run */
    private $socket;

    /** Payload bytes pushed onto the socket, for the failure text. */
    private int $bytesSent = 0;

    /** Inbound bytes not yet parsed into a complete WebSocket frame. */
    private string $rxBuffer = '';

    /**
     * @param resource $socket a connected, upgraded stream
     */
    private function __construct($socket, private readonly int $port)
    {
        $this->socket = $socket;
    }

    /**
     * Dial $port on the literal loopback address and complete a real WebSocket
     * Upgrade, asserting the RFC's accept hash came back.
     *
     * The accept-hash check is not decoration: without it a listener that
     * answered the upgrade with ANYTHING (a 200, a proxy, a reset) would let the
     * caller's later byte-slice writes look like a working WebSocket.
     *
     * @param int    $port           the child's claimed port
     * @param string $path           the upgrade path
     * @param float  $timeoutSeconds connect + handshake budget
     */
    public static function connect(int $port, string $path = '/', float $timeoutSeconds = 10.0): self
    {
        $socket = @stream_socket_client("tcp://127.0.0.1:$port", $errno, $errstr, $timeoutSeconds);

        if (!is_resource($socket)) {
            throw new RuntimeException(sprintf(
                'dial to 127.0.0.1:%d failed (%s: %s)',
                $port,
                (string) $errno,
                (string) $errstr,
            ));
        }

        stream_set_timeout($socket, (int) $timeoutSeconds);

        $client = new self($socket, $port);
        $client->handshake($path, $timeoutSeconds);

        return $client;
    }

    /**
     * Send $payload as ONE WebSocket binary message: FIN set, masked.
     *
     * This is the seam the finding is about — the caller hands in a byte SLICE of
     * a frame and each call is its own socket write, delivered by the peer's
     * protocol layer as its own onMessage.
     */
    public function sendBinary(string $payload): void
    {
        $this->writeAll($this->maskedFrame($payload, self::OPCODE_BINARY));
        $this->bytesSent += strlen($payload);
    }

    /**
     * Read the next complete non-control message the server sent.
     *
     * @return array{opcode: int, payload: string}
     */
    public function receiveMessage(float $timeoutSeconds = 10.0): array
    {
        $deadline = microtime(true) + $timeoutSeconds;

        while (true) {
            $frame = $this->takeFrame();
            if ($frame !== null) {
                if ($frame['opcode'] === self::OPCODE_PING || $frame['opcode'] === self::OPCODE_PONG) {
                    continue;
                }

                if ($frame['opcode'] === self::OPCODE_CLOSE) {
                    throw new RuntimeException(sprintf(
                        'the peer closed the socket (127.0.0.1:%d) after %d payload byte(s) were sent',
                        $this->port,
                        $this->bytesSent,
                    ));
                }

                return ['opcode' => $frame['opcode'], 'payload' => $frame['payload']];
            }

            if (microtime(true) >= $deadline) {
                throw new RuntimeException(sprintf(
                    'no complete WebSocket message arrived from 127.0.0.1:%d within %.1fs '
                    . '(%d payload byte(s) sent, %d buffered byte(s) parsed incomplete)',
                    $this->port,
                    $timeoutSeconds,
                    $this->bytesSent,
                    strlen($this->rxBuffer),
                ));
            }

            $this->pump();
        }
    }

    /**
     * Read one message and JSON-decode it as a harness report record.
     *
     * @return array<array-key, mixed>
     */
    public function receiveRecord(float $timeoutSeconds = 10.0): array
    {
        $message = $this->receiveMessage($timeoutSeconds);
        $decoded = json_decode($message['payload'], true);

        Assert::assertIsArray(
            $decoded,
            'the harness report must be a JSON object; got payload: ' . $message['payload'],
        );

        /** @var array<array-key, mixed> $decoded */
        return $decoded;
    }

    public function close(): void
    {
        if (is_resource($this->socket)) {
            fclose($this->socket);
        }

        // Psalm tracks the fclose: the property is a closed-resource until this
        // line re-runs it to null, and every later read goes through sock().
        $this->socket = null;
    }

    public function bytesSent(): int
    {
        return $this->bytesSent;
    }

    // ------------------------------------------------------------------ internals

    /**
     * Push the upgrade and verify the 101 plus its accept hash.
     */
    private function handshake(string $path, float $timeoutSeconds): void
    {
        $key = base64_encode(random_bytes(16));
        $this->writeAll(
            "GET $path HTTP/1.1\r\n"
            . 'Host: 127.0.0.1:' . $this->port . "\r\n"
            . "Upgrade: websocket\r\n"
            . "Connection: Upgrade\r\n"
            . "Sec-WebSocket-Key: $key\r\n"
            . "Sec-WebSocket-Version: 13\r\n\r\n",
        );

        $expected = base64_encode(sha1($key . self::WS_GUIDE, true));
        $headers = '';
        $deadline = microtime(true) + $timeoutSeconds;

        // The loop exits only when a COMPLETE header block was extracted and
        // assigned below; an empty $headers means "not yet".
        while ($headers === '') {
            if (microtime(true) >= $deadline) {
                // Inside this loop $headers is still empty — a complete header
                // block would have exited — so the diagnostic is the RAW bytes
                // read so far, which is exactly what a wrong-kind-of-listener
                // (plain HTTP 200, reset, proxy banner) looks like on the wire.
                throw new RuntimeException(sprintf(
                    'no complete upgrade response from 127.0.0.1:%d: %s',
                    $this->port,
                    $this->rxBuffer === '' ? '(nothing read)' : substr($this->rxBuffer, 0, 200),
                ));
            }

            $this->pump();

            $end = strpos($this->rxBuffer, "\r\n\r\n");
            if ($end === false) {
                continue;
            }

            $headers = substr($this->rxBuffer, 0, $end);
            $this->rxBuffer = substr($this->rxBuffer, $end + 4);
        }

        Assert::assertStringContainsString(
            ' 101',
            $headers,
            'the upgrade must complete with 101 Switching Protocol, never a plain HTTP answer: '
            . $headers,
        );
        Assert::assertStringContainsString(
            strtolower('sec-websocket-accept: ') . strtolower($expected),
            strtolower($headers),
            'RFC 6455 accept hash of the client key — the real handshake, not an echo: ' . $headers,
        );
    }

    /**
     * The live stream or a loud refusal — the only way the internals below
     * touch it, so a use-after-close names itself instead of becoming an
     * fread-on-null mystery.
     *
     * @return resource
     */
    private function sock()
    {
        if (!is_resource($this->socket)) {
            throw new RuntimeException(sprintf(
                'the client stream to 127.0.0.1:%d is closed',
                $this->port,
            ));
        }

        return $this->socket;
    }

    /**
     * One read into the parse buffer; a timeout with no bytes is simply retried.
     */
    private function pump(): void
    {
        $socket = $this->sock();
        $chunk = fread($socket, 8192);

        if ($chunk === false || $chunk === '') {
            if (feof($socket)) {
                throw new RuntimeException(sprintf(
                    'the peer at 127.0.0.1:%d closed the socket after %d payload byte(s) were sent',
                    $this->port,
                    $this->bytesSent,
                ));
            }

            return;
        }

        $this->rxBuffer .= $chunk;
    }

    /**
     * Extract one complete frame from the buffer, or null while it is short.
     *
     * @return array{opcode: int, payload: string}|null
     */
    private function takeFrame(): ?array
    {
        if (strlen($this->rxBuffer) < 2) {
            return null;
        }

        $opcode = ord($this->rxBuffer[0]) & 0x0F;
        $second = ord($this->rxBuffer[1]);
        $length = $second & 0x7F;
        $offset = 2;

        // Both harnesses emit one FIN-set frame per message, so a fragmented
        // inbound message is a harness bug rather than a codec fact, and it must
        // fail here instead of being reassembled by a parser the codec is not
        // supposed to need.
        Assert::assertSame(
            0x80,
            ord($this->rxBuffer[0]) & 0x80,
            'a fragmented server message would need WS reassembly before the frame codec could '
            . 'be blamed for anything: the harness is not emitting whole messages',
        );

        Assert::assertSame(
            0,
            $second & 0x80,
            'RFC 6455 5.1 forbids a masked frame from a server: a peer that masks is not the '
            . 'server half of this socket pair, so the thing under test is not the thing shipped',
        );

        if ($length === 126) {
            if (strlen($this->rxBuffer) < $offset + 2) {
                return null;
            }

            $unpacked = unpack('n', substr($this->rxBuffer, $offset, 2));
            Assert::assertIsArray($unpacked);
            /** @var array{1: int} $unpacked */
            $length = $unpacked[1];
            $offset += 2;
        } elseif ($length === 127) {
            if (strlen($this->rxBuffer) < $offset + 8) {
                return null;
            }

            $unpacked = unpack('J', substr($this->rxBuffer, $offset, 8));
            Assert::assertIsArray($unpacked);
            /** @var array{1: int} $unpacked */
            $length = $unpacked[1];
            $offset += 8;
        }

        if (strlen($this->rxBuffer) < $offset + $length) {
            return null;
        }

        $payload = substr($this->rxBuffer, $offset, $length);
        $this->rxBuffer = substr($this->rxBuffer, $offset + $length);

        return ['opcode' => $opcode, 'payload' => $payload];
    }

    /**
     * RFC 6455 client frame: FIN + $opcode, MASK set, 4-byte XOR mask.
     */
    private function maskedFrame(string $payload, int $opcode): string
    {
        $length = strlen($payload);

        if ($length <= 125) {
            $header = chr(0x80 | $opcode) . chr(0x80 | $length);
        } elseif ($length <= 0xFFFF) {
            $header = chr(0x80 | $opcode) . chr(0x80 | 126) . pack('n', $length);
        } else {
            $header = chr(0x80 | $opcode) . chr(0x80 | 127) . pack('J', $length);
        }

        $mask = random_bytes(4);
        $masked = '';
        for ($index = 0; $index < $length; $index++) {
            $masked .= $payload[$index] ^ $mask[$index % 4];
        }

        return $header . $mask . $masked;
    }

    /**
     * Write every byte, failing on a short write instead of losing one.
     */
    private function writeAll(string $bytes): void
    {
        $written = 0;
        $total = strlen($bytes);

        $socket = $this->sock();
        while ($written < $total) {
            $chunk = fwrite($socket, substr($bytes, $written));

            if ($chunk === false || $chunk === 0) {
                throw new RuntimeException(sprintf(
                    'write stalled on 127.0.0.1:%d at byte %d of %d',
                    $this->port,
                    $written,
                    $total,
                ));
            }

            $written += $chunk;
        }
    }
}
