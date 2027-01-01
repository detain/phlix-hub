<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Federation;

use Phlix\Hub\Federation\FederationFrameHandler;
use Phlix\Hub\Federation\FederationHandshake;
use Phlix\Hub\Federation\FederationHubRepository;
use Phlix\Hub\Federation\FederationLibraryShareRepository;
use Phlix\Hub\Federation\FederationSessionManager;
use Phlix\Hub\Federation\FederationConnectionManager;
use Phlix\Hub\Hub\Ed25519KeyManager;
use Phlix\Hub\Relay\FrameDecoder;
use Phlix\Hub\Common\Logger\AuditLogger;
use Phlix\Hub\Common\Logger\LoggerFactory;
use Phlix\Hub\Tests\Support\FederationFrameAssertions;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Workerman\Connection\ConnectionInterface;

/**
 * Unit tests for {@see FederationFrameHandler}.
 *
 * H-4: the handshake is a mutual Ed25519 proof-of-key ceremony. These tests
 * run it on REAL sodium keypairs (throwaway temp key files) so the wire
 * canonicals, signatures and the verified-channel gate are exercised exactly
 * as production executes them.
 *
 * @package Phlix\Hub\Tests\Unit\Federation
 */
final class FederationFrameHandlerTest extends TestCase
{
    use FederationFrameAssertions;

    private FederationConnectionManager $realConnMgr;

    private ?string $loggerTmp = null;

    private ?string $keyDir = null;

    private Ed25519KeyManager $masterKeyManager;

    /**
     * spl_object_id(ConnectionInterface mock) => list<string> of sent frames.
     *
     * @var array<int, list<string>>
     */
    private array $sentFrames = [];

    /**
     * close() call count per recording connection (spl_object_id keyed).
     *
     * @var array<int, int>
     */
    private array $closeCounts = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        // FederationConnectionManager is final, so we use a real instance
        $this->realConnMgr = new FederationConnectionManager();
        $this->sentFrames = [];

        // The mismatch/zombie/dataframe paths log via LoggerFactory::get(RELAY);
        // unit context has no config path — seed one pointing at a REAL file so
        // the hub-once-069 drop announcements can be read back.
        $this->loggerTmp = sys_get_temp_dir() . '/phlix-hub-fed-frame-' . bin2hex(random_bytes(6));
        mkdir($this->loggerTmp, 0700, true);
        file_put_contents(
            $this->loggerTmp . '/logger.php',
            "<?php return ['default' => 'mem', 'handlers' => ['mem' => "
            . "['type' => 'stream', 'path' => '" . $this->loggerTmp . "/capture.log', 'level' => 'debug']]];",
        );
        LoggerFactory::reset();
        LoggerFactory::init($this->loggerTmp . '/logger.php');

        // Real (temporary) master keypair so HELLO_ACK signing is genuine.
        $this->keyDir = sys_get_temp_dir() . '/phlix-hub-fed-keys-' . bin2hex(random_bytes(6));
        mkdir($this->keyDir, 0700, true);
        $this->masterKeyManager = new Ed25519KeyManager($this->keyDir . '/master-ed25519.pem');
    }

    #[\Override]
    protected function tearDown(): void
    {
        LoggerFactory::reset();
        if ($this->loggerTmp !== null && is_file($this->loggerTmp . '/logger.php')) {
            unlink($this->loggerTmp . '/logger.php');
            if (is_file($this->loggerTmp . '/capture.log')) {
                unlink($this->loggerTmp . '/capture.log');
            }
            rmdir($this->loggerTmp);
        }
        $this->loggerTmp = null;
        if ($this->keyDir !== null) {
            foreach (glob($this->keyDir . '/*') ?: [] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            @rmdir($this->keyDir);
        }
        $this->keyDir = null;
        parent::tearDown();
    }

    private function handler(
        ?FederationHubRepository $hubRepo = null,
        ?FederationSessionManager $sessions = null,
        ?FederationLibraryShareRepository $libraryShares = null,
        ?AuditLogger $audit = null,
        ?Ed25519KeyManager $keyManager = null,
    ): FederationFrameHandler {
        return new FederationFrameHandler(
            $hubRepo ?? $this->createMock(FederationHubRepository::class),
            $sessions ?? $this->createMock(FederationSessionManager::class),
            $libraryShares ?? $this->createMock(FederationLibraryShareRepository::class),
            $this->realConnMgr,
            $audit ?? $this->createMock(AuditLogger::class),
            $keyManager ?? $this->masterKeyManager,
        );
    }

    // -------------------------------------------------------- handleTextFrame

    public function testHandleTextFrameRejectsInvalidJson(): void
    {
        $handler = $this->handler();
        $result = $handler->handleTextFrame('hub-1', 'not valid json {', $this->recordingConnection());

        self::assertSame('Invalid JSON payload', $result);
    }

    public function testHandleTextFrameRejectsNonArrayPayload(): void
    {
        $handler = $this->handler();
        $result = $handler->handleTextFrame('hub-1', '"just a string"', $this->recordingConnection());

        self::assertSame('Invalid frame payload', $result);
    }

    public function testHandleTextFrameRejectsMissingType(): void
    {
        $handler = $this->handler();
        $result = $handler->handleTextFrame('hub-1', '{"foo":"bar"}', $this->recordingConnection());

        self::assertSame('Missing frame type', $result);
    }

    public function testHandleTextFrameAcceptsUnknownTypeAsNoOp(): void
    {
        $hubRepo = $this->createMock(FederationHubRepository::class);
        $hubRepo->expects(self::never())->method('getPeerByPublicKey');

        $handler = $this->handler($hubRepo);
        $result = $handler->handleTextFrame('hub-1', '{"type":"unknown_type"}', $this->recordingConnection());

        self::assertNull($result);
    }

    public function testHandleTextFrameHubHelloRejectsEmptyPublicKey(): void
    {
        $handler = $this->handler();
        $result = $handler->handleTextFrame(
            'hub-1',
            '{"type":"hub_hello","public_key":""}',
            $this->recordingConnection(),
        );

        self::assertSame('Invalid peer key', $result);
    }

    public function testHandleTextFrameHubHelloRejectsUnknownPeer(): void
    {
        $hubRepo = $this->createMock(FederationHubRepository::class);
        $hubRepo->method('getPeerByPublicKey')->willReturn(null);

        $handler = $this->handler($hubRepo);
        $result = $handler->handleTextFrame(
            'hub-1',
            '{"type":"hub_hello","public_key":"unknown_key"}',
            $this->recordingConnection(),
        );

        self::assertSame('Invalid peer key', $result);
    }

    /**
     * C-1(2) regression: a peer whose row is 'connected' (stale row after a
     * crash without onClose) or 'disconnected' (clean drop / reap) MUST be
     * accepted on re-HELLO. The old gate required 'pending', which the first
     * HELLO consumed forever — every reconnect was rejected permanently.
     *
     * H-4: acceptance at HELLO now means only "signed ACK sent" — shares,
     * the session row and the connect-audit are deferred to HELLO_AUTH
     * (S-tunnel-05 made the HELLO leg fully stateless).
     */
    public function testHubHelloAcceptsConnectedPeerReHello(): void
    {
        $this->expectHelloAcceptedWithPeerStatus('connected');
    }

    public function testHubHelloAcceptsDisconnectedPeerReHello(): void
    {
        $this->expectHelloAcceptedWithPeerStatus('disconnected');
    }

    public function testHubHelloAcceptsPendingPeer(): void
    {
        $this->expectHelloAcceptedWithPeerStatus('pending');
    }

    public function testHubHelloRejectsSuspendedPeer(): void
    {
        $hubRepo = $this->createMock(FederationHubRepository::class);
        $hubRepo->method('getPeerByPublicKey')->willReturn($this->peerRow('suspended'));
        $hubRepo->expects(self::never())->method('updatePeerStatus');
        $hubRepo->expects(self::never())->method('setPeerLeafHubId');
        $sessions = $this->createMock(FederationSessionManager::class);
        $sessions->expects(self::never())->method('registerSession');

        $handler = $this->handler($hubRepo, $sessions);
        $result = $handler->handleTextFrame('leaf-hub-1', $this->helloJson(), $this->recordingConnection());

        self::assertSame('Peer suspended', $result);
    }

    /**
     * L-6 regression: HELLO arriving before the connection is registered
     * must reject (no ACK-less orphan) and must NOT register a session.
     * Under S-tunnel-05 the HELLO never registers a session on ANY path —
     * the row write lives behind the verified AUTH leg — so this guard now
     * pins the pre-S-tunnel-05 orphan hazard doubly.
     */
    public function testHubHelloRejectsWhenConnectionNotRegistered(): void
    {
        $hubRepo = $this->createMock(FederationHubRepository::class);
        $hubRepo->method('getPeerByPublicKey')->willReturn($this->peerRow('pending'));
        $hubRepo->expects(self::never())->method('updatePeerStatus');
        $sessions = $this->createMock(FederationSessionManager::class);
        $sessions->expects(self::never())->method('registerSession');

        // No addConnection() on realConnMgr → getConnection() is null.
        $handler = $this->handler($hubRepo, $sessions);
        $result = $handler->handleTextFrame('hub-unknown', $this->helloJson(), $this->recordingConnection());

        self::assertSame('Connection not registered', $result);
    }

    /**
     * S-tunnel-05 regression (supersedes the C-1(3) HELLO-binding pin): an
     * unbound peer's HELLO must persist NOTHING. `hub_hello` is an unsigned
     * claim — leaf_hub_id binding, the session row and the peer-status write
     * all wait for the verified `hub_hello_auth` leg (see
     * testHelloAuthBindsLeafHubIdFromSignedPayloadWhenUnbound).
     */
    public function testHubHelloPersistsNothingForUnboundPeer(): void
    {
        $hubRepo = $this->createMock(FederationHubRepository::class);
        $hubRepo->method('getPeerByPublicKey')->willReturn($this->peerRow('pending', ''));
        $hubRepo->expects(self::never())->method('setPeerLeafHubId');
        $hubRepo->expects(self::never())->method('updatePeerStatus');

        $sessions = $this->createMock(FederationSessionManager::class);
        $sessions->expects(self::never())->method('registerSession');

        $audit = $this->createMock(AuditLogger::class);
        $audit->expects(self::never())->method('logHubConnect');
        $audit->expects(self::never())->method('logFailedAuth');

        $conn = $this->recordingConnection();
        $this->realConnMgr->addConnection('leaf-hub-1', $conn);

        $handler = $this->handler($hubRepo, $sessions, audit: $audit);
        $result = $handler->handleTextFrame('leaf-hub-1', $this->helloJson(), $conn);

        self::assertNull($result, 'The HELLO still answers with an ACK...');
        self::assertNotEmpty($this->textFramesOf($conn), '...but the ceremony itself writes no state');
    }

    /**
     * C-1(3) / L-6 regression: once bound, a HELLO reporting a DIFFERENT
     * hub_id is a key/identity confusion — refuse loudly.
     */
    public function testHubHelloRejectsMismatchedHubIdAfterBinding(): void
    {
        $hubRepo = $this->createMock(FederationHubRepository::class);
        $hubRepo->method('getPeerByPublicKey')->willReturn($this->peerRow('pending', 'leaf-hub-1'));
        $hubRepo->expects(self::never())->method('setPeerLeafHubId');
        $hubRepo->expects(self::never())->method('updatePeerStatus');
        $sessions = $this->createMock(FederationSessionManager::class);
        $sessions->expects(self::never())->method('registerSession');

        $handler = $this->handler($hubRepo, $sessions);
        $result = $handler->handleTextFrame(
            'leaf-hub-1',
            '{"type":"hub_hello","public_key":"valid_key","hub_id":"OTHER-hub","hub_name":"L"}',
            $this->recordingConnection(),
        );

        self::assertSame('Peer hub_id mismatch', $result);
    }

    /**
     * @return array<string, mixed>
     */
    private function peerRow(string $status, string $leafHubId = 'leaf-hub-1'): array
    {
        return [
            'id' => 'peer-1',
            'name' => 'Test Peer',
            'url' => 'https://peer.example.com',
            'status' => $status,
            'leaf_hub_id' => $leafHubId,
            'public_key' => 'valid_key',
        ];
    }

    private function helloJson(): string
    {
        return '{"type":"hub_hello","public_key":"valid_key","hub_id":"leaf-hub-1","hub_name":"Leaf"}';
    }

    // ------------------------------------------ recording-connection plumbing

    /**
     * Connection mock that records every send() into $this->sentFrames.
     */
    private function recordingConnection(): ConnectionInterface
    {
        $conn = $this->createMock(ConnectionInterface::class);
        $id = spl_object_id($conn);
        $this->sentFrames[$id] = [];
        $this->closeCounts[$id] = 0;
        $conn->method('send')->willReturnCallback(
            function (string $data) use ($id): void {
                $this->sentFrames[$id][] = $data;
            },
        );
        $conn->method('close')->willReturnCallback(
            function () use ($id): void {
                $this->closeCounts[$id]++;
            },
        );

        return $conn;
    }

    /** How many times the given recording connection was closed. */
    private function closeCountOf(ConnectionInterface $conn): int
    {
        return $this->closeCounts[spl_object_id($conn)] ?? 0;
    }

    /**
     * @return list<string>
     */
    private function textFramesOf(ConnectionInterface $conn): array
    {
        return array_values(array_filter(
            $this->sentFrames[spl_object_id($conn)] ?? [],
            static fn (string $f): bool => str_starts_with($f, '{'),
        ));
    }

    /**
     * @return list<string>
     */
    private function binaryFramesOf(ConnectionInterface $conn): array
    {
        return array_values(array_filter(
            $this->sentFrames[spl_object_id($conn)] ?? [],
            static fn (string $f): bool => !str_starts_with($f, '{'),
        ));
    }

    /**
     * Last HELLO_ACK JSON the connection received, decoded.
     *
     * @return array<string, mixed>
     */
    private function lastAckOf(ConnectionInterface $conn): array
    {
        foreach (array_reverse($this->textFramesOf($conn)) as $frame) {
            if (str_contains($frame, 'hub_hello_ack')) {
                /** @var array<string, mixed> $decoded */
                $decoded = json_decode($frame, true, 4, JSON_THROW_ON_ERROR);
                return $decoded;
            }
        }
        self::fail('No HELLO_ACK frame was sent on this connection');
    }

    private function expectHelloAcceptedWithPeerStatus(string $status): void
    {
        $hubRepo = $this->createMock(FederationHubRepository::class);
        $hubRepo->method('getPeerByPublicKey')->willReturn($this->peerRow($status));
        $hubRepo->method('getHubConfig')->willReturn(['id' => 'master-hub-1']);
        // S-tunnel-05: the HELLO leg writes NOTHING — no peer-status row, no
        // binding (the harness row is already bound: 'leaf-hub-1').
        $hubRepo->expects(self::never())->method('updatePeerStatus');
        $hubRepo->expects(self::never())->method('setPeerLeafHubId');

        $sessions = $this->createMock(FederationSessionManager::class);
        $sessions->expects(self::never())->method('registerSession');
        $sessions->expects(self::once())->method('beginHandshake');

        $shares = $this->createMock(FederationLibraryShareRepository::class);
        $shares->expects(self::never())->method('getActiveOutgoingSharesForPeer');

        $audit = $this->createMock(AuditLogger::class);
        $audit->expects(self::never())->method('logHubConnect');

        $conn = $this->recordingConnection();
        $this->realConnMgr->addConnection('leaf-hub-1', $conn);

        $handler = $this->handler($hubRepo, $sessions, $shares, $audit);
        $result = $handler->handleTextFrame('leaf-hub-1', $this->helloJson(), $conn);

        self::assertNull($result, "HELLO from a '{$status}' peer must be accepted");

        $ack = $this->lastAckOf($conn);
        // S-tunnel-05: session_id is now a pure in-memory ceremony handle
        // (minted per HELLO), not a federation_sessions row id — pin shape,
        // not a canned literal.
        self::assertIsString($ack['session_id'] ?? null);
        self::assertNotSame('', $ack['session_id'], 'ACK must carry a ceremony session id');
        self::assertSame('master-hub-1', $ack['master_hub_id']);
        self::assertIsString($ack['nonce'] ?? null);
        self::assertNotSame('', $ack['nonce'], 'ACK must carry the fresh handshake nonce');
        self::assertIsString($ack['signature'] ?? null);
        self::assertNotSame('', $ack['signature'], 'ACK must carry the master signature (H-4)');

        // The ACK signature must verify against THIS hub's registered key.
        $masterPub = $this->masterKeyManager->getOrCreateKeyPair()['public'];
        self::assertTrue(FederationHandshake::verify(
            FederationHandshake::helloAckCanonical(
                self::frameStringField($ack, 'session_id'),
                'master-hub-1',
                self::frameStringField($ack, 'nonce'),
            ),
            self::frameStringField($ack, 'signature'),
            base64_encode($masterPub),
        ));

        self::assertFalse(
            $this->realConnMgr->isVerified('leaf-hub-1'),
            'HELLO alone must not verify the channel (H-4)',
        );
        self::assertSame([], $this->binaryFramesOf($conn), 'Nothing binary may be pushed before HELLO_AUTH');
    }

    // ------------------------------------------------- H-4 HELLO_AUTH ceremony

    /**
     * Session-mock backing store replicating beginHandshake/consumeHandshake
     * semantics (consume is single-use, exactly like the real manager).
     *
     * @param array<string, array{peer_id:string,nonce:string}> $pending
     * @return \PHPUnit\Framework\MockObject\MockObject&FederationSessionManager the declared
     *         native type alone hides the mock API (method()/expects()); the
     *         intersection states exactly what createMock() returns at :461
     */
    private function sessionWithHandshakeState(array &$pending): FederationSessionManager
    {
        $sessions = $this->createMock(FederationSessionManager::class);
        $sessions->method('registerSession')->willReturnCallback(
            static function (string $peerId) use (&$pending): string {
                foreach ($pending as $sid => $entry) {
                    if ($entry['peer_id'] === $peerId) {
                        unset($pending[$sid]); // abandonHandshakesForPeer
                    }
                }
                return 'sess-' . $peerId;
            },
        );
        $sessions->method('beginHandshake')->willReturnCallback(
            static function (string $sid, string $pid, string $nonce) use (&$pending): void {
                foreach ($pending as $existingSid => $entry) {
                    if ($entry['peer_id'] === $pid) {
                        unset($pending[$existingSid]);
                    }
                }
                $pending[$sid] = ['peer_id' => $pid, 'nonce' => $nonce];
            },
        );
        $sessions->method('consumeHandshake')->willReturnCallback(
            static function (string $sid) use (&$pending): ?array {
                $entry = $pending[$sid] ?? null;
                unset($pending[$sid]); // single-use burn (replay-proof)
                return $entry;
            },
        );

        return $sessions;
    }

    /**
     * @param array<string, mixed>                              $peer
     * @param array<string, array{peer_id:string,nonce:string}> $pending
     */
    private function handlerForPeer(
        array $peer,
        array &$pending,
        ?FederationLibraryShareRepository $shares = null,
        ?AuditLogger $audit = null,
    ): FederationFrameHandler {
        $hubRepo = $this->createMock(FederationHubRepository::class);
        $hubRepo->method('getPeerByPublicKey')->willReturn($peer);
        $hubRepo->method('getPeerById')->willReturn($peer);
        $hubRepo->method('getHubConfig')->willReturn(['id' => 'master-hub-1']);
        $hubRepo->method('setPeerLeafHubId');
        $hubRepo->method('updatePeerStatus');

        return $this->handler(
            $hubRepo,
            $this->sessionWithHandshakeState($pending),
            $shares,
            $audit,
        );
    }

    /**
     * @param array<string, mixed> $peer
     */
    private function helloText(array $peer): string
    {
        return json_encode([
            'type' => 'hub_hello',
            'public_key' => $peer['public_key'],
            'hub_id' => $peer['leaf_hub_id'],
            'hub_name' => 'Leaf',
        ], JSON_THROW_ON_ERROR);
    }

    /**
     * A HELLO_AUTH text frame signed by $secret64 over the canonical string.
     */
    private function helloAuthJson(string $sessionId, string $nonce, string $leafHubId, string $secret64): string
    {
        return json_encode([
            'type' => 'hub_hello_auth',
            'leaf_hub_id' => $leafHubId,
            'session_id' => $sessionId,
            'signature' => FederationHandshake::sign(
                FederationHandshake::helloAuthCanonical($sessionId, $nonce, $leafHubId),
                $secret64,
            ),
        ], JSON_THROW_ON_ERROR);
    }

    /**
     * Peer row whose registered public key is $publicKey32 (raw), encoded b64
     * exactly as an operator would store it.
     *
     * @return array<string, mixed>
     */
    private function ceremonyPeer(string $publicKey32): array
    {
        return [
            'id' => 'peer-1',
            'name' => 'Test Peer',
            'url' => 'https://peer.example.com',
            'status' => 'pending',
            'leaf_hub_id' => 'leaf-hub-1',
            'public_key' => base64_encode($publicKey32),
        ];
    }

    /**
     * Full happy-path ceremony on REAL keys: HELLO → signed ACK → HELLO_AUTH →
     * channel VERIFIED, deferred share push fires, connect audited true.
     */
    public function testCeremonyHappyPathVerifiesChannelAndPushesShares(): void
    {
        $leafKp = sodium_crypto_sign_keypair();
        $peer = $this->ceremonyPeer(sodium_crypto_sign_publickey($leafKp));

        /** @var array<string, array{peer_id:string,nonce:string}> $pending */
        $pending = [];

        $shares = $this->createMock(FederationLibraryShareRepository::class);
        $shares->expects(self::once())->method('getActiveOutgoingSharesForPeer')->with('peer-1')->willReturn([[
            'id' => 'share-1',
            'peer_id' => 'LOCAL-MASTER-ROW-ID',
            'library_id' => 'lib-1',
            'library_name' => 'Movies',
            'permission' => 'read',
            'status' => 'active',
        ]]);

        $audit = $this->createMock(AuditLogger::class);
        $audit->expects(self::once())->method('logHubConnect')
            ->with('peer-1', 'Test Peer', 'https://peer.example.com', true);
        $audit->expects(self::never())->method('logFailedAuth');

        $conn = $this->recordingConnection();
        $this->realConnMgr->addConnection('leaf-hub-1', $conn);

        $handler = $this->handlerForPeer($peer, $pending, $shares, $audit);

        // Leg 1: HELLO — accepted, but NOTHING sensitive happens yet.
        self::assertNull($handler->handleTextFrame('leaf-hub-1', $this->helloText($peer), $conn));
        self::assertFalse($this->realConnMgr->isVerified('leaf-hub-1'));
        self::assertSame([], $this->binaryFramesOf($conn));

        // Leg 2: HELLO_AUTH with the registered key — the full flip.
        $ack = $this->lastAckOf($conn);
        $auth = $this->helloAuthJson(
            self::frameStringField($ack, 'session_id'),
            self::frameStringField($ack, 'nonce'),
            'leaf-hub-1',
            sodium_crypto_sign_secretkey($leafKp),
        );
        self::assertNull($handler->handleTextFrame('leaf-hub-1', $auth, $conn));

        self::assertTrue($this->realConnMgr->isVerified('leaf-hub-1'), 'Ceremony must verify the channel');

        $pushed = $this->binaryFramesOf($conn);
        self::assertCount(1, $pushed, 'The deferred share push must fire exactly once');
        self::assertStringContainsString('master-hub-1', $pushed[0]);
        self::assertStringContainsString('share-1', $pushed[0]);
        self::assertStringNotContainsString(
            'LOCAL-MASTER-ROW-ID',
            $pushed[0],
            'The master must not leak its local row ids as the wire peer_id',
        );
    }

    /**
     * hub-tunnel-022 (S-tunnel-009): the master's OWN egress is charged at
     * BOTH send sites — the signed `hub_hello_ack` (HELLO leg) and the
     * deferred share push (HELLO_AUTH leg). Pre-fix the master recorded
     * nothing, so federation accounting under-reported master out-bytes while
     * the leaf mirror row counted its own sends. The charged volume is strlen
     * of the exact buffer handed to send(), keyed to the LOCAL peer row id
     * ('peer-1'), and it lands in the in-memory sink (zero per-frame DB).
     */
    public function testMasterEgressIsChargedAtAckAndSharePushSendSites(): void
    {
        $leafKp = sodium_crypto_sign_keypair();
        $peer = $this->ceremonyPeer(sodium_crypto_sign_publickey($leafKp));

        /** @var array<string, array{peer_id:string,nonce:string}> $pending */
        $pending = [];
        $sessions = $this->sessionWithHandshakeState($pending);

        /** @var list<array{0: string, 1: int}> $egressCharges peer => strlen */
        $egressCharges = [];
        $sessions->method('recordBytesOutByPeerId')->willReturnCallback(
            static function (string $peerId, int $bytes) use (&$egressCharges): void {
                $egressCharges[] = [$peerId, $bytes];
            },
        );

        $hubRepo = $this->createMock(FederationHubRepository::class);
        $hubRepo->method('getPeerByPublicKey')->willReturn($peer);
        $hubRepo->method('getPeerById')->willReturn($peer);
        $hubRepo->method('getHubConfig')->willReturn(['id' => 'master-hub-1']);
        $hubRepo->method('setPeerLeafHubId');
        $hubRepo->method('updatePeerStatus');

        $shares = $this->createMock(FederationLibraryShareRepository::class);
        $shares->method('getActiveOutgoingSharesForPeer')->willReturn([[
            'id' => 'share-1',
            'peer_id' => 'LOCAL-MASTER-ROW-ID',
            'library_id' => 'lib-1',
            'library_name' => 'Movies',
            'permission' => 'read',
            'status' => 'active',
        ]]);

        $conn = $this->recordingConnection();
        $this->realConnMgr->addConnection('leaf-hub-1', $conn);

        $handler = $this->handler($hubRepo, $sessions, $shares);

        // HELLO → signed ACK. The ACK send must charge egress once.
        self::assertNull($handler->handleTextFrame('leaf-hub-1', $this->helloText($peer), $conn));
        self::assertCount(1, $egressCharges, 'the ACK send site charges master egress');
        self::assertSame('peer-1', $egressCharges[0][0], 'egress keyed to the LOCAL peer row id');
        $ackBytes = $egressCharges[0][1];
        $ackFrames = $this->textFramesOf($conn);
        self::assertNotSame([], $ackFrames);
        // count()-1 types as int<-1,max> for psalm, which rejects it as an
        // array offset even though the line above proves the list is non-empty.
        // The native assert states that fact in a form both analyzers honour.
        assert($ackFrames !== []);
        self::assertSame(
            strlen($ackFrames[count($ackFrames) - 1]),
            $ackBytes,
            'charged volume == strlen of the exact ACK buffer handed to send()',
        );

        // HELLO_AUTH → deferred share push. The push send site charges too.
        $ack = $this->lastAckOf($conn);
        $auth = $this->helloAuthJson(
            self::frameStringField($ack, 'session_id'),
            self::frameStringField($ack, 'nonce'),
            'leaf-hub-1',
            sodium_crypto_sign_secretkey($leafKp),
        );
        self::assertNull($handler->handleTextFrame('leaf-hub-1', $auth, $conn));

        self::assertCount(2, $egressCharges, 'the share-push send site charges master egress as well');
        self::assertSame('peer-1', $egressCharges[1][0]);
        $pushed = $this->binaryFramesOf($conn);
        self::assertCount(1, $pushed);
        self::assertSame(
            strlen($pushed[0]),
            $egressCharges[1][1],
            'charged volume == strlen of the encoded push frame, not the pre-framing payload',
        );
    }

    /**
     * Multi-leaf misdelivery regression: an active share targeted at peer A
     * must never be pushed to leaf B. After B's ceremony completes, the repo
     * is consulted with B's LOCAL row id and returns nothing.
     */
    public function testHelloPushNeverDeliversAnotherPeersShares(): void
    {
        $leafBKp = sodium_crypto_sign_keypair();
        $peerB = [
            'id' => 'peer-2',
            'name' => 'Leaf B',
            'url' => 'https://b.example.com',
            'status' => 'pending',
            'leaf_hub_id' => 'leaf-hub-2',
            'public_key' => base64_encode(sodium_crypto_sign_publickey($leafBKp)),
        ];

        /** @var array<string, array{peer_id:string,nonce:string}> $pending */
        $pending = [];

        $shares = $this->createMock(FederationLibraryShareRepository::class);
        $shares->expects(self::once())
            ->method('getActiveOutgoingSharesForPeer')
            ->with('peer-2')
            ->willReturn([]);

        $connB = $this->recordingConnection();
        $this->realConnMgr->addConnection('leaf-hub-2', $connB);

        $handler = $this->handlerForPeer($peerB, $pending, $shares);
        self::assertNull($handler->handleTextFrame('leaf-hub-2', $this->helloText($peerB), $connB));
        self::assertSame([], $this->binaryFramesOf($connB), 'No push before verification (H-4)');

        $ack = $this->lastAckOf($connB);
        self::assertNull($handler->handleTextFrame('leaf-hub-2', $this->helloAuthJson(
            self::frameStringField($ack, 'session_id'),
            self::frameStringField($ack, 'nonce'),
            'leaf-hub-2',
            sodium_crypto_sign_secretkey($leafBKp),
        ), $connB));

        self::assertSame([], $this->binaryFramesOf($connB), 'Leaf B must receive no share DATA frame');
    }

    /**
     * H-4 + S-tunnel-05: a HELLO_AUTH signed by a key the peer row does NOT
     * vouch for is knowledge-only impersonation — refused loudly in the file
     * log but SILENT on the audit database: the proof never verified, so the
     * writer is unauthenticated and must not be able to amplify refusals
     * into DB rows (M-HUB-11 law).
     */
    public function testHelloAuthFromWrongKeyIsRefused(): void
    {
        $registered = sodium_crypto_sign_keypair();
        $attacker = sodium_crypto_sign_keypair();
        $peer = $this->ceremonyPeer(sodium_crypto_sign_publickey($registered));

        /** @var array<string, array{peer_id:string,nonce:string}> $pending */
        $pending = [];

        $audit = $this->createMock(AuditLogger::class);
        $audit->expects(self::never())->method('logHubConnect');
        $audit->expects(self::never())->method('logFailedAuth');

        $conn = $this->recordingConnection();
        $this->realConnMgr->addConnection('leaf-hub-1', $conn);

        $handler = $this->handlerForPeer($peer, $pending, audit: $audit);
        self::assertNull($handler->handleTextFrame('leaf-hub-1', $this->helloText($peer), $conn));

        $ack = $this->lastAckOf($conn);
        $result = $handler->handleTextFrame('leaf-hub-1', $this->helloAuthJson(
            self::frameStringField($ack, 'session_id'),
            self::frameStringField($ack, 'nonce'),
            'leaf-hub-1',
            sodium_crypto_sign_secretkey($attacker),
        ), $conn);

        self::assertSame('HELLO_AUTH verification failed', $result);
        self::assertFalse($this->realConnMgr->isVerified('leaf-hub-1'));
        self::assertStringContainsString(
            'handshake_proof_failed',
            $this->capturedFrameLog(),
            'The pre-proof refusal must stay loud in the file log',
        );
    }

    /**
     * H-4 + S-tunnel-05: the nonce is single-use — a REPLAYED, otherwise-valid
     * HELLO_AUTH finds its handshake already burned and is refused. The replay
     * is a pre-proof refusal: file log only, zero audit-DB rows (the single
     * connect-audit belongs to the FIRST accepted proof).
     */
    public function testHelloAuthReplayIsRefused(): void
    {
        $leafKp = sodium_crypto_sign_keypair();
        $peer = $this->ceremonyPeer(sodium_crypto_sign_publickey($leafKp));

        /** @var array<string, array{peer_id:string,nonce:string}> $pending */
        $pending = [];

        $audit = $this->createMock(AuditLogger::class);
        $audit->expects(self::once())->method('logHubConnect')
            ->with('peer-1', 'Test Peer', 'https://peer.example.com', true);
        $audit->expects(self::never())->method('logFailedAuth');

        $conn = $this->recordingConnection();
        $this->realConnMgr->addConnection('leaf-hub-1', $conn);

        $handler = $this->handlerForPeer($peer, $pending, audit: $audit);
        self::assertNull($handler->handleTextFrame('leaf-hub-1', $this->helloText($peer), $conn));

        $ack = $this->lastAckOf($conn);
        $auth = $this->helloAuthJson(
            self::frameStringField($ack, 'session_id'),
            self::frameStringField($ack, 'nonce'),
            'leaf-hub-1',
            sodium_crypto_sign_secretkey($leafKp),
        );

        self::assertNull($handler->handleTextFrame('leaf-hub-1', $auth, $conn), 'First proof accepted');
        self::assertTrue($this->realConnMgr->isVerified('leaf-hub-1'));

        $replayRoute = 'leaf-hub-1';
        $replayProof = $auth;
        $again = $handler->handleTextFrame($replayRoute, $replayProof, $conn);
        self::assertIsString($again);
        self::assertStringContainsString('no pending handshake', $again);
        self::assertStringContainsString(
            'handshake_unknown_or_replayed',
            $this->capturedFrameLog(),
            'The replay refusal is recorded in the file log...',
        );
    }

    /**
     * H-4 + S-tunnel-05: a HELLO_AUTH for a session the master never issued
     * (or whose nonce was abandoned) is refused BEFORE any crypto — nothing
     * to verify against. Pre-proof refusal: loud in the file log, ZERO
     * audit-DB rows.
     */
    public function testHelloAuthWithUnknownSessionIsRefused(): void
    {
        $peer = $this->ceremonyPeer(sodium_crypto_sign_publickey(sodium_crypto_sign_keypair()));

        /** @var array<string, array{peer_id:string,nonce:string}> $pending */
        $pending = [];

        $audit = $this->createMock(AuditLogger::class);
        $audit->expects(self::never())->method('logHubConnect');
        $audit->expects(self::never())->method('logFailedAuth');

        $conn = $this->recordingConnection();
        $this->realConnMgr->addConnection('leaf-hub-1', $conn);

        $handler = $this->handlerForPeer($peer, $pending, audit: $audit);

        $forged = json_encode([
            'type' => 'hub_hello_auth',
            'leaf_hub_id' => 'leaf-hub-1',
            'session_id' => 'sess-forged',
            'signature' => 'AAAA',
        ], JSON_THROW_ON_ERROR);

        $result = $handler->handleTextFrame('leaf-hub-1', $forged, $conn);
        self::assertIsString($result);
        self::assertStringContainsString('no pending handshake', (string) $result);
        self::assertStringContainsString(
            'handshake_unknown_or_replayed',
            $this->capturedFrameLog(),
            'The forged-session refusal must be visible to the operator...',
        );
        self::assertStringContainsString(
            'suppressed-pre-proof',
            $this->capturedFrameLog(),
            '...and its audit suppression must be explicit in the record',
        );
    }

    /**
     * H-4 + S-tunnel-05: the proof is checked FIRST, and only a VERIFIED
     * signature may claim an identity — a valid signature over a foreign
     * leaf_hub_id is refused AFTER the proof, which keeps its audit trail
     * (the writer authenticated; the claim contradicts the binding). The
     * refusal must still not run any post-verify persistence: no bind, no
     * session row, no status flip, no verified stamp.
     */
    public function testHelloAuthIdentityMismatchIsRefused(): void
    {
        $leafKp = sodium_crypto_sign_keypair();
        $peer = $this->ceremonyPeer(sodium_crypto_sign_publickey($leafKp));

        /** @var array<string, array{peer_id:string,nonce:string}> $pending */
        $pending = [];

        $conn = $this->recordingConnection();
        $this->realConnMgr->addConnection('leaf-hub-1', $conn);

        $hubRepo = $this->createMock(FederationHubRepository::class);
        $hubRepo->method('getPeerByPublicKey')->willReturn($peer);
        $hubRepo->method('getPeerById')->willReturn($peer);
        $hubRepo->method('getHubConfig')->willReturn(['id' => 'master-hub-1']);
        $hubRepo->expects(self::never())->method('setPeerLeafHubId');
        $hubRepo->expects(self::never())->method('updatePeerStatus');

        $sessions = $this->sessionWithHandshakeState($pending);
        $sessions->expects(self::never())->method('registerSession');

        $audit = $this->createMock(AuditLogger::class);
        $audit->expects(self::once())->method('logHubConnect')
            ->with('peer-1', 'Test Peer', 'https://peer.example.com', false, 'handshake_identity_mismatch');
        $audit->expects(self::once())->method('logFailedAuth')
            ->with('federation_handshake_handshake_identity_mismatch', self::anything());

        $handler = $this->handler($hubRepo, $sessions, null, $audit);
        self::assertNull($handler->handleTextFrame('leaf-hub-1', $this->helloText($peer), $conn));

        $ack = $this->lastAckOf($conn);
        $result = $handler->handleTextFrame('leaf-hub-1', $this->helloAuthJson(
            self::frameStringField($ack, 'session_id'),
            self::frameStringField($ack, 'nonce'),
            'IMPOSTOR-hub',
            sodium_crypto_sign_secretkey($leafKp),
        ), $conn);

        self::assertIsString($result);
        self::assertStringContainsString('does not match the bound identity', (string) $result);
        self::assertFalse($this->realConnMgr->isVerified('leaf-hub-1'));
        self::assertStringContainsString(
            'handshake_identity_mismatch',
            $this->capturedFrameLog(),
            'The post-proof refusal is loud in the file log as well as the audit DB',
        );
    }

    /**
     * S-tunnel-05: the master binds leaf_hub_id from the SIGNED hello_auth
     * payload once the proof verifies — never from the unsigned HELLO. Leg 1
     * persists nothing for an unbound row; leg 2's proven claim is what
     * lands in the database, exactly once.
     */
    public function testHelloAuthBindsLeafHubIdFromSignedPayloadWhenUnbound(): void
    {
        $leafKp = sodium_crypto_sign_keypair();
        $peer = $this->ceremonyPeer(sodium_crypto_sign_publickey($leafKp));
        $peer['leaf_hub_id'] = ''; // unbound row

        /** @var array<string, array{peer_id:string,nonce:string}> $pending */
        $pending = [];

        /** @var list<array{0:string,1:string}> $bindCalls */
        $bindCalls = [];

        $hubRepo = $this->createMock(FederationHubRepository::class);
        $hubRepo->method('getPeerByPublicKey')->willReturn($peer);
        $hubRepo->method('getPeerById')->willReturn($peer);
        $hubRepo->method('getHubConfig')->willReturn(['id' => 'master-hub-1']);
        $hubRepo->method('updatePeerStatus');
        $hubRepo->method('setPeerLeafHubId')->willReturnCallback(
            static function (string $peerId, string $leafHubId) use (&$bindCalls): void {
                $bindCalls[] = [$peerId, $leafHubId];
            },
        );

        $conn = $this->recordingConnection();
        $this->realConnMgr->addConnection('leaf-hub-1', $conn);

        $sessions = $this->sessionWithHandshakeState($pending);
        $handler = $this->handler($hubRepo, $sessions);

        // Leg 1: HELLO CLAIMS the hub id; nothing may persist from it.
        $hello = json_encode([
            'type' => 'hub_hello',
            'public_key' => $peer['public_key'],
            'hub_id' => 'leaf-hub-1',
            'hub_name' => 'Leaf',
        ], JSON_THROW_ON_ERROR);
        self::assertNull($handler->handleTextFrame('leaf-hub-1', $hello, $conn));
        self::assertSame([], $bindCalls, 'The unsigned HELLO claim must never reach the database');

        $ack = $this->lastAckOf($conn);

        // Leg 2: the signed proof carries the identity claim — THAT is the bind.
        $result = $handler->handleTextFrame('leaf-hub-1', $this->helloAuthJson(
            self::frameStringField($ack, 'session_id'),
            self::frameStringField($ack, 'nonce'),
            'leaf-hub-1',
            sodium_crypto_sign_secretkey($leafKp),
        ), $conn);

        self::assertNull($result, 'A proven claim from an unbound peer must be accepted');
        self::assertSame([['peer-1', 'leaf-hub-1']], $bindCalls, 'The proven payload binds exactly once');
        self::assertTrue($this->realConnMgr->isVerified('leaf-hub-1'));
    }

    /**
     * S-tunnel-05 acceptance: session and peer-status rows appear ONLY after
     * the hello_auth proof verifies. Leg 1 leaves both counters at zero;
     * leg 2 writes each exactly once.
     */
    public function testHelloAuthPersistsSessionAndStatusOnlyAfterVerify(): void
    {
        $leafKp = sodium_crypto_sign_keypair();
        $peer = $this->ceremonyPeer(sodium_crypto_sign_publickey($leafKp));

        /** @var array<string, array{peer_id:string,nonce:string}> $pending */
        $pending = [];

        $registerCount = 0;
        $statusCount = 0;

        $hubRepo = $this->createMock(FederationHubRepository::class);
        $hubRepo->method('getPeerByPublicKey')->willReturn($peer);
        $hubRepo->method('getPeerById')->willReturn($peer);
        $hubRepo->method('getHubConfig')->willReturn(['id' => 'master-hub-1']);
        $hubRepo->method('updatePeerStatus')->willReturnCallback(
            static function () use (&$statusCount): void {
                $statusCount++;
            },
        );

        $sessions = $this->sessionWithHandshakeState($pending);
        $sessions->method('registerSession')->willReturnCallback(
            static function (string $peerId) use (&$registerCount): string {
                $registerCount++;
                return 'sess-' . $peerId;
            },
        );

        $conn = $this->recordingConnection();
        $this->realConnMgr->addConnection('leaf-hub-1', $conn);

        $handler = $this->handler($hubRepo, $sessions);

        self::assertNull($handler->handleTextFrame('leaf-hub-1', $this->helloText($peer), $conn));
        self::assertSame(0, $registerCount, 'HELLO alone must not mint a session row');
        self::assertSame(0, $statusCount, 'HELLO alone must not flip the peer status');

        $ack = $this->lastAckOf($conn);
        self::assertNull($handler->handleTextFrame('leaf-hub-1', $this->helloAuthJson(
            self::frameStringField($ack, 'session_id'),
            self::frameStringField($ack, 'nonce'),
            'leaf-hub-1',
            sodium_crypto_sign_secretkey($leafKp),
        ), $conn));

        self::assertSame(1, $registerCount, 'The session row appears exactly at verification');
        self::assertSame(1, $statusCount, 'The peer status flips exactly at verification');
        self::assertTrue($this->realConnMgr->isVerified('leaf-hub-1'));
    }

    /**
     * H-4: malformed HELLO_AUTH payloads are refused without touching state.
     */
    public function testHelloAuthRejectsMissingFields(): void
    {
        $handler = $this->handler();

        foreach (
            [
            '{"type":"hub_hello_auth"}',
            '{"type":"hub_hello_auth","session_id":"s"}',
            '{"type":"hub_hello_auth","session_id":"s","signature":"x"}',
            '{"type":"hub_hello_auth","session_id":"","signature":"x","leaf_hub_id":"y"}',
            ] as $bad
        ) {
            self::assertSame(
                'Invalid hello_auth payload',
                $handler->handleTextFrame('leaf-hub-1', $bad, $this->recordingConnection()),
            );
        }
    }

    /**
     * H-4 unverified-channel gate (master side): DATA payloads from a socket
     * that never completed the ceremony are dropped and audited — offers
     * never reach the repository.
     */
    public function testDataFrameIsDroppedBeforeVerification(): void
    {
        $conn = $this->recordingConnection();
        $this->realConnMgr->addConnection('leaf-hub-1', $conn);

        $hubRepo = $this->createMock(FederationHubRepository::class);
        $hubRepo->expects(self::never())->method('getPeerById');

        $shares = $this->createMock(FederationLibraryShareRepository::class);
        $shares->expects(self::never())->method('handleIncomingOffers');

        $audit = $this->createMock(AuditLogger::class);
        $audit->expects(self::once())->method('logFailedAuth')
            ->with('federation_data_frame_before_verification', self::anything());

        $handler = $this->handler($hubRepo, libraryShares: $shares, audit: $audit);
        $payload = json_encode(
            ['shares' => [['id' => 'offer-1', 'peer_id' => 'leaf-hub-1', 'library_id' => 'l']]],
            JSON_THROW_ON_ERROR,
        );
        $handler->handleBinaryFrame('leaf-hub-1', $payload, 5, $conn); // DATA, channel NOT verified

        // Same payload IS processed once the channel is verified — the gate is
        // the only difference between drop and process.
        $this->realConnMgr->markVerified('leaf-hub-1', $conn);
        $hubRepo2 = $this->createMock(FederationHubRepository::class);
        $hubRepo2->method('getPeerById')->willReturn($this->peerRow('connected'));
        $shares2 = $this->createMock(FederationLibraryShareRepository::class);
        $shares2->expects(self::once())->method('handleIncomingOffers');
        $this->handler($hubRepo2, libraryShares: $shares2)->handleBinaryFrame('leaf-hub-1', $payload, 5, $conn);
    }

    /**
     * S-tunnel-06: a VERIFIED-live incumbent cannot be displaced by a new
     * socket presenting the same hub id — the replacement attempt is refused
     * and changes NOTHING (incumbent registered, stamp intact). The "a fresh
     * socket starts unverified" law survives on the legitimate path: after the
     * incumbent's own departure (identity-safe removal), a successor registers
     * unverified and must complete the ceremony itself.
     */
    public function testReplacedConnectionCannotEvictVerifiedIncumbent(): void
    {
        $old = $this->recordingConnection();
        $this->realConnMgr->addConnection('leaf-hub-1', $old);
        self::assertTrue($this->realConnMgr->markVerified('leaf-hub-1', $old));
        self::assertTrue($this->realConnMgr->isVerified('leaf-hub-1'));

        $new = $this->recordingConnection();
        self::assertFalse(
            $this->realConnMgr->addConnection('leaf-hub-1', $new),
            'An unverified newcomer must not displace a verified incumbent',
        );

        self::assertTrue($this->realConnMgr->isVerified('leaf-hub-1'), 'Stamp survives the refused eviction');
        self::assertSame($old, $this->realConnMgr->getConnection('leaf-hub-1'));

        // Legitimate departure → successor registers, unverified (old law kept).
        self::assertTrue($this->realConnMgr->removeConnectionByConn($old));
        self::assertTrue($this->realConnMgr->addConnection('leaf-hub-1', $new));
        self::assertFalse($this->realConnMgr->isVerified('leaf-hub-1'));
    }

    /**
     * Review residual (e) hardening of the H-4 law: the leaf's proof is bound
     * to its CARRIER socket. A genuine leaf-signed HELLO_AUTH delivered over a
     * SUPERSEDED connection must be refused ('handshake_stale_connection') —
     * it neither burns the pending nonce nor verifies the replacement — and
     * the successor socket must complete its OWN ceremony before any DATA is
     * accepted. The control leg proves the current carrier still verifies.
     * S-tunnel-05: the carrier check precedes the proof, so this refusal is
     * PRE-PROOF — file log only, zero audit-DB rows.
     */
    public function testHelloAuthOverStaleConnectionIsRefusedAndCurrentStillMustProve(): void
    {
        $leafKp = sodium_crypto_sign_keypair();
        $peer = $this->ceremonyPeer(sodium_crypto_sign_publickey($leafKp));

        /** @var array<string, array{peer_id:string,nonce:string}> $pending */
        $pending = [];

        /** @var list<array{success:bool,reason:?string}> $connectAudits */
        $connectAudits = [];
        /** @var list<string> $failedAuths */
        $failedAuths = [];

        $audit = $this->createMock(AuditLogger::class);
        $audit->method('logHubConnect')->willReturnCallback(
            static function (mixed ...$args) use (&$connectAudits): void {
                $connectAudits[] = [
                    'success' => (bool) ($args[3] ?? false),
                    'reason' => isset($args[4]) && is_string($args[4]) ? $args[4] : null,
                ];
            },
        );
        $audit->method('logFailedAuth')->willReturnCallback(
            static function (string $reason) use (&$failedAuths): void {
                $failedAuths[] = $reason;
            },
        );

        $shares = $this->createMock(FederationLibraryShareRepository::class);
        $shares->method('getActiveOutgoingSharesForPeer')->willReturn([]);
        $shares->expects(self::never())->method('handleIncomingOffers');

        $stale = $this->recordingConnection();
        $this->realConnMgr->addConnection('leaf-hub-1', $stale);

        $handler = $this->handlerForPeer($peer, $pending, $shares, $audit);

        // The ceremony starts on the FIRST socket.
        self::assertNull($handler->handleTextFrame('leaf-hub-1', $this->helloText($peer), $stale));
        $ack = $this->lastAckOf($stale);
        $auth = $this->helloAuthJson(
            self::frameStringField($ack, 'session_id'),
            self::frameStringField($ack, 'nonce'),
            'leaf-hub-1',
            sodium_crypto_sign_secretkey($leafKp),
        );

        // The socket is replaced under the same hub id (addConnection supersedes).
        $current = $this->recordingConnection();
        $this->realConnMgr->addConnection('leaf-hub-1', $current);

        // The GENUINE proof, carried by the STALE socket: refused by identity.
        $result = $handler->handleTextFrame('leaf-hub-1', $auth, $stale);
        self::assertIsString($result);
        self::assertStringContainsString('superseded connection', $result);
        self::assertFalse(
            $this->realConnMgr->isVerified('leaf-hub-1'),
            'A stale carrier must never verify the successor socket',
        );
        self::assertSame([], $this->binaryFramesOf($current), 'Nothing may be pushed to the successor');

        // Placed BEFORE the nonce burn: the live ceremony survives the stale
        // frame. The ceremony handle is now an opaque uuid minted at HELLO
        // (S-tunnel-05: no session row exists yet), so locate it by peer.
        self::assertCount(
            1,
            array_filter($pending, static fn (array $entry): bool => $entry['peer_id'] === 'peer-1'),
            'Stale AUTH must not consume the handshake',
        );
        self::assertStringContainsString(
            'handshake_stale_connection',
            $this->capturedFrameLog(),
            'The stale-carrier refusal is loud in the file log...',
        );
        self::assertStringContainsString(
            'suppressed-pre-proof',
            $this->capturedFrameLog(),
            '...while its audit-DB silence is explicit in the record (S-tunnel-05)',
        );

        // The unverified gate still drops DATA while the successor proves nothing.
        $handler->handleBinaryFrame(
            'leaf-hub-1',
            '{"shares":[{"id":"o","peer_id":"leaf-hub-1","library_id":"l"}]}',
            5,
            $current,
        );

        // Control: the CURRENT socket completes its own ceremony and verifies.
        self::assertNull($handler->handleTextFrame('leaf-hub-1', $this->helloText($peer), $current));
        $newAck = $this->lastAckOf($current);
        self::assertNull($handler->handleTextFrame('leaf-hub-1', $this->helloAuthJson(
            self::frameStringField($newAck, 'session_id'),
            self::frameStringField($newAck, 'nonce'),
            'leaf-hub-1',
            sodium_crypto_sign_secretkey($leafKp),
        ), $current));
        self::assertTrue($this->realConnMgr->isVerified('leaf-hub-1'));

        self::assertSame(
            [
                ['success' => true, 'reason' => null],
            ],
            $connectAudits,
            'Only the control success audits — the stale refusal is pre-proof and DB-silent (S-tunnel-05)',
        );
        self::assertSame(
            [
                'federation_data_frame_before_verification',
            ],
            $failedAuths,
            'The pre-verification DATA drop is the ONLY failed-auth audit; the pre-proof '
                . 'stale refusal writes no audit rows',
        );
    }

    // ------------------------------------------------- binary lane (S-tunnel-051)

    /**
     * hub-tunnel-029: the identity-of-carrier law the text lane states
     * (capture the object, compare by identity, a stale carrier is inert)
     * now binds the binary lane too — handleBinaryFrame threads the
     * ConnectionInterface the bytes arrived on. A DISCONNECTED/DATA frame
     * delivered over a SUPERSEDED socket must act on NOTHING: neither the
     * successor's session (the old arms resolved their target by hub id, so
     * stale bytes tore down the live link) nor the offer sink behind the
     * successor's verification stamp. The control leg proves the live
     * carrier still reaches the sink — the gate, not the payload, is the
     * difference.
     */
    public function testBinaryFrameOverStaleCarrierIsInert(): void
    {
        $stale = $this->recordingConnection();
        $this->realConnMgr->addConnection('leaf-hub-1', $stale);

        // Unverified incumbent: the successor may register (S-tunnel-06).
        $current = $this->recordingConnection();
        $this->realConnMgr->addConnection('leaf-hub-1', $current);
        $this->realConnMgr->markVerified('leaf-hub-1', $current);

        $hubRepo = $this->createMock(FederationHubRepository::class);
        $hubRepo->expects(self::never())->method('getPeerById');

        $shares = $this->createMock(FederationLibraryShareRepository::class);
        $shares->expects(self::never())->method('handleIncomingOffers');
        $shares->expects(self::never())->method('deleteIncomingOffer');

        $audit = $this->createMock(AuditLogger::class);
        $audit->expects(self::never())->method('logFailedAuth');
        $audit->expects(self::never())->method('logHubDisconnect');

        $handler = $this->handler($hubRepo, libraryShares: $shares, audit: $audit);

        // DATA over the dead socket: inert — no state read at all.
        $handler->handleBinaryFrame(
            'leaf-hub-1',
            '{"shares":[{"id":"o","peer_id":"leaf-hub-1","library_id":"l"}]}',
            5,
            $stale,
        );
        // DISCONNECTED over the dead socket: must neither unmap nor close
        // the live successor link.
        $handler->handleBinaryFrame('leaf-hub-1', '{"reason":"bye"}', 7, $stale);

        self::assertTrue($this->realConnMgr->isConnected('leaf-hub-1'), 'Live link must survive stale bytes');
        self::assertTrue($this->realConnMgr->isVerified('leaf-hub-1'), 'Stamp must survive stale bytes');
        self::assertSame(0, $this->closeCountOf($current), 'The successor socket must not be closed');

        $log = $this->capturedFrameLog();
        self::assertStringContainsString('superseded carrier connection', $log, 'the drop is loud in the file log');
        self::assertStringContainsString('suppressed-stale-carrier', $log, 'and states its audit suppression');

        // Control: the SAME DATA payload over the live carrier reaches the sink.
        $shares2 = $this->createMock(FederationLibraryShareRepository::class);
        $shares2->expects(self::once())->method('handleIncomingOffers');
        $hubRepo2 = $this->createMock(FederationHubRepository::class);
        $hubRepo2->method('getPeerById')->willReturn($this->peerRow('connected'));
        $this->handler($hubRepo2, libraryShares: $shares2)->handleBinaryFrame(
            'leaf-hub-1',
            '{"shares":[{"id":"o","peer_id":"leaf-hub-1","library_id":"l"}]}',
            5,
            $current,
        );
    }

    /**
     * hub-tunnel-029: the stale-carrier drop counter follows the sibling
     * hot-path law — first + every 20th, never one line per frame.
     */
    public function testStaleCarrierDropIsAnnouncedAndRateLimited(): void
    {
        $stale = $this->recordingConnection();
        $this->realConnMgr->addConnection('leaf-hub-1', $stale);
        $current = $this->recordingConnection();
        $this->realConnMgr->addConnection('leaf-hub-1', $current);

        $handler = $this->handler();
        for ($attempt = 0; $attempt < 25; $attempt++) {
            $handler->handleBinaryFrame('leaf-hub-1', '{"shares":[]}', 5, $stale);
        }

        $log = $this->capturedFrameLog();
        self::assertSame(
            2,
            substr_count($log, 'superseded carrier connection'),
            '25 stale drops must announce exactly twice (first + twentieth)',
        );
    }

    /**
     * hub-tunnel-025: a DECLARED peer_id that is not a string used to slip
     * past the provenance cross-check untouched (the is_string() guard made
     * the check silently optional). Present-but-not-string is now refused;
     * ABSENT stays tolerated — the local FK is stamped from the transport
     * identity either way.
     */
    public function testDataFrameRefusesNonStringDeclaredPeerId(): void
    {
        $conn = $this->createMock(ConnectionInterface::class);
        $this->realConnMgr->addConnection('leaf-hub-1', $conn);
        $this->realConnMgr->markVerified('leaf-hub-1', $conn);

        $hubRepo = $this->createMock(FederationHubRepository::class);
        $hubRepo->method('getPeerById')->willReturn($this->peerRow('connected', 'leaf-hub-1'));

        $shares = $this->createMock(FederationLibraryShareRepository::class);
        $shares->expects(self::never())->method('handleIncomingOffers');

        $payload = json_encode(
            ['shares' => [['id' => 'offer-x', 'peer_id' => 123, 'library_id' => 'lib-1']]],
            JSON_THROW_ON_ERROR,
        );
        $this->handler($hubRepo, libraryShares: $shares)->handleBinaryFrame('leaf-hub-1', $payload, 5, $conn);

        $log = $this->capturedFrameLog();
        self::assertStringContainsString('peer_id discriminator is not a string', $log);

        // Control: the same frame WITHOUT the discriminator still lands.
        $shares2 = $this->createMock(FederationLibraryShareRepository::class);
        $shares2->expects(self::once())->method('handleIncomingOffers');
        $absent = json_encode(['shares' => [['id' => 'offer-y', 'library_id' => 'lib-1']]], JSON_THROW_ON_ERROR);
        $this->handler($hubRepo, libraryShares: $shares2)->handleBinaryFrame('leaf-hub-1', $absent, 5, $conn);
    }

    /**
     * hub-tunnel-024 at the seam: a `hub_hello_auth` whose wire-supplied
     * session_id carries CR/LF trips the canonical builder's shape valve.
     * The refusal must land on the SAME pre-proof path as a bad signature —
     * loud in the file log, zero audit-DB rows — never escape as a throw
     * into the worker barrier just to cost a socket teardown.
     */
    public function testHelloAuthWithCrLfComponentIsRefusedPreProof(): void
    {
        $leafKp = sodium_crypto_sign_keypair();
        $peer = $this->ceremonyPeer(sodium_crypto_sign_publickey($leafKp));

        /** @var array<string, array{peer_id:string,nonce:string}> $pending */
        $pending = [];

        $audit = $this->createMock(AuditLogger::class);
        $audit->expects(self::never())->method('logHubConnect');
        $audit->expects(self::never())->method('logFailedAuth');

        $conn = $this->recordingConnection();
        $this->realConnMgr->addConnection('leaf-hub-1', $conn);

        $handler = $this->handlerForPeer($peer, $pending, audit: $audit);

        $poisonedSession = "sess\n1";
        // Seed the ceremony directly: the forged id must survive the
        // consumeHandshake peer-match so the frame reaches the builder.
        $pending[$poisonedSession] = ['peer_id' => 'peer-1', 'nonce' => 'nonce-1'];

        $result = $handler->handleTextFrame('leaf-hub-1', json_encode([
            'type' => 'hub_hello_auth',
            'leaf_hub_id' => 'leaf-hub-1',
            'session_id' => $poisonedSession,
            'signature' => FederationHandshake::sign('anything', sodium_crypto_sign_secretkey($leafKp)),
        ], JSON_THROW_ON_ERROR), $conn);

        self::assertIsString($result);
        self::assertStringContainsString('canonical component carries CR/LF', (string) $result);
        self::assertFalse($this->realConnMgr->isVerified('leaf-hub-1'));
        self::assertStringContainsString(
            'handshake_malformed_component',
            $this->capturedFrameLog(),
            'the refusal is attributed in the file log as a pre-proof event',
        );
        self::assertStringContainsString('suppressed-pre-proof', $this->capturedFrameLog());
    }

    // ---------------------------------------------------- heartbeat / reaping

    /**
     * H-2 regression: master-side heartbeats must refresh the session row
     * ADDRESSED BY PEER (touchHeartbeatByPeerId), never by feeding a hub UUID
     * to the session-UUID-keyed touchHeartbeat (0 rows updated → reaper ate
     * live links).
     */
    public function testHeartbeatTouchesSessionByPeerId(): void
    {
        $hubRepo = $this->createMock(FederationHubRepository::class);
        $hubRepo->method('getPeerById')->willReturn($this->peerRow('connected'));

        $sessions = $this->createMock(FederationSessionManager::class);
        $sessions->expects(self::once())->method('touchHeartbeatByPeerId')->with('peer-1')->willReturn(true);
        $sessions->expects(self::never())->method('touchHeartbeat');

        $conn = $this->createMock(ConnectionInterface::class);
        $conn->expects(self::never())->method('close');
        $this->realConnMgr->addConnection('leaf-hub-1', $conn);

        $handler = $this->handler($hubRepo, $sessions);
        $handler->handleBinaryFrame('leaf-hub-1', '', 6, $conn); // HEARTBEAT = 0x06
        self::addToAssertionCount(1);
    }

    /**
     * S-tunnel-05: with session rows moving behind hello_auth verification,
     * a heartbeat arriving DURING a fresh ceremony legitimately finds no
     * live session row — it must be a no-op, never the zombie-close path.
     * The stale-pending arm (below, M-HUB-11) still bounds the no-op window
     * at PENDING_HANDSHAKE_TIMEOUT_SECONDS.
     */
    public function testHeartbeatDuringFreshCeremonyIsNoOpNotZombieClose(): void
    {
        $hubRepo = $this->createMock(FederationHubRepository::class);
        $hubRepo->method('getPeerById')->willReturn($this->peerRow('pending'));

        $sessions = $this->createMock(FederationSessionManager::class);
        $sessions->method('isPendingHandshakeStale')->with('peer-1')->willReturn(false);
        $sessions->method('hasFreshPendingHandshake')->with('peer-1')->willReturn(true);
        $sessions->expects(self::never())->method('touchHeartbeatByPeerId');
        $sessions->expects(self::never())->method('abandonHandshakesForPeer');

        $conn = $this->recordingConnection();
        $this->realConnMgr->addConnection('leaf-hub-1', $conn);

        $handler = $this->handler($hubRepo, $sessions);
        $handler->handleBinaryFrame('leaf-hub-1', '', 6, $conn); // HEARTBEAT = 0x06

        self::assertTrue($this->realConnMgr->isConnected('leaf-hub-1'), 'Mid-ceremony link must stay mapped');
        self::assertSame(0, $this->closeCountOf($conn), 'A fresh ceremony must never be reaped as a zombie');
        self::assertSame([], $this->binaryFramesOf($conn), 'No DISCONNECTED frame may be announced');
    }

    /**
     * H-2 zombie convergence: heartbeat on a reaped session (no live row)
     * must make the master send DISCONNECTED and close the WS so the leaf
     * reconnects and re-hellos instead of lingering half-dead.
     */
    public function testHeartbeatOnReapedSessionClosesZombieLink(): void
    {
        $hubRepo = $this->createMock(FederationHubRepository::class);
        $hubRepo->method('getPeerById')->willReturn($this->peerRow('connected'));

        $sessions = $this->createMock(FederationSessionManager::class);
        $sessions->method('touchHeartbeatByPeerId')->willReturn(false);

        $conn = $this->createMock(ConnectionInterface::class);
        $conn->expects(self::once())->method('close');
        $conn->expects(self::atLeastOnce())->method('send');
        $this->realConnMgr->addConnection('leaf-hub-1', $conn);

        $handler = $this->handler($hubRepo, $sessions);
        $handler->handleBinaryFrame('leaf-hub-1', '', 6, $conn);

        self::assertFalse($this->realConnMgr->isConnected('leaf-hub-1'), 'Zombie link must be unmapped');
    }

    /**
     * Minors campaign M-HUB-11: a HELLO claiming a protocol version this
     * build does not speak is refused at the very TOP of handleHubHello —
     * before the peer-key lookup, before any session/peer write, and with NO
     * audit row (pre-auth frames must not amplify DB writes).
     */
    public function testHubHelloRefusesMismatchedVersionWithoutStateReads(): void
    {
        $hubRepo = $this->createMock(FederationHubRepository::class);
        $hubRepo->expects(self::never())->method('getPeerByPublicKey');
        $hubRepo->expects(self::never())->method('updatePeerStatus');
        $sessions = $this->createMock(FederationSessionManager::class);
        $sessions->expects(self::never())->method('registerSession');
        $sessions->expects(self::never())->method('beginHandshake');
        $audit = $this->createMock(AuditLogger::class);
        $audit->expects(self::never())->method('logHubConnect');

        $conn = $this->recordingConnection();
        $handler = $this->handler($hubRepo, $sessions, null, $audit);
        $result = $handler->handleTextFrame(
            'leaf-hub-1',
            '{"type":"hub_hello","protocol_version":2,"public_key":"valid_key","hub_id":"leaf-hub-1"}',
            $conn,
        );

        self::assertSame('protocol_version_mismatch', $result);
        self::assertSame([], $this->textFramesOf($conn), 'A refused HELLO must never answer with an ACK');
    }

    /**
     * Minors campaign M-HUB-11: the negotiation is EXACT — a string "1" is
     * not the integer 1. Sloppy encoders get the same loud refusal.
     */
    public function testHubHelloRefusesNonIntegerVersion(): void
    {
        $hubRepo = $this->createMock(FederationHubRepository::class);
        $hubRepo->expects(self::never())->method('getPeerByPublicKey');

        $conn = $this->recordingConnection();
        $handler = $this->handler($hubRepo);
        $result = $handler->handleTextFrame(
            'leaf-hub-1',
            '{"type":"hub_hello","protocol_version":"1","public_key":"valid_key","hub_id":"leaf-hub-1"}',
            $conn,
        );

        self::assertSame('protocol_version_mismatch', $result);
    }

    /**
     * Minors campaign M-HUB-11, positive legs: an ABSENT version is legacy v1
     * and proceeds (every pre-versioning test in this file pins that shape);
     * an EXPLICIT version 1 proceeds too, and the master's ACK answers with
     * the negotiated version so the leaf can apply the same law.
     */
    public function testHubHelloAcceptsExplicitVersionAndEchoesItOnAck(): void
    {
        $hubRepo = $this->createMock(FederationHubRepository::class);
        $hubRepo->method('getPeerByPublicKey')->willReturn($this->peerRow('connected'));
        $hubRepo->method('getHubConfig')->willReturn(['id' => 'master-hub-1']);

        $sessions = $this->createMock(FederationSessionManager::class);
        $sessions->expects(self::never())->method('registerSession'); // S-tunnel-05: HELLO is stateless
        $sessions->expects(self::once())->method('beginHandshake');

        $conn = $this->recordingConnection();
        $this->realConnMgr->addConnection('leaf-hub-1', $conn);

        $handler = $this->handler($hubRepo, $sessions);
        $result = $handler->handleTextFrame(
            'leaf-hub-1',
            '{"type":"hub_hello","protocol_version":1,'
                . '"public_key":"valid_key","hub_id":"leaf-hub-1","hub_name":"Leaf"}',
            $conn,
        );

        self::assertNull($result, 'An explicit v1 HELLO must be accepted exactly like a legacy one');

        $ack = $this->lastAckOf($conn);
        self::assertSame(
            FederationHandshake::PROTOCOL_VERSION,
            $ack[FederationHandshake::PROTOCOL_VERSION_FIELD] ?? null,
            'The ACK must carry the negotiated protocol version',
        );
    }

    /**
     * Minors campaign M-HUB-11: a heartbeat arriving while the peer's
     * `hub_hello_auth` proof has aged out means a half-open ceremony — the
     * socket lives but the channel will never verify. The master abandons the
     * handshake and closes the link with DISCONNECTED {hello_auth_timeout};
     * touchHeartbeat must never refresh a session behind a dead ceremony.
     */
    public function testHeartbeatOnStalePendingHandshakeClosesHalfOpenCeremony(): void
    {
        $hubRepo = $this->createMock(FederationHubRepository::class);
        $hubRepo->method('getPeerById')->willReturn($this->peerRow('connected'));

        $sessions = $this->createMock(FederationSessionManager::class);
        $sessions->method('isPendingHandshakeStale')->with('peer-1')->willReturn(true);
        $sessions->expects(self::once())->method('abandonHandshakesForPeer')->with('peer-1');
        $sessions->expects(self::never())->method('touchHeartbeatByPeerId');

        $conn = $this->recordingConnection();
        $this->realConnMgr->addConnection('leaf-hub-1', $conn);

        $handler = $this->handler($hubRepo, $sessions);
        $handler->handleBinaryFrame('leaf-hub-1', '', 6, $conn); // HEARTBEAT = 0x06

        self::assertFalse($this->realConnMgr->isConnected('leaf-hub-1'), 'Half-open link must be unmapped');
        self::assertSame(1, $this->closeCountOf($conn), 'the half-open socket must be closed exactly once');
        $frames = $this->binaryFramesOf($conn);
        self::assertCount(1, $frames, 'Exactly one DISCONNECTED frame expected');
        self::assertStringContainsString('hello_auth_timeout', $frames[0]);
    }

    // ------------------------------------------------------------ close paths

    /**
     * M-6 regression: a late onClose from a SUPERSEDED connection must not
     * unmap the new registration nor mark the peer disconnected.
     */
    public function testHandleConnectionClosedIgnoresSupersededConnection(): void
    {
        $oldConn = $this->createMock(ConnectionInterface::class);
        $newConn = $this->createMock(ConnectionInterface::class);
        $this->realConnMgr->addConnection('leaf-hub-1', $oldConn);
        // addConnection replaces and closes the old one — suppress the close:
        $oldConn->method('close')->willReturnCallback(
            static function (): void {
            },
        );
        $this->realConnMgr->addConnection('leaf-hub-1', $newConn);

        $hubRepo = $this->createMock(FederationHubRepository::class);
        $hubRepo->expects(self::never())->method('getPeerById');
        $sessions = $this->createMock(FederationSessionManager::class);
        $sessions->expects(self::never())->method('getActiveSession');

        $handler = $this->handler($hubRepo, $sessions);
        $handler->handleConnectionClosed('leaf-hub-1', $oldConn);

        self::assertTrue($this->realConnMgr->isConnected('leaf-hub-1'), 'New conn must stay mapped');
        self::assertSame($newConn, $this->realConnMgr->getConnection('leaf-hub-1'));
    }

    /**
     * M-6: onClose for the CURRENT connection closes the live session row
     * (peer → disconnected) instead of leaving alive=1 rows behind.
     */
    public function testHandleConnectionClosedMarksSessionDeadAndPeerDisconnected(): void
    {
        $conn = $this->createMock(ConnectionInterface::class);
        $this->realConnMgr->addConnection('leaf-hub-1', $conn);

        $hubRepo = $this->createMock(FederationHubRepository::class);
        $hubRepo->method('getPeerById')->willReturn($this->peerRow('connected'));

        $sessions = $this->createMock(FederationSessionManager::class);
        $sessions->method('getActiveSession')->with('peer-1')
            ->willReturn(['id' => 'sess-1', 'peer_id' => 'peer-1']);
        $sessions->expects(self::once())->method('closeSession')->with('sess-1');

        $audit = $this->createMock(AuditLogger::class);
        $audit->expects(self::once())->method('logHubDisconnect');

        $handler = $this->handler($hubRepo, $sessions, audit: $audit);
        $handler->handleConnectionClosed('leaf-hub-1', $conn);

        self::assertFalse($this->realConnMgr->isConnected('leaf-hub-1'));
    }

    /**
     * handleDisconnected must resolve the local peer row via the dual-lookup
     * getPeerById (route id may be the peer id OR the bound leaf hub id) and
     * close the session under the RESOLVED id.
     */
    public function testHandleDisconnectedClosesSessionByResolvedPeerId(): void
    {
        $conn = $this->createMock(ConnectionInterface::class);
        $conn->method('close');
        $this->realConnMgr->addConnection('leaf-via-hubid', $conn);

        $hubRepo = $this->createMock(FederationHubRepository::class);
        // Route carries the LEAF's own hub id; dual lookup resolves row 'peer-1'.
        $hubRepo->method('getPeerById')->willReturnCallback(
            static fn (string $v) => $v === 'leaf-via-hubid' ? ['id' => 'peer-1', 'name' => 'Test Peer'] : null,
        );

        $sessions = $this->createMock(FederationSessionManager::class);
        $sessions->method('getActiveSession')->with('peer-1')
            ->willReturn(['id' => 'sess-9', 'peer_id' => 'peer-1']);
        $sessions->expects(self::once())->method('closeSession')->with('sess-9');

        $audit = $this->createMock(AuditLogger::class);

        $handler = $this->handler($hubRepo, $sessions, audit: $audit);
        $handler->handleBinaryFrame('leaf-via-hubid', '{"reason":"bye"}', 7, $conn); // DISCONNECTED = 0x07

        self::assertFalse($this->realConnMgr->isConnected('leaf-via-hubid'));
    }

    /**
     * hub-tunnel-013: the audit write sits between the identity-scoped unmap
     * and the socket close. When it throws — the historical trigger was MySQL
     * 1406 on an uncapped peer-supplied reason overflowing audit_logs.action —
     * the socket must STILL be unmapped and closed: an open, unmapped
     * connection is stranded state on the :8805 listener.
     */
    public function testHandleDisconnectedClosesSocketEvenWhenAuditWriteThrows(): void
    {
        $conn = $this->recordingConnection();
        $this->realConnMgr->addConnection('leaf-hub-1', $conn);

        $hubRepo = $this->createMock(FederationHubRepository::class);
        $hubRepo->method('getPeerById')->willReturn($this->peerRow('connected'));

        $sessions = $this->createMock(FederationSessionManager::class);
        $sessions->method('getActiveSession')->with('peer-1')
            ->willReturn(['id' => 'sess-1', 'peer_id' => 'peer-1']);

        $audit = $this->createMock(AuditLogger::class);
        $audit->method('logHubDisconnect')->willThrowException(
            new RuntimeException('SQLSTATE[22001]: String data, right truncated: 1406 Data too long for column'),
        );

        $handler = $this->handler($hubRepo, $sessions, audit: $audit);
        $handler->handleBinaryFrame('leaf-hub-1', '{"reason":"' . str_repeat('x', 500) . '"}', 7, $conn);

        self::assertFalse(
            $this->realConnMgr->isConnected('leaf-hub-1'),
            'Socket must be unmapped despite the failed audit write',
        );
        self::assertSame(
            1,
            $this->closeCountOf($conn),
            'conn->close() must execute even when the audit insert throws',
        );
    }

    // ------------------------------------------------------------- DATA sync

    /**
     * M-5 regression: leaf → master DATA offers are persisted with the
     * sender's LOCAL row id as FK (never the wire value), instead of the old
     * silent no-op that made one whole direction non-functional.
     * (H-4: the channel is verified first — here via the markVerified seam;
     * the full ceremony is covered by the tests above.)
     */
    public function testDataFrameUpsertsOfferWithLocalPeerFk(): void
    {
        $conn = $this->createMock(ConnectionInterface::class);
        $this->realConnMgr->addConnection('leaf-hub-1', $conn);
        $this->realConnMgr->markVerified('leaf-hub-1', $conn);

        $hubRepo = $this->createMock(FederationHubRepository::class);
        $hubRepo->method('getPeerById')->willReturn($this->peerRow('connected', 'leaf-hub-1'));

        $shares = $this->createMock(FederationLibraryShareRepository::class);
        // hub-tunnel-010 leg 3: the sink seam now takes the frame's WHOLE
        // offer batch as a list; the M-5 local-FK law is asserted on the
        // single entry it used to assert on.
        $shares->expects(self::once())->method('handleIncomingOffers')->with(
            self::callback(static fn (array $batch): bool => count($batch) === 1
                && ($batch[0]['peer_id'] ?? null) === 'peer-1'
                && ($batch[0]['library_id'] ?? null) === 'lib-1'),
        );

        $payload = json_encode([
            'shares' => [[
                'id' => 'offer-1',
                'peer_id' => 'leaf-hub-1',
                'library_id' => 'lib-1',
                'library_name' => 'L',
                'permission' => 'read',
            ]],
        ], JSON_THROW_ON_ERROR);

        $handler = $this->handler($hubRepo, libraryShares: $shares);
        $handler->handleBinaryFrame('leaf-hub-1', $payload, 5, $conn); // DATA = 0x05
    }

    /**
     * M-5: a DATA offer whose wire peer_id contradicts the bound identity is
     * dropped, never persisted under a mismatched row.
     */
    public function testDataFrameSkipsOfferWithMismatchedWirePeerId(): void
    {
        $conn = $this->createMock(ConnectionInterface::class);
        $this->realConnMgr->addConnection('leaf-hub-1', $conn);
        $this->realConnMgr->markVerified('leaf-hub-1', $conn);

        $hubRepo = $this->createMock(FederationHubRepository::class);
        $hubRepo->method('getPeerById')->willReturn($this->peerRow('connected', 'leaf-hub-1'));

        $shares = $this->createMock(FederationLibraryShareRepository::class);
        $shares->expects(self::never())->method('handleIncomingOffers');

        $payload = json_encode([
            'shares' => [['id' => 'offer-x', 'peer_id' => 'IMPOSTOR-hub', 'library_id' => 'lib-1']],
        ], JSON_THROW_ON_ERROR);

        $handler = $this->handler($hubRepo, libraryShares: $shares);
        $handler->handleBinaryFrame('leaf-hub-1', $payload, 5, $conn);
    }

    // -------------------------------- hub-tunnel-010: DATA shares[] entry cap

    /**
     * Leg 1 (master sink): a frame is charged ONE token-bucket unit, so it
     * may not buy unbounded per-entry work. Over the cap the frame is
     * dropped WHOLE and audited — under the same event name the leaf sink
     * emits. "Whole" is asserted, not assumed: the revocation riding the
     * same payload must not run either, or the drop would be a lie.
     */
    public function testOverCapDataFrameIsDroppedAndAuditedOnTheMasterSide(): void
    {
        $conn = $this->createMock(ConnectionInterface::class);
        $this->realConnMgr->addConnection('leaf-hub-1', $conn);
        $this->realConnMgr->markVerified('leaf-hub-1', $conn);

        $hubRepo = $this->createMock(FederationHubRepository::class);
        $hubRepo->method('getPeerById')->willReturn($this->peerRow('connected', 'leaf-hub-1'));

        $shares = $this->createMock(FederationLibraryShareRepository::class);
        $shares->expects(self::never())->method('handleIncomingOffers');
        $shares->expects(self::never())->method('deleteIncomingOffer');

        $audit = $this->createMock(AuditLogger::class);
        $audit->expects(self::once())->method('logFailedAuth')
            ->with(
                'federation_data_frame_shares_over_cap',
                self::callback(static fn (array $c): bool => ($c['share_count'] ?? null) === 257
                    && ($c['peer_id'] ?? null) === 'peer-1'),
            );

        $payload = json_encode([
            'shares' => $this->wireShares(FederationFrameHandler::MAX_SHARE_ENTRIES_PER_DATA_FRAME + 1),
            'share_id' => 'dddddddd-1111-4222-8333-444444444444',
        ], JSON_THROW_ON_ERROR);

        $handler = $this->handler($hubRepo, libraryShares: $shares, audit: $audit);
        $handler->handleBinaryFrame('leaf-hub-1', $payload, 5, $conn);

        self::assertStringContainsString(
            'shares[] over cap',
            $this->capturedFrameLog(),
            'the drop is loud in the relay channel, not only in the audit row',
        );
    }

    /**
     * The cap boundary, master side: a frame AT the cap passes — the cap is
     * a ceiling, not a target. Zero refusals, one accepted batch.
     */
    public function testAtCapDataFramePassesTheMasterGate(): void
    {
        $conn = $this->createMock(ConnectionInterface::class);
        $this->realConnMgr->addConnection('leaf-hub-1', $conn);
        $this->realConnMgr->markVerified('leaf-hub-1', $conn);

        $hubRepo = $this->createMock(FederationHubRepository::class);
        $hubRepo->method('getPeerById')->willReturn($this->peerRow('connected', 'leaf-hub-1'));

        $batches = [];
        $shares = $this->createMock(FederationLibraryShareRepository::class);
        $shares->expects(self::once())->method('handleIncomingOffers')
            ->willReturnCallback(static function (array $batch) use (&$batches): void {
                $batches[] = count($batch);
            });

        $audit = $this->createMock(AuditLogger::class);
        $audit->expects(self::never())->method('logFailedAuth');

        $payload = json_encode(
            ['shares' => $this->wireShares(FederationFrameHandler::MAX_SHARE_ENTRIES_PER_DATA_FRAME)],
            JSON_THROW_ON_ERROR,
        );

        $handler = $this->handler($hubRepo, libraryShares: $shares, audit: $audit);
        $handler->handleBinaryFrame('leaf-hub-1', $payload, 5, $conn);

        self::assertSame(
            [FederationFrameHandler::MAX_SHARE_ENTRIES_PER_DATA_FRAME],
            $batches,
            'an at-cap frame must be accepted as ONE batch of exactly the cap',
        );
    }

    /**
     * Legs 2 + 3 (master sink): the peer row is read ONCE per frame however
     * many entries ride it (the law hub-tunnel-030 states for the leaf), and
     * the frame's offers reach the repository as ONE batched upsert — not
     * one INSERT per entry on the count=1 worker.
     */
    public function testMultiShareFrameReadsPeerRowOnceAndUpsertsOneBatch(): void
    {
        $conn = $this->createMock(ConnectionInterface::class);
        $this->realConnMgr->addConnection('leaf-hub-1', $conn);
        $this->realConnMgr->markVerified('leaf-hub-1', $conn);

        $peerReads = 0;
        $hubRepo = $this->createMock(FederationHubRepository::class);
        $hubRepo->method('getPeerById')->willReturnCallback(
            function (string $id) use (&$peerReads): array {
                $peerReads++;

                return $this->peerRow('connected', 'leaf-hub-1');
            },
        );

        $captured = null;
        $shares = $this->createMock(FederationLibraryShareRepository::class);
        $shares->expects(self::once())->method('handleIncomingOffers')
            ->willReturnCallback(static function (array $batch) use (&$captured): void {
                $captured = $batch;
            });
        // The singular seam must not be used for a multi-entry frame.
        $shares->expects(self::never())->method('handleIncomingOffer');

        $payload = json_encode(['shares' => $this->wireShares(5)], JSON_THROW_ON_ERROR);

        $handler = $this->handler($hubRepo, libraryShares: $shares);
        $handler->handleBinaryFrame('leaf-hub-1', $payload, 5, $conn);

        self::assertSame(
            1,
            $peerReads,
            'a 5-share frame must read the peer row exactly once',
        );
        self::assertIsArray($captured);
        self::assertCount(5, $captured, 'all five entries ride the one batch');
        foreach ($captured as $offer) {
            // M-5 law survives the batching: local FK, never the wire id.
            self::assertSame('peer-1', $offer['peer_id']);
        }
    }

    /**
     * The producer side of the same law: the master's post-ceremony share
     * push CHUNKS at the cap, so a legitimate share set larger than one
     * frame still converges instead of being dropped by the sink gate.
     */
    public function testCeremonySharePushChunksAnOverCapShareSetIntoTwoFrames(): void
    {
        $leafKp = sodium_crypto_sign_keypair();
        $peer = $this->ceremonyPeer(sodium_crypto_sign_publickey($leafKp));

        /** @var array<string, array{peer_id:string,nonce:string}> $pending */
        $pending = [];

        $total = FederationFrameHandler::MAX_SHARE_ENTRIES_PER_DATA_FRAME + 44;
        $rows = [];
        for ($i = 0; $i < $total; $i++) {
            $rows[] = [
                'id' => sprintf('aaaaaaaa-1111-4222-8333-%012d', $i),
                'peer_id' => 'LOCAL-MASTER-ROW-ID',
                'library_id' => sprintf('cccccccc-1111-4222-8333-%012d', $i),
                'library_name' => 'Library ' . $i,
                'permission' => 'read',
                'status' => 'active',
            ];
        }

        $shares = $this->createMock(FederationLibraryShareRepository::class);
        $shares->method('getActiveOutgoingSharesForPeer')->with('peer-1')->willReturn($rows);

        $conn = $this->recordingConnection();
        $this->realConnMgr->addConnection('leaf-hub-1', $conn);

        $handler = $this->handlerForPeer($peer, $pending, $shares);

        // Drive the ceremony so the deferred push fires on the real path.
        self::assertNull($handler->handleTextFrame('leaf-hub-1', $this->helloText($peer), $conn));
        $ack = $this->lastAckOf($conn);
        self::assertNull($handler->handleTextFrame('leaf-hub-1', $this->helloAuthJson(
            self::frameStringField($ack, 'session_id'),
            self::frameStringField($ack, 'nonce'),
            'leaf-hub-1',
            sodium_crypto_sign_secretkey($leafKp),
        ), $conn));

        $pushed = $this->binaryFramesOf($conn);
        self::assertCount(2, $pushed, 'the over-cap share set must ride two chunked frames, not one doomed frame');

        $decoder = new FrameDecoder();
        $counts = [];
        foreach ($pushed as $bytes) {
            $frame = $decoder->decode($bytes);
            self::assertNotNull($frame, 'every pushed chunk must decode as a frame');
            /** @var array<string, mixed> $decoded */
            $decoded = json_decode((string) $frame->payload, true, 4, JSON_THROW_ON_ERROR);
            $shares = $decoded['shares'] ?? [];
            self::assertIsArray($shares, 'every chunk payload must carry a shares[] array');
            $entryCount = count($shares);
            $counts[]  = $entryCount;
            self::assertLessThanOrEqual(
                FederationFrameHandler::MAX_SHARE_ENTRIES_PER_DATA_FRAME,
                $entryCount,
                'no chunk may exceed the sink cap — that is the whole point of chunking',
            );
        }

        self::assertSame([256, 44], $counts, 'chunking must preserve every entry exactly once');
    }

    /**
     * @return list<array<string, string>>
     */
    private function wireShares(int $count): array
    {
        $shares = [];
        for ($i = 0; $i < $count; $i++) {
            $shares[] = [
                'id' => sprintf('aaaaaaaa-1111-4222-8333-%012d', $i),
                'peer_id' => 'leaf-hub-1',
                'library_id' => sprintf('cccccccc-1111-4222-8333-%012d', $i),
                'library_name' => 'Library ' . $i,
                'permission' => 'read',
            ];
        }

        return $shares;
    }

    public function testHandleTextFrameHubHelloAckIsNoOpOnMaster(): void
    {
        $hubRepo = $this->createMock(FederationHubRepository::class);
        $hubRepo->expects(self::never())->method('getPeerByPublicKey');

        $handler = $this->handler($hubRepo);
        $result = $handler->handleTextFrame(
            'hub-1',
            '{"type":"hub_hello_ack","session_id":"sess-1"}',
            $this->recordingConnection(),
        );

        // Master hub ignores HELLO_ACK from other hubs
        self::assertNull($result);
    }

    // ------------------------------------------------------ handleBinaryFrame

    public function testHandleBinaryFrameIgnoresUnknownFrameType(): void
    {
        $handler = $this->handler();
        // Invalid frame type 9999 should be ignored
        $handler->handleBinaryFrame('hub-1', 'payload', 9999, $this->createMock(ConnectionInterface::class));
        // No exception means success - we're just verifying it doesn't crash
        self::addToAssertionCount(1);
    }

    public function testHandleBinaryFrameDisconnectedIgnoresWhenNoConnection(): void
    {
        $connMgr = new FederationConnectionManager();
        $connMgr->removeConnection('non-existent'); // just to ensure it's clean

        $handler = new FederationFrameHandler(
            $this->createMock(FederationHubRepository::class),
            $this->createMock(FederationSessionManager::class),
            $this->createMock(FederationLibraryShareRepository::class),
            $connMgr,
            $this->createMock(AuditLogger::class),
            $this->masterKeyManager,
        );
        // Should not throw - no connection to close
        $handler->handleBinaryFrame(
            'hub-1',
            '',
            7, // DISCONNECTED frame type value
            $this->createMock(ConnectionInterface::class),
        );
        self::addToAssertionCount(1);
    }

    // ---- DECODE-ADOPT: over-depth text frames keep the wire verdict ----

    public function testHandleTextFrameRejectsOverDeepJsonWithTheInvalidJsonPayloadVerdict(): void
    {
        // The seam rethrows the depth class; the wire close reason stays the
        // historical 'Invalid JSON payload' (byte-identical to the pre-seam
        // throw arm pinned by testHandleTextFrameRejectsInvalidJson above).
        $deep = str_repeat('[', 600) . str_repeat(']', 600);
        $result = $this->handler()->handleTextFrame('hub-1', $deep, $this->recordingConnection());

        self::assertSame('Invalid JSON payload', $result);
    }

    public function testHandleTextFrameRejectsNullLiteralWithTheInvalidJsonPayloadVerdict(): void
    {
        // Seam null arm (the `null` literal is indistinguishable from
        // malformed at the seam contract): same wire verdict as a syntax
        // error, exactly as the pre-seam plain decode produced (null ->
        // !is_array -> 'Invalid JSON payload').
        $result = $this->handler()->handleTextFrame('hub-1', 'null', $this->recordingConnection());

        self::assertSame('Invalid JSON payload', $result);
    }

    /**
     * hub-tunnel-027 (S-tunnel-052): the ingress seam hands the handler its
     * single depth-4 parse as a pre-parsed envelope (the leaf
     * isProtocolShapedFrame out-param idiom). A non-null envelope IS the
     * input of record — the raw string is never re-decoded, so a raw payload
     * the handler could never parse itself dispatches cleanly off the
     * envelope. Red without the pass-through: the raw garbage parse refuses
     * with 'Invalid JSON payload' before the envelope is ever consulted.
     */
    public function testPreParsedEnvelopeShortCircuitsTheHandlerParse(): void
    {
        $result = $this->handler()->handleTextFrame(
            'hub-1',
            'not valid json {{{',
            $this->recordingConnection(),
            ['type' => 'unknown_type'],
        );

        self::assertNull($result, 'the envelope dispatches (match default = ignore) without any re-parse');
    }

    /**
     * The same law's negative arm: the envelope, not the raw string, is what
     * dispatches. The envelope carries a fully-shaped hub_hello_auth (past
     * the payload guard) and the default peer mock answers null — 'Unknown
     * peer' is the observable ONLY the envelope arm can produce. Had the raw
     * garbage been re-parsed instead, the refusal would be 'Invalid JSON
     * payload' before any dispatch.
     */
    public function testDispatchFollowsTheEnvelopeNotTheRawPayload(): void
    {
        $result = $this->handler()->handleTextFrame(
            'hub-1',
            '{not json at all',
            $this->recordingConnection(),
            ['type' => 'hub_hello_auth', 'session_id' => 'sess-x', 'signature' => 'sig-x', 'leaf_hub_id' => 'leaf-x'],
        );

        self::assertSame(
            'Unknown peer',
            $result,
            'the auth envelope dispatched to the peer lookup (mock null); the raw garbage was never parsed',
        );
    }

    // ------------------------------------------------- hub-once-069 drop audio

    /**
     * hub-once-069: an inbound frame whose type byte matches no RelayFrameType
     * used to vanish without a trace. It is still dropped (fail-closed is the
     * law), but now announced with type + length, rate-limited first-and-
     * every-20th so a hostile or mis-versioned peer cannot flood the log.
     */
    public function testUnknownBinaryFrameDropIsAnnouncedAndRateLimited(): void
    {
        $handler = $this->handler();
        $carrier = $this->createMock(ConnectionInterface::class);
        for ($attempt = 0; $attempt < 25; $attempt++) {
            $handler->handleBinaryFrame('hub-1', 'xyz', 9999, $carrier);
        }

        $log = $this->capturedFrameLog();
        self::assertSame(
            2,
            substr_count($log, 'Federation inbound binary frame dropped: unknown frame type'),
            '25 drops must announce exactly twice (first + twentieth)',
        );
        self::assertStringContainsString('"frame_type":9999', $log);
        self::assertStringContainsString('"payload_bytes":3', $log);
        self::assertStringContainsString('"drop_count":1,', $log);
        self::assertStringContainsString('"drop_count":20', $log);
    }

    /**
     * hub-once-069: a verified channel sending undecodable DATA payload used to
     * vanish silently. Arm map (Json::decodeInbound contract): a SYNTAX error
     * or a JSON null comes back as `null` and lands in the !is_array arm;
     * only DEPTH exhaustion throws, landing in the catch arm. Both arms now
     * announce the drop with payload length + counter.
     */
    public function testDataFrameMalformedPayloadIsAnnounced(): void
    {
        $conn = $this->createMock(ConnectionInterface::class);
        $this->realConnMgr->addConnection('leaf-hub-1', $conn);
        $this->realConnMgr->markVerified('leaf-hub-1', $conn);

        // Syntax error → decodeInbound returns null → non-object arm.
        $this->handler()->handleBinaryFrame('leaf-hub-1', 'not-json{', 5, $conn);

        $log = $this->capturedFrameLog();
        self::assertSame(
            1,
            substr_count($log, 'Federation DATA frame payload dropped: non-object JSON'),
        );
        self::assertStringContainsString('"payload_bytes":9', $log);
        self::assertStringContainsString('"drop_count":1', $log);

        // Depth exhaustion (6 bracket levels vs the depth-4 ceiling) → the
        // catch arm, announced with the same law.
        $deep = str_repeat('[', 6) . str_repeat(']', 6);
        $this->handler()->handleBinaryFrame('leaf-hub-1', $deep, 5, $conn);

        $log = $this->capturedFrameLog();
        self::assertSame(
            1,
            substr_count($log, 'Federation DATA frame payload dropped: malformed JSON'),
        );
        self::assertStringContainsString('"error":"Maximum stack depth exceeded"', $log);
    }

    /**
     * hub-once-069: the scalar arm — decodes fine but is a JSON NUMBER, not an
     * object. Same reason line, same counter law (fresh handler → drop #1).
     */
    public function testNonObjectDataFrameIsAnnounced(): void
    {
        $conn = $this->createMock(ConnectionInterface::class);
        $this->realConnMgr->addConnection('leaf-hub-1', $conn);
        $this->realConnMgr->markVerified('leaf-hub-1', $conn);

        $this->handler()->handleBinaryFrame('leaf-hub-1', '"5"', 5, $conn);

        $log = $this->capturedFrameLog();
        self::assertSame(
            1,
            substr_count($log, 'Federation DATA frame payload dropped: non-object JSON'),
        );
        self::assertStringContainsString('"payload_bytes":3', $log);
    }

    /**
     * Read back everything the seeded logger config has written this test.
     */
    private function capturedFrameLog(): string
    {
        $file = (string) $this->loggerTmp . '/capture.log';

        return is_file($file) ? (string) file_get_contents($file) : '';
    }

    /**
     * S-tunnel-15 r2 (verdict route a): frozen-wire pin for the converted
     * closeZombieLink sender. The expected bytes are constructed directly
     * from the frame format (uint32-BE seq, 1-byte type, uint16-BE length,
     * payload) — NOT via the encoder under test — so they hold identically
     * for the pre-conversion plain encode(…,0,…) and the post-conversion
     * encodeFederation(…,0,…): the conversion is provably byte-identical.
     * Any future seq change at the site fails here, and the guarded route
     * means an out-of-cap seq can only fail LOUD (FrameEncoder census pin).
     */
    public function testZombieCloseDisconnectedFrameMatchesFrozenWireBytes(): void
    {
        $hubRepo = $this->createMock(FederationHubRepository::class);
        $hubRepo->method('getPeerById')->willReturn($this->peerRow('connected'));

        $sessions = $this->createMock(FederationSessionManager::class);
        $sessions->method('isPendingHandshakeStale')->with('peer-1')->willReturn(true);

        $conn = $this->recordingConnection();
        $this->realConnMgr->addConnection('leaf-hub-1', $conn);

        $handler = $this->handler($hubRepo, $sessions);
        $handler->handleBinaryFrame('leaf-hub-1', '', 6, $conn); // HEARTBEAT = 0x06

        $frames = $this->binaryFramesOf($conn);
        self::assertCount(1, $frames, 'Exactly one binary DISCONNECTED frame expected');

        $json = '{"reason":"hello_auth_timeout"}';
        self::assertSame(
            pack('N', 0) . chr(0x07) . pack('n', strlen($json)) . $json,
            $frames[0],
            'Zombie-close frame must equal the frozen seq-0 DISCONNECTED wire bytes',
        );
    }

    /**
     * hub-tunnel-022 (S-tunnel-009 r1, verdict minor 2): the heartbeat-teardown
     * DISCONNECTED frame is master egress and is CHARGED at its send site.
     * Pre-r1 the two charged sites (ACK, hello-time share replay) left this
     * third FrameHandler sender uncounted while the docblock declared the gap
     * closed; the charge is strlen of the exact encoded buffer handed to
     * send(), keyed to the LOCAL peer row id. Deleting the charge line reddens
     * this by name (zero charges recorded).
     */
    public function testZombieCloseSendSiteChargesMasterEgress(): void
    {
        $hubRepo = $this->createMock(FederationHubRepository::class);
        $hubRepo->method('getPeerById')->willReturn($this->peerRow('connected'));

        /** @var list<array{0: string, 1: int}> $charges */
        $charges = [];
        $sessions = $this->createMock(FederationSessionManager::class);
        $sessions->method('isPendingHandshakeStale')->with('peer-1')->willReturn(true);
        $sessions->method('recordBytesOutByPeerId')->willReturnCallback(
            static function (string $peerId, int $bytes) use (&$charges): void {
                $charges[] = [$peerId, $bytes];
            },
        );

        $conn = $this->recordingConnection();
        $this->realConnMgr->addConnection('leaf-hub-1', $conn);

        $handler = $this->handler($hubRepo, $sessions);
        $handler->handleBinaryFrame('leaf-hub-1', '', 6, $conn); // HEARTBEAT = 0x06

        $frames = $this->binaryFramesOf($conn);
        self::assertCount(1, $frames);

        self::assertSame(
            [['peer-1', strlen($frames[0])]],
            $charges,
            'the zombie-close send site charges master egress: one charge, keyed to the '
            . 'LOCAL peer row id, strlen of the exact buffer handed to send()',
        );
    }

    /**
     * S-tunnel-15 r2 (verdict route a): the same frozen-wire pin for the
     * second converted sender — pushLibrarySharesToLeaf's binary DATA
     * {shares:[…]} frame, captured through a full ceremony on real keys.
     */
    public function testLibrarySharePushDataFrameMatchesFrozenWireBytes(): void
    {
        $leafKp = sodium_crypto_sign_keypair();
        $peer = $this->ceremonyPeer(sodium_crypto_sign_publickey($leafKp));

        /** @var array<string, array{peer_id:string,nonce:string}> $pending */
        $pending = [];

        $shares = $this->createMock(FederationLibraryShareRepository::class);
        $shares->method('getActiveOutgoingSharesForPeer')->willReturn([[
            'id' => 'share-1',
            'peer_id' => 'LOCAL-MASTER-ROW-ID',
            'library_id' => 'lib-1',
            'library_name' => 'Movies',
            'permission' => 'read',
            'status' => 'active',
        ]]);

        $conn = $this->recordingConnection();
        $this->realConnMgr->addConnection('leaf-hub-1', $conn);

        $handler = $this->handlerForPeer($peer, $pending, $shares);
        self::assertNull($handler->handleTextFrame('leaf-hub-1', $this->helloText($peer), $conn));

        $ack = $this->lastAckOf($conn);
        $auth = $this->helloAuthJson(
            self::frameStringField($ack, 'session_id'),
            self::frameStringField($ack, 'nonce'),
            'leaf-hub-1',
            sodium_crypto_sign_secretkey($leafKp),
        );
        self::assertNull($handler->handleTextFrame('leaf-hub-1', $auth, $conn));

        $pushed = $this->binaryFramesOf($conn);
        self::assertCount(1, $pushed, 'Exactly one binary DATA frame expected');

        $payload = json_encode([
            'shares' => [[
                'id' => 'share-1',
                // Wire identity: the master's OWN configured hub id (M-5).
                'peer_id' => 'master-hub-1',
                'library_id' => 'lib-1',
                'library_name' => 'Movies',
                'permission' => 'read',
                'status' => 'active',
            ]],
        ], JSON_THROW_ON_ERROR);
        self::assertSame(
            pack('N', 0) . chr(0x05) . pack('n', strlen($payload)) . $payload,
            $pushed[0],
            'Share-push frame must equal the frozen seq-0 DATA wire bytes',
        );
    }
}
