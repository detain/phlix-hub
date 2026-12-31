<?php

/**
 * S-tunnel-046 (finding hub-tunnel-031): IPv4 address-family fallback for the
 * async version-marker fetcher — the shared shape with the federation leaf dial.
 *
 * The vendored `workerman/http-client` pool dials ONLY the first getaddrinfo
 * answer (same root cause the class docblock already documents for the Fastly
 * POP). When that answer is a black-holed IPv6 route while the A record
 * answers, every fetch dies on every retry — and the pre-existing
 * api.github.com HOST fallback cannot cure it, because it is a different
 * HOST, not a different FAMILY of the same host. This fetcher now rotates to
 * the NEXT FAMILY (bounded), pinning the original hostname for TLS identity
 * (peer_name on the rotation client + the request's Host header) so a family
 * fallback can never downgrade or mis-verify a mandated-TLS fetch (the
 * tunnel-003 posture law, restated here).
 *
 * Every leg here runs on the RecordingVersionHttpClient double — no socket is
 * opened, so the pinned-address/Host-header/peer_name facts are asserted at
 * the seam, and the "connects" leg is proven by driving the rotated leg's
 * success callback (the double's contract for a connected fetch), exactly as
 * the existing Fastly-fallback pins in this suite do.
 *
 * @copyright 2026 Phlix
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Hub\Updates;

use Phlix\Hub\Hub\Updates\AsyncVersionMarkerFetcher;
use Phlix\Hub\Tests\Support\Updates\RecordingVersionHttpClient;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;
use Workerman\Http\Client;

/**
 * @package Phlix\Hub\Tests\Unit\Hub\Updates
 */
final class AsyncVersionMarkerFamilyFallbackTest extends TestCase
{
    private const RAW_URL = 'https://raw.githubusercontent.com/detain/phlix-hub/master/VERSION';

    /** @return (callable(string): list<string>) */
    private function resolver(string ...$addresses): callable
    {
        return static fn (): array => array_values($addresses);
    }

    /** A minimal PSR-7-ish response carrying `$body`. */
    private function response(string $body): object
    {
        return new class ($body) {
            public function __construct(private readonly string $body)
            {
            }

            public function getBody(): string
            {
                return $this->body;
            }
        };
    }

    /**
     * ACCEPTANCE (the brief's minimum marker leg): a transport error on the
     * first (unpinned) family re-issues the SAME marker against the NEXT
     * family pinned as a literal, with the original hostname preserved in the
     * Host header; a success there is a clean completion.
     */
    public function testAFamilyErrorRotatesToThePinnedARecordAndConnects(): void
    {
        $client  = new RecordingVersionHttpClient();
        $fetcher = new AsyncVersionMarkerFetcher(5, $client, $this->resolver('::1', '127.0.0.1'));

        $seen = [];
        $fetcher->fetch(self::RAW_URL, static function (?string $body, ?string $error) use (&$seen): void {
            $seen[] = [$body, $error];
        });

        // Leg 0 is the historical unpinned dial of the raw host.
        self::assertSame(1, $client->requestCount());
        self::assertSame(self::RAW_URL, $client->urlOf(0), 'leg 0 dials the configured host unpinned');

        // The first family black-holes.
        ($client->errorOf(0))(new RuntimeException('connect ::1 timed out'));

        self::assertSame([], $seen, 'a rotated family leg is in flight; nothing completes yet');
        self::assertSame(2, $client->requestCount(), 'exactly one family rotation leg');

        // The rotated leg pins the A record as a literal, same scheme/port/path.
        self::assertSame(
            'https://127.0.0.1/detain/phlix-hub/master/VERSION',
            $client->urlOf(1),
            'the fallback dials the next family as a literal, path preserved',
        );

        // TLS identity + virtual-host identity survive the address swap.
        $headers = $client->optionsOf(1)['headers'] ?? null;
        self::assertIsArray($headers, 'the rotated leg carries a Host header');
        self::assertSame(
            'raw.githubusercontent.com',
            $headers['Host'] ?? null,
            'the Host header keeps the ORIGINAL hostname, not the fallback address',
        );

        // The pinned A family connects.
        ($client->successOf(1))($this->response("1.2.3\n"));
        self::assertSame([["1.2.3\n", null]], $seen, 'a successful family rotation is a clean status');
    }

    /**
     * BOUNDED rotation: a host with more candidates than the cap dials at most
     * MAX_FAMILY_LEGS family legs (leg 0 unpinned + the cap-1 pinned), then
     * falls through to the pre-existing api.github.com HOST fallback. This is
     * the mutation target for "rotation cannot loop forever".
     */
    public function testRotationIsBoundedThenFallsBackToTheHostLeg(): void
    {
        $client  = new RecordingVersionHttpClient();
        // 6 candidates: leg 0 + up to (MAX_FAMILY_LEGS-1)=3 pinned = 4 family legs.
        $fetcher = new AsyncVersionMarkerFetcher(
            5,
            $client,
            $this->resolver('::1', '2001:db8::1', '127.0.0.1', '127.0.0.2', '127.0.0.3', '127.0.0.4'),
        );

        $seen = [];
        $fetcher->fetch(self::RAW_URL, static function (?string $body, ?string $error) use (&$seen): void {
            $seen[] = [$body, $error];
        });

        // Fail every family leg as it comes up.
        $familyLegs = 0;
        for ($i = 0; $i < AsyncVersionMarkerFetcher::MAX_FAMILY_LEGS; $i++) {
            if ($i >= $client->requestCount()) {
                break;
            }

            ($client->errorOf($i))(new RuntimeException("family leg $i dead"));
            $familyLegs++;
        }

        self::assertSame(
            AsyncVersionMarkerFetcher::MAX_FAMILY_LEGS,
            $familyLegs,
            'rotation stops at the documented bound, no matter how many candidates resolve',
        );

        // Exhaustion hands off to the HOST fallback (api.github.com) — the leg
        // that already existed; it is NOT another family.
        self::assertSame(
            AsyncVersionMarkerFetcher::MAX_FAMILY_LEGS + 1,
            $client->requestCount(),
            'the host fallback runs once, after the bounded family rotation',
        );
        self::assertSame(
            'https://api.github.com/repos/detain/phlix-hub/contents/VERSION?ref=master',
            $client->urlOf(AsyncVersionMarkerFetcher::MAX_FAMILY_LEGS),
        );

        // The combined error names the FIRST family's failure (the symptom the
        // operator would have seen), not the last rotation.
        ($client->errorOf(AsyncVersionMarkerFetcher::MAX_FAMILY_LEGS))(new RuntimeException('host fallback also dead'));
        self::assertCount(1, $seen);
        self::assertStringContainsString('family leg 0 dead', (string) $seen[0][1]);
        self::assertStringContainsString('host fallback also dead', (string) $seen[0][1]);
    }

    /**
     * NO-FALLBACK-NEEDED: a healthy first family completes on leg 0 and issues
     * exactly ONE request — no needless rotation. Mutation target for "rotate
     * even when the first answer was fine".
     */
    public function testAHealthyFirstFamilyIssuesNoRotation(): void
    {
        $client  = new RecordingVersionHttpClient();
        $fetcher = new AsyncVersionMarkerFetcher(5, $client, $this->resolver('::1', '127.0.0.1'));

        $seen = [];
        $fetcher->fetch(self::RAW_URL, static function (?string $body, ?string $error) use (&$seen): void {
            $seen[] = [$body, $error];
        });

        ($client->successOf(0))($this->response('1.2.3'));

        self::assertSame(1, $client->requestCount(), 'a healthy first family costs one request');
        self::assertSame([['1.2.3', null]], $seen);
    }

    /**
     * TLS-identity pin (tunnel-003 shape): the rotation client the fetcher
     * builds for a hostname carries the STRICT context PLUS ssl.peer_name
     * pinned to the ORIGINAL host — so a leg dialed by literal address still
     * verifies the certificate against the configured identity, never the
     * fallback IP. Asserted on a real Client (no request issued, no socket),
     * mirroring how the existing suite inspects the lazy client's pool.
     */
    public function testTheRotationClientPinsPeerNameToTheOriginalHost(): void
    {
        $fetcher = new AsyncVersionMarkerFetcher(5, null, $this->resolver('::1', '127.0.0.1'));

        $rotationClient = new ReflectionMethod($fetcher, 'rotationClient');
        $rotationClient->setAccessible(true);

        /** @var Client $client */
        $client = $rotationClient->invoke($fetcher, 'raw.githubusercontent.com');
        self::assertInstanceOf(Client::class, $client);

        $pool = (new ReflectionClass(Client::class))->getProperty('_connectionPool')->getValue($client);
        self::assertIsObject($pool);
        $options = (new ReflectionClass($pool))->getProperty('options')->getValue($pool);
        self::assertIsArray($options);

        // $options is mixed off the reflection read; narrow each hop through
        // is_array so the shape assertions below run on arrays, not mixed.
        $context = is_array($options['context'] ?? null) ? $options['context'] : [];
        $ssl     = is_array($context['ssl'] ?? null) ? $context['ssl'] : null;
        self::assertIsArray($ssl, 'the rotation client carries an ssl context');
        self::assertTrue($ssl['verify_peer'], 'family rotation never relaxes verify_peer');
        self::assertTrue($ssl['verify_peer_name']);
        self::assertFalse($ssl['allow_self_signed']);
        self::assertSame(
            'raw.githubusercontent.com',
            $ssl['peer_name'] ?? null,
            'peer_name pins the certificate check to the ORIGINAL host, not the fallback address',
        );
    }

    /**
     * Backward-compatibility: with NO resolver wired (every pre-cure
     * construction site), a raw-github transport error takes the historical
     * path — a single api.github.com HOST fallback, zero pinned family legs.
     */
    public function testNoResolverKeepsTheHistoricalHostFallbackShape(): void
    {
        $client  = new RecordingVersionHttpClient();
        $fetcher = new AsyncVersionMarkerFetcher(5, $client);

        $seen = [];
        $fetcher->fetch(self::RAW_URL, static function (?string $body, ?string $error) use (&$seen): void {
            $seen[] = [$body, $error];
        });

        ($client->errorOf(0))(new RuntimeException('read timeout'));

        self::assertSame(2, $client->requestCount(), 'no resolver means no family legs — just the host fallback');
        self::assertSame(
            'https://api.github.com/repos/detain/phlix-hub/contents/VERSION?ref=master',
            $client->urlOf(1),
        );

        ($client->successOf(1))($this->response('9.9.9'));
        self::assertSame([['9.9.9', null]], $seen);
    }

    /**
     * A non-github (operator mirror) URL with a wired resolver still rotates
     * families, but when they are exhausted it completes as-is — there is no
     * host fallback for a non-github shape (that scoping is unchanged).
     */
    public function testANonGithubUrlRotatesFamiliesButHasNoHostFallback(): void
    {
        $client  = new RecordingVersionHttpClient();
        $fetcher = new AsyncVersionMarkerFetcher(5, $client, $this->resolver('::1', '127.0.0.1'));

        $seen = [];
        $fetcher->fetch('https://mirror.invalid/VERSION', static function (
            ?string $body,
            ?string $error,
        ) use (&$seen): void {
            $seen[] = [$body, $error];
        });

        ($client->errorOf(0))(new RuntimeException('v6 dead'));
        // leg 1 is the pinned A family; fail it too.
        ($client->errorOf(1))(new RuntimeException('v4 dead'));

        self::assertSame(2, $client->requestCount(), 'families rotate, but no host fallback for a mirror URL');
        self::assertSame(
            'https://127.0.0.1/VERSION',
            $client->urlOf(1),
            'the mirror URL rotates to the pinned A family too',
        );
        self::assertSame(
            [[null, 'v4 dead']],
            $seen,
            'the last family error completes as-is (no host fallback to combine)',
        );
    }
}
