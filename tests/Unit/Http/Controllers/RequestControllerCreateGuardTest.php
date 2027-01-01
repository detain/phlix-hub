<?php

/**
 * Phlix hub component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Http\Controllers;

use Phlix\Hub\Auth\RateLimitException;
use Phlix\Hub\Auth\UserRepository;
use Phlix\Hub\Common\Logger\AuditLogger;
use Phlix\Hub\Common\RateLimit\RateLimiterInterface;
use Phlix\Hub\Common\RateLimit\RateLimitState;
use Phlix\Hub\Http\Controllers\RequestController;
use Phlix\Hub\Http\Request;
use Phlix\Hub\Requests\PendingDuplicateException;
use Phlix\Hub\Requests\RequestManager;
use Phlix\Hub\Requests\RequestNotification;
use Phlix\Hub\Tests\Support\DecodedJsonAssertions;
use PHPUnit\Framework\TestCase;

/**
 * M-HUB-23 — the create surface cannot be pumped: per-member budget, pending
 * dedup, and the standing pending cap, each pinned at the controller boundary.
 *
 * The pre-cure route (bare auth-group registration in the review evidence)
 * let any member insert admin-queue rows and fire admin notifications at will
 * — a slow-motion DoS on the operator's queue and the hub's log volume.
 * Cure mirrors the M-HUB-22 relay-token precedent: budget spent BEFORE any
 * queue read, one boundary-transition audit, RateLimitException escaping to
 * the central 429 mapping; then dedup (echo, 200 — no second row, no second
 * notification) and the {@see RequestManager::MAX_PENDING_REQUESTS_PER_USER}
 * cap riding the already-registered `quota.exceeded` code with its additive
 * QuotaFrames discriminator (zero new wire codes).
 *
 * @package Phlix\Hub\Tests\Unit\Http\Controllers
 */
final class RequestControllerCreateGuardTest extends TestCase
{
    use DecodedJsonAssertions;

    /** @var RequestManager&\PHPUnit\Framework\MockObject\MockObject */
    private RequestManager $manager;
    /** @var RequestNotification&\PHPUnit\Framework\MockObject\MockObject */
    private RequestNotification $notification;
    /** @var UserRepository&\PHPUnit\Framework\MockObject\MockObject */
    private UserRepository $users;
    /** @var AuditLogger&\PHPUnit\Framework\MockObject\MockObject */
    private AuditLogger $audit;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->manager = $this->createMock(RequestManager::class);
        $this->notification = $this->createMock(RequestNotification::class);
        $this->users = $this->createMock(UserRepository::class);
        $this->audit = $this->createMock(AuditLogger::class);
    }

    private function controller(?RateLimiterInterface $limiter): RequestController
    {
        return new RequestController($this->manager, $this->notification, $this->users, $this->audit, $limiter);
    }

    /** @param array<string, mixed> $body */
    private function post(array $body): Request
    {
        $req = new Request();
        $req->method = 'POST';
        $req->path = '/api/v1/me/requests';
        $req->userId = 'u1';
        $req->body = $body;
        return $req;
    }

    /** @return array<string, mixed> */
    private function validBody(): array
    {
        return ['type' => 'movie', 'tmdb_id' => 42, 'title' => 'The Movie'];
    }

    public function testTheCreateValueIsPinnedByLaw(): void
    {
        self::assertSame(50, RequestManager::MAX_PENDING_REQUESTS_PER_USER);
    }

    public function testOverBudgetCreateThrowsBeforeAnyQueueRead(): void
    {
        $limiter = $this->createMock(RateLimiterInterface::class);
        $limiter->expects(self::once())
            ->method('hit')
            ->with('client_request_create:u1')
            ->willReturn(new RateLimitState(count: 4, remaining: 0, resetAt: 123, limited: true, limit: 3));

        $this->manager->expects(self::never())->method('findPendingDuplicate');
        $this->manager->expects(self::never())->method('countPendingForUser');
        $this->manager->expects(self::never())->method('createRequest');

        $this->expectException(RateLimitException::class);
        $this->controller($limiter)->createRequest($this->post($this->validBody()), []);
    }

    public function testBoundaryTransitionAuditsExactlyOnce(): void
    {
        $limiter = $this->createMock(RateLimiterInterface::class);
        $limiter->method('hit')
            ->willReturn(new RateLimitState(count: 3, remaining: 0, resetAt: 123, limited: true, limit: 3));

        $this->audit->expects(self::once())
            ->method('logFailedAuth')
            ->with('request_create_rate_limited', ['user_id' => 'u1']);

        $this->expectException(RateLimitException::class);
        $this->controller($limiter)->createRequest($this->post($this->validBody()), []);
    }

    public function testBeyondBoundaryDoesNotReAudit(): void
    {
        $limiter = $this->createMock(RateLimiterInterface::class);
        $limiter->method('hit')
            ->willReturn(new RateLimitState(count: 9, remaining: 0, resetAt: 123, limited: true, limit: 3));

        $this->audit->expects(self::never())->method('logFailedAuth');

        $this->expectException(RateLimitException::class);
        $this->controller($limiter)->createRequest($this->post($this->validBody()), []);
    }

    public function testWithinBudgetProceedsThroughEveryGuard(): void
    {
        $limiter = $this->createMock(RateLimiterInterface::class);
        $limiter->method('hit')
            ->willReturn(new RateLimitState(count: 1, remaining: 19, resetAt: 123, limited: false, limit: 20));

        $this->manager->method('findPendingDuplicate')->willReturn(null);
        $this->manager->method('countPendingForUser')->willReturn(0);
        $this->manager->expects(self::once())->method('createRequest')->willReturn($this->row([]));
        $this->notification->expects(self::once())->method('notifySubmitted');

        $response = $this->controller($limiter)->createRequest($this->post($this->validBody()), []);
        self::assertSame(201, $response->statusCode);
    }

    public function testPendingDuplicateEchoesExistingRowWithoutSecondInsertOrNotify(): void
    {
        $existing = $this->row(['id' => 'r-existing', 'title' => 'The Movie', 'tmdb_id' => 42]);

        $this->manager->expects(self::once())
            ->method('findPendingDuplicate')
            ->with('u1', 'movie', 42, null, null)
            ->willReturn($existing);
        $this->manager->expects(self::never())->method('countPendingForUser');
        $this->manager->expects(self::never())->method('createRequest');
        $this->notification->expects(self::never())->method('notifySubmitted');

        $response = $this->controller(null)->createRequest($this->post($this->validBody()), []);

        self::assertSame(200, $response->statusCode);
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('Request already pending.', $decoded['message']);
        /** @var array<string, mixed> $pending */
        $pending = $decoded['request'];
        self::assertSame('r-existing', $pending['id']);
    }

    public function testLostRaceEchoesTheWinnerWithoutNotify(): void
    {
        // S-edge-030: the probe said no (both concurrent submits passed it),
        // but the database's pending-dedup UNIQUE refused our INSERT and the
        // manager handed back the winner. The answer must be byte-identical
        // to the probe-hit echo above — same 200 frame, same message — and
        // notifySubmitted must stay silent: the winner's submitter already
        // got the admin notice, a second one is the pump this guard exists
        // to stop.
        $winner = $this->row(['id' => 'r-winner', 'title' => 'The Movie', 'tmdb_id' => 42]);

        $this->manager->method('findPendingDuplicate')->willReturn(null);
        $this->manager->method('countPendingForUser')->willReturn(0);
        $this->manager->expects(self::once())
            ->method('createRequest')
            ->willThrowException(new PendingDuplicateException($winner));
        $this->notification->expects(self::never())->method('notifySubmitted');

        $response = $this->controller(null)->createRequest($this->post($this->validBody()), []);

        self::assertSame(200, $response->statusCode);
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('Request already pending.', $decoded['message']);
        /** @var array<string, mixed> $pending */
        $pending = $decoded['request'];
        self::assertSame('r-winner', $pending['id']);
    }

    public function testStandingPendingCapRefusesWithQuotaExceededFrame(): void
    {
        $this->manager->method('findPendingDuplicate')->willReturn(null);
        $this->manager->method('countPendingForUser')
            ->with('u1')
            ->willReturn(RequestManager::MAX_PENDING_REQUESTS_PER_USER);
        $this->manager->expects(self::never())->method('createRequest');
        $this->notification->expects(self::never())->method('notifySubmitted');

        $response = $this->controller(null)->createRequest($this->post($this->validBody()), []);

        self::assertSame(409, $response->statusCode);
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('quota.exceeded', $decoded['code']);
        self::assertSame('requests', $decoded['quota_kind']);
        self::assertSame('on_release', $decoded['quota_reset']);
        // Review hub__copywriter: this was the family's only cap text without
        // its reset path; the remedy clause is the cure — pin it (the frame
        // shape above stays generic on purpose: error and message are the
        // same string by law).
        self::assertStringContainsString(
            'an admin approval or rejection frees a slot',
            self::stringNode($decoded['message']),
        );
        self::assertIsString($decoded['error']);
        self::assertSame($decoded['error'], $decoded['message']);
    }

    public function testCapCountsOnlyUntilTheBoundaryLeavesRoom(): void
    {
        $this->manager->method('findPendingDuplicate')->willReturn(null);
        $this->manager->method('countPendingForUser')
            ->willReturn(RequestManager::MAX_PENDING_REQUESTS_PER_USER - 1);
        $this->manager->expects(self::once())->method('createRequest')->willReturn($this->row([]));

        $response = $this->controller(null)->createRequest($this->post($this->validBody()), []);
        self::assertSame(201, $response->statusCode);
    }

    // -----------------------------------------------------------------
    // S-hub-edge-36 (finding phlix-hub-edge-045): poster_url admission —
    // the VARCHAR(500) column truth (migrations/011:17) and the image
    // renderer's http(s)-only scheme law are enforced at the boundary,
    // riding the ALREADY-REGISTERED `invalid_url` code (zero new wire
    // codes; the ErrorCodesContractTest scanner sees the literal). Each
    // refusal pins that no budget was spent, no queue was read, and no
    // INSERT was attempted — the cheap-check-first ordering law.
    // -----------------------------------------------------------------

    public function testPosterUrlOverColumnCapRefusesWithInvalidUrlFrame(): void
    {
        // 'https://example.com/' is 20 characters; +481 lands at 501 — one
        // character past the column. mb_strlen proves the construction so the
        // conviction is about the CAP, never about a typo'd fixture.
        $overCap = 'https://example.com/' . str_repeat('a', 481);
        self::assertSame(501, mb_strlen($overCap, 'UTF-8'));

        $body = $this->validBody();
        $body['poster_url'] = $overCap;

        $limiter = $this->createMock(RateLimiterInterface::class);
        $limiter->expects(self::never())->method('hit');
        $this->manager->expects(self::never())->method('findPendingDuplicate');
        $this->manager->expects(self::never())->method('countPendingForUser');
        $this->manager->expects(self::never())->method('createRequest');
        $this->notification->expects(self::never())->method('notifySubmitted');

        $response = $this->controller($limiter)->createRequest($this->post($body), []);

        self::assertSame(400, $response->statusCode);
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('invalid_url', $decoded['code']);
        self::assertSame('Bad Request', self::stringNode($decoded['error']));
        self::assertSame(
            'poster_url must be a valid http(s) URL of at most 500 characters',
            self::stringNode($decoded['message']),
        );
    }

    public function testPosterUrlAtExactlyColumnCapIsAdmittedVerbatim(): void
    {
        $atCap = 'https://example.com/' . str_repeat('a', 480);
        self::assertSame(500, mb_strlen($atCap, 'UTF-8'));

        $this->manager->method('findPendingDuplicate')->willReturn(null);
        $this->manager->method('countPendingForUser')->willReturn(0);
        $this->manager->expects(self::once())
            ->method('createRequest')
            ->with('u1', 'movie', 42, 'The Movie', $atCap, null, null)
            ->willReturn($this->row([]));

        $body = $this->validBody();
        $body['poster_url'] = $atCap;
        $response = $this->controller(null)->createRequest($this->post($body), []);

        // Verbatim law: admission never mutates — the boundary value reaching
        // the manager is the value that will land in the column.
        self::assertSame(201, $response->statusCode);
    }

    public function testBareNonUrlPosterShapesRefuseWithInvalidUrlFrame(): void
    {
        // Scheme-arm convictions (r1 attribution truth): 'not a url at all'
        // yields NO parse_url scheme at all and dies on the missing-scheme
        // guard (filter_var rejects it too, but not alone); the host-less
        // single-slash `data:` spelling carries a PARSEABLE non-web scheme
        // and dies on the allowlist. Neither value is a unique filter_var
        // conviction — the shape arm's own witnesses live in
        // testMalformedWebSchemePosterUrlsConvictTheShapeArmAlone.
        foreach (['not a url at all', 'data:text/html,<script>alert(1)</script>'] as $shape) {
            $body = $this->validBody();
            $body['poster_url'] = $shape;

            $this->manager->expects(self::never())->method('createRequest');

            $response = $this->controller(null)->createRequest($this->post($body), []);
            self::assertSame(400, $response->statusCode, $shape);
            /** @var array<string, mixed> $decoded */
            $decoded = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);
            self::assertSame('invalid_url', $decoded['code'], $shape);
        }
    }

    public function testMalformedWebSchemePosterUrlsConvictTheShapeArmAlone(): void
    {
        // MINOR-1 (r1): the UNIQUE conviction pin for the filter_var arm.
        // Both witnesses pass the length cap and carry an allowed scheme —
        // parse_url still extracts 'https'/'http' (pinned below, so the
        // scheme arms cannot be the executing convict) — yet filter_var
        // rejects them: a space inside the host, and a raw non-ASCII byte
        // in the path (the column-cap sibling law: IDN/path values must
        // reach the wire punycoded or percent-encoded, never raw). Strip
        // the shape arm and these ADMIT; no other test in the family
        // notices, which is exactly the hole this pin closes.
        $witnesses = ['https://ex ample.com/x', 'https://example.com/é'];

        foreach ($witnesses as $poster) {
            // Three-arm attribution proven from the fixture itself: the
            // value survives the cap arm, survives the allowlist arm, and
            // fails ONLY filter_var.
            self::assertLessThanOrEqual(500, mb_strlen($poster, 'UTF-8'), $poster);
            self::assertContains(parse_url($poster, PHP_URL_SCHEME), ['http', 'https'], $poster);
            self::assertFalse(filter_var($poster, FILTER_VALIDATE_URL), $poster);

            $body = $this->validBody();
            $body['poster_url'] = $poster;

            $this->manager->expects(self::never())->method('createRequest');
            $this->notification->expects(self::never())->method('notifySubmitted');

            $response = $this->controller(null)->createRequest($this->post($body), []);
            self::assertSame(400, $response->statusCode, $poster);
            /** @var array<string, mixed> $decoded */
            $decoded = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);
            self::assertSame('invalid_url', $decoded['code'], $poster);
        }
    }

    public function testNonHttpPosterSchemesRefuseWithInvalidUrlFrame(): void
    {
        // Allowlist arm convictions: every value here IS a shape-valid URL
        // (filter_var admits all four — proved, and the data:// case is the
        // exact reason a bare filter check was never enough) but none is a
        // loadable image source. `data:` reaching a renderer is an XSS sink;
        // ftp/file are exfil and local-read probes.
        $probeUrls = [
            'data://text/html;base64,PHNjcmlwdD4=',
            'javascript://cdn.example.com/%0aalert(1)',
            'ftp://poster.example.com/x.jpg',
            'file:///etc/passwd',
        ];

        foreach ($probeUrls as $poster) {
            self::assertNotFalse(filter_var($poster, FILTER_VALIDATE_URL), $poster);

            $body = $this->validBody();
            $body['poster_url'] = $poster;

            $this->manager->expects(self::never())->method('createRequest');
            $this->notification->expects(self::never())->method('notifySubmitted');

            $response = $this->controller(null)->createRequest($this->post($body), []);
            self::assertSame(400, $response->statusCode, $poster);
            /** @var array<string, mixed> $decoded */
            $decoded = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);
            self::assertSame('invalid_url', $decoded['code'], $poster);
        }
    }

    public function testLegitWebSchemePosterUrlsAreAdmittedVerbatim(): void
    {
        $legit = [
            'https://image.tmdb.org/t/p/w500/abc123.jpg',
            'http://192.168.1.10:8096/posters/x.jpg',
        ];

        $this->manager->method('findPendingDuplicate')->willReturn(null);
        $this->manager->method('countPendingForUser')->willReturn(0);

        // Verbatim law: admission never mutates — every poster that reaches
        // the manager is the exact boundary value, character-for-character.
        // The mock callback compares the real fifth argument directly, so the
        // whole map is checked across the two calls (once() would not stack).
        $admitted = [];
        $this->manager->expects(self::exactly(2))
            ->method('createRequest')
            ->willReturnCallback(
                function (
                    string $userId,
                    string $type,
                    int $tmdbId,
                    string $title,
                    ?string $posterUrl
                ) use (
                    $legit,
                    &$admitted
                ): array {
                    self::assertSame('u1', $userId);
                    self::assertSame('movie', $type);
                    self::assertSame(42, $tmdbId);
                    self::assertSame('The Movie', $title);
                    self::assertContains($posterUrl, $legit);
                    $admitted[] = $posterUrl;
                    return $this->row([]);
                },
            );

        foreach ($legit as $poster) {
            $body = $this->validBody();
            $body['poster_url'] = $poster;
            $response = $this->controller(null)->createRequest($this->post($body), []);
            self::assertSame(201, $response->statusCode, $poster);
        }
        self::assertSame($legit, $admitted);
    }

    public function testUppercaseSchemeIsMatchedButValueStoredVerbatim(): void
    {
        $mixedCase = 'HTTPS://example.com/a.jpg';

        $this->manager->method('findPendingDuplicate')->willReturn(null);
        $this->manager->method('countPendingForUser')->willReturn(0);
        $this->manager->expects(self::once())
            ->method('createRequest')
            ->with('u1', 'movie', 42, 'The Movie', $mixedCase, null, null)
            ->willReturn($this->row([]));

        $body = $this->validBody();
        $body['poster_url'] = $mixedCase;
        $response = $this->controller(null)->createRequest($this->post($body), []);

        self::assertSame(201, $response->statusCode);
    }

    public function testNonStringPosterValueKeepsThePreExistingNullCoercion(): void
    {
        // Scope pin: the admission law governs strings (the only values that
        // can reach the column). Non-string poster values never did and
        // still do not store anything — they stay coerced to null, refused
        // neither here nor at the DB.
        $this->manager->method('findPendingDuplicate')->willReturn(null);
        $this->manager->method('countPendingForUser')->willReturn(0);
        $this->manager->expects(self::once())
            ->method('createRequest')
            ->with('u1', 'movie', 42, 'The Movie', null, null, null)
            ->willReturn($this->row([]));

        $body = $this->validBody();
        $body['poster_url'] = ['nested', 'array'];
        $response = $this->controller(null)->createRequest($this->post($body), []);

        self::assertSame(201, $response->statusCode);
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private function row(array $overrides): array
    {
        return array_merge([
            'id' => 'default-id',
            'user_id' => 'default-user',
            'type' => 'movie',
            'tmdb_id' => 1,
            'title' => 'Default Title',
            'poster_url' => null,
            'season' => null,
            'episode' => null,
            'status' => 'pending',
            'rejection_reason' => null,
            'created_at' => '2024-01-01 00:00:00',
            'updated_at' => '2024-01-01 00:00:00',
        ], $overrides);
    }
}
