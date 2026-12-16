<?php

/**
 * Phlix hub test: Federation.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Federation;

use Phlix\Hub\Common\Logger\AuditLogger;
use Phlix\Hub\Common\Logger\LoggerFactory;
use Phlix\Hub\Common\RateLimit\RateLimiter;
use Phlix\Hub\Federation\FederationAdminDelegationRepository;
use Phlix\Hub\Federation\FederationHubRepository;
use Phlix\Hub\Federation\FederationLibraryShareRepository;
use Phlix\Hub\Federation\FederationPeerManager;
use Phlix\Hub\Federation\FederationSessionManager;
use Phlix\Hub\Hub\Ed25519KeyManager;
use Phlix\Hub\Tests\Support\Federation\RecordingFrameBudgetLimiter;
use Phlix\Hub\Tests\Support\LoggerFactoryIsolation;
use Phlix\Hub\Tests\Support\WorkermanTimerRuntimeControl;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use Workerman\Connection\AsyncTcpConnection;
use Workerman\Timer;

/**
 * M-HUB-14 (review hub__exploiter M3, leaf role): the outbound master link's
 * inbound frames must pass the shared :8805 frame budget before any dispatch,
 * and the over-budget reaction must be the self-healing one — drop
 * the link, let the capped reconnect ladder re-dial after the window.
 * R2 cure (review hub__asphp): the budget now sits BEHIND a free shape gate
 * — malformed frames never charge it (validate-then-charge).
 *
 * ## Why the two-part proof shape
 *
 * The guard's semantics are fully observable calling `guardIncomingFrame()`
 * directly — the public `@internal` visible-for-tests door the file already
 * keeps for {@see FederationPeerManager::failHelloTimeout()}. What direct
 * calls cannot prove is the one thing r1 was REWORKed over: the guard being
 * WIRED into the live onMessage closure. Unit-venue `connect()` throws
 * synchronously (no event loop), so the constructed socket — and the closure
 * assigned to it — is gone by the time establishConnection() returns; no
 * in-process behaviour test can reach that closure. This suite therefore
 * pins the wiring as a SOURCE-SHAPE law over establishConnection's own text:
 * the onMessage closure must guard-then-handle, in that order. Both halves
 * carry mutation teeth: unwire the call site (the exact r1 defect) and the
 * shape pin reddens; break the guard logic and the behaviour pins redden.
 *
 * @package Phlix\Hub\Tests\Unit\Federation
 */
final class FederationPeerManagerFrameBudgetTest extends TestCase
{
    use WorkermanTimerRuntimeControl;
    use LoggerFactoryIsolation;

    private FederationHubRepository&MockObject $hubRepo;

    private string $keyDir = '';

    private string $logFile = '';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->hubRepo = $this->createMock(FederationHubRepository::class);
        $this->keyDir = sys_get_temp_dir() . '/phlix-hub-fedbudget-' . bin2hex(random_bytes(6));
        mkdir($this->keyDir, 0700, true);

        $this->logFile = (string) tempnam(sys_get_temp_dir(), 'phlix-hub-fedbudget-log-');
        file_put_contents(
            $this->keyDir . '/logger.php',
            "<?php return ['default' => 'mem', 'handlers' => ['mem' => "
            . "['type' => 'stream', 'path' => '" . $this->logFile . "', 'level' => 'debug']]];",
        );
        LoggerFactory::reset();
        LoggerFactory::init($this->keyDir . '/logger.php');
        // Order-independence normalization: the process-global Timer::$tasks table can
        // carry entries armed by EARLIER CLASSES in the same PHPUnit process (several
        // suites write it without restoring it; the WorkermanTimerRuntimeControl trait
        // snapshots and restores faithfully but cannot un-inherit pre-existing garbage).
        // Every ladder assertion in this file measures what the test body itself arms,
        // so normalize the table here - after the trait's #[Before] snapshot, which
        // #[After] still restores unchanged. Nothing is weakened: an arm performed
        // inside a test remains fully visible to that test's assertions.
        (new ReflectionProperty(Timer::class, 'tasks'))->setValue(null, []);
    }

    #[\Override]
    protected function tearDown(): void
    {
        LoggerFactory::reset();
        if ($this->logFile !== '' && is_file($this->logFile)) {
            unlink($this->logFile);
        }
        if (is_file($this->keyDir . '/logger.php')) {
            unlink($this->keyDir . '/logger.php');
        }
        foreach (glob($this->keyDir . '/*') ?: [] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        if ($this->keyDir !== '' && is_dir($this->keyDir)) {
            @rmdir($this->keyDir);
        }
        $this->keyDir = '';
        $this->logFile = '';
        parent::tearDown();
    }

    // --------------------------------------------------- wiring (r1 defect)

    /**
     * The live leaf onMessage closure must route through the guarded seam,
     * and INSIDE the seam the frame guard must gate dispatch: shape first
     * (free drops), then budget, then parse — the validate-then-charge law
     * of the R2 cure. r1's REWORK-1 verdict existed because a lane shipped
     * the limiter plumbing with no call site; this pin is the
     * red-on-that-regression guard.
     */
    public function testEstablishConnectionMessageClosureGuardsBeforeHandle(): void
    {
        $method = new ReflectionMethod(FederationPeerManager::class, 'establishConnection');
        $lines = file((string) $method->getFileName());
        self::assertIsArray($lines);

        $slice = implode('', array_slice(
            $lines,
            $method->getStartLine() - 1,
            $method->getEndLine() - $method->getStartLine() + 1,
        ));

        $block = [];
        // Isolate the onMessage closure (between its assignment and the next
        // callback assignment) — the guard must gate the dispatch INSIDE it.
        self::assertSame(
            1,
            preg_match(
                '/\$this->masterConnection->onMessage\s*=\s*function.*?\/\/\s*On close/s',
                $slice,
                $block,
            ),
            'establishConnection() must keep exactly one onMessage closure block',
        );

        $body = (string) ($block[0] ?? '');
        // The r1 law (guard gates dispatch) now rides the GUARDED SEAM
        // (review hub__asphp R1: every inbound leg runs through
        // handleInboundLeafFrame); the closure must stay a bare route to it.
        // R2 refined the guard's ORDER: shape first, budget second — a
        // malformed frame drops FREE, so junk can never spend a peer's
        // charge budget (validate-then-charge, review hub__asphp R2 Major).
        self::assertStringContainsString(
            '$this->handleInboundLeafFrame($data)',
            $body,
            'the live onMessage closure must route through the guarded seam',
        );
        $seamText = implode('', array_slice(
            $lines,
            (new ReflectionMethod(FederationPeerManager::class, 'handleInboundLeafFrame'))->getStartLine() - 1,
            (new ReflectionMethod(FederationPeerManager::class, 'handleInboundLeafFrame'))->getEndLine()
                - (new ReflectionMethod(FederationPeerManager::class, 'handleInboundLeafFrame'))->getStartLine()
                + 1,
        ));
        $guardAt = strpos($seamText, '$this->guardIncomingFrame($data)');
        $handleAt = strpos($seamText, '$this->handleMessage($data, $decoded)');

        self::assertIsInt(
            $guardAt,
            'the guarded seam must call guardIncomingFrame() — the r1 defect was its absence',
        );
        self::assertIsInt($handleAt, 'the guarded seam must still dispatch via handleMessage()');
        self::assertLessThan(
            $handleAt,
            $guardAt,
            'guard runs BEFORE parse/dispatch (validate-then-charge law: only shaped frames are charged)',
        );
        self::assertStringContainsString(
            'if (!$this->guardIncomingFrame($data)) {',
            $seamText,
            'the guard result must GATE the dispatch (early-return form), not merely precede it',
        );
    }

    // ---------------------------------------------------------- behaviour

    /**
     * HUB-58: the shape gate hands its single depth-4 parse down, so the
     * dispatch path never re-decodes a text frame.
     */
    public function testShapeGateSurfacesSingleParseForTextFrames(): void
    {
        $manager = $this->peerManager();
        $gate = new ReflectionMethod($manager, 'isProtocolShapedFrame');
        $gate->setAccessible(true);

        $parsed = null;
        $args = ['{"type":"hub_hello_ack","n":1}', &$parsed];
        self::assertTrue($gate->invokeArgs($manager, $args));
        self::assertSame(['type' => 'hub_hello_ack', 'n' => 1], $parsed);

        $parsed = null;
        $args = ['{"foo":"bar"}', &$parsed];
        self::assertFalse($gate->invokeArgs($manager, $args));
        self::assertSame(null, $args[1]);

        $parsed = null;
        $args = ['{"type":{"a":{"b":{"c":{"d":1}}}}}', &$parsed];
        self::assertFalse($gate->invokeArgs($manager, $args), 'depth parity with the old depth-4 decode');
        self::assertSame(null, $args[1]);
    }

    /**
     * Under budget: the guard passes the frame and consumes exactly one hit,
     * keyed on the REMOTE peer hub id (`federation_frame:<masterPeerId>` —
     * the same key the master side uses for THIS hub, i.e. one per-link
     * budget seen from either end).
     */
    public function testUnderBudgetPassesWithPerPeerKey(): void
    {
        $hits = [];
        $limiter = new class ($hits) implements \Phlix\Hub\Common\RateLimit\RateLimiterInterface {
            /** @param list<string> $hits */
            public function __construct(public array $hits)
            {
            }

            #[\Override]
            public function hit(string $key): \Phlix\Hub\Common\RateLimit\RateLimitState
            {
                $this->hits[] = $key;

                return new \Phlix\Hub\Common\RateLimit\RateLimitState(1, 5, time() + 60, false, 6);
            }

            #[\Override]
            public function reset(string $key): void
            {
            }

            #[\Override]
            public function peek(string $key): \Phlix\Hub\Common\RateLimit\RateLimitState
            {
                return new \Phlix\Hub\Common\RateLimit\RateLimitState(0, 6, 0, false, 6);
            }
        };

        $manager = $this->peerManager();
        $manager->setReceiveFrameLimiter($limiter);
        $this->setMasterPeerId($manager, 'peer-master-1');

        self::assertTrue($manager->guardIncomingFrame('{"type":"hub_hello_ack"}'));
        self::assertSame(['federation_frame:peer-master-1'], $limiter->hits);
    }

    /**
     * Over budget: frame refused (false), ONE warning carrying the peer id
     * and the frame's byte size, the link dropped via close(), the slot
     * cleared — and the drop SELF-HEALS via the guard's OWN ladder arm (R2
     * revision): the identity-guarded close arm REFUSES this slot-first
     * teardown, so guardIncomingFrame() calls scheduleReconnect() directly,
     * arming exactly one capped-ladder timer (initial 5 s), the same ladder
     * every other link loss re-uses. No proliferation, no dead chain.
     */
    public function testOverBudgetDropsLinkOnceAndReusesTheCappedLadder(): void
    {
        $this->forceWorkermanRuntime();

        // max=1 → the FIRST hit is the limited one (semantics pinned by the
        // sibling client-mount suite).
        $limiter = new RateLimiter(60, 1, 10000, static fn (): int => 3_000_000);

        $manager = $this->peerManager();
        $manager->setReceiveFrameLimiter($limiter);
        $this->setMasterPeerId($manager, 'peer-master-2');

        $closeCount = 0;
        $connection = new AsyncTcpConnection('ws://127.0.0.1:1');
        $connection->onClose = static function () use (&$closeCount, $manager, $connection): void {
            $closeCount++;
            // Reproduce the production arm faithfully (the real closure is
            // created inside establishConnection, which the unit venue
            // cannot keep alive): the identity-guarded handler sees the
            // slot already cleared by the guard and REFUSES to act — the
            // ladder must therefore be armed by the guard itself, which is
            // exactly what this pin now measures.
            $manager->handleLeafClose($connection);
        };
        $this->setMasterConnection($manager, $connection);

        $payload = str_repeat('x', 77);
        self::assertFalse($manager->guardIncomingFrame($payload), 'over-budget frame must be refused');

        self::assertSame(1, $closeCount, 'exactly one link drop per refused frame');
        self::assertNull(
            $this->readProp($manager, 'masterConnection'),
            'the guard must clear the slot before closing (no double-teardown race)',
        );

        $armed = $this->armedTimers();
        self::assertCount(1, $armed, 'the drop must hand the link to exactly one reconnect timer');
        self::assertSame(5.0, $armed[0]['interval'], 'reconnect rides the standard ladder head (5 s)');

        $log = (string) file_get_contents($this->logFile);
        self::assertSame(1, substr_count($log, 'frame budget exceeded'), 'ONE warning line, no amp');
        self::assertStringContainsString('peer-master-2', $log);
        self::assertStringContainsString('"frame_bytes":77', $log);
    }

    /**
     * A second over-budget frame cannot arrive after the drop in production
     * (the socket is gone) — but the guard must still be idempotent-safe:
     * slot already null → refusal is recorded, no close is attempted on a
     * null connection, no extra timers appear.
     */
    public function testRefusalAfterTeardownIsSideEffectFree(): void
    {
        $this->forceWorkermanRuntime();

        $limiter = new RateLimiter(60, 1, 10000, static fn (): int => 4_000_000);
        $manager = $this->peerManager();
        $manager->setReceiveFrameLimiter($limiter);
        $this->setMasterPeerId($manager, 'peer-master-3');
        // Slot never populated (post-teardown shape): null masterConnection.

        $armedBefore = count($this->armedTimers());
        self::assertFalse($manager->guardIncomingFrame('anything'));
        self::assertCount($armedBefore, $this->armedTimers(), 'no timer may be armed by a drop attempt with no socket');

        $log = (string) file_get_contents($this->logFile);
        self::assertSame(1, substr_count($log, 'frame budget exceeded'), 'the refusal is still logged');
    }

    /**
     * Vacuity arm 1 — limiter null (fail-open family law, the shape a hub
     * with an unwireable limiter runs): frames pass, NOTHING is hit.
     */
    public function testNoLimiterInstalledPassesFramesUnlimited(): void
    {
        $manager = $this->peerManager();
        // No setReceiveFrameLimiter() call at all.
        $this->setMasterPeerId($manager, 'peer-master-4');

        self::assertTrue($manager->guardIncomingFrame(str_repeat('y', 40)));
        self::assertSame('', (string) file_get_contents($this->logFile));
    }

    /**
     * Vacuity arm 2 — explicit null install is legal and means unlimited (the
     * worker's fail-open resolver hands exactly this value in).
     */
    public function testNullInstallMeansUnlimited(): void
    {
        $manager = $this->peerManager();
        $manager->setReceiveFrameLimiter(null);
        $this->setMasterPeerId($manager, 'peer-master-5');

        self::assertTrue($manager->guardIncomingFrame('frame'));
    }

    /**
     * Vacuity arm 3 — no dialed peer identity: the guard cannot key a bucket
     * meaningfully, so it passes the frame (belt for pre-ceremony/hand-built
     * states) and never touches a limiter.
     */
    public function testUnsetMasterPeerIdPassesFramesWithoutHits(): void
    {
        $hits = [];
        $limiter = new class ($hits) implements \Phlix\Hub\Common\RateLimit\RateLimiterInterface {
            /** @param list<string> $hits */
            public function __construct(public array $hits)
            {
            }

            #[\Override]
            public function hit(string $key): \Phlix\Hub\Common\RateLimit\RateLimitState
            {
                $this->hits[] = $key;

                return new \Phlix\Hub\Common\RateLimit\RateLimitState(1, 1, time() + 60, true, 1);
            }

            #[\Override]
            public function reset(string $key): void
            {
            }

            #[\Override]
            public function peek(string $key): \Phlix\Hub\Common\RateLimit\RateLimitState
            {
                return new \Phlix\Hub\Common\RateLimit\RateLimitState(0, 1, 0, true, 1);
            }
        };

        $manager = $this->peerManager();
        $manager->setReceiveFrameLimiter($limiter);
        // masterPeerId left '' (never dialed).

        self::assertTrue($manager->guardIncomingFrame('frame'));
        self::assertSame([], $limiter->hits);
    }

    // --------------------------------------------- validate-then-charge (R2)

    /**
     * Review hub__asphp R2-Major: a BURST of malformed frames must leave the
     * budget untouched. Pre-cure, the seam charged the limiter before any
     * shape validation, so hostile junk on a healthy link drove the shared
     * per-peer budget to a drop — the victim's own counter was the DoS lever.
     * Post-cure the seam validates first: unprotocolable frames are dropped
     * FREE (no hit, no ladder, link survives), and the well-formed frame
     * that follows the burst is charged exactly once — proving the gate,
     * not the wiring, is what held the budget intact.
     */
    public function testMalformedBurstLeavesTheBudgetUntouched(): void
    {
        $this->forceWorkermanRuntime();

        $limiter = $this->recordingLimiter();
        $manager = $this->peerManager();
        $manager->setReceiveFrameLimiter($limiter);
        $this->setMasterPeerId($manager, 'peer-burst');
        $connection = new AsyncTcpConnection('ws://127.0.0.1:1');
        $this->setMasterConnection($manager, $connection);

        $junk = [
            '{not json',              // fails the text decode AND the 0x00 envelope head
            'null',                   // valid JSON, not an array
            '{"foo":true}',           // array without a string type — undispatchable
            str_repeat('x', 77),      // oversized-style junk: no envelope head either
        ];
        foreach ($junk as $frame) {
            $manager->handleInboundLeafFrame($frame);
        }

        self::assertSame([], $limiter->hits, 'a malformed burst may not spend one unit of the budget');
        self::assertSame([], $this->armedTimers(), 'the free drops must not arm a reconnect ladder');
        self::assertSame(
            $connection,
            $this->readProp($manager, 'masterConnection'),
            'the live link must survive the whole burst',
        );
        self::assertSame('', (string) file_get_contents($this->logFile), 'free drops log nothing (anti-amp)');

        $manager->handleInboundLeafFrame('{"type":"hub_hello_ack"}');
        self::assertSame(
            ['federation_frame:peer-burst'],
            $limiter->hits,
            'the well-formed frame after the burst pays exactly one hit',
        );
    }

    /**
     * S-tunnel-07 (phlix-hub-tunnel-013) SOURCE LAW: text classification is
     * a pure byte sniff — the classifier must never parse, and no
     * default-depth (512) Json::decodeInbound call may survive anywhere in
     * FederationPeerManager. Pre-cure, isTextFrame() ran the unbounded parse
     * to classify, so hostile junk forced the deepest parse the decoder
     * allows for the CHEAPEST possible outcome (a free drop), and legit
     * frames paid two parses. The bound is structural here: the isTextFrame
     * body contains no decode call at all, and every remaining
     * Json::decodeInbound site in the file passes an explicit depth.
     */
    public function testClassificationSourceLawNoParseNoDefaultDepth(): void
    {
        $method = new ReflectionMethod(FederationPeerManager::class, 'isTextFrame');
        $file = (string) file_get_contents((string) $method->getFileName());
        self::assertNotFalse($file);

        $classifier = implode("\n", array_slice(
            explode("\n", $file),
            $method->getStartLine() - 1,
            $method->getEndLine() - $method->getStartLine() + 1,
        ));
        self::assertStringNotContainsString(
            'decodeInbound',
            $classifier,
            'the classifier must be parse-free (byte sniff only)',
        );

        // Every decode site is depth-bounded: no `Json::decodeInbound($data)`
        // single-argument call shape survives in the file.
        self::assertSame(
            0,
            preg_match('/Json::decodeInbound\(\s*\$data\s*\)/', $file),
            'no default-depth inbound parse may remain in FederationPeerManager',
        );
    }

    /**
     * S-tunnel-07 classification table: the sniff names TEXT CANDIDATES; the
     * shape gate's depth-4 parse remains the authority. A brace-headed
     * syntax corpse is a candidate (and then refused free at the gate);
     * whitespace-prefixed JSON is no longer text (disclosed delta — every
     * estate producer emits json_encode output, which never leads with
     * whitespace); the 0x00 binary envelope head cannot collide with a
     * brace.
     */
    public function testTextCandidateClassificationTable(): void
    {
        $manager = $this->peerManager();
        $sniff = new ReflectionMethod($manager, 'isTextFrame');
        $sniff->setAccessible(true);

        $candidates = ['{"type":"hub_hello_ack"}', '[1,2]', '{', '{not json'];
        foreach ($candidates as $frame) {
            self::assertTrue($sniff->invoke($manager, $frame), "candidate: $frame");
        }

        $nonText = [
            '',                                  // empty is never text
            ' {"type":"hub_hello_ack"}',         // leading whitespace — disclosed delta
            'ping',                              // bare prose was never text
            "\x00\x00\x00\x00\x00\x00\x00",      // binary envelope head (7 bytes)
        ];
        foreach ($nonText as $frame) {
            self::assertFalse($sniff->invoke($manager, $frame), 'not text: ' . addcslashes($frame, "\x00"));
        }
    }

    /**
     * S-tunnel-07: valid JSON nested BEYOND depth 4 is refused by the single
     * bounded gate parse — the frame dies FREE (no hit, no ladder, link
     * intact, log silent) exactly like the malformed burst, but the attacker
     * now pays one depth-4 parse instead of the unbounded default-depth
     * parse the old classifier ran before the gate ever saw it.
     */
    public function testDeepNestedJunkCostsOneBoundedParseAndDropsFree(): void
    {
        $this->forceWorkermanRuntime();

        $limiter = $this->recordingLimiter();
        $manager = $this->peerManager();
        $manager->setReceiveFrameLimiter($limiter);
        $this->setMasterPeerId($manager, 'peer-deep');
        $connection = new AsyncTcpConnection('ws://127.0.0.1:1');
        $this->setMasterConnection($manager, $connection);

        // Valid JSON at every depth the OLD default (512) accepted, past the
        // gate's depth 4 — old code: classify-parsed it (expensive), gate
        // parse threw, free drop. New code: zero-parse classify, one bounded
        // gate parse that dies early, same free drop.
        $manager->handleInboundLeafFrame(
            '{"type":"hub_hello_ack","p":' . str_repeat('[', 40) . str_repeat(']', 40) . '}',
        );

        self::assertSame([], $limiter->hits, 'depth-refused junk is a free drop, budget intact');
        self::assertSame([], $this->armedTimers(), 'the free drop must not arm a reconnect ladder');
        self::assertSame(
            $connection,
            $this->readProp($manager, 'masterConnection'),
            'the live link must survive the depth refusal',
        );
        self::assertSame('', (string) file_get_contents($this->logFile), 'free drops log nothing (anti-amp)');
    }

    /**
     * S-tunnel-07 disclosed delta: a whitespace-prefixed shaped frame is no
     * longer classified text, so it free-drops at the seam instead of
     * paying a hit and dispatching pre-cure. No estate producer emits
     * leading whitespace (json_encode cannot); a peer that DID send one is
     * refused silently and its link is untouched — the safe direction of
     * the delta is pinned here.
     */
    public function testWhitespacePrefixedFrameNowDropsFree(): void
    {
        $this->forceWorkermanRuntime();

        $limiter = $this->recordingLimiter();
        $manager = $this->peerManager();
        $manager->setReceiveFrameLimiter($limiter);
        $this->setMasterPeerId($manager, 'peer-ws');
        $connection = new AsyncTcpConnection('ws://127.0.0.1:1');
        $this->setMasterConnection($manager, $connection);

        $manager->handleInboundLeafFrame(' {"type":"hub_hello_ack"}');

        self::assertSame([], $limiter->hits, 'the reclassified frame never reaches the charge leg');
        self::assertSame([], $this->armedTimers());
        self::assertSame($connection, $this->readProp($manager, 'masterConnection'));
        self::assertSame('', (string) file_get_contents($this->logFile));
    }

    /**
     * The charge side of the same law: WELL-FORMED means protocol-shape
     * (text array with a string type), not "reaches a match arm" — an
     * unknown type is a forward-compatible, dispatch-attempting frame and
     * rides the budget like any other.
     */
    public function testTypedUnknownFrameIsWellFormedAndCharged(): void
    {
        $limiter = $this->recordingLimiter();
        $manager = $this->peerManager();
        $manager->setReceiveFrameLimiter($limiter);
        $this->setMasterPeerId($manager, 'peer-typed');
        $this->setMasterConnection($manager, new AsyncTcpConnection('ws://127.0.0.1:1'));

        $manager->handleInboundLeafFrame('{"type":"not_a_real_frame_type"}');

        self::assertSame(
            ['federation_frame:peer-typed'],
            $limiter->hits,
            'a protocol-shape text frame is charged even when its type has no handler',
        );
    }

    // --------------------------------------- limiter-failure containment (R3)

    /**
     * Review hub__asphp R3 (F-R3-1): the leaf-side charge leg was the third
     * limiter site of the :8805 venue and the only one left bare — a
     * throwing DbRateLimiter (its hit() issues uncaught queries; a dead
     * pool is the ordinary production shape) escaped the onMessage closure
     * into Workerman's callback funnel and took the count=1 resident worker
     * down with every other live link. The cure mirrors the master-side
     * frame gate (FederationWorker::onMessage): catch Throwable, ONE named
     * containment line, treat as unlimited — the frame proceeds, the link
     * is untouched, no ladder is armed. Red at parent: the throwable
     * escapes guardIncomingFrame() verbatim.
     */
    public function testThrowingFrameLimiterFailsOpenWithOneContainmentLine(): void
    {
        $limiter = new class () implements \Phlix\Hub\Common\RateLimit\RateLimiterInterface {
            #[\Override]
            public function hit(string $key): \Phlix\Hub\Common\RateLimit\RateLimitState
            {
                throw new \RuntimeException('dead pool: hit() cannot read');
            }

            #[\Override]
            public function reset(string $key): void
            {
            }

            #[\Override]
            public function peek(string $key): \Phlix\Hub\Common\RateLimit\RateLimitState
            {
                throw new \RuntimeException('dead pool: peek() cannot read');
            }
        };

        $connection = new AsyncTcpConnection('ws://127.0.0.1:1');
        $manager = $this->peerManager();
        $manager->setReceiveFrameLimiter($limiter);
        $this->setMasterPeerId($manager, 'peer-exploding');
        $this->setMasterConnection($manager, $connection);

        self::assertTrue(
            $manager->guardIncomingFrame('{"type":"hub_hello_ack"}'),
            'a throwing limiter must fail OPEN (unlimited) — never limited, never fatal',
        );

        $lines = array_values(array_filter(
            explode("\n", trim((string) file_get_contents($this->logFile))),
            static fn (string $line): bool => trim($line) !== '',
        ));
        self::assertCount(1, $lines, 'exactly one containment line, no error amplification');
        self::assertStringContainsString('frame limiter threw — failing open', $lines[0]);

        self::assertSame([], $this->armedTimers(), 'fail-open must not arm the reconnect ladder');
        self::assertSame(
            $connection,
            $this->readProp($manager, 'masterConnection'),
            'fail-open must not drop the live link',
        );
    }

    /**
     * HUB-15 / HUB-S33: an undecodable binary frame must tear the link down
     * through the shared closeLinkAndReschedule() path — slot cleared, one
     * reconnect timer armed — never a bare close() that leaves the stale
     * masterConnection slot behind (establishConnection() would then refuse
     * every redial as "already connected").
     */
    public function testInvalidFrameTypeClearsSlotAndArmsReconnect(): void
    {
        $this->forceWorkermanRuntime();

        $manager = $this->peerManager();
        $connection = new AsyncTcpConnection('ws://127.0.0.1:1');
        $this->setMasterConnection($manager, $connection);

        // seq=1, type=0xFF (invalid), len=0.
        $bad = pack('NCn', 1, 0xFF, 0);
        (new \ReflectionMethod(FederationPeerManager::class, 'handleBinaryFrame'))
            ->invoke($manager, $bad);

        self::assertNull(
            $this->readProp($manager, 'masterConnection'),
            'a stale slot would make establishConnection() refuse every redial',
        );
        $armed = $this->armedTimers();
        self::assertCount(1, $armed, 'the teardown must hand the link to exactly one reconnect timer');
        self::assertSame(5.0, $armed[0]['interval']);
    }

    // ------------------------------------------------------------- helpers

    /**
     * The always-unlimited limiter recording every key it was asked to
     * charge (the R2 pins observe the CHARGE set, not the verdict). The
     * double lives as a named support class — R3 cure (review hub__asphp
     * F-R3-3): the previous inline anonymous class forced an intersection
     * `@return` psalm cannot infer, and the CI Psalm (tests) job had been
     * red on every push since 42693425.
     */
    private function recordingLimiter(): RecordingFrameBudgetLimiter
    {
        return new RecordingFrameBudgetLimiter();
    }

    /**
     * The setter stores the SAME limiter object (identity, not copy) — the
     * shared-instance law of the :8805 surface: a per-role `new RateLimiter`
     * would double the effective budget with two counters over one key space.
     */
    public function testInstalledLimiterIsRetainedByIdentity(): void
    {
        $limiter = new RateLimiter(60, 120);
        $manager = $this->peerManager();
        $manager->setReceiveFrameLimiter($limiter);

        $stored = (new ReflectionProperty(FederationPeerManager::class, 'receiveFrameLimiter'))
            ->getValue($manager);

        self::assertSame($limiter, $stored);
    }

    private function peerManager(): FederationPeerManager
    {
        return new FederationPeerManager(
            $this->hubRepo,
            $this->createMock(FederationSessionManager::class),
            $this->createMock(FederationLibraryShareRepository::class),
            $this->createMock(FederationAdminDelegationRepository::class),
            $this->createMock(AuditLogger::class),
            new Ed25519KeyManager($this->keyDir . '/ed25519.pem'),
            static fn (): bool => true,
        );
    }

    private function setMasterPeerId(FederationPeerManager $manager, string $peerId): void
    {
        (new ReflectionProperty(FederationPeerManager::class, 'masterPeerId'))
            ->setValue($manager, $peerId);
    }

    private function setMasterConnection(FederationPeerManager $manager, AsyncTcpConnection $conn): void
    {
        (new ReflectionProperty(FederationPeerManager::class, 'masterConnection'))
            ->setValue($manager, $conn);
    }

    private function readProp(FederationPeerManager $manager, string $name): mixed
    {
        return (new ReflectionProperty(FederationPeerManager::class, $name))->getValue($manager);
    }

    /** @return list<array{interval: float, callback: callable}> */
    private function armedTimers(): array
    {
        /** @var array<int, array<int, array{0: callable, 1: array<array-key, mixed>, 2: bool, 3: float}>> $tasks */
        $tasks = (new ReflectionProperty(Timer::class, 'tasks'))->getValue();

        $armed = [];
        foreach ($tasks as $bucket) {
            foreach ($bucket as $task) {
                $armed[] = ['interval' => (float) $task[3], 'callback' => $task[0]];
            }
        }

        return $armed;
    }
}
