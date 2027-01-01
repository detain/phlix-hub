<?php

/**
 * Phlix hub component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit;

use Phlix\Hub\Application;
use Channel\Client as ChannelClient;
use Phlix\Hub\Common\Logger\LogChannels;
use Phlix\Hub\Common\Logger\LoggerFactory;
use Phlix\Hub\Federation\FederationPushBridge;
use Phlix\Hub\Relay\RelayProxyBridge;
use Phlix\Hub\SyncPlay\ChannelPendingCommandPusher;
use Phlix\Hub\SyncPlay\PendingCommandPusherInterface;
use Phlix\Hub\Tests\Support\RecordingServiceContainer;
use Phlix\Hub\Tests\Support\TempLoggerCapture;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;

/**
 * S-hub-edge-39 (phlix-hub-edge-050): the HTTP worker's four broker legs
 * (ChannelClient connect, relay-proxy bridge, pending-command pusher,
 * federation push bridge) used to share ONE broad try/catch that reported
 * every failure under a single 'HTTP worker channel init failed' token.
 *
 * These tests drive the extracted seam {@see
 * Application::bootHttpWorkerChannels()} through its injectable $connect /
 * $subscribe boundaries (the vendor broker only fails synchronously outside a
 * workerman event loop, so the seams are what make real boot isolation
 * observable) and prove, against the REAL emitted log lines:
 *
 *  - a throw in the connect leg still lets all three subscription legs
 *    attempt their container resolution;
 *  - each leg failure logs its OWN distinct token (and only that one);
 *  - a failing subscription in one leg does not block the later legs;
 *  - a healthy boot subscribes all three unique reply events and logs
 *    nothing;
 *  - the old catch-all token is extinct from the source.
 *
 * @package Phlix\Hub\Tests\Unit
 */
final class ApplicationWorkerStartIsolationTest extends TestCase
{
    use TempLoggerCapture;

    /** Tokens under test — one per leg, exactly as the seam emits them. */
    private const CONNECT_TOKEN = 'Relay proxy: HTTP worker channel broker connect failed';
    private const BRIDGE_TOKEN = 'Relay proxy: HTTP worker relay-proxy bridge subscription failed';
    private const PENDING_TOKEN = 'Relay proxy: HTTP worker pending-command pusher subscription failed';
    private const FEDERATION_TOKEN = 'Relay proxy: HTTP worker federation push subscription failed';
    private const OLD_CATCH_ALL_TOKEN = 'Relay proxy: HTTP worker channel init failed';

    private const RELAY_EVENT = 'phlix.test.relay.proxy.reply.iso';
    private const PENDING_EVENT = 'phlix.test.syncplay.pending.reply.iso';
    private const FEDERATION_EVENT = 'phlix.test.federation.push.reply.iso';

    #[\Override]
    protected function setUp(): void
    {
        $this->startLoggerCapture();
    }

    #[\Override]
    protected function tearDown(): void
    {
        // r1 major made the seam WATCH the vendor's async signals: driving it
        // here assigns ChannelClient::$onConnect/$onClose process-globally, and
        // a stale closure pointing at this class's dead fakes must not leak
        // into a later suite that boots the real client (mirrors the reset in
        // ApplicationBrokerConnectBackoffTest).
        /** @psalm-suppress InvalidPropertyAssignmentValue */
        // @phpstan-ignore assign.propertyType
        ChannelClient::$onConnect = null;
        /** @psalm-suppress InvalidPropertyAssignmentValue */
        // @phpstan-ignore assign.propertyType
        ChannelClient::$onClose  = null;
        $this->stopLoggerCapture();
    }

    /**
     * Invoke the private static seam with explicit test seams.
     *
     * @param (callable(string, int): void)|null       $connect
     * @param (callable(string, callable): void)|null  $subscribe
     */
    private function bootChannels(
        RecordingServiceContainer $container,
        ?callable $connect,
        ?callable $subscribe,
    ): void {
        $method = new ReflectionMethod(Application::class, 'bootHttpWorkerChannels');
        $method->invoke(null, '127.0.0.1', 1881, $container, $connect, $subscribe);
    }

    public function testConnectFailureStillAttemptsAllThreeSubscriptionLegs(): void
    {
        // No presets, no declared failures: every id resolves to a
        // wrong-type object, so the legs skip silently AFTER attempting.
        $container = new RecordingServiceContainer();
        $connectCalls = 0;

        $connect = static function (string $host, int $port) use (&$connectCalls): void {
            $connectCalls++;
            throw new RuntimeException('broker refused connect on ' . $host . ':' . $port);
        };
        $subscribe = static function (string $event, callable $handler): void {
            // Never reached: every service is the wrong type.
        };

        $this->bootChannels($container, $connect, $subscribe);

        $output = $this->capturedLoggerOutput();

        $this->assertSame(1, $connectCalls, 'the connect leg ran once');
        // The acceptance core: connect DIED, yet every subscription leg still
        // attempted its container resolution (none was skipped behind a
        // shared catch).
        $this->assertSame(
            [
                RelayProxyBridge::class,
                PendingCommandPusherInterface::class,
                FederationPushBridge::class,
            ],
            $container->requestedIds(),
            'all three legs resolved even though the connect leg threw',
        );
        $this->assertStringContainsString(self::CONNECT_TOKEN, $output);
        $this->assertStringNotContainsString(self::BRIDGE_TOKEN, $output);
        $this->assertStringNotContainsString(self::PENDING_TOKEN, $output);
        $this->assertStringNotContainsString(self::FEDERATION_TOKEN, $output);
        $this->assertStringNotContainsString(
            self::OLD_CATCH_ALL_TOKEN,
            $output,
            'the single catch-all token must never be emitted again',
        );
    }

    public function testEachLegFailureLogsItsOwnDistinctToken(): void
    {
        // bridge get THROWS, pending resolves real but its subscribe fails,
        // federation resolves wrong-type (silently skipped, no token).
        $pending = $this->pendingPusher();
        $container = new RecordingServiceContainer(
            [PendingCommandPusherInterface::class => $pending],
            [RelayProxyBridge::class],
        );

        $connect = static function (string $host, int $port): void {
            throw new RuntimeException('connect refused');
        };
        $subscribe = static function (string $event, callable $handler) use ($pending): void {
            if ($event === $pending->replyEvent()) {
                throw new RuntimeException('broker refused subscribe for ' . $event);
            }
        };

        $this->bootChannels($container, $connect, $subscribe);

        $output = $this->capturedLoggerOutput();

        $this->assertStringContainsString(self::CONNECT_TOKEN, $output, 'connect leg token');
        $this->assertStringContainsString(self::BRIDGE_TOKEN, $output, 'bridge leg token');
        $this->assertStringContainsString(self::PENDING_TOKEN, $output, 'pending leg token');
        $this->assertStringNotContainsString(self::FEDERATION_TOKEN, $output);
        $this->assertStringNotContainsString(self::OLD_CATCH_ALL_TOKEN, $output);

        // The three emitted tokens are pairwise distinct — the very property
        // the finding asked for (operator can tell WHICH subsystem died).
        $emitted = array_values(array_filter(
            [self::CONNECT_TOKEN, self::BRIDGE_TOKEN, self::PENDING_TOKEN, self::FEDERATION_TOKEN],
            static fn (string $token): bool => str_contains($output, $token),
        ));
        $this->assertSame(
            [self::CONNECT_TOKEN, self::BRIDGE_TOKEN, self::PENDING_TOKEN],
            $emitted,
            'exactly the three failing legs logged, each under its own token',
        );
    }

    public function testBridgeSubscribeFailureDoesNotBlockPendingCommandLeg(): void
    {
        $bridge = $this->bridge();
        $pending = $this->pendingPusher();
        $container = new RecordingServiceContainer([
            RelayProxyBridge::class => $bridge,
            PendingCommandPusherInterface::class => $pending,
        ]);

        $connect = static function (string $host, int $port): void {
            // Healthy broker.
        };
        $subscribed = [];
        $subscribe = static function (string $event, callable $handler) use (&$subscribed, $bridge): void {
            if ($event === $bridge->replyEvent()) {
                throw new RuntimeException('broker refused the bridge event');
            }
            $subscribed[] = $event;
        };

        $this->bootChannels($container, $connect, $subscribe);

        $output = $this->capturedLoggerOutput();

        $this->assertStringContainsString(self::BRIDGE_TOKEN, $output);
        $this->assertStringNotContainsString(self::PENDING_TOKEN, $output);
        $this->assertSame(
            [$pending->replyEvent()],
            $subscribed,
            'the later leg still subscribed after the earlier leg failed',
        );
    }

    public function testHealthyBootSubscribesAllThreeReplyEventsWithNoErrors(): void
    {
        $bridge = $this->bridge();
        $pending = $this->pendingPusher();
        $federation = $this->federationBridge();
        $container = new RecordingServiceContainer([
            RelayProxyBridge::class => $bridge,
            PendingCommandPusherInterface::class => $pending,
            FederationPushBridge::class => $federation,
        ]);

        $connectArgs = [];
        $connect = static function (string $host, int $port) use (&$connectArgs): void {
            $connectArgs = [$host, $port];
        };
        $subscribed = [];
        $subscribe = static function (string $event, callable $handler) use (&$subscribed): void {
            $subscribed[] = $event;
        };

        $this->bootChannels($container, $connect, $subscribe);

        $this->assertSame(['127.0.0.1', 1881], $connectArgs);
        $this->assertSame(
            [$bridge->replyEvent(), $pending->replyEvent(), $federation->replyEvent()],
            $subscribed,
            'all three unique reply events subscribed, in boot order',
        );
        $this->assertSame('', $this->capturedLoggerOutput(), 'a healthy boot logs nothing');
    }

    public function testCatchAllTokenIsExtinctAndFourTokensLiveOnceInSource(): void
    {
        $source = file_get_contents(__DIR__ . '/../../src/Application.php');
        $this->assertIsString($source);

        $this->assertStringNotContainsString(
            self::OLD_CATCH_ALL_TOKEN,
            $source,
            'no single catch-all remains in Application.php',
        );
        foreach (
            [
                self::CONNECT_TOKEN,
                self::BRIDGE_TOKEN,
                self::FEDERATION_TOKEN,
                self::PENDING_TOKEN,
            ] as $token
        ) {
            $this->assertSame(
                1,
                substr_count($source, "'" . $token . "'"),
                'token pinned exactly once at its own leg: ' . $token,
            );
        }
    }

    private function bridge(): RelayProxyBridge
    {
        return new RelayProxyBridge(
            LoggerFactory::get(LogChannels::RELAY),
            static function (string $event, array $data): void {
                // never publishes in these tests
            },
            self::RELAY_EVENT,
        );
    }

    private function pendingPusher(): ChannelPendingCommandPusher
    {
        return new ChannelPendingCommandPusher(
            LoggerFactory::get(LogChannels::RELAY),
            static function (string $event, array $data): void {
                // never publishes in these tests
            },
            self::PENDING_EVENT,
        );
    }

    private function federationBridge(): FederationPushBridge
    {
        return new FederationPushBridge(
            LoggerFactory::get(LogChannels::RELAY),
            static function (string $event, array $data): void {
                // never publishes in these tests
            },
            self::FEDERATION_EVENT,
        );
    }
}
