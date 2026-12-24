<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Federation;

use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Federation\FederationConnectionManager;
use Phlix\Hub\Federation\FederationPeerManager;
use Phlix\Hub\Federation\FederationPushBridge;
use Phlix\Hub\Federation\FederationPushDispatcher;
use Phlix\Hub\Federation\FederationPushProtocol;
use Phlix\Hub\Relay\FederationWorker;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;

/*
 * S-tunnel-09 — the process-minted COMMAND_EVENT broker secret.
 *
 * Finding phlix-hub-tunnel-043: the :8805 worker subscribes
 * FederationPushProtocol::COMMAND_EVENT on the 127.0.0.1 channel broker,
 * and ANY process that can reach that broker could inject a push command.
 * The dispatcher's per-target isVerified gate kept the blast radius at
 * "forced re-push of already-entitled data" rather than forgery — but the
 * access itself was unauthenticated. The fix is a process-minted secret:
 *
 *  - FederationWorker::start() (master, pre-fork) mints-or-adopts a hex
 *    secret via handoffPushSecret() and exports it (putenv + $_ENV +
 *    $_SERVER) so every forked worker inherits the same value;
 *  - FederationPushBridge (HTTP-worker publisher) attaches it to every
 *    command envelope as FederationPushProtocol::COMMAND_SECRET_FIELD;
 *  - FederationPushDispatcher (subscriber) verifies it FIRST, before any
 *    field parsing or execution: a command without the secret is refused
 *    with no reply (same silence as malformed), and a dispatcher with no
 *    secret to verify against is fail-CLOSED — every command is refused
 *    loudly, because a dispatcher that exists means the master's handoff
 *    was supposed to run and an absent expected value means it did not.
 *
 * ## Behavioural pins here (each is lost if the gate regresses)
 *
 * | mutation                                        | convicts |
 * | ----------------------------------------------- | -------- |
 * | remove the secret gate from onCommand()         | 2, 3     |
 * | refuse a bad secret WITH a reply (oracle leak)  | 3, 4     |
 * | make an unconfigured dispatcher accept          | 5        |
 * | drop the bridge's push_secret envelope key      | 6        |
 * | reorder the envelope keys                       | 6        |
 * | resolve the dispatcher/bridge secret without env| 7, 8     |
 * | mint non-hex / wrong length                     | 9        |
 * | handoff ignored an adopted env value            | 9        |
 * | handoff not exported to getenv/$_ENV/$_SERVER   | 9        |
 * | handoff overriding an operator-pinned value     | 10       |
 * | start() mint moved after the posture throw      | 11       |
 */
final class FederationPushDispatcherTest extends TestCase
{
    /** The secret every object in these tests shares. */
    private const SECRET = 'dispatcher-test-process-secret-0123456789abcdef';

    /**
     * A dispatcher with the house publisher-double shape: every publish the
     * object makes lands in $published (by reference, the estate pattern)
     * so refusals are proven by ZERO publishes — the publisher is the only
     * outbound path from the dispatcher, and an execution that passes the
     * gate lands exactly one reply (see executeLeaf's no-peer-manager arm).
     *
     * @param array<int, array{event: string, data: mixed}> $published
     */
    private function dispatcherWithCollector(array &$published, ?string $secret): FederationPushDispatcher
    {
        $published = [];

        return new FederationPushDispatcher(
            new StructuredLogger('fed-push-dispatcher-test', []),
            new FederationConnectionManager(),
            static function (string $event, mixed $data) use (&$published): void {
                $published[] = ['event' => $event, 'data' => $data];
            },
            null,
            $secret,
        );
    }

    /**
     * The smallest envelope that PASSES every gate when the secret is
     * right: a leaf-scoped share-offer with valid JSON and no leaf peer
     * wired — executeLeaf() then pushes nothing and replies delivered:false
     * exactly once, which proves the gate was CROSSED, not swallowed.
     *
     * @return array<string, mixed>
     */
    private static function leafOfferEnvelope(?string $secret): array
    {
        return [
            'request_id'  => 'req-1',
            'reply_event' => 'reply.event.test',
            'action'      => FederationPushProtocol::ACTION_LEAF_SHARE_OFFER,
            'leaf_hub_id' => '',
            'payload'     => '{"share_id":"share-1"}',
            'push_secret' => $secret,
        ];
    }

    /**
     * Remove COMMAND_SECRET_ENV from the process for one test; returns the
     * prior value (null when it was absent) for restoreProcessSecretEnv().
     */
    private static function clearProcessSecretEnv(): ?string
    {
        $saved = getenv(FederationPushProtocol::COMMAND_SECRET_ENV);

        putenv(FederationPushProtocol::COMMAND_SECRET_ENV);

        return false === $saved ? null : $saved;
    }

    private static function restoreProcessSecretEnv(?string $saved): void
    {
        putenv(
            null === $saved
                ? FederationPushProtocol::COMMAND_SECRET_ENV
                : FederationPushProtocol::COMMAND_SECRET_ENV . '=' . $saved,
        );
    }

    public function testTheEnvelopeFieldAndEnvNameAreTheWireAndConfigContract(): void
    {
        // These two strings are the wire contract (field name) and the
        // operator contract (env var name); renaming either without
        // coordination across the estate documents is exactly what the
        // pin prevents.
        self::assertSame('push_secret', FederationPushProtocol::COMMAND_SECRET_FIELD);
        self::assertSame('HUB_FEDERATION_PUSH_SECRET', FederationPushProtocol::COMMAND_SECRET_ENV);
    }

    public function testACommandCarryingTheProcessSecretIsExecuted(): void
    {
        $published = [];
        $dispatcher = $this->dispatcherWithCollector($published, self::SECRET);

        $dispatcher->onCommand(self::leafOfferEnvelope(self::SECRET));

        self::assertCount(
            1,
            $published,
            'a correct-secret command must cross the gate and reach executeLeaf — the '
            . 'whole point of the gate is that it refuses, never that it swallows valid work',
        );
        self::assertSame('reply.event.test', $published[0]['event']);
        self::assertSame(
            ['request_id' => 'req-1', 'delivered' => false],
            $published[0]['data'],
            'delivered:false here is executeLeaf\'s measured "no leaf peer wired" answer, '
            . 'which only runs AFTER the secret gate passed',
        );
    }

    /**
     * S-tunnel-53 (finding hub-tunnel-059): the leaf command payload is read
     * through the shared Json::decodeInbound seam with an explicit depth.
     * Malformed bytes take the seam's documented null arm and land in the
     * existing measured-false reply — the same honest `delivered: false` the
     * bare decode's false produced, and the peer manager is never touched.
     */
    public function testAMalformedLeafPayloadAnswersMeasuredFalse(): void
    {
        $peerManager = $this->createMock(FederationPeerManager::class);
        $peerManager->expects(self::never())->method('pushLibraryShare');

        $published = [];
        $dispatcher = new FederationPushDispatcher(
            new StructuredLogger('fed-push-dispatcher-test', []),
            new FederationConnectionManager(),
            static function (string $event, mixed $data) use (&$published): void {
                $published[] = ['event' => $event, 'data' => $data];
            },
            $peerManager,
            self::SECRET,
        );

        $envelope = self::leafOfferEnvelope(self::SECRET);
        $envelope['payload'] = '{"share_id":"share-1",';

        $dispatcher->onCommand($envelope);

        self::assertCount(1, $published, 'undecodable payload is answered, not silenced — the false was measured');
        self::assertSame(
            ['request_id' => 'req-1', 'delivered' => false],
            $published[0]['data'],
        );
    }

    /**
     * The seam's second class: a payload nested past the flat-object ceiling
     * is a structural impossibility for a command envelope this controller
     * mints (every field is re-narrowed as a string), so the seam RETHROWS
     * JsonException — and this site maps it onto the same measured-false
     * answer (the JwtHeader adoption precedent). Nothing may throw out of a
     * resident channel subscriber, and nothing undecodable is half-sent.
     */
    public function testAnOverDeepLeafPayloadAnswersMeasuredFalse(): void
    {
        $peerManager = $this->createMock(FederationPeerManager::class);
        $peerManager->expects(self::never())->method('pushLibraryShare');

        $published = [];
        $dispatcher = new FederationPushDispatcher(
            new StructuredLogger('fed-push-dispatcher-test', []),
            new FederationConnectionManager(),
            static function (string $event, mixed $data) use (&$published): void {
                $published[] = ['event' => $event, 'data' => $data];
            },
            $peerManager,
            self::SECRET,
        );

        $envelope = self::leafOfferEnvelope(self::SECRET);
        // Nested four levels deep — past the seam's depth-2 flat-object cap
        // (k levels need a depth argument of k+1; PHP counts the root, so
        // the cap admits one). Every offer field IS present at the top
        // level, so a bare 512-depth decode would decode this and call
        // pushLibraryShare — which this test forbids. The ceiling is what
        // refuses it, as the seam's structural class.
        $envelope['payload'] = json_encode([
            'share_id' => 'share-1',
            'library_id' => 'lib-1',
            'library_name' => 'My Movies',
            'permission' => 'read',
            'junk' => ['a' => ['b' => 1]],
        ], JSON_THROW_ON_ERROR);

        $dispatcher->onCommand($envelope);

        self::assertCount(1, $published, 'depth exhaustion takes the same honest delivered:false arm');
        self::assertSame(
            ['request_id' => 'req-1', 'delivered' => false],
            $published[0]['data'],
        );
    }

    /**
     * The cap must not break the legitimate shape: the controller mints the
     * offer payload as a FLAT object of strings (FederationController's
     * json_encode of share_id/library_id/library_name/permission) — one
     * bracket level, inside the seam's depth-2 ceiling — and it must still
     * reach the push arm intact.
     */
    public function testTheFlatLeafOfferPayloadStillCrossesTheSeamCap(): void
    {
        $peerManager = $this->createMock(FederationPeerManager::class);
        $peerManager->expects(self::once())
            ->method('pushLibraryShare')
            ->with('share-1', 'lib-1', 'My Movies', 'read')
            ->willReturn(true);

        $published = [];
        $dispatcher = new FederationPushDispatcher(
            new StructuredLogger('fed-push-dispatcher-test', []),
            new FederationConnectionManager(),
            static function (string $event, mixed $data) use (&$published): void {
                $published[] = ['event' => $event, 'data' => $data];
            },
            $peerManager,
            self::SECRET,
        );

        $envelope = self::leafOfferEnvelope(self::SECRET);
        // The exact shape FederationController mints for a leaf offer.
        $envelope['payload'] = json_encode([
            'share_id' => 'share-1',
            'library_id' => 'lib-1',
            'library_name' => 'My Movies',
            'permission' => 'read',
        ], JSON_THROW_ON_ERROR);

        $dispatcher->onCommand($envelope);

        self::assertCount(1, $published);
        self::assertSame(
            ['request_id' => 'req-1', 'delivered' => true],
            $published[0]['data'],
            'the depth cap admits the real wire shape — adoption held the contract',
        );
    }

    public function testACommandWithNoSecretFieldIsRefusedWithNoReply(): void
    {
        $published = [];
        $dispatcher = $this->dispatcherWithCollector($published, self::SECRET);

        $envelope = self::leafOfferEnvelope(self::SECRET);
        unset($envelope[FederationPushProtocol::COMMAND_SECRET_FIELD]);

        $dispatcher->onCommand($envelope);

        self::assertSame(
            [],
            $published,
            'a same-host foreign process injecting a COMMAND_EVENT envelope must be refused '
            . 'with NO reply at all — replying to refusals would hand it a validation oracle, '
            . 'the same silence the malformed doctrine keeps',
        );
    }

    public function testACommandWithAForeignSecretIsRefusedWithNoReply(): void
    {
        $published = [];
        $dispatcher = $this->dispatcherWithCollector($published, self::SECRET);

        $dispatcher->onCommand(self::leafOfferEnvelope('some-other-process-secret'));

        self::assertSame(
            [],
            $published,
            'a wrong secret must behave exactly like a missing one — no reply, no execution',
        );
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function unusableSuppliedSecrets(): array
    {
        return [
            'null'   => [null],
            'empty'  => [''],
            'zero'   => [0],
            'true'   => [true],
            'array'  => [['x', 'y']],
            'object' => [new \stdClass()],
        ];
    }

    #[DataProvider('unusableSuppliedSecrets')]
    public function testANonStringOrEmptySuppliedSecretIsRefused(mixed $supplied): void
    {
        $published = [];
        $dispatcher = $this->dispatcherWithCollector($published, self::SECRET);

        $envelope = self::leafOfferEnvelope(null);
        $envelope[FederationPushProtocol::COMMAND_SECRET_FIELD] = $supplied;

        $dispatcher->onCommand($envelope);

        self::assertSame(
            [],
            $published,
            'the gate type-checks before it value-checks: no non-string shape (and no '
            . 'empty string) is ever compared, so no attacker can probe the expected value',
        );
    }

    public function testADispatcherWithoutAnyProcessSecretRefusesEverything(): void
    {
        $saved = self::clearProcessSecretEnv();
        try {
            // The dispatcher is constructed by the container inside a forked
            // :8805 child — the env handoff is what reaches it. No parameter
            // AND no env means the master never minted (or this is not the
            // hub's own broker consumer). Accept-any in that shape re-opens
            // the exact hole the step closes, so the posture is fail-CLOSED.
            $published = [];
            $dispatcher = $this->dispatcherWithCollector($published, null);

            $dispatcher->onCommand(self::leafOfferEnvelope('anything'));
            $dispatcher->onCommand(self::leafOfferEnvelope(null));

            self::assertSame(
                [],
                $published,
                'an unconfigured dispatcher must refuse every command, even one carrying a '
                . 'secret — a perfectly-formed envelope proves nothing when there is no '
                . 'expected value to verify it against',
            );
        } finally {
            self::restoreProcessSecretEnv($saved);
        }
    }

    public function testTheDispatcherAdoptsTheEnvironmentSecretWhenNoParameterIsGiven(): void
    {
        // The container factory passes no secret (it is not in the step's
        // file list and must not need editing): the dispatcher self-reads
        // COMMAND_SECRET_ENV. Scope the env write to this method.
        putenv(FederationPushProtocol::COMMAND_SECRET_ENV . '=' . self::SECRET);
        try {
            $published = [];
            $dispatcher = $this->dispatcherWithCollector($published, null);

            $dispatcher->onCommand(self::leafOfferEnvelope(self::SECRET));

            self::assertCount(1, $published, 'a null-parameter dispatcher must execute '
                . 'what the env secret authorises — this is the production wiring shape');
        } finally {
            // Restore to absent (the outer default for the suite: no other
            // test in the repo reads this variable, and every writer in
            // this file restores in its own finally).
            putenv(FederationPushProtocol::COMMAND_SECRET_ENV);
        }
    }

    public function testTheBridgeAttachesTheSecretAsTheSixthEnvelopeField(): void
    {
        $published = [];
        $bridge = null;
        $bridge = new FederationPushBridge(
            new StructuredLogger('fed-push-dispatcher-test', []),
            static function (string $event, array $data) use (&$bridge, &$published): void {
                $published[] = ['event' => $event, 'data' => $data];

                /** @var mixed $requestId */
                $requestId = $data['request_id'] ?? null;
                /** @var FederationPushBridge $bridge */
                $bridge->onReply(['request_id' => $requestId, 'delivered' => true]);
            },
            null,
            self::SECRET,
        );

        self::assertTrue(
            $bridge->dispatch(
                FederationPushProtocol::ACTION_LEAF_SHARE_REVOCATION,
                '',
                '{"share_id":"share-1"}',
            ),
        );

        self::assertCount(1, $published);
        self::assertSame(FederationPushProtocol::COMMAND_EVENT, $published[0]['event']);
        self::assertSame(
            ['request_id', 'reply_event', 'action', 'leaf_hub_id', 'payload', 'push_secret'],
            array_keys($published[0]['data']),
            'the secret rides as the SIXTH key — every legacy key keeps its name and position, '
            . 'and the field order itself is the documented wire shape',
        );
        self::assertSame(
            self::SECRET,
            $published[0]['data'][FederationPushProtocol::COMMAND_SECRET_FIELD],
            'the value published is exactly the secret the process handed off',
        );
    }

    public function testTheBridgeResolvesTheSecretFromTheEnvironmentAndMarksItEmptyOtherwise(): void
    {
        // Configured shape: env-only (no parameter) publishes the env value.
        putenv(FederationPushProtocol::COMMAND_SECRET_ENV . '=' . self::SECRET);
        try {
            $published = [];
            $bridge = null;
            $bridge = new FederationPushBridge(
                new StructuredLogger('fed-push-dispatcher-test', []),
                static function (string $event, array $data) use (&$bridge, &$published): void {
                    $published[] = ['event' => $event, 'data' => $data];

                    /** @var mixed $requestId */
                    $requestId = $data['request_id'] ?? null;
                    /** @var FederationPushBridge $bridge */
                    $bridge->onReply(['request_id' => $requestId, 'delivered' => true]);
                },
            );

            $bridge->dispatch(FederationPushProtocol::ACTION_LEAF_SHARE_REVOCATION, '', '{"share_id":"share-1"}');

            self::assertSame(
                self::SECRET,
                $published[0]['data'][FederationPushProtocol::COMMAND_SECRET_FIELD],
                'a parameter-less bridge in a minted process publishes the env secret',
            );
        } finally {
            putenv(FederationPushProtocol::COMMAND_SECRET_ENV);
        }

        // Unconfigured shape: the key is ALWAYS present — empty, never
        // absent — so the envelope never forks between publishers.
        $saved = self::clearProcessSecretEnv();
        try {
            $unpublished = [];
            $bare = null;
            $bare = new FederationPushBridge(
                new StructuredLogger('fed-push-dispatcher-test', []),
                static function (string $event, array $data) use (&$bare, &$unpublished): void {
                    $unpublished[] = ['event' => $event, 'data' => $data];

                    /** @var mixed $requestId */
                    $requestId = $data['request_id'] ?? null;
                    /** @var FederationPushBridge $bare */
                    $bare->onReply(['request_id' => $requestId, 'delivered' => true]);
                },
            );

            $bare->dispatch(FederationPushProtocol::ACTION_CLOSE_PEER, 'leaf-x', '');

            self::assertArrayHasKey(FederationPushProtocol::COMMAND_SECRET_FIELD, $unpublished[0]['data']);
            self::assertSame(
                '',
                $unpublished[0]['data'][FederationPushProtocol::COMMAND_SECRET_FIELD],
                'an unconfigured bridge publishes the empty marker (which the fail-closed '
                . 'dispatcher refuses) rather than a shape-varying envelope',
            );
        } finally {
            self::restoreProcessSecretEnv($saved);
        }
    }

    public function testHandoffMintsARandomHexSecretAndExportsItEverywhere(): void
    {
        $savedEnv = self::clearProcessSecretEnv();
        $savedGet = $_ENV[FederationPushProtocol::COMMAND_SECRET_ENV] ?? null;
        $savedServer = $_SERVER[FederationPushProtocol::COMMAND_SECRET_ENV] ?? null;
        unset($_ENV[FederationPushProtocol::COMMAND_SECRET_ENV], $_SERVER[FederationPushProtocol::COMMAND_SECRET_ENV]);
        try {
            $secret = FederationWorker::handoffPushSecret();

            self::assertMatchesRegularExpression(
                '/^[0-9a-f]{' . (FederationWorker::PUSH_SECRET_BYTES * 2) . '}$/D',
                $secret,
                'the mint is 32 random bytes rendered hex — length and charset are the '
                . 'operator-visible contract (grep-able in logs of a mis-wired deploy)',
            );

            // A second call adopts: the master may hand off again on a
            // re-start path, and children forked at different times MUST
            // agree on one value.
            self::assertSame($secret, FederationWorker::handoffPushSecret(), 'the handoff is idempotent');

            self::assertSame($secret, getenv(FederationPushProtocol::COMMAND_SECRET_ENV));
            self::assertSame($secret, $_ENV[FederationPushProtocol::COMMAND_SECRET_ENV] ?? null);
            self::assertSame($secret, $_SERVER[FederationPushProtocol::COMMAND_SECRET_ENV] ?? null);
        } finally {
            self::restoreProcessSecretEnv($savedEnv);
            if (null === $savedGet) {
                unset($_ENV[FederationPushProtocol::COMMAND_SECRET_ENV]);
            } else {
                $_ENV[FederationPushProtocol::COMMAND_SECRET_ENV] = $savedGet;
            }
            if (null === $savedServer) {
                unset($_SERVER[FederationPushProtocol::COMMAND_SECRET_ENV]);
            } else {
                $_SERVER[FederationPushProtocol::COMMAND_SECRET_ENV] = $savedServer;
            }
        }
    }

    public function testHandoffAdoptsAnOperatorPinnedSecretVerbatim(): void
    {
        // An env-pinned deployment (container spec, ansible) pre-dates the
        // process; the handoff must adopt that value, never replace it.
        putenv(FederationPushProtocol::COMMAND_SECRET_ENV . '=operator-pinned-pre-secret');
        try {
            self::assertSame('operator-pinned-pre-secret', FederationWorker::handoffPushSecret());
        } finally {
            putenv(FederationPushProtocol::COMMAND_SECRET_ENV);
        }
    }

    public function testStartHandsOffTheSecretBeforeTheTlsPostureThrow(): void
    {
        // The M22 posture gate throws before any listener exists when
        // require_tls is set without TLS — and the handoff line precedes
        // it: a federation-skipped master must still leave every other
        // broker consumer with a consistent secret rather than children
        // discovering a missing one (fail-closed refusals of legitimate
        // traffic are the bug this pin prevents).
        $saved = self::clearProcessSecretEnv();
        $savedGet = $_ENV[FederationPushProtocol::COMMAND_SECRET_ENV] ?? null;
        $savedServer = $_SERVER[FederationPushProtocol::COMMAND_SECRET_ENV] ?? null;
        unset($_ENV[FederationPushProtocol::COMMAND_SECRET_ENV], $_SERVER[FederationPushProtocol::COMMAND_SECRET_ENV]);
        try {
            $worker = new FederationWorker(
                new class implements ContainerInterface {
                    #[\Override]
                    public function get(string $id): mixed
                    {
                        return null;
                    }

                    #[\Override]
                    public function has(string $id): bool
                    {
                        return false;
                    }
                },
                18899,
                requireTls: true,
            );

            try {
                $worker->start();
                self::fail('require_tls without TLS material must throw at start() before any bind');
            } catch (RuntimeException $thrown) {
                // The throw is the posture; the point of the test is what
                // the master left behind on its way out.
                self::assertMatchesRegularExpression(
                    '/^[0-9a-f]{' . (FederationWorker::PUSH_SECRET_BYTES * 2) . '}$/D',
                    (string) getenv(FederationPushProtocol::COMMAND_SECRET_ENV),
                    'start() must mint the broker secret before the posture check can abort it',
                );
            }
        } finally {
            self::restoreProcessSecretEnv($saved);
            if (null === $savedGet) {
                unset($_ENV[FederationPushProtocol::COMMAND_SECRET_ENV]);
            } else {
                $_ENV[FederationPushProtocol::COMMAND_SECRET_ENV] = $savedGet;
            }
            if (null === $savedServer) {
                unset($_SERVER[FederationPushProtocol::COMMAND_SECRET_ENV]);
            } else {
                $_SERVER[FederationPushProtocol::COMMAND_SECRET_ENV] = $savedServer;
            }
        }
    }
}
