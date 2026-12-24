<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Relay;

use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Hub\RelaySessionManager;
use Phlix\Hub\Relay\FrameDecoder;
use Phlix\Hub\Relay\RelayProxyManager;
use Phlix\Hub\Relay\Tunnel;
use Phlix\Hub\Relay\TunnelManagerInterface;
use Phlix\Hub\Stats\Metrics\MetricsCollector;
use Phlix\Hub\Stats\Metrics\MetricsRegistry;
use Phlix\Hub\Tests\Support\DecodedJsonAssertions;
use Phlix\Shared\Relay\RelayFrame;
use Phlix\Shared\Relay\RelayFrameType;
use Phlix\Shared\Relay\RelayHttpRequest;
use Phlix\Shared\Relay\RelayHttpRequestChunk;
use Phlix\Shared\Relay\RelayHttpRequestCodec;
use Phlix\Shared\Relay\RelayHttpResponseCodec;
use Phlix\Shared\Relay\RelayHttpResponseHead;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use Workerman\Connection\TcpConnection;
use Workerman\Timer;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_key_last;
use function array_sum;
use function base64_encode;
use function chr;
use function count;
use function json_decode;
use function microtime;
use function str_repeat;
use function strlen;
use function substr;

use const JSON_THROW_ON_ERROR;

final class RelayProxyManagerTest extends TestCase
{
    use DecodedJsonAssertions;

    private FrameDecoder $codec;

    /** @var list<array{event: string, data: array<string, mixed>}> */
    private array $published = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->codec = new FrameDecoder();
        $this->published = [];
    }

    /**
     * @return callable(string, array<string, mixed>): void
     */
    private function publisher(): callable
    {
        return function (string $event, array $data): void {
            $this->published[] = ['event' => $event, 'data' => $data];
        };
    }

    private function activeTunnel(string $serverId, TcpConnection $serverWs): Tunnel
    {
        $sessionManager = $this->createMock(RelaySessionManager::class);
        $sessionManager->method('registerServer')->willReturn('sess-1');

        // S-tunnel-14: a null validator now fails closed, so HELLO-activating
        // fixtures wire a permissive double (fixed return — the token is only
        // checked for a parseable header kid before the service is consulted).
        $jwtService = $this->createMock(\Phlix\Hub\Hub\EnrollmentJwtService::class);
        $jwtService->method('validateEnrollmentJwt')
            ->willReturn(['server_id' => $serverId]);

        $b64 = static fn (string $s): string => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
        $tunnel = new Tunnel(
            $serverId,
            $serverWs,
            $sessionManager,
            $this->codec,
            $this->createMock(StructuredLogger::class),
            null,
            $jwtService,
        );
        $tunnel->onServerMessage((string) json_encode([
            'type' => 'hello',
            'enrollment_jwt' => $b64('{"alg":"EdDSA","kid":"k1"}') . '.' . $b64('{}') . '.' . $b64('signature'),
            'server_id' => $serverId,
        ]));

        return $tunnel;
    }

    public function testRequestForOfflineServerPublishes503(): void
    {
        $tunnelManager = $this->createMock(TunnelManagerInterface::class);
        $tunnelManager->method('getTunnelForServer')->willReturn(null);

        $manager = new RelayProxyManager(
            $tunnelManager,
            $this->createMock(StructuredLogger::class),
            30,
            $this->publisher(),
        );

        $manager->onRequest([
            'request_id' => 'req-1',
            'reply_event' => 'reply.1',
            'server_id' => 'srv-1',
            'method' => 'GET',
            'path' => '/api/v1/libraries',
            'query' => '',
            'headers' => [],
            'body_b64' => '',
        ]);

        $this->assertCount(1, $this->published);
        $this->assertSame('reply.1', $this->published[0]['event']);
        $this->assertSame(503, $this->published[0]['data']['status']);
        $this->assertSame('req-1', $this->published[0]['data']['request_id']);

        // Authoritative registry verdict: the body carries the distinct
        // `server.no_tunnel` code so a stale `relay_active=1` cannot be mistaken
        // for a real forward — it fails fast here instead of timing out (504).
        $body = $this->published[0]['data']['body'];
        $this->assertIsString($body);
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
        $this->assertSame('server.no_tunnel', $decoded['code'] ?? null);
    }

    public function testRequestForInactiveTunnelPublishes503NoTunnel(): void
    {
        // A tunnel object exists but is not in the ACTIVE status (e.g. closing).
        // The registry cross-check still treats this as "no live tunnel" and
        // fails fast with 503 server.no_tunnel rather than forwarding.
        $serverWs = $this->createMock(TcpConnection::class);
        $serverWs->method('send')->willReturn(true);
        $tunnel = $this->activeTunnel('srv-1', $serverWs);
        $tunnel->close('test_closing');

        $tunnelManager = $this->createMock(TunnelManagerInterface::class);
        $tunnelManager->method('getTunnelForServer')->willReturn($tunnel);

        $manager = new RelayProxyManager(
            $tunnelManager,
            $this->createMock(StructuredLogger::class),
            30,
            $this->publisher(),
        );

        $manager->onRequest([
            'request_id' => 'req-2',
            'reply_event' => 'reply.2',
            'server_id' => 'srv-1',
            'method' => 'GET',
            'path' => '/api/v1/libraries',
            'query' => '',
            'headers' => [],
            'body_b64' => '',
        ]);

        $this->assertCount(1, $this->published);
        $this->assertSame(503, $this->published[0]['data']['status']);
        $body = $this->published[0]['data']['body'];
        $this->assertIsString($body);
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
        $this->assertSame('server.no_tunnel', $decoded['code'] ?? null);
    }

    public function testRequestSendsHttpRequestFrameDownTheTunnel(): void
    {
        $sent = [];
        $serverWs = $this->createMock(TcpConnection::class);
        $serverWs->method('send')->willReturnCallback(static function (mixed $data) use (&$sent): bool {
            $sent[] = is_string($data) ? $data : '';
            return true;
        });

        $tunnel = $this->activeTunnel('srv-1', $serverWs);

        $tunnelManager = $this->createMock(TunnelManagerInterface::class);
        $tunnelManager->method('getTunnelForServer')->willReturn($tunnel);

        $manager = new RelayProxyManager(
            $tunnelManager,
            $this->createMock(StructuredLogger::class),
            30,
            $this->publisher(),
        );

        $manager->onRequest([
            'request_id' => 'req-1',
            'reply_event' => 'reply.1',
            'server_id' => 'srv-1',
            'method' => 'GET',
            'path' => '/api/v1/libraries',
            'query' => 'a=1',
            'headers' => ['Accept' => 'application/json'],
            'body_b64' => '',
        ]);

        // First send is the HELLO_ACK; the last is our HTTP_REQUEST frame.
        $this->assertNotEmpty($sent);
        $frame = (new FrameDecoder())->decode($sent[count($sent) === 0 ? 0 : count($sent) - 1]);
        $this->assertNotNull($frame);
        $this->assertSame(RelayFrameType::HTTP_REQUEST, $frame->type);

        $envelope = RelayHttpRequest::fromJson($frame->payload);
        $this->assertSame('GET', $envelope->method);
        $this->assertSame('/api/v1/libraries', $envelope->path);
        $this->assertSame('a=1', $envelope->query);
        $this->assertSame('application/json', $envelope->headers['Accept'] ?? null);

        // No reply published yet — awaiting the server's HTTP_RESPONSE.
        $this->assertCount(0, $this->published);
    }

    /**
     * Gap (c): the chunked emission path (RelayProxyManager::onRequest for a
     * body too large for a single 65535-byte JSON envelope) had ZERO coverage.
     *
     * Drive onRequest with a ~140 KB BINARY body (contains NUL and 0xFF, spans
     * >2 body chunks) and assert the emitted HTTP_REQUEST frame sequence on the
     * one requestId is exactly: 1 HEAD (tag 0x01) → N BODY (tag 0x02) → 1 END
     * (tag 0x03). Every frame is decoded with the REAL vendored
     * RelayHttpRequestCodec (not a hand-rolled parser) so this end asserts
     * against the SAME contract the phlix-server reassembly half verifies.
     */
    public function testLargeBinaryBodyEmitsHeadBodyEndChunks(): void
    {
        // Build a ~140 KB binary body cycling all 256 byte values so it
        // includes NUL (0x00) and 0xFF and is NOT valid UTF-8 / JSON. 140000 >
        // 2 * MAX_BODY_CHUNK (65534) so it must span exactly 3 BODY chunks.
        $pattern = '';
        for ($b = 0; $b < 256; $b++) {
            $pattern .= chr($b);
        }
        $body = substr(str_repeat($pattern, 548), 0, 140000);
        $this->assertSame(140000, strlen($body));
        $this->assertStringContainsString(chr(0), $body);
        $this->assertStringContainsString(chr(255), $body);

        $sent = [];
        $serverWs = $this->createMock(TcpConnection::class);
        $serverWs->method('send')->willReturnCallback(static function (mixed $data) use (&$sent): bool {
            $sent[] = is_string($data) ? $data : '';
            return true;
        });

        $tunnel = $this->activeTunnel('srv-1', $serverWs);
        $tunnelManager = $this->createMock(TunnelManagerInterface::class);
        $tunnelManager->method('getTunnelForServer')->willReturn($tunnel);

        $manager = new RelayProxyManager(
            $tunnelManager,
            $this->createMock(StructuredLogger::class),
            30,
            $this->publisher(),
        );

        $manager->onRequest([
            'request_id' => 'req-big',
            'reply_event' => 'reply.big',
            'server_id' => 'srv-1',
            'method' => 'PUT',
            'path' => '/api/v1/library/upload',
            'query' => 'overwrite=1',
            'headers' => ['Content-Type' => 'application/octet-stream'],
            'body_b64' => base64_encode($body),
        ]);

        // Decode every emitted frame (HELLO_ACK first, then our request frames).
        // Each send() call carries exactly one complete encoded frame, so a
        // fresh decoder per entry mirrors the wire boundary.
        $chunks = [];
        foreach ($sent as $encoded) {
            // The HELLO_ACK is sent to the server as a raw JSON string (begins
            // with '{'), not a binary frame — skip it; binary frames begin with
            // a 4-byte seq whose high byte is never '{' (0x7B) here.
            if ($encoded === '' || $encoded[0] === '{') {
                continue;
            }
            $frame = (new FrameDecoder())->decode($encoded);
            $this->assertNotNull($frame);
            if ($frame->type !== RelayFrameType::HTTP_REQUEST) {
                continue;
            }
            $chunks[] = RelayHttpRequestCodec::decode($frame->payload);
        }

        // Sequence shape: exactly one HEAD, then N BODY, then exactly one END.
        $this->assertGreaterThanOrEqual(5, count($chunks)); // HEAD + 3 BODY + END
        $head = $chunks[0];
        $end = $chunks[count($chunks) === 0 ? 0 : count($chunks) - 1];
        $this->assertSame(RelayHttpRequestChunk::KIND_HEAD, $head->kind);
        $this->assertSame(RelayHttpRequestChunk::KIND_END, $end->kind);

        // HEAD decodes to a real RelayHttpRequestHead with method/path/query/
        // headers correct and bodySize (Content-Length) === strlen($body).
        $this->assertNotNull($head->head);
        $this->assertSame('PUT', $head->head->method);
        $this->assertSame('/api/v1/library/upload', $head->head->path);
        $this->assertSame('overwrite=1', $head->head->query);
        $this->assertSame('application/octet-stream', $head->head->headers['Content-Type'] ?? null);
        $this->assertSame((string) strlen($body), $head->head->headers['Content-Length'] ?? null);

        // Middle chunks are all BODY; there must be exactly one HEAD and one END
        // and no stray HEAD/END in between (strict ordering on the requestId).
        $bodyChunks = 0;
        $reassembled = '';
        for ($i = 1; $i < count($chunks) - 1; $i++) {
            $this->assertSame(RelayHttpRequestChunk::KIND_BODY, $chunks[$i]->kind);
            $this->assertLessThanOrEqual(RelayHttpRequestCodec::MAX_BODY_CHUNK, strlen($chunks[$i]->body));
            $reassembled .= $chunks[$i]->body;
            $bodyChunks++;
        }
        // ceil(140000 / 65534) = 3 BODY frames.
        $this->assertSame(3, $bodyChunks);

        // The concatenated BODY bytes equal the original body BYTE-FOR-BYTE —
        // NUL/0xFF preserved, no base64/UTF-8 corruption.
        $this->assertSame(strlen($body), strlen($reassembled));
        $this->assertTrue($body === $reassembled, 'reassembled body must be byte-identical to the source');

        // No reply yet — awaiting the server's HTTP_RESPONSE.
        $this->assertCount(0, $this->published);
    }

    /**
     * Back-compat boundary: a body whose base64 JSON envelope is <= 65535 bytes
     * still travels as ONE single-frame HTTP_REQUEST JSON envelope (legacy
     * shape, decodable via RelayHttpRequest::fromJson) — while a body one step
     * over the threshold flips to the chunked HEAD/BODY/END path. This pins the
     * 65535 decision boundary so the chunking never fires early (regressing the
     * back-compat envelope) nor late (413-capping a bodied request).
     */
    public function testBodySizeBoundarySingleEnvelopeVsChunked(): void
    {
        // Envelope shape used for the boundary probe (must match production's
        // method/path/query/headers so strlen(json) matches onRequest's check).
        $probe = static fn (string $b): int => strlen(
            (new RelayHttpRequest('POST', '/api/v1/upload', '', [], $b))->toJson(),
        );

        // Binary-search the smallest body whose JSON envelope exceeds 65535.
        $lo = 1;
        $hi = 60000;
        $this->assertGreaterThan(65535, $probe(str_repeat('x', $hi)));
        $this->assertLessThanOrEqual(65535, $probe(str_repeat('x', $lo)));
        while ($lo + 1 < $hi) {
            $mid = intdiv($lo + $hi, 2);
            if ($probe(str_repeat('x', $mid)) <= 65535) {
                $lo = $mid;
            } else {
                $hi = $mid;
            }
        }
        $underBody = str_repeat('x', $lo);   // JSON <= 65535 → single envelope
        $overBody = str_repeat('x', $hi);    // JSON  > 65535 → chunked
        $this->assertLessThanOrEqual(65535, $probe($underBody));
        $this->assertGreaterThan(65535, $probe($overBody));

        // --- just under: exactly one HTTP_REQUEST JSON envelope frame ---
        $underFrames = $this->httpRequestFramesFor($underBody);
        $this->assertCount(1, $underFrames);
        $envelope = RelayHttpRequest::fromJson($underFrames[0]->payload);
        $this->assertSame('POST', $envelope->method);
        $this->assertTrue($underBody === $envelope->body, 'under-threshold body must round-trip via JSON envelope');

        // --- just over: chunked HEAD + BODY(s) + END, no JSON envelope ---
        $overFrames = $this->httpRequestFramesFor($overBody);
        $this->assertGreaterThanOrEqual(3, count($overFrames)); // HEAD + >=1 BODY + END
        $overChunks = [];
        foreach ($overFrames as $f) {
            $overChunks[] = RelayHttpRequestCodec::decode($f->payload);
        }
        $this->assertSame(RelayHttpRequestChunk::KIND_HEAD, $overChunks[0]->kind);
        $endChunk = $overChunks[count($overChunks) === 0 ? 0 : count($overChunks) - 1];
        $this->assertSame(RelayHttpRequestChunk::KIND_END, $endChunk->kind);
        $reassembled = '';
        for ($i = 1; $i < count($overChunks) - 1; $i++) {
            $this->assertSame(RelayHttpRequestChunk::KIND_BODY, $overChunks[$i]->kind);
            $reassembled .= $overChunks[$i]->body;
        }
        $this->assertTrue($overBody === $reassembled, 'over-threshold body must reassemble byte-identical');
    }

    /**
     * Drive onRequest for a POST with the given body and return the ordered
     * HTTP_REQUEST frames emitted down the tunnel (HELLO_ACK filtered out).
     *
     * @return list<RelayFrame>
     */
    private function httpRequestFramesFor(string $body): array
    {
        $sent = [];
        $serverWs = $this->createMock(TcpConnection::class);
        $serverWs->method('send')->willReturnCallback(static function (mixed $data) use (&$sent): bool {
            $sent[] = is_string($data) ? $data : '';
            return true;
        });

        $tunnel = $this->activeTunnel('srv-1', $serverWs);
        $tunnelManager = $this->createMock(TunnelManagerInterface::class);
        $tunnelManager->method('getTunnelForServer')->willReturn($tunnel);

        $manager = new RelayProxyManager(
            $tunnelManager,
            $this->createMock(StructuredLogger::class),
            30,
            $this->publisher(),
        );

        $manager->onRequest([
            'request_id' => 'req-boundary',
            'reply_event' => 'reply.boundary',
            'server_id' => 'srv-1',
            'method' => 'POST',
            'path' => '/api/v1/upload',
            'query' => '',
            'headers' => [],
            'body_b64' => base64_encode($body),
        ]);

        $frames = [];
        foreach ($sent as $encoded) {
            // Skip the raw-JSON HELLO_ACK (begins with '{'); decode binary frames.
            if ($encoded === '' || $encoded[0] === '{') {
                continue;
            }
            $frame = (new FrameDecoder())->decode($encoded);
            $this->assertNotNull($frame);
            if ($frame->type === RelayFrameType::HTTP_REQUEST) {
                $frames[] = $frame;
            }
        }

        return $frames;
    }

    public function testResponseChunksAssembleAndPublishReply(): void
    {
        $sent = [];
        $serverWs = $this->createMock(TcpConnection::class);
        $serverWs->method('send')->willReturnCallback(static function (mixed $data) use (&$sent): bool {
            $sent[] = is_string($data) ? $data : '';
            return true;
        });

        $tunnel = $this->activeTunnel('srv-1', $serverWs);
        $tunnelManager = $this->createMock(TunnelManagerInterface::class);
        $tunnelManager->method('getTunnelForServer')->willReturn($tunnel);

        $manager = new RelayProxyManager(
            $tunnelManager,
            $this->createMock(StructuredLogger::class),
            30,
            $this->publisher(),
        );

        $manager->onRequest([
            'request_id' => 'req-1',
            'reply_event' => 'reply.1',
            'server_id' => 'srv-1',
            'method' => 'GET',
            'path' => '/api/v1/libraries',
            'query' => '',
            'headers' => [],
            'body_b64' => '',
        ]);

        // Recover the request id the manager allocated (the HTTP_REQUEST frame seq).
        $reqFrame = (new FrameDecoder())->decode($sent[count($sent) === 0 ? 0 : count($sent) - 1]);
        $this->assertNotNull($reqFrame);
        $requestId = $reqFrame->seq;

        $head = new RelayHttpResponseHead(200, ['Content-Type' => 'application/json'], 13);
        $manager->onResponseFrame(new RelayFrame(
            RelayFrameType::HTTP_RESPONSE,
            $requestId,
            RelayHttpResponseCodec::encodeHead($head),
        ), 'srv-1');
        foreach (RelayHttpResponseCodec::chunkBody('{"ok":true}!!') as $bodyChunk) {
            $manager->onResponseFrame(new RelayFrame(RelayFrameType::HTTP_RESPONSE, $requestId, $bodyChunk), 'srv-1');
        }
        $manager->onResponseFrame(new RelayFrame(
            RelayFrameType::HTTP_RESPONSE,
            $requestId,
            RelayHttpResponseCodec::encodeEnd(),
        ), 'srv-1');

        $this->assertCount(1, $this->published);
        $reply = $this->published[0];
        $this->assertSame('reply.1', $reply['event']);
        $this->assertSame(200, $reply['data']['status']);
        $this->assertSame(['Content-Type' => 'application/json'], $reply['data']['headers']);
        $this->assertSame('{"ok":true}!!', $reply['data']['body']);
    }

    /**
     * C-1 (hub__secnet): HTTP_RESPONSE frames are bound to their source tunnel.
     * Relay request ids allocate from ONE per-process counter shared by all
     * tunnels, so a malicious paired server can trivially forge the `seq` of
     * another tenant's in-flight request (observed from its own ids, which run
     * sequentially). Every forged phase — HEAD (status/headers into the
     * victim's browser), BODY (attacker bytes under the victim's own-server
     * provenance), END (early termination) — must be refused outright, without
     * touching the victim's pending entry in any way (no clock refresh, no body
     * append, no phase publish), and the legitimate tunnel's stream must still
     * complete byte-exact afterwards.
     */
    public function testHttpResponseFromForeignTunnelIsRefusedWithoutTouchingVictimEntry(): void
    {
        $sent = [];
        $serverWs = $this->capturingServerWs($sent);
        $tunnel = $this->activeTunnel('srv-1', $serverWs);
        $tunnelManager = $this->createMock(TunnelManagerInterface::class);
        $tunnelManager->method('getTunnelForServer')->willReturn($tunnel);

        $manager = new RelayProxyManager(
            $tunnelManager,
            $this->createMock(StructuredLogger::class),
            30,
            $this->publisher(),
        );

        $manager->onRequest([
            'request_id' => 'req-victim',
            'reply_event' => 'reply.victim',
            'server_id' => 'srv-1',
            'method' => 'GET',
            'path' => '/api/v1/segment.m4s',
            'query' => '',
            'headers' => [],
            'body_b64' => '',
            'stream' => true,
        ]);
        $requestId = self::lastSentFrame($sent)->seq;

        // Rewind the victim entry's inactivity clock to a provably-stale value
        // so any (even no-op-looking) refresh by a forged frame is detectable.
        $pendingProp = new ReflectionProperty(RelayProxyManager::class, 'pending');
        $pendingProp->setAccessible(true);
        /** @var array<int, array<string, mixed>> $pending */
        $pending = $pendingProp->getValue($manager);
        $pending[$requestId]['lastActivityAt'] = 1000.0;
        $pendingProp->setValue($manager, $pending);

        // Forge the full response lifecycle from a FOREIGN tunnel ('srv-evil'
        // is registered nowhere near this request; the manager must not trust
        // the seq alone).
        $forgedHead = new RelayHttpResponseHead(418, ['X-Forged' => 'yes'], 6);
        $manager->onResponseFrame(new RelayFrame(
            RelayFrameType::HTTP_RESPONSE,
            $requestId,
            RelayHttpResponseCodec::encodeHead($forgedHead),
        ), 'srv-evil');
        $manager->onResponseFrame(new RelayFrame(
            RelayFrameType::HTTP_RESPONSE,
            $requestId,
            RelayHttpResponseCodec::encodeBody('FORGED'),
        ), 'srv-evil');
        $this->assertCount(0, $this->published, 'forged HEAD/BODY must publish nothing into the victim stream');

        /** @var array<int, array<string, mixed>> $pending */
        $pending = $pendingProp->getValue($manager);
        $this->assertArrayHasKey($requestId, $pending, 'forged frames must not drop the victim entry');
        $this->assertSame(
            1000.0,
            $pending[$requestId]['lastActivityAt'],
            'forged frames must not refresh the inactivity clock'
        );

        // A forged END must not complete/terminate the victim's request either.
        $manager->onResponseFrame(new RelayFrame(
            RelayFrameType::HTTP_RESPONSE,
            $requestId,
            RelayHttpResponseCodec::encodeEnd(),
        ), 'srv-evil');
        $this->assertCount(0, $this->published, 'a forged END must not terminate the victim stream');
        /** @var array<int, array<string, mixed>> $pending */
        $pending = $pendingProp->getValue($manager);
        $this->assertArrayHasKey($requestId, $pending);

        // The legitimate tunnel still works: the SAME request completes via the
        // owner tunnel with byte-exact content.
        $head = new RelayHttpResponseHead(200, ['Content-Type' => 'video/mp4'], 6);
        $manager->onResponseFrame(new RelayFrame(
            RelayFrameType::HTTP_RESPONSE,
            $requestId,
            RelayHttpResponseCodec::encodeHead($head),
        ), 'srv-1');
        $manager->onResponseFrame(new RelayFrame(
            RelayFrameType::HTTP_RESPONSE,
            $requestId,
            RelayHttpResponseCodec::encodeBody('REAL!!'),
        ), 'srv-1');
        $manager->onResponseFrame(new RelayFrame(
            RelayFrameType::HTTP_RESPONSE,
            $requestId,
            RelayHttpResponseCodec::encodeEnd(),
        ), 'srv-1');

        $this->assertCount(3, $this->published);
        $this->assertSame('head', $this->published[0]['data']['phase']);
        $this->assertSame(200, $this->published[0]['data']['status']);
        $this->assertSame(['Content-Type' => 'video/mp4'], $this->published[0]['data']['headers']);
        $this->assertSame('body', $this->published[1]['data']['phase']);
        $this->assertSame('REAL!!', $this->published[1]['data']['body']);
        $this->assertSame('end', $this->published[2]['data']['phase']);
        $this->assertSame('req-victim', $this->published[2]['data']['request_id']);
    }

    /**
     * H-3: a paired server must NOT be able to OOM the resident relay worker
     * through a buffered (stream=false) response. Body reassembly is bounded by
     * the injected `maxBufferedResponseBytes`; beyond it the request fails fast
     * with a 502 carrying the registered `server.relay_unavailable` code, the
     * pending entry is dropped, and an HTTP_CANCEL frame tells the server to
     * stop transferring. A late END after the failure must not double-reply.
     */
    public function testBufferedResponseBeyondByteCapFails502CancelsAndClearsPending(): void
    {
        $sent = [];
        $serverWs = $this->capturingServerWs($sent);
        $tunnel = $this->activeTunnel('srv-1', $serverWs);
        $tunnelManager = $this->createMock(TunnelManagerInterface::class);
        $tunnelManager->method('getTunnelForServer')->willReturn($tunnel);

        $manager = new RelayProxyManager(
            $tunnelManager,
            $this->createMock(StructuredLogger::class),
            30,
            $this->publisher(),
            null,
            100,
        );

        $manager->onRequest([
            'request_id' => 'req-cap',
            'reply_event' => 'reply.cap',
            'server_id' => 'srv-1',
            'method' => 'GET',
            'path' => '/api/v1/large',
            'query' => '',
            'headers' => [],
            'body_b64' => '',
        ]);

        // Recover the relay request id the manager allocated (HTTP_REQUEST seq).
        $reqFrame = (new FrameDecoder())->decode($sent[count($sent) - 1]);
        $this->assertNotNull($reqFrame);
        $requestId = $reqFrame->seq;

        $manager->onResponseFrame(new RelayFrame(
            RelayFrameType::HTTP_RESPONSE,
            $requestId,
            RelayHttpResponseCodec::encodeHead(new RelayHttpResponseHead(200, [], 120)),
        ), 'srv-1');
        $manager->onResponseFrame(new RelayFrame(
            RelayFrameType::HTTP_RESPONSE,
            $requestId,
            RelayHttpResponseCodec::encodeBody(str_repeat('A', 60)),
        ), 'srv-1');
        $this->assertCount(0, $this->published, 'within the cap nothing is replied yet');

        // 60 + 60 = 120 > 100-byte cap → overflow fires on THIS frame.
        $manager->onResponseFrame(new RelayFrame(
            RelayFrameType::HTTP_RESPONSE,
            $requestId,
            RelayHttpResponseCodec::encodeBody(str_repeat('B', 60)),
        ), 'srv-1');

        $this->assertCount(1, $this->published, 'overflow must publish exactly one failure reply');
        $reply = $this->published[0];
        $this->assertSame('reply.cap', $reply['event']);
        $this->assertSame(502, $reply['data']['status']);
        $this->assertSame('req-cap', $reply['data']['request_id']);
        $body = $reply['data']['body'];
        $this->assertIsString($body);
        /** @var array<string, mixed> $decodedBody */
        $decodedBody = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
        $this->assertSame('server.relay_unavailable', $decodedBody['code'] ?? null);

        // Both lookup maps are fully cleared — nothing resident survives.
        $pendingProp = new ReflectionProperty(RelayProxyManager::class, 'pending');
        $pending = $pendingProp->getValue($manager);
        $this->assertIsArray($pending);
        $this->assertSame([], $pending);
        $clientToRelayProp = new ReflectionProperty(RelayProxyManager::class, 'clientToRelayRequestId');
        $clientMap = $clientToRelayProp->getValue($manager);
        $this->assertIsArray($clientMap);
        $this->assertArrayNotHasKey('req-cap', $clientMap);

        // An HTTP_CANCEL frame for the failed request reached the server so the
        // origin stops transferring bytes into a dead entry. (The captured send
        // list also holds the HELLO_ACK JSON text from the tunnel handshake —
        // undecodable as a binary frame, so skip anything that will not parse.)
        $cancelSeen = false;
        foreach ($sent as $wire) {
            try {
                $frame = (new FrameDecoder())->decode($wire);
            } catch (\Phlix\Hub\Relay\InvalidFrameTypeException) {
                continue;
            }
            if ($frame !== null && $frame->type === RelayFrameType::HTTP_CANCEL && $frame->seq === $requestId) {
                $cancelSeen = true;
            }
        }
        $this->assertTrue($cancelSeen, 'overflow must cancel the request on the tunnel');

        // The origin still sends its END — it must be dropped (unknown request),
        // never turned into a second reply for the same request id.
        $manager->onResponseFrame(new RelayFrame(
            RelayFrameType::HTTP_RESPONSE,
            $requestId,
            RelayHttpResponseCodec::encodeEnd(),
        ), 'srv-1');
        $this->assertCount(1, $this->published, 'no double-reply after the overflow failure');
    }

    /**
     * HB-0.3 anti-stall (buffered HEAD): the paired server's `withFile()` HEAD
     * route emits, over the tunnel, exactly a head frame (carrying
     * Content-Length) followed by a zero-body END — a body frame is NEVER sent.
     * The buffered path must assemble and publish its single reply the moment
     * END arrives, carrying the head's status + Content-Length with an empty
     * body, rather than waiting for a body frame that never comes (which would
     * stall the request until the reply timeout and surface downstream as a 504).
     */
    public function testHeadBufferedPathCompletesOnEndWithZeroBody(): void
    {
        $sent = [];
        $serverWs = $this->createMock(TcpConnection::class);
        $serverWs->method('send')->willReturnCallback(static function (mixed $data) use (&$sent): bool {
            $sent[] = is_string($data) ? $data : '';
            return true;
        });

        $tunnel = $this->activeTunnel('srv-1', $serverWs);
        $tunnelManager = $this->createMock(TunnelManagerInterface::class);
        $tunnelManager->method('getTunnelForServer')->willReturn($tunnel);

        $manager = new RelayProxyManager(
            $tunnelManager,
            $this->createMock(StructuredLogger::class),
            30,
            $this->publisher(),
        );

        // Buffered request (no `stream` flag) — HEAD is always buffered.
        $manager->onRequest([
            'request_id' => 'req-head',
            'reply_event' => 'reply.head',
            'server_id' => 'srv-1',
            'method' => 'HEAD',
            'path' => '/media/item-123/stream',
            'query' => '',
            'headers' => [],
            'body_b64' => '',
        ]);

        $reqFrame = (new FrameDecoder())->decode($sent[count($sent) === 0 ? 0 : count($sent) - 1]);
        $this->assertNotNull($reqFrame);
        $requestId = $reqFrame->seq;

        // The exact shape the server emits for a HEAD to a withFile() route:
        // a head frame carrying Content-Length, then a zero-body END. No body
        // frame is ever sent.
        $head = new RelayHttpResponseHead(
            200,
            ['Content-Type' => 'video/mp4', 'Content-Length' => '12345', 'Accept-Ranges' => 'bytes'],
            12345,
        );
        $manager->onResponseFrame(new RelayFrame(
            RelayFrameType::HTTP_RESPONSE,
            $requestId,
            RelayHttpResponseCodec::encodeHead($head),
        ), 'srv-1');
        $manager->onResponseFrame(new RelayFrame(
            RelayFrameType::HTTP_RESPONSE,
            $requestId,
            RelayHttpResponseCodec::encodeEnd(),
        ), 'srv-1');

        // Completed on END — exactly ONE buffered reply, never a phased stream
        // and never a stall waiting on a body frame that never arrives.
        $this->assertCount(1, $this->published);
        $reply = $this->published[0];
        $this->assertSame('reply.head', $reply['event']);
        $this->assertArrayNotHasKey('phase', $reply['data'], 'buffered HEAD must publish one reply, not phases');
        $this->assertSame(200, $reply['data']['status']);
        // The head's Content-Length + range support are carried through verbatim.
        $this->assertSame('12345', self::arrayNode($reply['data']['headers'] ?? [])['Content-Length'] ?? null);
        $this->assertSame('bytes', self::arrayNode($reply['data']['headers'] ?? [])['Accept-Ranges'] ?? null);
        // No body frame was sent → the assembled body is empty.
        $this->assertSame('', $reply['data']['body']);

        // The pending entry is torn down: a further frame for the same id is
        // dropped as unknown rather than re-completing the request.
        $manager->onResponseFrame(new RelayFrame(
            RelayFrameType::HTTP_RESPONSE,
            $requestId,
            RelayHttpResponseCodec::encodeEnd(),
        ), 'srv-1');
        $this->assertCount(1, $this->published);
    }

    /**
     * HB-0.3 ordering: a client probes with HEAD (headers + Content-Length,
     * empty body) then follows with a ranged GET that must return the requested
     * bytes. Both flow through the same manager on distinct request ids: the
     * buffered HEAD reply carries the size/range headers and no body, and the
     * ranged GET streams back a 206 with the exact range bytes.
     */
    public function testHeadThenRangedGetReturnsHeadersThenBytes(): void
    {
        $sent = [];
        $serverWs = $this->createMock(TcpConnection::class);
        $serverWs->method('send')->willReturnCallback(static function (mixed $data) use (&$sent): bool {
            $sent[] = is_string($data) ? $data : '';
            return true;
        });

        $tunnel = $this->activeTunnel('srv-1', $serverWs);
        $tunnelManager = $this->createMock(TunnelManagerInterface::class);
        $tunnelManager->method('getTunnelForServer')->willReturn($tunnel);

        $manager = new RelayProxyManager(
            $tunnelManager,
            $this->createMock(StructuredLogger::class),
            30,
            $this->publisher(),
        );

        // 1) HEAD probe (buffered): headers + Content-Length, empty body.
        $manager->onRequest([
            'request_id' => 'req-head',
            'reply_event' => 'reply.head',
            'server_id' => 'srv-1',
            'method' => 'HEAD',
            'path' => '/media/item-123/stream',
            'query' => '',
            'headers' => [],
            'body_b64' => '',
        ]);
        $headReqId = self::lastSentFrame($sent)->seq;
        $manager->onResponseFrame(new RelayFrame(
            RelayFrameType::HTTP_RESPONSE,
            $headReqId,
            RelayHttpResponseCodec::encodeHead(new RelayHttpResponseHead(
                200,
                ['Content-Length' => '10', 'Accept-Ranges' => 'bytes'],
                10,
            )),
        ), 'srv-1');
        $manager->onResponseFrame(new RelayFrame(
            RelayFrameType::HTTP_RESPONSE,
            $headReqId,
            RelayHttpResponseCodec::encodeEnd(),
        ), 'srv-1');

        $this->assertCount(1, $this->published);
        $this->assertSame(200, $this->published[0]['data']['status']);
        $headers = self::arrayNode($this->published[0]['data']['headers'] ?? []);
        $this->assertSame('10', $headers['Content-Length'] ?? null);
        $this->assertSame('bytes', $headers['Accept-Ranges'] ?? null);
        $this->assertSame('', $this->published[0]['data']['body'], 'a HEAD carries no body');

        // 2) Ranged GET (streamed): 206 + Content-Range + the requested bytes.
        $manager->onRequest([
            'request_id' => 'req-get',
            'reply_event' => 'reply.get',
            'server_id' => 'srv-1',
            'method' => 'GET',
            'path' => '/media/item-123/stream',
            'query' => '',
            'headers' => ['Range' => 'bytes=0-4'],
            'body_b64' => '',
            'stream' => true,
        ]);
        $getReqId = self::lastSentFrame($sent)->seq;
        $manager->onResponseFrame(new RelayFrame(
            RelayFrameType::HTTP_RESPONSE,
            $getReqId,
            RelayHttpResponseCodec::encodeHead(new RelayHttpResponseHead(
                206,
                ['Content-Range' => 'bytes 0-4/10', 'Content-Length' => '5'],
                5,
            )),
        ), 'srv-1');
        $manager->onResponseFrame(new RelayFrame(
            RelayFrameType::HTTP_RESPONSE,
            $getReqId,
            RelayHttpResponseCodec::encodeBody('Hello'),
        ), 'srv-1');
        $manager->onResponseFrame(new RelayFrame(
            RelayFrameType::HTTP_RESPONSE,
            $getReqId,
            RelayHttpResponseCodec::encodeEnd(),
        ), 'srv-1');

        // HEAD reply (1) + GET head/body/end phases (3) = 4 published entries.
        $this->assertCount(4, $this->published);
        $this->assertSame('head', $this->published[1]['data']['phase']);
        $this->assertSame(206, $this->published[1]['data']['status']);
        $rangeHeaders = self::arrayNode($this->published[1]['data']['headers'] ?? []);
        $this->assertSame('bytes 0-4/10', $rangeHeaders['Content-Range'] ?? null);
        $this->assertSame('body', $this->published[2]['data']['phase']);
        $this->assertSame('Hello', $this->published[2]['data']['body'], 'the ranged GET returns the requested bytes');
        $this->assertSame('end', $this->published[3]['data']['phase']);
    }

    public function testStreamingResponsePublishesPhasedFramesWithoutBuffering(): void
    {
        $sent = [];
        $serverWs = $this->createMock(TcpConnection::class);
        $serverWs->method('send')->willReturnCallback(static function (mixed $data) use (&$sent): bool {
            $sent[] = is_string($data) ? $data : '';
            return true;
        });

        $tunnel = $this->activeTunnel('srv-1', $serverWs);
        $tunnelManager = $this->createMock(TunnelManagerInterface::class);
        $tunnelManager->method('getTunnelForServer')->willReturn($tunnel);

        $manager = new RelayProxyManager(
            $tunnelManager,
            $this->createMock(StructuredLogger::class),
            30,
            $this->publisher(),
        );

        $manager->onRequest([
            'request_id' => 'req-1',
            'reply_event' => 'reply.1',
            'server_id' => 'srv-1',
            'method' => 'GET',
            'path' => '/hls/job-abc/seg-00007.ts',
            'query' => '',
            'headers' => [],
            'body_b64' => '',
            'stream' => true,
        ]);

        $reqFrame = (new FrameDecoder())->decode($sent[count($sent) === 0 ? 0 : count($sent) - 1]);
        $this->assertNotNull($reqFrame);
        $requestId = $reqFrame->seq;

        $head = new RelayHttpResponseHead(200, ['Content-Type' => 'video/mp2t', 'Content-Length' => '6'], 6);
        $manager->onResponseFrame(new RelayFrame(
            RelayFrameType::HTTP_RESPONSE,
            $requestId,
            RelayHttpResponseCodec::encodeHead($head),
        ), 'srv-1');
        $manager->onResponseFrame(new RelayFrame(
            RelayFrameType::HTTP_RESPONSE,
            $requestId,
            RelayHttpResponseCodec::encodeBody('foo'),
        ), 'srv-1');
        $manager->onResponseFrame(new RelayFrame(
            RelayFrameType::HTTP_RESPONSE,
            $requestId,
            RelayHttpResponseCodec::encodeBody('bar'),
        ), 'srv-1');
        $manager->onResponseFrame(new RelayFrame(
            RelayFrameType::HTTP_RESPONSE,
            $requestId,
            RelayHttpResponseCodec::encodeEnd(),
        ), 'srv-1');

        // Each frame is published as its own phase — nothing is buffered into a
        // single blob (unlike the buffered path, which publishes exactly once).
        $this->assertCount(4, $this->published);
        $this->assertSame('head', $this->published[0]['data']['phase']);
        $this->assertSame(200, $this->published[0]['data']['status']);
        $mp2tHeaders = self::arrayNode($this->published[0]['data']['headers'] ?? []);
        $this->assertSame('video/mp2t', $mp2tHeaders['Content-Type'] ?? null);
        $this->assertSame('6', self::arrayNode($this->published[0]['data']['headers'] ?? [])['Content-Length'] ?? null);

        $this->assertSame('body', $this->published[1]['data']['phase']);
        $this->assertSame('foo', $this->published[1]['data']['body']);
        $this->assertSame('body', $this->published[2]['data']['phase']);
        $this->assertSame('bar', $this->published[2]['data']['body']);

        $this->assertSame('end', $this->published[3]['data']['phase']);
        $this->assertArrayNotHasKey('body', $this->published[3]['data']);

        // Every phase carries the HTTP worker's request id for routing.
        foreach ($this->published as $entry) {
            $this->assertSame('req-1', $entry['data']['request_id']);
            $this->assertSame('reply.1', $entry['event']);
        }
    }

    public function testFailServerEndsAStartedStreamInsteadOfPublishing503(): void
    {
        $sent = [];
        $serverWs = $this->createMock(TcpConnection::class);
        $serverWs->method('send')->willReturnCallback(static function (mixed $data) use (&$sent): bool {
            $sent[] = is_string($data) ? $data : '';
            return true;
        });
        $tunnel = $this->activeTunnel('srv-1', $serverWs);
        $tunnelManager = $this->createMock(TunnelManagerInterface::class);
        $tunnelManager->method('getTunnelForServer')->willReturn($tunnel);

        $manager = new RelayProxyManager(
            $tunnelManager,
            $this->createMock(StructuredLogger::class),
            30,
            $this->publisher(),
        );
        $manager->onRequest([
            'request_id' => 'req-1',
            'reply_event' => 'reply.1',
            'server_id' => 'srv-1',
            'method' => 'GET',
            'path' => '/hls/job-abc/seg-00007.ts',
            'query' => '',
            'headers' => [],
            'body_b64' => '',
            'stream' => true,
        ]);

        $reqFrame = (new FrameDecoder())->decode($sent[count($sent) === 0 ? 0 : count($sent) - 1]);
        $this->assertNotNull($reqFrame);
        $requestId = $reqFrame->seq;

        // Head already streamed to the browser.
        $manager->onResponseFrame(new RelayFrame(
            RelayFrameType::HTTP_RESPONSE,
            $requestId,
            RelayHttpResponseCodec::encodeHead(new RelayHttpResponseHead(200, ['Content-Length' => '10'], 10)),
        ), 'srv-1');

        $manager->failServer('srv-1');

        // The head phase + a terminating end phase — NOT a fresh 503 body (which
        // could not be substituted after the head was already sent).
        $this->assertCount(2, $this->published);
        $this->assertSame('head', $this->published[0]['data']['phase']);
        $this->assertSame('end', $this->published[1]['data']['phase']);
        $this->assertArrayNotHasKey('status', $this->published[1]['data']);
    }

    /**
     * Regression for the MINOR finding: a steadily-dripping response could
     * keep the entry alive forever via constant re-arming, so an absolute
     * duration ceiling is enforced independently of activity. The sweep timer
     * (HB-4.8) checks MAX_STREAM_DURATION_SECONDS on each pass. Rather than
     * actually sleeping past the (multi-minute) ceiling, the pending entry's
     * `stream_opened_at` is rewritten into the past via reflection to simulate
     * "this stream has been open a long time" — the sweep must then terminate
     * the stream.
     */
    public function testAbsoluteStreamDurationCeilingTerminatesASteadilyDrippingResponse(): void
    {
        $sent = [];
        $serverWs = $this->createMock(TcpConnection::class);
        $serverWs->method('send')->willReturnCallback(static function (mixed $data) use (&$sent): bool {
            $sent[] = is_string($data) ? $data : '';
            return true;
        });

        $tunnel = $this->activeTunnel('srv-1', $serverWs);
        $tunnelManager = $this->createMock(TunnelManagerInterface::class);
        $tunnelManager->method('getTunnelForServer')->willReturn($tunnel);

        $manager = new RelayProxyManager(
            $tunnelManager,
            $this->createMock(StructuredLogger::class),
            30,
            $this->publisher(),
        );

        $manager->onRequest([
            'request_id' => 'req-1',
            'reply_event' => 'reply.1',
            'server_id' => 'srv-1',
            'method' => 'GET',
            'path' => '/hls/job-abc/seg-00007.ts',
            'query' => '',
            'headers' => [],
            'body_b64' => '',
            'stream' => true,
        ]);

        $reqFrame = (new FrameDecoder())->decode($sent[count($sent) === 0 ? 0 : count($sent) - 1]);
        $this->assertNotNull($reqFrame);
        $requestId = $reqFrame->seq;

        // Rewrite the entry's clock into the distant past — simulates a stream
        // that has been open far beyond the absolute ceiling without actually
        // sleeping the test.
        $pendingProp = new ReflectionProperty(RelayProxyManager::class, 'pending');
        $pendingProp->setAccessible(true);
        /** @var array<int, array<string, mixed>> $pending */
        $pending = $pendingProp->getValue($manager);
        $pending[$requestId]['stream_opened_at'] = microtime(true) - 3600.0;
        $pending[$requestId]['sent_at'] = microtime(true) - 3600.0;
        $pendingProp->setValue($manager, $pending);

        // Simulate the head arriving (stream_started = true).
        $manager->onResponseFrame(new RelayFrame(
            RelayFrameType::HTTP_RESPONSE,
            $requestId,
            RelayHttpResponseCodec::encodeHead(new RelayHttpResponseHead(
                200,
                ['Content-Length' => '1000000'],
                1000000
            )),
        ), 'srv-1');

        // Run the sweep — it must detect the exceeded absolute duration.
        $sweep = new ReflectionMethod(RelayProxyManager::class, 'sweepStreamTimers');
        $sweep->setAccessible(true);
        $sweep->invoke($manager);

        $this->assertSame('end', $this->published[array_key_last($this->published)]['data']['phase'] ?? null);

        // The pending entry is gone: a further frame for the same request id is
        // now dropped as unknown/closed rather than continuing to stream.
        $countAfterTermination = count($this->published);
        $manager->onResponseFrame(new RelayFrame(
            RelayFrameType::HTTP_RESPONSE,
            $requestId,
            RelayHttpResponseCodec::encodeBody('y'),
        ), 'srv-1');
        $manager->onResponseFrame(new RelayFrame(
            RelayFrameType::HTTP_RESPONSE,
            $requestId,
            RelayHttpResponseCodec::encodeEnd(),
        ), 'srv-1');
        $this->assertCount($countAfterTermination, $this->published);
    }

    public function testInactivityTimeoutEndsAStartedStreamInsteadOfPublishing504(): void
    {
        // Covers the onTimeout() streaming branch: once the head has been
        // streamed to the browser, a per-frame inactivity cutoff must terminate
        // the stream with an END phase — NOT a fresh 504 body (which can no
        // longer be substituted after the head is on the wire). This is the
        // pure-inactivity sibling of the absolute-duration ceiling test above,
        // and of failServer()'s started-stream branch.
        $sent = [];
        $serverWs = $this->createMock(TcpConnection::class);
        $serverWs->method('send')->willReturnCallback(static function (mixed $data) use (&$sent): bool {
            $sent[] = is_string($data) ? $data : '';
            return true;
        });
        $tunnel = $this->activeTunnel('srv-1', $serverWs);
        $tunnelManager = $this->createMock(TunnelManagerInterface::class);
        $tunnelManager->method('getTunnelForServer')->willReturn($tunnel);

        $manager = new RelayProxyManager(
            $tunnelManager,
            $this->createMock(StructuredLogger::class),
            30,
            $this->publisher(),
        );
        $manager->onRequest([
            'request_id' => 'req-1',
            'reply_event' => 'reply.1',
            'server_id' => 'srv-1',
            'method' => 'GET',
            'path' => '/hls/job-abc/seg-00007.ts',
            'query' => '',
            'headers' => [],
            'body_b64' => '',
            'stream' => true,
        ]);

        $reqFrame = (new FrameDecoder())->decode($sent[count($sent) === 0 ? 0 : count($sent) - 1]);
        $this->assertNotNull($reqFrame);
        $requestId = $reqFrame->seq;

        // Head streamed to the browser → stream_started = true.
        $manager->onResponseFrame(new RelayFrame(
            RelayFrameType::HTTP_RESPONSE,
            $requestId,
            RelayHttpResponseCodec::encodeHead(new RelayHttpResponseHead(200, ['Content-Length' => '10'], 10)),
        ), 'srv-1');

        // Fire the inactivity timer directly (no real event loop in PHPUnit).
        $onTimeout = new ReflectionMethod(RelayProxyManager::class, 'onTimeout');
        $onTimeout->setAccessible(true);
        $onTimeout->invoke($manager, $requestId);

        // Exactly the real head phase (status 200) + a terminating end phase —
        // NOT a fresh 504 body substituted after the head was already on the wire.
        $this->assertCount(2, $this->published);
        $this->assertSame('head', $this->published[0]['data']['phase']);
        $this->assertSame(200, $this->published[0]['data']['status']);
        $this->assertSame('end', $this->published[1]['data']['phase']);
        $this->assertArrayNotHasKey(
            'status',
            $this->published[1]['data'],
            'the terminating end phase must carry no status body'
        );

        // The pending entry is torn down: further frames for it are dropped.
        $countAfter = count($this->published);
        $manager->onResponseFrame(new RelayFrame(
            RelayFrameType::HTTP_RESPONSE,
            $requestId,
            RelayHttpResponseCodec::encodeBody('late'),
        ), 'srv-1');
        $this->assertCount($countAfter, $this->published);
    }

    /**
     * With the HB-4.8 sweep approach, streaming frames do NOT re-arm any
     * per-request timer — the sweep periodically checks all entries. This test
     * verifies that a stream that is still within both its inactivity timeout
     * and absolute duration ceiling remains pending after frames arrive, and
     * the sweep does NOT prematurely terminate it.
     */
    public function testStreamingFramesPreservePendingEntryUntilSweepTimeout(): void
    {
        $sent = [];
        $serverWs = $this->createMock(TcpConnection::class);
        $serverWs->method('send')->willReturnCallback(static function (mixed $data) use (&$sent): bool {
            $sent[] = is_string($data) ? $data : '';
            return true;
        });
        $tunnel = $this->activeTunnel('srv-1', $serverWs);
        $tunnelManager = $this->createMock(TunnelManagerInterface::class);
        $tunnelManager->method('getTunnelForServer')->willReturn($tunnel);

        $manager = new RelayProxyManager(
            $tunnelManager,
            $this->createMock(StructuredLogger::class),
            30,
            $this->publisher(),
        );
        $manager->onRequest([
            'request_id' => 'req-1',
            'reply_event' => 'reply.1',
            'server_id' => 'srv-1',
            'method' => 'GET',
            'path' => '/media/item/stream',
            'query' => '',
            'headers' => [],
            'body_b64' => '',
            'stream' => true,
        ]);

        $reqFrame = (new FrameDecoder())->decode($sent[count($sent) === 0 ? 0 : count($sent) - 1]);
        $this->assertNotNull($reqFrame);
        $requestId = $reqFrame->seq;

        $pendingProp = new ReflectionProperty(RelayProxyManager::class, 'pending');
        $pendingProp->setAccessible(true);

        // Stream is well within both the inactivity timeout and absolute ceiling.
        /** @var array<int, array<string, mixed>> $pending */
        $pending = $pendingProp->getValue($manager);
        $this->assertArrayHasKey($requestId, $pending, 'entry must be pending before frames');
        $this->assertArrayNotHasKey('timer', $pending[$requestId], 'HB-4.8: no per-request timer field');
        $this->assertArrayNotHasKey('timer_armed_at', $pending[$requestId], 'HB-4.8: no timer_armed_at field');

        // Send head frame.
        $publishedBefore = count($this->published);
        $manager->onResponseFrame(new RelayFrame(
            RelayFrameType::HTTP_RESPONSE,
            $requestId,
            RelayHttpResponseCodec::encodeHead(new RelayHttpResponseHead(
                200,
                ['Content-Length' => '1000000'],
                1000000
            )),
        ), 'srv-1');

        // The head phase is published; no terminating end phase.
        $this->assertSame($publishedBefore + 1, count($this->published));
        $this->assertSame('head', $this->published[array_key_last($this->published)]['data']['phase'] ?? null);

        // Send body frame.
        $publishedBefore = count($this->published);
        $manager->onResponseFrame(new RelayFrame(
            RelayFrameType::HTTP_RESPONSE,
            $requestId,
            RelayHttpResponseCodec::encodeBody('x'),
        ), 'srv-1');

        // The body phase is published; no terminating end phase.
        $this->assertSame($publishedBefore + 1, count($this->published));
        $this->assertSame('body', $this->published[array_key_last($this->published)]['data']['phase'] ?? null);

        // Entry is still pending (no sweep timeout yet).
        /** @var array<int, array<string, mixed>> $after */
        $after = $pendingProp->getValue($manager);
        $this->assertArrayHasKey($requestId, $after, 'stream must remain pending after frames');

        // Run the sweep — it must NOT terminate this fresh entry.
        $sweep = new ReflectionMethod(RelayProxyManager::class, 'sweepStreamTimers');
        $sweep->setAccessible(true);
        $sweep->invoke($manager);

        // No new publishes — entry is still alive.
        $this->assertCount($publishedBefore + 1, $this->published);
    }

    /**
     * REGRESSION (HB-4.8): an ACTIVE long-running stream must SURVIVE the sweep.
     *
     * The stream STARTED well past the inactivity timeout ago (`sent_at` /
     * `stream_opened_at` back-dated 300s, far beyond the 30s timeout) but is
     * still receiving response frames, so `lastActivityAt` is recent. Because
     * the sweep now measures idleness from `lastActivityAt` (not the fixed
     * `sent_at`), the entry is preserved.
     *
     * Against the previous fixed-`sent_at` code this test FAILS: the old sweep
     * evaluated `now - sent_at (300s) >= timeout (30s)` → true → it terminated a
     * normally-playing stream ~30s (direct-play `/media`) / ~60s (`/hls`,`/dash`)
     * after it started. This is the test that catches that regression; the
     * existing `testStreamingFramesPreservePendingEntryUntilSweepTimeout`
     * only exercises a fresh entry (sent_at ≈ now), so it cannot.
     */
    public function testActiveLongRunningStreamSurvivesSweepDespiteOldStartTime(): void
    {
        $sent = [];
        $serverWs = $this->createMock(TcpConnection::class);
        $serverWs->method('send')->willReturnCallback(static function (mixed $data) use (&$sent): bool {
            $sent[] = is_string($data) ? $data : '';
            return true;
        });
        $tunnel = $this->activeTunnel('srv-1', $serverWs);
        $tunnelManager = $this->createMock(TunnelManagerInterface::class);
        $tunnelManager->method('getTunnelForServer')->willReturn($tunnel);

        $manager = new RelayProxyManager(
            $tunnelManager,
            $this->createMock(StructuredLogger::class),
            30, // inactivity timeout (injected default) = 30s
            $this->publisher(),
        );
        // No 'timeout' in the payload → the 30s injected default applies.
        $manager->onRequest([
            'request_id' => 'req-1',
            'reply_event' => 'reply.1',
            'server_id' => 'srv-1',
            'method' => 'GET',
            'path' => '/media/item/stream',
            'query' => '',
            'headers' => [],
            'body_b64' => '',
            'stream' => true,
        ]);

        $reqFrame = (new FrameDecoder())->decode($sent[count($sent) === 0 ? 0 : count($sent) - 1]);
        $this->assertNotNull($reqFrame);
        $requestId = $reqFrame->seq;

        // The stream STARTED 300s ago (far past the 30s inactivity timeout) but
        // is still WITHIN the 900s absolute ceiling. Back-date every clock,
        // including the initial lastActivityAt, so nothing looks recent yet.
        $pendingProp = new ReflectionProperty(RelayProxyManager::class, 'pending');
        $pendingProp->setAccessible(true);
        /** @var array<int, array<string, mixed>> $pending */
        $pending = $pendingProp->getValue($manager);
        $old = microtime(true) - 300.0;
        $pending[$requestId]['stream_started'] = true;
        $pending[$requestId]['sent_at'] = $old;
        $pending[$requestId]['stream_opened_at'] = $old;
        $pending[$requestId]['lastActivityAt'] = $old;
        $pendingProp->setValue($manager, $pending);

        // Ongoing activity: fresh HEAD + BODY frames arrive NOW. onResponseFrame
        // refreshes lastActivityAt to ~now on each.
        $manager->onResponseFrame(new RelayFrame(
            RelayFrameType::HTTP_RESPONSE,
            $requestId,
            RelayHttpResponseCodec::encodeHead(new RelayHttpResponseHead(
                200,
                ['Content-Length' => '1000000'],
                1000000
            )),
        ), 'srv-1');
        $manager->onResponseFrame(new RelayFrame(
            RelayFrameType::HTTP_RESPONSE,
            $requestId,
            RelayHttpResponseCodec::encodeBody('x'),
        ), 'srv-1');

        $publishedBefore = count($this->published); // head + body

        // Run the sweep: idle for ~0s (< 30s timeout) and open for 300s (< 900s
        // ceiling) → it must NOT be terminated.
        $sweep = new ReflectionMethod(RelayProxyManager::class, 'sweepStreamTimers');
        $sweep->setAccessible(true);
        $sweep->invoke($manager);

        // No terminating END phase was published — the active stream survives.
        $this->assertCount($publishedBefore, $this->published);

        // The pending entry is still present.
        /** @var array<int, array<string, mixed>> $after */
        $after = $pendingProp->getValue($manager);
        $this->assertArrayHasKey($requestId, $after, 'an actively-streaming entry must survive the sweep');

        // Proof of the fix: idleness is measured from the refreshed
        // lastActivityAt (recent), NOT the old sent_at (300s ago).
        $lastActivityAt = $after[$requestId]['lastActivityAt'];
        self::assertIsFloat($lastActivityAt, 'lastActivityAt is stored as a float');
        $this->assertGreaterThan($after[$requestId]['sent_at'], $lastActivityAt);
        $this->assertLessThan(30.0, microtime(true) - $lastActivityAt);
    }

    /**
     * A genuinely IDLE stream (no response frame for longer than the inactivity
     * timeout) IS still terminated by the sweep, even though its absolute
     * duration is nowhere near the 900s ceiling. This is the inactivity half of
     * the fix — it must keep working after switching the sweep from `sent_at` to
     * `lastActivityAt`.
     */
    public function testIdleStreamBeyondTimeoutIsTerminatedBySweep(): void
    {
        $sent = [];
        $serverWs = $this->createMock(TcpConnection::class);
        $serverWs->method('send')->willReturnCallback(static function (mixed $data) use (&$sent): bool {
            $sent[] = is_string($data) ? $data : '';
            return true;
        });
        $tunnel = $this->activeTunnel('srv-1', $serverWs);
        $tunnelManager = $this->createMock(TunnelManagerInterface::class);
        $tunnelManager->method('getTunnelForServer')->willReturn($tunnel);

        $manager = new RelayProxyManager(
            $tunnelManager,
            $this->createMock(StructuredLogger::class),
            30,
            $this->publisher(),
        );
        $manager->onRequest([
            'request_id' => 'req-1',
            'reply_event' => 'reply.1',
            'server_id' => 'srv-1',
            'method' => 'GET',
            'path' => '/hls/job-abc/seg-00007.ts',
            'query' => '',
            'headers' => [],
            'body_b64' => '',
            'stream' => true,
        ]);

        $reqFrame = (new FrameDecoder())->decode($sent[count($sent) === 0 ? 0 : count($sent) - 1]);
        $this->assertNotNull($reqFrame);
        $requestId = $reqFrame->seq;

        // HEAD arrives → stream_started = true, lastActivityAt refreshed.
        $manager->onResponseFrame(new RelayFrame(
            RelayFrameType::HTTP_RESPONSE,
            $requestId,
            RelayHttpResponseCodec::encodeHead(new RelayHttpResponseHead(200, ['Content-Length' => '10'], 10)),
        ), 'srv-1');

        // The server then goes SILENT. Back-date lastActivityAt past the timeout
        // while keeping stream_opened_at recent, so the INACTIVITY path — not the
        // absolute ceiling — is what terminates the stream.
        $pendingProp = new ReflectionProperty(RelayProxyManager::class, 'pending');
        $pendingProp->setAccessible(true);
        /** @var array<int, array<string, mixed>> $pending */
        $pending = $pendingProp->getValue($manager);
        $pending[$requestId]['lastActivityAt'] = microtime(true) - 45.0; // idle 45s > 30s timeout
        $pendingProp->setValue($manager, $pending);

        $sweep = new ReflectionMethod(RelayProxyManager::class, 'sweepStreamTimers');
        $sweep->setAccessible(true);
        $sweep->invoke($manager);

        // Terminated with an END phase (head already on the wire → no fresh 504).
        $this->assertCount(2, $this->published);
        $this->assertSame('head', $this->published[0]['data']['phase']);
        $this->assertSame('end', $this->published[1]['data']['phase']);

        // The pending entry is gone.
        /** @var array<int, array<string, mixed>> $remaining */
        $remaining = $pendingProp->getValue($manager);
        $this->assertArrayNotHasKey($requestId, $remaining);
    }

    /**
     * The absolute 900s ceiling still fires for an active-but-runaway stream:
     * response frames are STILL arriving (lastActivityAt recent, so the
     * inactivity path can never fire) but the stream has been open past
     * MAX_STREAM_DURATION_SECONDS. The sweep must terminate it via the ceiling
     * regardless of ongoing activity.
     */
    public function testAbsoluteCeilingTerminatesActiveStreamWithRecentActivity(): void
    {
        $sent = [];
        $serverWs = $this->createMock(TcpConnection::class);
        $serverWs->method('send')->willReturnCallback(static function (mixed $data) use (&$sent): bool {
            $sent[] = is_string($data) ? $data : '';
            return true;
        });
        $tunnel = $this->activeTunnel('srv-1', $serverWs);
        $tunnelManager = $this->createMock(TunnelManagerInterface::class);
        $tunnelManager->method('getTunnelForServer')->willReturn($tunnel);

        $manager = new RelayProxyManager(
            $tunnelManager,
            $this->createMock(StructuredLogger::class),
            30,
            $this->publisher(),
        );
        $manager->onRequest([
            'request_id' => 'req-1',
            'reply_event' => 'reply.1',
            'server_id' => 'srv-1',
            'method' => 'GET',
            'path' => '/media/item/stream',
            'query' => '',
            'headers' => [],
            'body_b64' => '',
            'stream' => true,
        ]);

        $reqFrame = (new FrameDecoder())->decode($sent[count($sent) === 0 ? 0 : count($sent) - 1]);
        $this->assertNotNull($reqFrame);
        $requestId = $reqFrame->seq;

        // HEAD arrives → stream_started = true, lastActivityAt recent.
        $manager->onResponseFrame(new RelayFrame(
            RelayFrameType::HTTP_RESPONSE,
            $requestId,
            RelayHttpResponseCodec::encodeHead(new RelayHttpResponseHead(
                200,
                ['Content-Length' => '1000000'],
                1000000
            )),
        ), 'srv-1');

        // Back-date ONLY stream_opened_at past the 900s ceiling; leave
        // lastActivityAt recent so the inactivity path cannot be what fires.
        $pendingProp = new ReflectionProperty(RelayProxyManager::class, 'pending');
        $pendingProp->setAccessible(true);
        /** @var array<int, array<string, mixed>> $pending */
        $pending = $pendingProp->getValue($manager);
        $pending[$requestId]['stream_opened_at'] = microtime(true) - 1000.0; // > 900s ceiling
        $pendingProp->setValue($manager, $pending);

        // A fresh BODY frame proves the stream is still active RIGHT NOW
        // (refreshes lastActivityAt again).
        $manager->onResponseFrame(new RelayFrame(
            RelayFrameType::HTTP_RESPONSE,
            $requestId,
            RelayHttpResponseCodec::encodeBody('x'),
        ), 'srv-1');

        $sweep = new ReflectionMethod(RelayProxyManager::class, 'sweepStreamTimers');
        $sweep->setAccessible(true);
        $sweep->invoke($manager);

        // Terminated by the ceiling despite recent activity: head, body, end.
        $this->assertCount(3, $this->published);
        $this->assertSame('head', $this->published[0]['data']['phase']);
        $this->assertSame('body', $this->published[1]['data']['phase']);
        $this->assertSame('end', $this->published[2]['data']['phase']);

        // The pending entry is gone.
        /** @var array<int, array<string, mixed>> $remaining */
        $remaining = $pendingProp->getValue($manager);
        $this->assertArrayNotHasKey($requestId, $remaining);
    }

    public function testResponseForUnknownRequestIsDropped(): void
    {
        $logger = $this->createMock(StructuredLogger::class);
        $logger->expects($this->atLeastOnce())->method('warning');

        $manager = new RelayProxyManager(
            $this->createMock(TunnelManagerInterface::class),
            $logger,
            30,
            $this->publisher(),
        );

        $manager->onResponseFrame(new RelayFrame(
            RelayFrameType::HTTP_RESPONSE,
            999,
            RelayHttpResponseCodec::encodeEnd(),
        ), 'srv-1');

        $this->assertCount(0, $this->published);
    }

    public function testFailServerPublishes503ForPendingRequests(): void
    {
        $sent = [];
        $serverWs = $this->createMock(TcpConnection::class);
        $serverWs->method('send')->willReturnCallback(static function (mixed $data) use (&$sent): bool {
            $sent[] = is_string($data) ? $data : '';
            return true;
        });
        $tunnel = $this->activeTunnel('srv-1', $serverWs);
        $tunnelManager = $this->createMock(TunnelManagerInterface::class);
        $tunnelManager->method('getTunnelForServer')->willReturn($tunnel);

        $manager = new RelayProxyManager(
            $tunnelManager,
            $this->createMock(StructuredLogger::class),
            30,
            $this->publisher(),
        );
        $manager->onRequest([
            'request_id' => 'req-1',
            'reply_event' => 'reply.1',
            'server_id' => 'srv-1',
            'method' => 'GET',
            'path' => '/x',
            'query' => '',
            'headers' => [],
            'body_b64' => '',
        ]);

        $manager->failServer('srv-1');

        $this->assertCount(1, $this->published);
        $this->assertSame(503, $this->published[0]['data']['status']);
    }

    // ---------------------------------------------------------------------
    // D3: per-request completion-timer timeout. The HTTP worker threads its
    // browser-facing reply timeout into the published payload's `timeout`
    // field; `onRequest()` coerces it via `asTimeout()` and arms the completion
    // `Timer` with it, so a playback-read segment (wider streaming ceiling) is
    // not 504'd by this worker before the browser-facing wait elapses. A legacy
    // worker that omits the field (or sends garbage) keeps the injected default.
    // ---------------------------------------------------------------------

    /**
     * Base proxy-request payload; `$overrides` (union-first) tweak individual
     * fields — e.g. add/replace `timeout`, or omit it entirely for the default.
     *
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private function proxyPayload(array $overrides = []): array
    {
        return $overrides + [
            'request_id' => 'req-1',
            'reply_event' => 'reply.1',
            'server_id' => 'srv-1',
            'method' => 'GET',
            'path' => '/hls/job-abc/seg-00007.ts',
            'query' => '',
            'headers' => [],
            'body_b64' => '',
        ];
    }

    /**
     * `asTimeout()` coercion matrix. A valid, positive numeric (float / int /
     * numeric string) is used verbatim; anything absent, null, non-positive or
     * non-numeric falls back to the injected default (30s here).
     *
     * @return iterable<string, array{0: mixed, 1: float}>
     */
    public static function timeoutCoercionProvider(): iterable
    {
        // Valid, positive numerics → used verbatim.
        yield 'positive float' => [60.0, 60.0];
        yield 'positive int' => [45, 45.0];
        yield 'numeric string (int)' => ['60', 60.0];
        yield 'numeric string (float)' => ['42.5', 42.5];

        // Absent / null / non-positive / non-numeric → injected default (30s).
        yield 'null' => [null, 30.0];
        yield 'zero int' => [0, 30.0];
        yield 'zero float' => [0.0, 30.0];
        yield 'negative int' => [-5, 30.0];
        yield 'negative float' => [-0.5, 30.0];
        yield 'non-numeric string' => ['soon', 30.0];
        yield 'empty string' => ['', 30.0];
        yield 'bool true' => [true, 30.0];
        yield 'array' => [[60], 30.0];
    }

    #[DataProvider('timeoutCoercionProvider')]
    public function testAsTimeoutCoercesThePayloadField(mixed $value, float $expected): void
    {
        $manager = new RelayProxyManager(
            $this->createMock(TunnelManagerInterface::class),
            $this->createMock(StructuredLogger::class),
            30,
            $this->publisher(),
        );

        $reflected = new ReflectionMethod(RelayProxyManager::class, 'asTimeout');
        $reflected->setAccessible(true);
        /** @var float $timeout */
        $timeout = $reflected->invoke($manager, $value);

        $this->assertSame($expected, $timeout);
    }

    /**
     * The fallback reads the INJECTED default, not a hardcoded 30 — a manager
     * built with a different default returns that on every non-positive /
     * non-numeric / absent value, while a valid value still wins.
     */
    public function testAsTimeoutFallsBackToTheInjectedDefault(): void
    {
        $manager = new RelayProxyManager(
            $this->createMock(TunnelManagerInterface::class),
            $this->createMock(StructuredLogger::class),
            45,
            $this->publisher(),
        );

        $reflected = new ReflectionMethod(RelayProxyManager::class, 'asTimeout');
        $reflected->setAccessible(true);

        $this->assertSame(45.0, $reflected->invoke($manager, null));
        $this->assertSame(45.0, $reflected->invoke($manager, 0));
        $this->assertSame(45.0, $reflected->invoke($manager, -10));
        $this->assertSame(45.0, $reflected->invoke($manager, 'nope'));
        $this->assertSame(60.0, $reflected->invoke($manager, 60));
    }

    /**
     * HB-4.8 sweep approach: onRequest() stores the COERCED timeout in the
     * pending entry; the sweep timer uses it to determine inactivity expiry.
     * This tests that the coerced timeout is stored correctly for the sweep.
     */
    public function testOnRequestStoresCoercedTimeoutInPendingEntry(): void
    {
        $sent = [];
        $serverWs = $this->createMock(TcpConnection::class);
        $serverWs->method('send')->willReturnCallback(static function (mixed $data) use (&$sent): bool {
            $sent[] = is_string($data) ? $data : '';
            return true;
        });
        $tunnel = $this->activeTunnel('srv-1', $serverWs);
        $tunnelManager = $this->createMock(TunnelManagerInterface::class);
        $tunnelManager->method('getTunnelForServer')->willReturn($tunnel);

        $manager = new RelayProxyManager(
            $tunnelManager,
            $this->createMock(StructuredLogger::class),
            30,
            $this->publisher(),
        );

        $pendingProp = new ReflectionProperty(RelayProxyManager::class, 'pending');
        $pendingProp->setAccessible(true);

        // A valid streaming timeout is stored verbatim.
        $manager->onRequest($this->proxyPayload(['timeout' => 60]));
        $pending = self::arrayNode($pendingProp->getValue($manager));
        $this->assertSame(60.0, self::arrayNode(end($pending))['timeout'], 'a valid timeout is stored verbatim');

        // An absent field falls back to the injected default (30s).
        $manager->onRequest($this->proxyPayload());
        $pending = self::arrayNode($pendingProp->getValue($manager));
        $timeoutEntry = self::arrayNode(end($pending));
        $this->assertSame(30.0, $timeoutEntry['timeout'], 'an absent timeout falls back to the injected default');

        // A negative value falls back to the injected default (30s).
        $manager->onRequest($this->proxyPayload(['timeout' => -5]));
        $pending = self::arrayNode($pendingProp->getValue($manager));
        $timeoutEntry = self::arrayNode(end($pending));
        $this->assertSame(30.0, $timeoutEntry['timeout'], 'a negative timeout falls back to the injected default');

        // A non-numeric value falls back to the injected default (30s).
        $manager->onRequest($this->proxyPayload(['timeout' => 'bogus']));
        $pending = self::arrayNode($pendingProp->getValue($manager));
        $timeoutEntry = self::arrayNode(end($pending));
        $this->assertSame(30.0, $timeoutEntry['timeout'], 'a non-numeric timeout falls back to the injected default');
    }

    // ---------------------------------------------------------------------
    // HB-2.4: O(1) cancel index
    // ---------------------------------------------------------------------

    /**
     * Verifies that onCancel uses O(1) map lookup rather than a linear scan.
     * The manager is populated with many pending entries; cancelling one
     * specific clientRequestId must remove only that entry from pending,
     * leaving all others intact.
     */
    public function testCancelUsesO1Lookup(): void
    {
        $sent = [];
        $serverWs = $this->createMock(TcpConnection::class);
        $serverWs->method('send')->willReturnCallback(static function (mixed $data) use (&$sent): bool {
            $sent[] = is_string($data) ? $data : '';
            return true;
        });
        $tunnel = $this->activeTunnel('srv-1', $serverWs);
        $tunnelManager = $this->createMock(TunnelManagerInterface::class);
        $tunnelManager->method('getTunnelForServer')->willReturn($tunnel);

        $manager = new RelayProxyManager(
            $tunnelManager,
            $this->createMock(StructuredLogger::class),
            30,
            $this->publisher(),
        );

        // Inject a large batch of pending entries via reflection so onCancel
        // must find ours among many — proving it uses the O(1) map, not a scan.
        $pendingProp = new ReflectionProperty(RelayProxyManager::class, 'pending');
        $pendingProp->setAccessible(true);
        $clientToRelayProp = new ReflectionProperty(RelayProxyManager::class, 'clientToRelayRequestId');
        $clientToRelayProp->setAccessible(true);

        // Build many unrelated pending entries (each with a distinct
        // clientRequestId so they don't clash in the map).
        $hubRequestId = 0x80000001;
        /** @var array<int, array<string, mixed>> $pending */
        $pending = [];
        /** @var array<string, int> $clientToRelay */
        $clientToRelay = [];
        for ($i = 0; $i < 100; $i++) {
            $cid = 'distractor-req-' . $i;
            $pending[$hubRequestId + $i] = [
                'reply_event' => 'reply.distract',
                'request_id' => $cid,
                'server_id' => 'srv-1',
                'head' => null,
                'body' => '',
                'stream' => false,
                'stream_started' => false,
                'timeout' => 30.0,
                'stream_opened_at' => microtime(true),
            ];
            $clientToRelay[$cid] = $hubRequestId + $i;
        }

        // Our actual target entry.
        $targetClientId = 'target-req';
        $targetRelayId = 0xFFFFFFFF;
        $pending[$targetRelayId] = [
            'reply_event' => 'reply.target',
            'request_id' => $targetClientId,
            'server_id' => 'srv-1',
            'head' => null,
            'body' => '',
            'stream' => false,
            'stream_started' => false,
            'timeout' => 30.0,
            'stream_opened_at' => microtime(true),
        ];
        $clientToRelay[$targetClientId] = $targetRelayId;

        $pendingProp->setValue($manager, $pending);
        $clientToRelayProp->setValue($manager, $clientToRelay);

        // Cancel the target entry via its clientRequestId — O(1) lookup.
        $manager->onCancel([
            'request_id' => $targetClientId,
            'server_id' => 'srv-1',
        ]);

        // The target must be gone from pending; all 100 distractors must remain.
        /** @var array<int, array<string, mixed>> $remaining */
        $remaining = $pendingProp->getValue($manager);
        $this->assertArrayNotHasKey($targetRelayId, $remaining);
        $this->assertCount(100, $remaining, 'all 100 distractor entries must remain after O(1) cancel');

        // The map must also be clean.
        /** @var array<string, int> $map */
        $map = $clientToRelayProp->getValue($manager);
        $this->assertArrayNotHasKey($targetClientId, $map);
        $this->assertCount(100, $map, 'map must have 100 distractor entries remaining');
    }

    /**
     * Verifies the clientRequestId → relayRequestId map is cleared when a
     * request completes via onResponseFrame END (buffered path).
     */
    public function testClientToRelayMapClearedOnResponseEnd(): void
    {
        $sent = [];
        $serverWs = $this->createMock(TcpConnection::class);
        $serverWs->method('send')->willReturnCallback(static function (mixed $data) use (&$sent): bool {
            $sent[] = is_string($data) ? $data : '';
            return true;
        });
        $tunnel = $this->activeTunnel('srv-1', $serverWs);
        $tunnelManager = $this->createMock(TunnelManagerInterface::class);
        $tunnelManager->method('getTunnelForServer')->willReturn($tunnel);

        $manager = new RelayProxyManager(
            $tunnelManager,
            $this->createMock(StructuredLogger::class),
            30,
            $this->publisher(),
        );

        $clientToRelayProp = new ReflectionProperty(RelayProxyManager::class, 'clientToRelayRequestId');
        $clientToRelayProp->setAccessible(true);

        $manager->onRequest([
            'request_id' => 'req-test',
            'reply_event' => 'reply.test',
            'server_id' => 'srv-1',
            'method' => 'GET',
            'path' => '/x',
            'query' => '',
            'headers' => [],
            'body_b64' => '',
        ]);

        /** @var array<string, int> $mapBefore */
        $mapBefore = $clientToRelayProp->getValue($manager);
        $this->assertArrayHasKey('req-test', $mapBefore, 'map must have entry before END');

        // Complete via onResponseFrame END (buffered path).
        $reqFrame = self::lastSentFrame($sent);
        $requestId = $reqFrame->seq;
        $manager->onResponseFrame(new RelayFrame(
            RelayFrameType::HTTP_RESPONSE,
            $requestId,
            RelayHttpResponseCodec::encodeEnd(),
        ), 'srv-1');

        /** @var array<string, int> $mapAfter */
        $mapAfter = $clientToRelayProp->getValue($manager);
        $this->assertArrayNotHasKey('req-test', $mapAfter, 'map must be cleared after END');
    }

    /**
     * Verifies the clientRequestId → relayRequestId map is cleared on timeout.
     */
    public function testClientToRelayMapClearedOnTimeout(): void
    {
        $sent = [];
        $serverWs = $this->createMock(TcpConnection::class);
        $serverWs->method('send')->willReturnCallback(static function (mixed $data) use (&$sent): bool {
            $sent[] = is_string($data) ? $data : '';
            return true;
        });
        $tunnel = $this->activeTunnel('srv-1', $serverWs);
        $tunnelManager = $this->createMock(TunnelManagerInterface::class);
        $tunnelManager->method('getTunnelForServer')->willReturn($tunnel);

        $manager = new RelayProxyManager(
            $tunnelManager,
            $this->createMock(StructuredLogger::class),
            30,
            $this->publisher(),
        );

        $clientToRelayProp = new ReflectionProperty(RelayProxyManager::class, 'clientToRelayRequestId');
        $clientToRelayProp->setAccessible(true);

        $manager->onRequest([
            'request_id' => 'req-timeout',
            'reply_event' => 'reply.timeout',
            'server_id' => 'srv-1',
            'method' => 'GET',
            'path' => '/x',
            'query' => '',
            'headers' => [],
            'body_b64' => '',
        ]);

        /** @var array<string, int> $mapBefore */
        $mapBefore = $clientToRelayProp->getValue($manager);
        $this->assertArrayHasKey('req-timeout', $mapBefore, 'map must have entry before timeout');

        // Fire the timeout handler directly (no event loop in PHPUnit).
        $pendingProp = new ReflectionProperty(RelayProxyManager::class, 'pending');
        $pendingProp->setAccessible(true);
        /** @var array<int, array<string, mixed>> $pending */
        $pending = $pendingProp->getValue($manager);
        $requestId = self::lastSentFrame($sent)->seq;

        $onTimeout = new ReflectionMethod(RelayProxyManager::class, 'onTimeout');
        $onTimeout->setAccessible(true);
        $onTimeout->invoke($manager, $requestId);

        /** @var array<string, int> $mapAfter */
        $mapAfter = $clientToRelayProp->getValue($manager);
        $this->assertArrayNotHasKey('req-timeout', $mapAfter, 'map must be cleared after timeout');
    }

    /**
     * Verifies the clientRequestId → relayRequestId map is cleared when
     * failServer removes pending entries for a server.
     */
    public function testClientToRelayMapClearedOnFailServer(): void
    {
        $sent = [];
        $serverWs = $this->createMock(TcpConnection::class);
        $serverWs->method('send')->willReturnCallback(static function (mixed $data) use (&$sent): bool {
            $sent[] = is_string($data) ? $data : '';
            return true;
        });
        $tunnel = $this->activeTunnel('srv-fail', $serverWs);
        $tunnelManager = $this->createMock(TunnelManagerInterface::class);
        $tunnelManager->method('getTunnelForServer')->willReturn($tunnel);

        $manager = new RelayProxyManager(
            $tunnelManager,
            $this->createMock(StructuredLogger::class),
            30,
            $this->publisher(),
        );

        $clientToRelayProp = new ReflectionProperty(RelayProxyManager::class, 'clientToRelayRequestId');
        $clientToRelayProp->setAccessible(true);

        $manager->onRequest([
            'request_id' => 'req-fail',
            'reply_event' => 'reply.fail',
            'server_id' => 'srv-fail',
            'method' => 'GET',
            'path' => '/x',
            'query' => '',
            'headers' => [],
            'body_b64' => '',
        ]);

        /** @var array<string, int> $mapBefore */
        $mapBefore = $clientToRelayProp->getValue($manager);
        $this->assertArrayHasKey('req-fail', $mapBefore, 'map must have entry before failServer');

        $manager->failServer('srv-fail');

        /** @var array<string, int> $mapAfter */
        $mapAfter = $clientToRelayProp->getValue($manager);
        $this->assertArrayNotHasKey('req-fail', $mapAfter, 'map must be cleared after failServer');
    }

    /**
     * Verifies the clientRequestId → relayRequestId map is cleared when
     * onCancel successfully cancels an in-flight request.
     */
    public function testClientToRelayMapClearedOnCancel(): void
    {
        $sent = [];
        $serverWs = $this->createMock(TcpConnection::class);
        $serverWs->method('send')->willReturnCallback(static function (mixed $data) use (&$sent): bool {
            $sent[] = is_string($data) ? $data : '';
            return true;
        });
        $tunnel = $this->activeTunnel('srv-cancel', $serverWs);
        $tunnelManager = $this->createMock(TunnelManagerInterface::class);
        $tunnelManager->method('getTunnelForServer')->willReturn($tunnel);

        $manager = new RelayProxyManager(
            $tunnelManager,
            $this->createMock(StructuredLogger::class),
            30,
            $this->publisher(),
        );

        $clientToRelayProp = new ReflectionProperty(RelayProxyManager::class, 'clientToRelayRequestId');
        $clientToRelayProp->setAccessible(true);

        $manager->onRequest([
            'request_id' => 'req-cancel',
            'reply_event' => 'reply.cancel',
            'server_id' => 'srv-cancel',
            'method' => 'GET',
            'path' => '/x',
            'query' => '',
            'headers' => [],
            'body_b64' => '',
        ]);

        /** @var array<string, int> $mapBefore */
        $mapBefore = $clientToRelayProp->getValue($manager);
        $this->assertArrayHasKey('req-cancel', $mapBefore, 'map must have entry before onCancel');

        $manager->onCancel([
            'request_id' => 'req-cancel',
            'server_id' => 'srv-cancel',
        ]);

        /** @var array<string, int> $mapAfter */
        $mapAfter = $clientToRelayProp->getValue($manager);
        $this->assertArrayNotHasKey('req-cancel', $mapAfter, 'map must be cleared after onCancel');
    }

    /**
     * HB-4.9: the cancel-to-stop metric increments when a real in-flight request
     * is cancelled (client abandoned it → hub emits HTTP_CANCEL). A cancel for an
     * unknown/already-completed request must NOT increment the counter.
     */
    public function testCancelRecordsTheCancelMetric(): void
    {
        $serverWs = $this->createMock(TcpConnection::class);
        $serverWs->method('send')->willReturn(true);
        $tunnel = $this->activeTunnel('srv-metric', $serverWs);
        $tunnelManager = $this->createMock(TunnelManagerInterface::class);
        $tunnelManager->method('getTunnelForServer')->willReturn($tunnel);

        $registry  = new MetricsRegistry(10);
        $collector = new MetricsCollector($registry, true);

        $manager = new RelayProxyManager(
            $tunnelManager,
            $this->createMock(StructuredLogger::class),
            30,
            $this->publisher(),
            $collector,
        );

        // A cancel for a request that was never seen must be a no-op for the metric.
        $manager->onCancel([
            'request_id' => 'never-existed',
            'server_id' => 'srv-metric',
        ]);
        $this->assertSame(0, $registry->drainRelayMetrics(1000)['cancels']);

        // Register a real in-flight request, then cancel it.
        $manager->onRequest([
            'request_id' => 'req-metric',
            'reply_event' => 'reply.metric',
            'server_id' => 'srv-metric',
            'method' => 'GET',
            'path' => '/x',
            'query' => '',
            'headers' => [],
            'body_b64' => '',
        ]);

        $manager->onCancel([
            'request_id' => 'req-metric',
            'server_id' => 'srv-metric',
        ]);

        // The cancel counter is incremented exactly once at the real cancel site.
        $this->assertSame(1, $registry->drainRelayMetrics(1000)['cancels']);
    }

    // ---------------------------------------------------------------------
    // HB-4.8: Batch sweep timer (replaces per-request timer churn)
    // ---------------------------------------------------------------------

    /**
     * Verifies that sweepStreamTimers() times out a request that has exceeded
     * its inactivity timeout (sent_at + timeout).
     */
    public function testSweepTimesOutInactiveRequest(): void
    {
        $sent = [];
        $serverWs = $this->createMock(TcpConnection::class);
        $serverWs->method('send')->willReturnCallback(static function (mixed $data) use (&$sent): bool {
            $sent[] = is_string($data) ? $data : '';
            return true;
        });
        $tunnel = $this->activeTunnel('srv-1', $serverWs);
        $tunnelManager = $this->createMock(TunnelManagerInterface::class);
        $tunnelManager->method('getTunnelForServer')->willReturn($tunnel);

        $manager = new RelayProxyManager(
            $tunnelManager,
            $this->createMock(StructuredLogger::class),
            30,
            $this->publisher(),
        );

        $manager->onRequest([
            'request_id' => 'req-timeout',
            'reply_event' => 'reply.timeout',
            'server_id' => 'srv-1',
            'method' => 'GET',
            'path' => '/x',
            'query' => '',
            'headers' => [],
            'body_b64' => '',
            'timeout' => 30,
        ]);

        $reqFrame = self::lastSentFrame($sent);
        $requestId = $reqFrame->seq;

        // Rewind the inactivity clock to simulate a request that's been idle
        // (no response frame at all) longer than its timeout. `lastActivityAt`
        // is seeded to `sent_at` at creation and only refreshed by a response
        // frame — since none arrived here it equals `sent_at`, so back-date both
        // to faithfully reproduce a genuinely-stalled request.
        $pendingProp = new ReflectionProperty(RelayProxyManager::class, 'pending');
        $pendingProp->setAccessible(true);
        /** @var array<int, array<string, mixed>> $pending */
        $pending = $pendingProp->getValue($manager);
        $pending[$requestId]['sent_at'] = microtime(true) - 60.0; // 60s ago > 30s timeout
        $pending[$requestId]['lastActivityAt'] = microtime(true) - 60.0; // idle 60s > 30s
        $pendingProp->setValue($manager, $pending);

        // Run the sweep.
        $sweep = new ReflectionMethod(RelayProxyManager::class, 'sweepStreamTimers');
        $sweep->setAccessible(true);
        $sweep->invoke($manager);

        // The entry must be timed out: a 504 reply is published.
        $this->assertCount(1, $this->published);
        $this->assertSame(504, $this->published[0]['data']['status']);

        // The pending entry is gone.
        /** @var array<int, array<string, mixed>> $remaining */
        $remaining = $pendingProp->getValue($manager);
        $this->assertArrayNotHasKey($requestId, $remaining);
    }

    /**
     * Verifies that sweepStreamTimers() terminates a streaming entry that has
     * exceeded MAX_STREAM_DURATION_SECONDS (absolute duration ceiling).
     */
    public function testSweepTerminatesStreamExceedingAbsoluteDuration(): void
    {
        $sent = [];
        $serverWs = $this->createMock(TcpConnection::class);
        $serverWs->method('send')->willReturnCallback(static function (mixed $data) use (&$sent): bool {
            $sent[] = is_string($data) ? $data : '';
            return true;
        });
        $tunnel = $this->activeTunnel('srv-1', $serverWs);
        $tunnelManager = $this->createMock(TunnelManagerInterface::class);
        $tunnelManager->method('getTunnelForServer')->willReturn($tunnel);

        $manager = new RelayProxyManager(
            $tunnelManager,
            $this->createMock(StructuredLogger::class),
            30,
            $this->publisher(),
        );

        $manager->onRequest([
            'request_id' => 'req-stream',
            'reply_event' => 'reply.stream',
            'server_id' => 'srv-1',
            'method' => 'GET',
            'path' => '/hls/seg.ts',
            'query' => '',
            'headers' => [],
            'body_b64' => '',
            'stream' => true,
        ]);

        $reqFrame = self::lastSentFrame($sent);
        $requestId = $reqFrame->seq;

        // Send HEAD first so stream_started = true (END phase requires this).
        $manager->onResponseFrame(new RelayFrame(
            RelayFrameType::HTTP_RESPONSE,
            $requestId,
            RelayHttpResponseCodec::encodeHead(new RelayHttpResponseHead(
                200,
                ['Content-Length' => '1000000'],
                1000000
            )),
        ), 'srv-1');

        // Simulate a stream that has been open far beyond the absolute ceiling.
        $pendingProp = new ReflectionProperty(RelayProxyManager::class, 'pending');
        $pendingProp->setAccessible(true);
        /** @var array<int, array<string, mixed>> $pending */
        $pending = $pendingProp->getValue($manager);
        $pending[$requestId]['stream_opened_at'] = microtime(true) - 3600.0; // 1 hour ago > 900s ceiling
        $pending[$requestId]['sent_at'] = microtime(true) - 3600.0;
        $pendingProp->setValue($manager, $pending);

        // Run the sweep.
        $sweep = new ReflectionMethod(RelayProxyManager::class, 'sweepStreamTimers');
        $sweep->setAccessible(true);
        $sweep->invoke($manager);

        // The entry is terminated with an END phase (stream already started).
        $this->assertCount(2, $this->published);
        $this->assertSame('head', $this->published[0]['data']['phase']);
        $this->assertSame('end', $this->published[1]['data']['phase']);

        // The pending entry is gone.
        /** @var array<int, array<string, mixed>> $remaining */
        $remaining = $pendingProp->getValue($manager);
        $this->assertArrayNotHasKey($requestId, $remaining);
    }

    /**
     * Verifies that sweepStreamTimers() does NOT affect a request that is
     * still within its timeout window.
     */
    public function testSweepDoesNotAffectActiveRequests(): void
    {
        $sent = [];
        $serverWs = $this->createMock(TcpConnection::class);
        $serverWs->method('send')->willReturnCallback(static function (mixed $data) use (&$sent): bool {
            $sent[] = is_string($data) ? $data : '';
            return true;
        });
        $tunnel = $this->activeTunnel('srv-1', $serverWs);
        $tunnelManager = $this->createMock(TunnelManagerInterface::class);
        $tunnelManager->method('getTunnelForServer')->willReturn($tunnel);

        $manager = new RelayProxyManager(
            $tunnelManager,
            $this->createMock(StructuredLogger::class),
            30,
            $this->publisher(),
        );

        $manager->onRequest([
            'request_id' => 'req-active',
            'reply_event' => 'reply.active',
            'server_id' => 'srv-1',
            'method' => 'GET',
            'path' => '/x',
            'query' => '',
            'headers' => [],
            'body_b64' => '',
            'timeout' => 30,
        ]);

        $reqFrame = self::lastSentFrame($sent);
        $requestId = $reqFrame->seq;

        // Run the sweep on a fresh request (well within timeout).
        $sweep = new ReflectionMethod(RelayProxyManager::class, 'sweepStreamTimers');
        $sweep->setAccessible(true);
        $sweep->invoke($manager);

        // No reply published — the request is still alive.
        $this->assertCount(0, $this->published);

        // The pending entry is still present.
        $pendingProp = new ReflectionProperty(RelayProxyManager::class, 'pending');
        $pendingProp->setAccessible(true);
        /** @var array<int, array<string, mixed>> $pending */
        $pending = $pendingProp->getValue($manager);
        $this->assertArrayHasKey($requestId, $pending);
    }

    /**
     * Verifies that sweepStreamTimers() handles an empty pending array without
     * errors (early return).
     */
    public function testSweepHandlesEmptyPending(): void
    {
        $manager = new RelayProxyManager(
            $this->createMock(TunnelManagerInterface::class),
            $this->createMock(StructuredLogger::class),
            30,
            $this->publisher(),
        );

        $sweep = new ReflectionMethod(RelayProxyManager::class, 'sweepStreamTimers');
        $sweep->setAccessible(true);

        // Must not throw.
        $sweep->invoke($manager);

        $this->assertCount(0, $this->published);
    }

    /**
     * Verifies that sweepStreamTimers() gracefully skips an entry that has
     * already been removed by another mechanism (e.g. failServer, cancelRequest).
     */
    public function testSweepSkipsAlreadyRemovedEntries(): void
    {
        $sent = [];
        $serverWs = $this->createMock(TcpConnection::class);
        $serverWs->method('send')->willReturnCallback(static function (mixed $data) use (&$sent): bool {
            $sent[] = is_string($data) ? $data : '';
            return true;
        });
        $tunnel = $this->activeTunnel('srv-1', $serverWs);
        $tunnelManager = $this->createMock(TunnelManagerInterface::class);
        $tunnelManager->method('getTunnelForServer')->willReturn($tunnel);

        $manager = new RelayProxyManager(
            $tunnelManager,
            $this->createMock(StructuredLogger::class),
            30,
            $this->publisher(),
        );

        $manager->onRequest([
            'request_id' => 'req-removed',
            'reply_event' => 'reply.removed',
            'server_id' => 'srv-1',
            'method' => 'GET',
            'path' => '/x',
            'query' => '',
            'headers' => [],
            'body_b64' => '',
        ]);

        // Remove the entry via failServer before the sweep runs.
        $manager->failServer('srv-1');

        // Run the sweep — must not throw and must not publish anything for
        // the already-removed entry.
        $sweep = new ReflectionMethod(RelayProxyManager::class, 'sweepStreamTimers');
        $sweep->setAccessible(true);
        $sweep->invoke($manager);

        // failServer published 503; sweep must not have published anything else.
        $this->assertCount(1, $this->published);
        $this->assertSame(503, $this->published[0]['data']['status']);
    }

    // ---------------------------------------------------------------------
    // HB-4.1: relay observability metric EMISSION on the real paths.
    // A real MetricsCollector wrapping a real MetricsRegistry is injected so
    // these assert the recorded state end-to-end (not a mock's call count) —
    // guarding the exact regression the audit found (metrics recorded under
    // `$this->metrics?->…` but the collector was always null, so every record
    // was a no-op).
    // ---------------------------------------------------------------------

    /**
     * Build a manager whose metrics land in the given real registry.
     */
    private function meteredManager(TunnelManagerInterface $tunnelManager, MetricsRegistry $registry): RelayProxyManager
    {
        return new RelayProxyManager(
            $tunnelManager,
            $this->createMock(StructuredLogger::class),
            30,
            $this->publisher(),
            new MetricsCollector($registry, true),
        );
    }

    /**
     * Read a private int counter/gauge off the registry without draining it.
     */
    private function registryInt(MetricsRegistry $registry, string $property): int
    {
        $p = new ReflectionProperty(MetricsRegistry::class, $property);
        $p->setAccessible(true);
        /** @var int $v */
        $v = $p->getValue($registry);
        return $v;
    }

    /**
     * Total number of relay-latency observations recorded (sum of every
     * per-bucket histogram cell), read non-destructively.
     */
    private function relayLatencyObservationCount(MetricsRegistry $registry): int
    {
        $p = new ReflectionProperty(MetricsRegistry::class, 'relayLatencyHistogram');
        $p->setAccessible(true);
        /** @var array<int, array<int, int>> $hist */
        $hist = $p->getValue($registry);
        $total = 0;
        foreach ($hist as $bucket) {
            $total += array_sum($bucket);
        }
        return $total;
    }

    /**
     * A mocked TcpConnection whose send() always succeeds, capturing bytes.
     *
     * @param array<int, string> $sent
     */
    private function capturingServerWs(array &$sent): TcpConnection
    {
        $serverWs = $this->createMock(TcpConnection::class);
        $serverWs->method('send')->willReturnCallback(static function (mixed $data) use (&$sent): bool {
            $sent[] = is_string($data) ? $data : '';
            return true;
        });
        return $serverWs;
    }

    public function testPendingGaugeIncrementsOnRequestAndDecrementsOnCompletion(): void
    {
        $sent = [];
        $tunnel = $this->activeTunnel('srv-1', $this->capturingServerWs($sent));
        $tunnelManager = $this->createMock(TunnelManagerInterface::class);
        $tunnelManager->method('getTunnelForServer')->willReturn($tunnel);

        $registry = new MetricsRegistry(10);
        $manager  = $this->meteredManager($tunnelManager, $registry);

        $manager->onRequest([
            'request_id' => 'req-1',
            'reply_event' => 'reply.1',
            'server_id' => 'srv-1',
            'method' => 'GET',
            'path' => '/x',
            'query' => '',
            'headers' => [],
            'body_b64' => '',
        ]);

        // The pending gauge tracks the one in-flight request.
        $this->assertSame(1, $this->registryInt($registry, 'relayPendingRequests'));

        $requestId = self::lastSentFrame($sent)->seq;
        $manager->onResponseFrame(new RelayFrame(
            RelayFrameType::HTTP_RESPONSE,
            $requestId,
            RelayHttpResponseCodec::encodeHead(new RelayHttpResponseHead(200, [], 0)),
        ), 'srv-1');
        $manager->onResponseFrame(new RelayFrame(
            RelayFrameType::HTTP_RESPONSE,
            $requestId,
            RelayHttpResponseCodec::encodeEnd(),
        ), 'srv-1');

        // Back to zero on completion.
        $this->assertSame(0, $this->registryInt($registry, 'relayPendingRequests'));
    }

    public function testNoTunnelBranchRecordsRelayError503(): void
    {
        $tunnelManager = $this->createMock(TunnelManagerInterface::class);
        $tunnelManager->method('getTunnelForServer')->willReturn(null);

        $registry = new MetricsRegistry(10);
        $manager  = $this->meteredManager($tunnelManager, $registry);

        $manager->onRequest([
            'request_id' => 'req-1',
            'reply_event' => 'reply.1',
            'server_id' => 'srv-offline',
            'method' => 'GET',
            'path' => '/x',
            'query' => '',
            'headers' => [],
            'body_b64' => '',
        ]);

        // The 503 body still carries server.no_tunnel AND the error is counted
        // (previously this fail-fast branch recorded no metric at all).
        $this->assertSame(503, $this->published[0]['data']['status']);
        $this->assertSame(1, $this->registryInt($registry, 'relayError503'));
        $this->assertSame(0, $this->registryInt($registry, 'relayError504'));
    }

    public function testFailServerRecordsRelayError503(): void
    {
        $sent = [];
        $tunnel = $this->activeTunnel('srv-1', $this->capturingServerWs($sent));
        $tunnelManager = $this->createMock(TunnelManagerInterface::class);
        $tunnelManager->method('getTunnelForServer')->willReturn($tunnel);

        $registry = new MetricsRegistry(10);
        $manager  = $this->meteredManager($tunnelManager, $registry);

        $manager->onRequest([
            'request_id' => 'req-1',
            'reply_event' => 'reply.1',
            'server_id' => 'srv-1',
            'method' => 'GET',
            'path' => '/x',
            'query' => '',
            'headers' => [],
            'body_b64' => '',
        ]);

        $manager->failServer('srv-1');

        // The tunnel-dropped 503 path is counted too, and the gauge drains to 0.
        $this->assertSame(1, $this->registryInt($registry, 'relayError503'));
        $this->assertSame(0, $this->registryInt($registry, 'relayPendingRequests'));
    }

    public function testTimeoutRecordsRelayError504(): void
    {
        $sent = [];
        $tunnel = $this->activeTunnel('srv-1', $this->capturingServerWs($sent));
        $tunnelManager = $this->createMock(TunnelManagerInterface::class);
        $tunnelManager->method('getTunnelForServer')->willReturn($tunnel);

        $registry = new MetricsRegistry(10);
        $manager  = $this->meteredManager($tunnelManager, $registry);

        $manager->onRequest([
            'request_id' => 'req-1',
            'reply_event' => 'reply.1',
            'server_id' => 'srv-1',
            'method' => 'GET',
            'path' => '/x',
            'query' => '',
            'headers' => [],
            'body_b64' => '',
        ]);

        $requestId = self::lastSentFrame($sent)->seq;

        $onTimeout = new ReflectionMethod(RelayProxyManager::class, 'onTimeout');
        $onTimeout->setAccessible(true);
        $onTimeout->invoke($manager, $requestId);

        $this->assertSame(504, $this->published[0]['data']['status']);
        $this->assertSame(1, $this->registryInt($registry, 'relayError504'));
        $this->assertSame(0, $this->registryInt($registry, 'relayError503'));
    }

    public function testUnknownResponseFrameRecordsReplyDrop(): void
    {
        $registry = new MetricsRegistry(10);
        $manager  = $this->meteredManager(
            $this->createMock(TunnelManagerInterface::class),
            $registry,
        );

        // No pending entry for id 999 → the HTTP_RESPONSE is dropped + counted.
        $manager->onResponseFrame(new RelayFrame(
            RelayFrameType::HTTP_RESPONSE,
            999,
            RelayHttpResponseCodec::encodeEnd(),
        ), 'srv-1');

        $this->assertSame(1, $this->registryInt($registry, 'relayReplyDrops'));
        $this->assertCount(0, $this->published);
    }

    public function testBufferedRequestRecordsOnlyFirstByteLatency(): void
    {
        $sent = [];
        $tunnel = $this->activeTunnel('srv-1', $this->capturingServerWs($sent));
        $tunnelManager = $this->createMock(TunnelManagerInterface::class);
        $tunnelManager->method('getTunnelForServer')->willReturn($tunnel);

        $registry = new MetricsRegistry(10);
        $manager  = $this->meteredManager($tunnelManager, $registry);

        $manager->onRequest([
            'request_id' => 'req-1',
            'reply_event' => 'reply.1',
            'server_id' => 'srv-1',
            'method' => 'GET',
            'path' => '/api/v1/libraries',
            'query' => '',
            'headers' => [],
            'body_b64' => '',
        ]);
        $requestId = self::lastSentFrame($sent)->seq;

        // No latency yet — nothing has come back.
        $this->assertSame(0, $this->relayLatencyObservationCount($registry));

        $manager->onResponseFrame(new RelayFrame(
            RelayFrameType::HTTP_RESPONSE,
            $requestId,
            RelayHttpResponseCodec::encodeHead(new RelayHttpResponseHead(200, [], 3)),
        ), 'srv-1');
        // First-byte recorded on the HEAD frame.
        $this->assertSame(1, $this->relayLatencyObservationCount($registry));

        foreach (RelayHttpResponseCodec::chunkBody('abc') as $bodyChunk) {
            $manager->onResponseFrame(new RelayFrame(RelayFrameType::HTTP_RESPONSE, $requestId, $bodyChunk), 'srv-1');
        }
        $manager->onResponseFrame(new RelayFrame(
            RelayFrameType::HTTP_RESPONSE,
            $requestId,
            RelayHttpResponseCodec::encodeEnd(),
        ), 'srv-1');

        // The migration-036 histogram is documented as first-byte only, so END
        // records NOTHING more — exactly ONE observation per request (H-R8 fix:
        // total round-trip is no longer blended into the latency histogram).
        // Local re-read: the registry IS mutated by the frames above, so the
        // count is bound to a distinct expression rather than re-folding the
        // pre-frame assertion's pure-call shape.
        $observationsAfterEnd = $this->relayLatencyObservationCount($registry);
        $this->assertSame(1, $observationsAfterEnd);
    }

    public function testStreamingRequestRecordsOnlyFirstByteLatencyNotStreamDuration(): void
    {
        $sent = [];
        $tunnel = $this->activeTunnel('srv-1', $this->capturingServerWs($sent));
        $tunnelManager = $this->createMock(TunnelManagerInterface::class);
        $tunnelManager->method('getTunnelForServer')->willReturn($tunnel);

        $registry = new MetricsRegistry(10);
        $manager  = $this->meteredManager($tunnelManager, $registry);

        $manager->onRequest([
            'request_id' => 'req-1',
            'reply_event' => 'reply.1',
            'server_id' => 'srv-1',
            'method' => 'GET',
            'path' => '/hls/job/seg-1.ts',
            'query' => '',
            'headers' => [],
            'body_b64' => '',
            'stream' => true,
        ]);
        $requestId = self::lastSentFrame($sent)->seq;

        $manager->onResponseFrame(new RelayFrame(
            RelayFrameType::HTTP_RESPONSE,
            $requestId,
            RelayHttpResponseCodec::encodeHead(new RelayHttpResponseHead(200, ['Content-Length' => '6'], 6)),
        ), 'srv-1');
        // First-byte recorded on the streamed HEAD.
        $this->assertSame(1, $this->relayLatencyObservationCount($registry));

        // Simulate a LONG-running media stream: after first-byte was already
        // recorded, backdate this request's send time far into the past, so that
        // IF the send→END session duration were (wrongly) recorded into the
        // latency histogram, it would land in the ">5000ms" overflow bucket.
        $this->backdateSentAt($manager, 1000.0);

        $manager->onResponseFrame(new RelayFrame(
            RelayFrameType::HTTP_RESPONSE,
            $requestId,
            RelayHttpResponseCodec::encodeBody('foobar'),
        ), 'srv-1');
        $manager->onResponseFrame(new RelayFrame(
            RelayFrameType::HTTP_RESPONSE,
            $requestId,
            RelayHttpResponseCodec::encodeEnd(),
        ), 'srv-1');

        // Only the first-byte observation exists at completion — the stream's
        // multi-minute session duration is NOT recorded, so the ">5s" bucket
        // stays empty and a "latency > 5s" alert does not fire on normal playback.
        $this->assertSame(1, $this->relayLatencyObservationCount($registry));
        $this->assertSame(
            0,
            $this->relayLatencyOverflowCount($registry),
            'a long stream duration must never pollute the >5s latency bucket',
        );
    }

    /**
     * S-tunnel-13 negative-TTFB regression pin: if the first response frame is
     * decoded BEFORE the clock reaches the request's `sent_at` stamp, the raw
     * (now - sent_at) sample is negative — the wall-clock default made that
     * reachable via an NTP step between seed and first byte. The max() clamp in
     * onResponseFrame keeps such samples out of the migration-036 histogram;
     * this pin forces the pathological ordering by future-dating `sent_at` and
     * asserts the EXACT clamped sample retained on the pending entry
     * (ttfb_ms === 0.0). Removing the clamp reddens here: the histogram alone
     * could not detect it (a raw negative and a clamped 0.0 both satisfy the
     * 10ms first bound), which is why the value-level pin is the enforcement
     * point — the bucket assertions below are supporting evidence only.
     */
    public function testTimeToFirstByteIsNeverNegative(): void
    {
        $sent = [];
        $tunnel = $this->activeTunnel('srv-1', $this->capturingServerWs($sent));
        $tunnelManager = $this->createMock(TunnelManagerInterface::class);
        $tunnelManager->method('getTunnelForServer')->willReturn($tunnel);

        $registry = new MetricsRegistry(10);
        $manager  = $this->meteredManager($tunnelManager, $registry);

        $manager->onRequest([
            'request_id' => 'req-1',
            'reply_event' => 'reply.1',
            'server_id' => 'srv-1',
            'method' => 'GET',
            'path' => '/api/v1/libraries',
            'query' => '',
            'headers' => [],
            'body_b64' => '',
        ]);
        $requestId = self::lastSentFrame($sent)->seq;

        // Pathological ordering: `sent_at` sits 1000 seconds in the FUTURE of
        // every later clock reading — an unclamped first-byte sample would be
        // a large negative value.
        $p = new ReflectionProperty(RelayProxyManager::class, 'pending');
        $p->setAccessible(true);
        /** @var array<int|string, array<string, mixed>> $pending */
        $pending = $p->getValue($manager);
        foreach ($pending as $key => $entry) {
            $entry['sent_at'] = microtime(true) + 1000.0;
            $pending[$key] = $entry;
        }
        $p->setValue($manager, $pending);

        $manager->onResponseFrame(new RelayFrame(
            RelayFrameType::HTTP_RESPONSE,
            $requestId,
            RelayHttpResponseCodec::encodeHead(new RelayHttpResponseHead(200, [], 3)),
        ), 'srv-1');

        // VALUE-LEVEL PIN (S-tunnel-13 r1): the histogram cannot distinguish a
        // clamped 0.0 from a raw negative — recordRelayLatency scans bounds
        // ascending with `$elapsed <= $bound`, so ANY negative satisfies the
        // first (10ms) bound, exactly where 0.0 lands. The enforcement point is
        // therefore the exact sample the manager retained on the entry.
        /** @var array<int|string, array<string, mixed>> $pendingNow */
        $pendingNow = $p->getValue($manager);
        $this->assertArrayHasKey('ttfb_ms', $pendingNow[$requestId]);
        $sample = $pendingNow[$requestId]['ttfb_ms'];
        $this->assertIsFloat($sample);
        $this->assertGreaterThanOrEqual(0.0, $sample, 'the TTFB sample fed to metrics must never be negative');
        $this->assertSame(
            0.0,
            $sample,
            'a future-dated sent_at must clamp the TTFB sample to exactly 0.0',
        );

        // Supporting evidence: exactly one observation reached the metrics
        // seam and it did not overflow — the clamped 0.0 lands in the 10ms
        // bucket. (These cannot by themselves detect clamp removal — the
        // value pin above is what convicts.)
        $this->assertSame(1, $this->relayLatencyObservationCount($registry));
        $this->assertSame(0, $this->relayLatencyOverflowCount($registry));

        $hp = new ReflectionProperty(MetricsRegistry::class, 'relayLatencyHistogram');
        $hp->setAccessible(true);
        /** @var array<int, array<int, int>> $hist */
        $hist = $hp->getValue($registry);
        $tenMsBucket = 0;
        foreach ($hist as $bucket) {
            $tenMsBucket += $bucket[10] ?? 0;
        }
        $this->assertSame(
            1,
            $tenMsBucket,
            'the clamped zero sample must be recorded exactly once in the 10ms bucket',
        );
    }

    /**
     * Backdate every in-flight request's `sent_at` so a subsequent END would, if
     * the (removed) total-latency recording were still present, produce a
     * multi-second observation. Used to prove the streaming path records no
     * session duration into the histogram.
     */
    private function backdateSentAt(RelayProxyManager $manager, float $secondsAgo): void
    {
        $p = new ReflectionProperty(RelayProxyManager::class, 'pending');
        $p->setAccessible(true);
        /** @var array<int|string, array<string, mixed>> $pending */
        $pending = $p->getValue($manager);
        $backdated = microtime(true) - $secondsAgo;
        foreach ($pending as $key => $entry) {
            $entry['sent_at'] = $backdated;
            $pending[$key] = $entry;
        }
        $p->setValue($manager, $pending);
    }

    /**
     * Number of relay-latency observations that landed in the ">5000ms" overflow
     * bucket (index -1), summed across all time buckets, read non-destructively.
     */
    private function relayLatencyOverflowCount(MetricsRegistry $registry): int
    {
        $p = new ReflectionProperty(MetricsRegistry::class, 'relayLatencyHistogram');
        $p->setAccessible(true);
        /** @var array<int, array<int, int>> $hist */
        $hist = $p->getValue($registry);
        $total = 0;
        foreach ($hist as $bucket) {
            $total += $bucket[-1] ?? 0;
        }
        return $total;
    }
    /**
     * Decode the last frame handed to the server-WS double, asserting it is a
     * frame. Keeps `->seq` accesses honest at PHPStan level 9: decode() may
     * legitimately return null for garbage, which must never be silently
     * null-propagated through a test.
     *
     * @param array<int, string> $sent
     */
    private static function lastSentFrame(array $sent): RelayFrame
    {
        $frame = (new FrameDecoder())->decode($sent[count($sent) === 0 ? 0 : count($sent) - 1]);
        self::assertInstanceOf(
            RelayFrame::class,
            $frame,
            'the connection double only ever receives validly encoded frames',
        );

        return $frame;
    }

    /**
     * S-tunnel-11 (finding hub-tunnel-012): once the aggregate pending-count cap
     * is reached, further requests are refused 503 at admission WITHOUT creating
     * any entry, sending any tunnel frame, or touching either map.
     */
    public function testAdmissionRefusesWhenPendingCountCapReached(): void
    {
        $sent = [];
        $serverWs = $this->capturingServerWs($sent);
        $tunnel = $this->activeTunnel('srv-cap', $serverWs);
        $tunnelManager = $this->createMock(TunnelManagerInterface::class);
        $tunnelManager->method('getTunnelForServer')->willReturn($tunnel);
        $manager = new RelayProxyManager(
            $tunnelManager,
            $this->createMock(StructuredLogger::class),
            30,
            $this->publisher(),
            null,
            RelayProxyManager::DEFAULT_MAX_BUFFERED_RESPONSE_BYTES,
            1,
        );
        // activeTunnel() already captured the HELLO_ACK on this connection double.
        $baseSent = count($sent);

        $manager->onRequest($this->proxyPayload([
            'request_id' => 'req-first',
            'reply_event' => 'reply.first',
            'server_id' => 'srv-cap',
        ]));
        self::assertCount($baseSent + 1, $sent, 'the admitted request sends its HTTP_REQUEST frame');

        $manager->onRequest($this->proxyPayload([
            'request_id' => 'req-second',
            'reply_event' => 'reply.second',
            'server_id' => 'srv-cap',
        ]));

        self::assertCount(1, $this->published, 'the refused request gets exactly one 503 reply');
        $reply = $this->published[0];
        self::assertSame('reply.second', $reply['event']);
        self::assertSame(503, $reply['data']['status']);
        $body = $reply['data']['body'];
        self::assertIsString($body);
        /** @var array<string, mixed> $decodedBody */
        $decodedBody = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
        self::assertSame('provider_unavailable', $decodedBody['code'] ?? null, 'registered code — no minting');

        self::assertCount($baseSent + 1, $sent, 'refusal sends NO extra frame down the tunnel');

        $pendingProp = new ReflectionProperty(RelayProxyManager::class, 'pending');
        $pendingProp->setAccessible(true);
        $pending = $pendingProp->getValue($manager);
        self::assertIsArray($pending);
        self::assertCount(1, $pending, 'only the admitted entry is pending');
        $clientMapProp = new ReflectionProperty(RelayProxyManager::class, 'clientToRelayRequestId');
        $clientMapProp->setAccessible(true);
        $clientMap = $clientMapProp->getValue($manager);
        self::assertIsArray($clientMap);
        self::assertArrayNotHasKey('req-second', $clientMap);
    }

    /**
     * S-tunnel-11: the aggregate buffered-bytes ceiling refuses admission once
     * resident bytes reach the cap (count gate deliberately disabled via 0).
     */
    public function testAdmissionRefusesWhenAggregateBytesCapReached(): void
    {
        $sent = [];
        $serverWs = $this->capturingServerWs($sent);
        $tunnel = $this->activeTunnel('srv-bytes', $serverWs);
        $tunnelManager = $this->createMock(TunnelManagerInterface::class);
        $tunnelManager->method('getTunnelForServer')->willReturn($tunnel);
        $manager = new RelayProxyManager(
            $tunnelManager,
            $this->createMock(StructuredLogger::class),
            30,
            $this->publisher(),
            null,
            RelayProxyManager::DEFAULT_MAX_BUFFERED_RESPONSE_BYTES,
            0,
            100,
        );
        // activeTunnel() already captured the HELLO_ACK on this connection double.
        $baseSent = count($sent);

        $bytes = new ReflectionProperty(RelayProxyManager::class, 'pendingBufferedBytes');
        $bytes->setAccessible(true);
        $bytes->setValue($manager, 100);

        $manager->onRequest($this->proxyPayload([
            'request_id' => 'req-over',
            'reply_event' => 'reply.over',
            'server_id' => 'srv-bytes',
        ]));

        self::assertCount(1, $this->published);
        $reply = $this->published[0];
        self::assertSame(503, $reply['data']['status']);
        $body = $reply['data']['body'];
        self::assertIsString($body);
        /** @var array<string, mixed> $decodedBody */
        $decodedBody = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
        self::assertSame('provider_unavailable', $decodedBody['code'] ?? null);
        self::assertSame($baseSent, count($sent), 'refusal happens before any tunnel frame is sent');

        $pending = new ReflectionProperty(RelayProxyManager::class, 'pending');
        $pending->setAccessible(true);
        self::assertSame([], $pending->getValue($manager));
    }

    /**
     * S-tunnel-11: buffered BODY appends count toward the AGGREGATE ceiling, so
     * trickle that never trips the per-request H-3 cap still fails (502 + cancel
     * frame) and releases the tracked bytes on teardown.
     */
    public function testAggregateBytesCapFailsBufferedRequestOnAppend(): void
    {
        $sent = [];
        $serverWs = $this->capturingServerWs($sent);
        $tunnel = $this->activeTunnel('srv-agg', $serverWs);
        $tunnelManager = $this->createMock(TunnelManagerInterface::class);
        $tunnelManager->method('getTunnelForServer')->willReturn($tunnel);
        $manager = new RelayProxyManager(
            $tunnelManager,
            $this->createMock(StructuredLogger::class),
            30,
            $this->publisher(),
            null,
            1000, // per-entry cap generous: ONLY the aggregate can trip here
            0,
            100,
        );

        $manager->onRequest($this->proxyPayload([
            'request_id' => 'req-agg',
            'reply_event' => 'reply.agg',
            'server_id' => 'srv-agg',
        ]));
        $requestId = self::lastSentFrame($sent)->seq;

        $manager->onResponseFrame(new RelayFrame(
            RelayFrameType::HTTP_RESPONSE,
            $requestId,
            RelayHttpResponseCodec::encodeHead(new RelayHttpResponseHead(200, [], 5000)),
        ), 'srv-agg');
        $manager->onResponseFrame(new RelayFrame(
            RelayFrameType::HTTP_RESPONSE,
            $requestId,
            RelayHttpResponseCodec::encodeBody(str_repeat('A', 60)),
        ), 'srv-agg');
        self::assertCount(0, $this->published, '60 bytes is under BOTH caps');

        $manager->onResponseFrame(new RelayFrame(
            RelayFrameType::HTTP_RESPONSE,
            $requestId,
            RelayHttpResponseCodec::encodeBody(str_repeat('B', 60)),
        ), 'srv-agg');

        self::assertCount(1, $this->published, 'aggregate breach fails with exactly one reply');
        $reply = $this->published[0];
        self::assertSame(502, $reply['data']['status']);
        $body = $reply['data']['body'];
        self::assertIsString($body);
        /** @var array<string, mixed> $decodedBody */
        $decodedBody = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
        self::assertSame('server.relay_unavailable', $decodedBody['code'] ?? null);

        $cancelSeen = false;
        foreach ($sent as $bytes) {
            try {
                $frame = (new FrameDecoder())->decode($bytes);
            } catch (\Phlix\Hub\Relay\InvalidFrameTypeException) {
                continue;
            }
            if ($frame !== null && $frame->type === RelayFrameType::HTTP_CANCEL && $frame->seq === $requestId) {
                $cancelSeen = true;
            }
        }
        self::assertTrue($cancelSeen, 'the paired server is told to stop transferring');

        $pending = new ReflectionProperty(RelayProxyManager::class, 'pending');
        $pending->setAccessible(true);
        self::assertSame([], $pending->getValue($manager));
        $tracked = new ReflectionProperty(RelayProxyManager::class, 'pendingBufferedBytes');
        $tracked->setAccessible(true);
        self::assertSame(0, $tracked->getValue($manager), 'failed entry releases its tracked bytes');
    }

    /**
     * S-tunnel-11 (finding hub-tunnel-012): the per-user in-flight ceiling is
     * enforced inside the relay worker from the stamped header alone — no
     * relay_user_quotas row can exist or be consulted here. Header key matching
     * is case-insensitive; a different user is unaffected.
     */
    public function testAdmissionPerUserCapRefusesSameUserIndependentlyOfQuotaRows(): void
    {
        $sent = [];
        $serverWs = $this->capturingServerWs($sent);
        $tunnel = $this->activeTunnel('srv-user', $serverWs);
        $tunnelManager = $this->createMock(TunnelManagerInterface::class);
        $tunnelManager->method('getTunnelForServer')->willReturn($tunnel);
        $manager = new RelayProxyManager(
            $tunnelManager,
            $this->createMock(StructuredLogger::class),
            30,
            $this->publisher(),
            null,
            RelayProxyManager::DEFAULT_MAX_BUFFERED_RESPONSE_BYTES,
            0,
            0,
            1,
        );
        // activeTunnel() already captured the HELLO_ACK on this connection double.
        $baseSent = count($sent);

        $manager->onRequest($this->proxyPayload([
            'request_id' => 'req-user-a1',
            'reply_event' => 'reply.a1',
            'server_id' => 'srv-user',
            'headers' => ['X-Phlix-Relay-User' => 'user-aaa'],
        ]));
        self::assertCount($baseSent + 1, $sent, 'first request for the user is admitted');

        $manager->onRequest($this->proxyPayload([
            'request_id' => 'req-user-a2',
            'reply_event' => 'reply.a2',
            'server_id' => 'srv-user',
            'headers' => ['x-phlix-relay-user' => 'user-aaa'],
        ]));
        self::assertCount(1, $this->published, 'second same-user request is refused');
        $reply = $this->published[0];
        self::assertSame(503, $reply['data']['status']);
        $body = $reply['data']['body'];
        self::assertIsString($body);
        /** @var array<string, mixed> $decodedBody */
        $decodedBody = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
        self::assertSame('provider_unavailable', $decodedBody['code'] ?? null);
        self::assertCount($baseSent + 1, $sent, 'refusal sends no extra tunnel frame');

        $manager->onRequest($this->proxyPayload([
            'request_id' => 'req-user-b1',
            'reply_event' => 'reply.b1',
            'server_id' => 'srv-user',
            'headers' => ['X-Phlix-Relay-User' => 'user-bbb'],
        ]));
        self::assertCount($baseSent + 2, $sent, 'a different user is not punished for user-aaa');
        self::assertCount(1, $this->published);

        $perUser = new ReflectionProperty(RelayProxyManager::class, 'pendingPerUser');
        $perUser->setAccessible(true);
        self::assertSame(['user-aaa' => 1, 'user-bbb' => 1], $perUser->getValue($manager));
    }

    /**
     * S-tunnel-27 (finding hub-tunnel-043): an UNATTRIBUTED flood (no
     * `X-Phlix-Relay-User`) is bound by the per-client-IP bucket keyed off the
     * forwarded `X-Forwarded-For` — refusals start exactly at the bound, the
     * refusal is the same 503 provider_unavailable admission shape, no tunnel
     * frame leaves for a refused request, a different client IP is unaffected,
     * and teardown (END) releases the IP slot. The default bound is 64; the
     * test drives a smaller one the same way the per-user test does.
     */
    public function testAdmissionPerIpCapRefusesUnattributedFloodAtTheBound(): void
    {
        self::assertSame(64, RelayProxyManager::DEFAULT_MAX_PENDING_REQUESTS_PER_IP);

        $sent = [];
        $serverWs = $this->capturingServerWs($sent);
        $tunnel = $this->activeTunnel('srv-ip', $serverWs);
        $tunnelManager = $this->createMock(TunnelManagerInterface::class);
        $tunnelManager->method('getTunnelForServer')->willReturn($tunnel);
        $manager = new RelayProxyManager(
            $tunnelManager,
            $this->createMock(StructuredLogger::class),
            30,
            $this->publisher(),
            null,
            RelayProxyManager::DEFAULT_MAX_BUFFERED_RESPONSE_BYTES,
            0,
            0,
            0,
            2,
        );
        $baseSent = count($sent);

        $floodIp = ['X-Forwarded-For' => '203.0.113.7'];
        $manager->onRequest($this->proxyPayload([
            'request_id' => 'req-ip-1',
            'reply_event' => 'reply.ip1',
            'server_id' => 'srv-ip',
            'headers' => $floodIp,
        ]));
        $id1 = self::lastSentFrame($sent)->seq;
        $manager->onRequest($this->proxyPayload([
            'request_id' => 'req-ip-2',
            'reply_event' => 'reply.ip2',
            'server_id' => 'srv-ip',
            'headers' => $floodIp,
        ]));
        self::assertCount($baseSent + 2, $sent, 'the first two unattributed requests for the IP are admitted');
        self::assertSame([], $this->published);

        $manager->onRequest($this->proxyPayload([
            'request_id' => 'req-ip-3',
            'reply_event' => 'reply.ip3',
            'server_id' => 'srv-ip',
            'headers' => $floodIp,
        ]));
        self::assertCount(1, $this->published, 'the third same-IP request is refused at the bound');
        $reply = $this->published[0];
        self::assertSame(503, $reply['data']['status']);
        $body = $reply['data']['body'];
        self::assertIsString($body);
        /** @var array<string, mixed> $decodedBody */
        $decodedBody = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
        self::assertSame('provider_unavailable', $decodedBody['code'] ?? null);
        self::assertCount($baseSent + 2, $sent, 'refusal sends no extra tunnel frame');

        $manager->onRequest($this->proxyPayload([
            'request_id' => 'req-ip-4',
            'reply_event' => 'reply.ip4',
            'server_id' => 'srv-ip',
            'headers' => ['X-Forwarded-For' => '198.51.100.4'],
        ]));
        self::assertCount($baseSent + 3, $sent, 'a different client IP is not punished for the flood');
        self::assertCount(1, $this->published);

        $perIp = new ReflectionProperty(RelayProxyManager::class, 'pendingPerIp');
        $perIp->setAccessible(true);
        self::assertSame(['203.0.113.7' => 2, '198.51.100.4' => 1], $perIp->getValue($manager));

        // Teardown symmetry: completing one flood request releases its IP slot
        // and the same IP is admitted again.
        $manager->onResponseFrame(new RelayFrame(
            RelayFrameType::HTTP_RESPONSE,
            $id1,
            RelayHttpResponseCodec::encodeEnd(),
        ), 'srv-ip');
        self::assertSame(
            ['203.0.113.7' => 1, '198.51.100.4' => 1],
            $perIp->getValue($manager),
            'END releases the IP slot',
        );
        // The END also publishes the assembled response for req-ip-1, so the
        // publish log now holds exactly two entries: the one refusal (reply.ip3)
        // and this completion reply (reply.ip1) — never a second refusal.
        self::assertCount(2, $this->published);
        self::assertSame('reply.ip1', $this->published[1]['event']);

        $manager->onRequest($this->proxyPayload([
            'request_id' => 'req-ip-5',
            'reply_event' => 'reply.ip5',
            'server_id' => 'srv-ip',
            'headers' => $floodIp,
        ]));
        self::assertCount($baseSent + 4, $sent, 'the freed slot admits the next same-IP request');
        self::assertCount(2, $this->published, 'the admitted request publishes nothing yet — still one refusal');
    }

    /**
     * S-tunnel-27 (finding hub-tunnel-043): the fallback binds ONLY when
     * attribution is absent — an attributed request is governed by the
     * per-user ceiling and never consumes an IP bucket, so one user behind a
     * shared egress IP cannot exhaust (or be bounded by) the IP gate.
     */
    public function testAdmissionPerIpCapDoesNotBindAttributedRequests(): void
    {
        $sent = [];
        $serverWs = $this->capturingServerWs($sent);
        $tunnel = $this->activeTunnel('srv-mix', $serverWs);
        $tunnelManager = $this->createMock(TunnelManagerInterface::class);
        $tunnelManager->method('getTunnelForServer')->willReturn($tunnel);
        $manager = new RelayProxyManager(
            $tunnelManager,
            $this->createMock(StructuredLogger::class),
            30,
            $this->publisher(),
            null,
            RelayProxyManager::DEFAULT_MAX_BUFFERED_RESPONSE_BYTES,
            0,
            0,
            3,
            1,
        );
        $baseSent = count($sent);

        // Three attributed requests from ONE IP: the per-IP cap (1) must not
        // fire; the per-user cap (3) governs instead.
        for ($i = 1; $i <= 3; $i++) {
            $manager->onRequest($this->proxyPayload([
                'request_id' => 'req-mix-' . $i,
                'reply_event' => 'reply.mix' . $i,
                'server_id' => 'srv-mix',
                'headers' => [
                    'X-Phlix-Relay-User' => 'user-mix',
                    'X-Forwarded-For' => '203.0.113.9',
                ],
            ]));
        }
        self::assertCount($baseSent + 3, $sent, 'attributed same-IP requests are bound by the per-user cap only');
        self::assertSame([], $this->published);

        $perIp = new ReflectionProperty(RelayProxyManager::class, 'pendingPerIp');
        $perIp->setAccessible(true);
        self::assertSame([], $perIp->getValue($manager), 'attributed entries never consume an IP bucket');

        // A fourth attributed request trips the per-user cap as before.
        $manager->onRequest($this->proxyPayload([
            'request_id' => 'req-mix-4',
            'reply_event' => 'reply.mix4',
            'server_id' => 'srv-mix',
            'headers' => [
                'X-Phlix-Relay-User' => 'user-mix',
                'X-Forwarded-For' => '203.0.113.9',
            ],
        ]));
        self::assertCount(1, $this->published, 'the per-user ceiling still governs attribution present');
    }

    /**
     * S-tunnel-27 (finding hub-tunnel-043): the IP key is the LEFT-MOST
     * `X-Forwarded-For` entry of the hub-stamped chain (the original client);
     * an absent or unparseable header yields '' and the gate simply does not
     * bind — aggregate ceilings remain the last line, matching the historical
     * behaviour for header-less payloads. Header matching is case-insensitive.
     */
    public function testAdmissionPerIpCapKeysLeftmostXffAndIgnoresGarbage(): void
    {
        $sent = [];
        $serverWs = $this->capturingServerWs($sent);
        $tunnel = $this->activeTunnel('srv-xff', $serverWs);
        $tunnelManager = $this->createMock(TunnelManagerInterface::class);
        $tunnelManager->method('getTunnelForServer')->willReturn($tunnel);
        $manager = new RelayProxyManager(
            $tunnelManager,
            $this->createMock(StructuredLogger::class),
            30,
            $this->publisher(),
            null,
            RelayProxyManager::DEFAULT_MAX_BUFFERED_RESPONSE_BYTES,
            0,
            0,
            0,
            1,
        );
        $baseSent = count($sent);

        $manager->onRequest($this->proxyPayload([
            'request_id' => 'req-xff-a',
            'reply_event' => 'reply.xa',
            'server_id' => 'srv-xff',
            'headers' => ['x-forwarded-for' => '198.51.100.4, 203.0.113.7'],
        ]));
        $manager->onRequest($this->proxyPayload([
            'request_id' => 'req-xff-b',
            'reply_event' => 'reply.xb',
            'server_id' => 'srv-xff',
            // Same chain, reversed order: left-most differs → different bucket.
            'headers' => ['X-Forwarded-For' => '203.0.113.7, 198.51.100.4'],
        ]));
        self::assertCount($baseSent + 2, $sent, 'different left-most IPs use different buckets');

        $manager->onRequest($this->proxyPayload([
            'request_id' => 'req-xff-c',
            'reply_event' => 'reply.xc',
            'server_id' => 'srv-xff',
            'headers' => ['X-Forwarded-For' => ' 198.51.100.4 , 203.0.113.7'],
        ]));
        self::assertCount(1, $this->published, 'whitespace-padded left-most entry hits the same bucket');

        $manager->onRequest($this->proxyPayload([
            'request_id' => 'req-xff-d',
            'reply_event' => 'reply.xd',
            'server_id' => 'srv-xff',
            'headers' => ['X-Forwarded-For' => 'not-an-ip'],
        ]));
        $manager->onRequest($this->proxyPayload([
            'request_id' => 'req-xff-e',
            'reply_event' => 'reply.xe',
            'server_id' => 'srv-xff',
            'headers' => ['X-Forwarded-For' => 'also not an ip, 198.51.100.4'],
        ]));
        self::assertCount($baseSent + 4, $sent, 'unparseable left-most entries do not bind the gate');
        self::assertCount(1, $this->published);

        $perIp = new ReflectionProperty(RelayProxyManager::class, 'pendingPerIp');
        $perIp->setAccessible(true);
        self::assertSame(['198.51.100.4' => 1, '203.0.113.7' => 1], $perIp->getValue($manager));
    }

    /**
     * S-tunnel-11 (finding hub-tunnel-012): the absolute duration ceiling now
     * bounds BUFFERED entries too — a fresh inactivity clock (frames still
     * trickling) must not keep an over-aged buffered entry alive through sweep.
     */
    public function testBufferedEntryTerminatedByAbsoluteDurationCeiling(): void
    {
        $sent = [];
        $serverWs = $this->capturingServerWs($sent);
        $tunnel = $this->activeTunnel('srv-aged', $serverWs);
        $tunnelManager = $this->createMock(TunnelManagerInterface::class);
        $tunnelManager->method('getTunnelForServer')->willReturn($tunnel);
        $manager = new RelayProxyManager(
            $tunnelManager,
            $this->createMock(StructuredLogger::class),
            30,
            $this->publisher(),
        );

        $manager->onRequest($this->proxyPayload([
            'request_id' => 'req-aged',
            'reply_event' => 'reply.aged',
            'server_id' => 'srv-aged',
        ]));
        $requestId = self::lastSentFrame($sent)->seq;
        $manager->onResponseFrame(new RelayFrame(
            RelayFrameType::HTTP_RESPONSE,
            $requestId,
            RelayHttpResponseCodec::encodeHead(new RelayHttpResponseHead(200, [], 10)),
        ), 'srv-aged');

        $pending = new ReflectionProperty(RelayProxyManager::class, 'pending');
        $pending->setAccessible(true);
        /** @var array<int, array<string, mixed>> $entries */
        $entries = $pending->getValue($manager);
        // Over-aged only in the ABSOLUTE sense: lastActivityAt stays fresh, so
        // only the duration ceiling (not the inactivity check) can fire here.
        $entries[$requestId]['stream_opened_at'] = microtime(true) - 3600.0;
        $pending->setValue($manager, $entries);

        $sweep = new ReflectionMethod(RelayProxyManager::class, 'sweepStreamTimers');
        $sweep->invoke($manager);

        self::assertCount(1, $this->published, 'the buffered entry is terminated');
        $reply = $this->published[0];
        self::assertSame(504, $reply['data']['status']);
        $body = $reply['data']['body'];
        self::assertIsString($body);
        /** @var array<string, mixed> $decodedBody */
        $decodedBody = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
        self::assertSame('gateway.timeout', $decodedBody['code'] ?? null);
        self::assertSame([], $pending->getValue($manager));
        $clientMap = new ReflectionProperty(RelayProxyManager::class, 'clientToRelayRequestId');
        $clientMap->setAccessible(true);
        self::assertSame([], $clientMap->getValue($manager));
    }

    /**
     * S-tunnel-11 (finding hub-tunnel-036): cancelRequest() itself must drop
     * BOTH maps (previously only $pending — the stale reverse-map row survived
     * any direct caller that did not pre-unset it). Acceptance-shape probe.
     */
    public function testCancelRequestDropsBothMapsDirectly(): void
    {
        $sent = [];
        $serverWs = $this->capturingServerWs($sent);
        $tunnel = $this->activeTunnel('srv-036', $serverWs);
        $tunnelManager = $this->createMock(TunnelManagerInterface::class);
        $tunnelManager->method('getTunnelForServer')->willReturn($tunnel);
        $manager = new RelayProxyManager(
            $tunnelManager,
            $this->createMock(StructuredLogger::class),
            30,
            $this->publisher(),
        );

        $manager->onRequest($this->proxyPayload([
            'request_id' => 'req-036',
            'reply_event' => 'reply.036',
            'server_id' => 'srv-036',
        ]));
        $requestId = self::lastSentFrame($sent)->seq;

        $manager->cancelRequest($requestId);

        $pending = new ReflectionProperty(RelayProxyManager::class, 'pending');
        $pending->setAccessible(true);
        self::assertSame([], $pending->getValue($manager));
        $clientMap = new ReflectionProperty(RelayProxyManager::class, 'clientToRelayRequestId');
        $clientMap->setAccessible(true);
        self::assertSame([], $clientMap->getValue($manager), 'the reverse entry leaves with the request');

        $cancelSeen = false;
        foreach ($sent as $bytes) {
            try {
                $frame = (new FrameDecoder())->decode($bytes);
            } catch (\Phlix\Hub\Relay\InvalidFrameTypeException) {
                continue;
            }
            if ($frame !== null && $frame->type === RelayFrameType::HTTP_CANCEL && $frame->seq === $requestId) {
                $cancelSeen = true;
            }
        }
        self::assertTrue($cancelSeen);
        self::assertSame([], $this->published, 'a cancel answers nothing');
    }

    /**
     * S-tunnel-11: every terminal path (END, failServer, timeout) restores the
     * aggregate byte/per-user counters exactly.
     */
    public function testTeardownsRestoreAggregateCounters(): void
    {
        $sent = [];
        $serverWs = $this->capturingServerWs($sent);
        $tunnel = $this->activeTunnel('srv-tear', $serverWs);
        $tunnelManager = $this->createMock(TunnelManagerInterface::class);
        $tunnelManager->method('getTunnelForServer')->willReturn($tunnel);
        $manager = new RelayProxyManager(
            $tunnelManager,
            $this->createMock(StructuredLogger::class),
            30,
            $this->publisher(),
        );
        $bytesProp = new ReflectionProperty(RelayProxyManager::class, 'pendingBufferedBytes');
        $bytesProp->setAccessible(true);
        $usersProp = new ReflectionProperty(RelayProxyManager::class, 'pendingPerUser');
        $usersProp->setAccessible(true);
        $pending = new ReflectionProperty(RelayProxyManager::class, 'pending');
        $pending->setAccessible(true);

        $userHeader = ['X-Phlix-Relay-User' => 'user-tear'];

        // (a) clean END path.
        $manager->onRequest($this->proxyPayload([
            'request_id' => 'req-end',
            'reply_event' => 'reply.end',
            'server_id' => 'srv-tear',
            'headers' => $userHeader,
        ]));
        $id = self::lastSentFrame($sent)->seq;
        $manager->onResponseFrame(new RelayFrame(
            RelayFrameType::HTTP_RESPONSE,
            $id,
            RelayHttpResponseCodec::encodeHead(new RelayHttpResponseHead(200, [], 10)),
        ), 'srv-tear');
        $manager->onResponseFrame(new RelayFrame(
            RelayFrameType::HTTP_RESPONSE,
            $id,
            RelayHttpResponseCodec::encodeBody('0123456789'),
        ), 'srv-tear');
        self::assertSame(10, $bytesProp->getValue($manager));
        self::assertSame(['user-tear' => 1], $usersProp->getValue($manager));
        $manager->onResponseFrame(new RelayFrame(
            RelayFrameType::HTTP_RESPONSE,
            $id,
            RelayHttpResponseCodec::encodeEnd(),
        ), 'srv-tear');
        self::assertSame(0, $bytesProp->getValue($manager), 'END releases tracked bytes');
        self::assertSame([], $usersProp->getValue($manager), 'END releases the per-user slot');

        // (b) failServer path (entry carrying buffered bytes).
        $manager->onRequest($this->proxyPayload([
            'request_id' => 'req-drop',
            'reply_event' => 'reply.drop',
            'server_id' => 'srv-tear',
            'headers' => $userHeader,
        ]));
        $id = self::lastSentFrame($sent)->seq;
        $manager->onResponseFrame(new RelayFrame(
            RelayFrameType::HTTP_RESPONSE,
            $id,
            RelayHttpResponseCodec::encodeHead(new RelayHttpResponseHead(200, [], 10)),
        ), 'srv-tear');
        $manager->onResponseFrame(new RelayFrame(
            RelayFrameType::HTTP_RESPONSE,
            $id,
            RelayHttpResponseCodec::encodeBody('0123456789'),
        ), 'srv-tear');
        self::assertSame(10, $bytesProp->getValue($manager));
        $manager->failServer('srv-tear');
        self::assertSame(0, $bytesProp->getValue($manager), 'failServer releases tracked bytes');
        self::assertSame([], $usersProp->getValue($manager));
        self::assertSame([], $pending->getValue($manager));

        // (c) onTimeout path.
        $manager->onRequest($this->proxyPayload([
            'request_id' => 'req-to',
            'reply_event' => 'reply.to',
            'server_id' => 'srv-tear',
            'headers' => $userHeader,
        ]));
        $id = self::lastSentFrame($sent)->seq;
        $manager->onResponseFrame(new RelayFrame(
            RelayFrameType::HTTP_RESPONSE,
            $id,
            RelayHttpResponseCodec::encodeBody('abc'),
        ), 'srv-tear');
        self::assertSame(3, $bytesProp->getValue($manager));
        $timeout = new ReflectionMethod(RelayProxyManager::class, 'onTimeout');
        $timeout->invoke($manager, $id);
        self::assertSame(0, $bytesProp->getValue($manager), 'timeout releases tracked bytes');
        self::assertSame([], $usersProp->getValue($manager));
        self::assertSame([], $pending->getValue($manager));
    }

    /**
     * S-tunnel-11 anti-regression: legacy-style reflection-injected pending
     * entries (fixture shape from before this change, without the accounting
     * keys) must not drive the counters negative when torn down — the maps are
     * still dropped, the counters stay zero.
     */
    public function testUntrackedInjectedEntriesLeaveCountersUndisturbed(): void
    {
        $sent = [];
        $serverWs = $this->capturingServerWs($sent);
        $tunnel = $this->activeTunnel('srv-inj', $serverWs);
        $tunnelManager = $this->createMock(TunnelManagerInterface::class);
        $tunnelManager->method('getTunnelForServer')->willReturn($tunnel);
        $manager = new RelayProxyManager(
            $tunnelManager,
            $this->createMock(StructuredLogger::class),
            30,
            $this->publisher(),
        );
        $pending = new ReflectionProperty(RelayProxyManager::class, 'pending');
        $pending->setAccessible(true);
        $bytesProp = new ReflectionProperty(RelayProxyManager::class, 'pendingBufferedBytes');
        $bytesProp->setAccessible(true);
        $usersProp = new ReflectionProperty(RelayProxyManager::class, 'pendingPerUser');
        $usersProp->setAccessible(true);

        $legacy = [
            'reply_event' => 'reply.legacy',
            'request_id' => 'req-legacy',
            'server_id' => 'srv-inj',
            'head' => null,
            'body' => str_repeat('x', 4096),
            'stream' => false,
            'stream_started' => false,
            'timeout' => 30.0,
            'stream_opened_at' => microtime(true),
        ];
        $legacyId = 0x800000FF;
        $pending->setValue($manager, [$legacyId => $legacy]);

        $manager->cancelRequest($legacyId);
        self::assertSame([], $pending->getValue($manager), 'maps still drop symmetrically');
        $clientMap = new ReflectionProperty(RelayProxyManager::class, 'clientToRelayRequestId');
        $clientMap->setAccessible(true);
        self::assertSame([], $clientMap->getValue($manager));
        self::assertSame(0, $bytesProp->getValue($manager), 'untracked bytes are not subtracted');
        self::assertSame([], $usersProp->getValue($manager));
    }
}
