<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Relay;

use InvalidArgumentException;
use Phlix\Hub\Federation\FederationFrameHandler;
use Phlix\Hub\Federation\FederationMasterPusher;
use Phlix\Hub\Federation\FederationPeerManager;
use Phlix\Hub\Federation\FederationPushDispatcher;
use Phlix\Hub\Relay\FrameDecoder;
use Phlix\Hub\Relay\FrameEncoder;
use Phlix\Hub\Tests\Support\DecodedJsonAssertions;
use Phlix\Shared\Relay\RelayFrame;
use Phlix\Shared\Relay\RelayFrameType;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

class FrameEncoderTest extends TestCase
{
    use DecodedJsonAssertions;

    /**
     * Helper: decode a frame using the same codec.
     */
    private function decodeFrame(string $bytes): ?RelayFrame
    {
        $decoder = new FrameDecoder();
        return $decoder->decode($bytes);
    }

    public function testDataFrameRoundtrip(): void
    {
        $payload = 'Hello, World!';
        $seq = 42;

        $encoded = FrameEncoder::data($seq, $payload);
        $decoded = $this->decodeFrame($encoded);

        $this->assertInstanceOf(RelayFrame::class, $decoded);
        $this->assertSame(RelayFrameType::DATA, $decoded->type);
        $this->assertSame($seq, $decoded->seq);
        $this->assertSame($payload, $decoded->payload);
    }

    public function testClientConnectFrameRoundtrip(): void
    {
        $seq = 10;
        $clientId = 'client-abc-123';
        $sessionId = 'session-xyz-789';

        $encoded = FrameEncoder::clientConnect($seq, $clientId, $sessionId);
        $decoded = $this->decodeFrame($encoded);

        $this->assertInstanceOf(RelayFrame::class, $decoded);
        $this->assertSame(RelayFrameType::CLIENT_CONNECT, $decoded->type);
        $this->assertSame($seq, $decoded->seq);

        $payload = self::arrayNode(json_decode($decoded->payload, true, 2, JSON_THROW_ON_ERROR));
        $this->assertSame($clientId, $payload['client_id']);
        $this->assertSame($sessionId, $payload['session_id']);
    }

    public function testClientDisconnectFrameRoundtrip(): void
    {
        $seq = 11;
        $clientId = 'client-abc-123';

        $encoded = FrameEncoder::clientDisconnect($seq, $clientId);
        $decoded = $this->decodeFrame($encoded);

        $this->assertInstanceOf(RelayFrame::class, $decoded);
        $this->assertSame(RelayFrameType::CLIENT_DISCONNECT, $decoded->type);
        $this->assertSame($seq, $decoded->seq);

        $payload = self::arrayNode(json_decode($decoded->payload, true, 2, JSON_THROW_ON_ERROR));
        $this->assertSame($clientId, $payload['client_id']);
    }

    public function testHeartbeatFrameRoundtrip(): void
    {
        $seq = 99;

        $encoded = FrameEncoder::heartbeat($seq);
        $decoded = $this->decodeFrame($encoded);

        $this->assertInstanceOf(RelayFrame::class, $decoded);
        $this->assertSame(RelayFrameType::HEARTBEAT, $decoded->type);
        $this->assertSame($seq, $decoded->seq);
        $this->assertSame('', $decoded->payload);
    }

    public function testDisconnectedFrameRoundtrip(): void
    {
        $seq = 12;
        $reason = 'server_replaced';

        $encoded = FrameEncoder::disconnected($seq, $reason);
        $decoded = $this->decodeFrame($encoded);

        $this->assertInstanceOf(RelayFrame::class, $decoded);
        $this->assertSame(RelayFrameType::DISCONNECTED, $decoded->type);
        $this->assertSame($seq, $decoded->seq);

        $payload = self::arrayNode(json_decode($decoded->payload, true, 2, JSON_THROW_ON_ERROR));
        $this->assertSame($reason, $payload['reason']);
    }

    public function testErrorFrameRoundtrip(): void
    {
        $seq = 13;
        $code = 'PROTOCOL_ERROR';
        $message = 'Invalid frame type received';

        $encoded = FrameEncoder::error($seq, $code, $message);
        $decoded = $this->decodeFrame($encoded);

        $this->assertInstanceOf(RelayFrame::class, $decoded);
        $this->assertSame(RelayFrameType::ERROR, $decoded->type);
        $this->assertSame($seq, $decoded->seq);

        $payload = self::arrayNode(json_decode($decoded->payload, true, 2, JSON_THROW_ON_ERROR));
        $this->assertSame($code, $payload['code']);
        $this->assertSame($message, $payload['message']);
    }

    public function testEncodeHelloJson(): void
    {
        $jwt = 'eyJhbGciOiJFUzI1NiJ9.test.test';
        $serverId = 'server-123';

        $encoder = new FrameEncoder();
        $result = $encoder->encodeHello($jwt, $serverId);

        $decoded = self::arrayNode(json_decode($result, true, 2, JSON_THROW_ON_ERROR));
        $this->assertSame('hello', $decoded['type']);
        $this->assertSame($jwt, $decoded['enrollment_jwt']);
        $this->assertSame($serverId, $decoded['server_id']);
    }

    public function testEncodeHelloAckJson(): void
    {
        $sessionId = 'session-456';
        $tunnelId = 'tunnel-789';

        $encoder = new FrameEncoder();
        $result = $encoder->encodeHelloAck($sessionId, $tunnelId);

        $decoded = self::arrayNode(json_decode($result, true, 2, JSON_THROW_ON_ERROR));
        $this->assertSame('hello_ack', $decoded['type']);
        $this->assertSame($sessionId, $decoded['relay_session_id']);
        $this->assertSame($tunnelId, $decoded['tunnel_id']);
    }

    public function testInstanceEncode(): void
    {
        $encoder = new FrameEncoder();
        $payload = 'test';
        $seq = 5;

        $encoded = $encoder->encode(RelayFrameType::DATA, $seq, $payload);
        $decoded = $this->decodeFrame($encoded);

        $this->assertInstanceOf(RelayFrame::class, $decoded);
        $this->assertSame($seq, $decoded->seq);
        $this->assertSame($payload, $decoded->payload);
    }

    public function testEncoderExposesNoDecodeSurface(): void
    {
        // hub-tunnel-056: the static decode convenience used to live HERE — an
        // encoder method that built a throwaway decoder per call and blurred
        // codec responsibilities. It now lives on FrameDecoder
        // (::decodeStatic, pinned in FrameDecoderTest); this pin is the grep
        // extinction check that it never migrates back.
        $encoderClass = new ReflectionClass(FrameEncoder::class);

        $this->assertFalse(
            $encoderClass->hasMethod('decode'),
            'FrameEncoder must not carry a decode() entry point — decoding belongs to FrameDecoder',
        );

        $file = $encoderClass->getFileName();
        if ($file === false) {
            self::fail('the FrameEncoder source path must resolve');
        }
        $source = file_get_contents($file);
        if ($source === false) {
            self::fail('the FrameEncoder source must be readable');
        }

        $this->assertSame(
            0,
            substr_count($source, 'function decode'),
            'no decode-shaped method may reappear on FrameEncoder',
        );
    }

    public function testEncoderAcceptsCustomCodec(): void
    {
        $customDecoder = new FrameDecoder();
        $encoder = new FrameEncoder($customDecoder);

        $payload = 'custom codec test';
        $seq = 100;

        $encoded = $encoder->encode(RelayFrameType::DATA, $seq, $payload);
        $decoded = $customDecoder->decode($encoded);

        $this->assertInstanceOf(RelayFrame::class, $decoded);
        $this->assertSame($payload, $decoded->payload);
    }

    public function testDataThrowsForPayloadExceedingMax(): void
    {
        $payload = str_repeat('x', 65536);

        $this->expectException(InvalidArgumentException::class);
        FrameEncoder::data(1, $payload);
    }

    // ---------------------------------------------------------------
    // S-tunnel-15 (phlix-hub-tunnel-039 / tunnel-052): lazy shared
    // statics backing, and the federation seq cap as a loud law.
    // ---------------------------------------------------------------

    public function testSharedInstanceIsStableAcrossCalls(): void
    {
        // tunnel-039: the static entry points allocate ONE encoder for the
        // process instead of a fresh one (plus a throwaway decoder) per call.
        $this->assertSame(FrameEncoder::sharedInstance(), FrameEncoder::sharedInstance());
    }

    public function testStaticsByteEqualInstancePath(): void
    {
        $direct = new FrameEncoder();

        $this->assertSame(
            $direct->encode(RelayFrameType::DATA, 5, 'payload'),
            FrameEncoder::data(5, 'payload'),
        );
        $this->assertSame(
            $direct->encode(RelayFrameType::HEARTBEAT, 9, ''),
            FrameEncoder::heartbeat(9),
        );
        $this->assertSame(
            $direct->encode(RelayFrameType::ERROR, 1, (string) json_encode(['code' => 'c', 'message' => 'm'])),
            FrameEncoder::error(1, 'c', 'm'),
        );
        $this->assertSame(
            $direct->encode(
                RelayFrameType::CLIENT_CONNECT,
                3,
                (string) json_encode(['client_id' => 'cid', 'session_id' => 'sid']),
            ),
            FrameEncoder::clientConnect(3, 'cid', 'sid'),
        );
        $this->assertSame(
            $direct->encode(RelayFrameType::CLIENT_DISCONNECT, 4, (string) json_encode(['client_id' => 'cid'])),
            FrameEncoder::clientDisconnect(4, 'cid'),
        );
        $this->assertSame(
            $direct->encode(RelayFrameType::DISCONNECTED, 6, (string) json_encode(['reason' => 'r'])),
            FrameEncoder::disconnected(6, 'r'),
        );
        $this->assertSame(
            $direct->encodeHello('jwt', 'server-1'),
            FrameEncoder::encodeHelloStatic('jwt', 'server-1'),
        );
        $this->assertSame(
            $direct->encodeHelloAck('session-1', 'tunnel-1'),
            FrameEncoder::encodeHelloAckStatic('session-1', 'tunnel-1'),
        );
    }

    public function testNoStaticHotPathAllocatesItsOwnEncoder(): void
    {
        // tunnel-039 structural pin: exactly ONE self-construction may exist
        // in the class — the lazily-built sharedInstance() itself. Every
        // static helper must route through it.
        $file = (new ReflectionClass(FrameEncoder::class))->getFileName();
        if ($file === false) {
            self::fail('the FrameEncoder source path must resolve');
        }
        $source = file_get_contents($file);
        if ($source === false) {
            self::fail('the FrameEncoder source must be readable');
        }

        $this->assertSame(1, substr_count($source, 'new self()'));

        $sharedFrom = strpos($source, 'function sharedInstance');
        $this->assertIsInt($sharedFrom);
        $this->assertStringContainsString('new self()', substr($source, $sharedFrom));
        $this->assertStringNotContainsString('new self()', substr($source, 0, $sharedFrom));
    }

    public function testEncodeFederationAdmitsEveryHeadByteZeroSequence(): void
    {
        // tunnel-052: admitted seqs emit the SAME bytes as encode(), and every
        // admitted frame satisfies the receiver's 0x00 uint32-head screen.
        $encoder = new FrameEncoder();

        foreach ([0, 1, 0xFFFFFE, FrameEncoder::FEDERATION_SEQ_MAX] as $seq) {
            $wire = $encoder->encodeFederation(RelayFrameType::DATA, $seq, 'federation-bytes');
            $this->assertSame($encoder->encode(RelayFrameType::DATA, $seq, 'federation-bytes'), $wire);
            $this->assertSame("\x00", $wire[0], 'head byte for admitted seq ' . $seq);
        }
    }

    public function testEncodeFederationRefusesSeqThePeerWouldSilentlyDrop(): void
    {
        // tunnel-052: a seq past the 2^24 head-byte cap used to be a SILENT
        // drop trap (all senders hardcoded 0 by convention only). It now fails
        // LOUD at the sending site instead of shipping a frame the receiver's
        // shape screen would discard without a trace.
        $encoder = new FrameEncoder();

        foreach ([-1, 0x01000000, FrameEncoder::FEDERATION_SEQ_MAX + 1, 0xFFFFFFFF] as $seq) {
            $thrown = null;
            try {
                $encoder->encodeFederation(RelayFrameType::DATA, $seq, 'nope');
            } catch (InvalidArgumentException $e) {
                $thrown = $e;
            }
            $this->assertInstanceOf(InvalidArgumentException::class, $thrown, 'seq ' . $seq . ' must fail loud');
            $this->assertMatchesRegularExpression('/Federation frames must carry a sequence/i', $thrown->getMessage());
        }
    }

    public function testEveryFederationSenderSiteRoutesThroughEncodeFederation(): void
    {
        // S-tunnel-15 r2 sender-shape law: the federation seq cap is only
        // universal while every federation sender EMITS THROUGH
        // encodeFederation() — the encoder-side refusal (above) is inert for
        // a frame built on the plain encode() path. Source-gate census over
        // every federation sender file: zero plain encoder->encode( calls,
        // and the exact guarded-site count. A future seq change at a
        // converted site still cannot bypass the cap (the runtime encoder
        // refuses it); a future sender added or migrated back to plain
        // encode() is convicted HERE, at the sending site, before the
        // silent-drop trap can ever re-open.
        $senderFiles = [
            'FederationPeerManager' => FederationPeerManager::class,
            'FederationPushDispatcher' => FederationPushDispatcher::class,
            'FederationMasterPusher' => FederationMasterPusher::class,
            'FederationFrameHandler' => FederationFrameHandler::class,
        ];
        // Guarded-site census (measured at the S-tunnel-15 r2 landing):
        // PeerManager DATA x3 + HEARTBEAT x2; PushDispatcher x2; MasterPusher x2;
        // FrameHandler DISCONNECTED (zombie close) + DATA (share push) = 2.
        $expectedGuardedSites = [
            'FederationPeerManager' => 5,
            'FederationPushDispatcher' => 2,
            'FederationMasterPusher' => 2,
            'FederationFrameHandler' => 2,
        ];

        foreach ($senderFiles as $name => $class) {
            $file = (new ReflectionClass($class))->getFileName();
            if ($file === false) {
                self::fail($name . ': source path must resolve');
            }
            $source = file_get_contents($file);
            if ($source === false) {
                self::fail($name . ': source must be readable');
            }

            // $this->encoder->encode( is the unguarded emission shape; the
            // guarded ->encodeFederation( is immune to this needle.
            $this->assertSame(
                0,
                preg_match_all('/\$this->encoder->encode\(/', $source),
                $name . ' must not emit ANY frame through the unguarded encoder->encode()',
            );
            $this->assertSame(
                $expectedGuardedSites[$name],
                substr_count($source, '$this->encoder->encodeFederation('),
                $name . ' guarded federation-sender census drifted',
            );
        }
    }
}
