<?php

/**
 * Phlix hub component: Hub.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Hub;

use InvalidArgumentException;
use Phlix\Hub\Auth\RateLimitException;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Common\RateLimit\RateLimiter;
use Phlix\Hub\Common\RateLimit\RateLimiterInterface;
use Phlix\Hub\Jwt\JwtHeader;
use Throwable;
use Workerman\MySQL\Connection;

/**
 * Handles enrollment-JWT renewal for a paired server.
 *
 * A server presents its CURRENT (still-valid) enrollment JWT and receives a
 * freshly minted JWT with a full TTL, allowing it to stay enrolled past the
 * original 7-day expiry without re-claiming.
 *
 * Throttling (tunnel-05): each successful-or-attempted renewal after JWT
 * proof consumes one slot of a per-server 10/60s window, keyed
 * `'renew:' . $serverId` exactly like {@see HeartbeatHandler} keys its
 * heartbeat bucket (HB-4.6c: keyed by the JWT-PROVEN server id so an
 * unproven id can never mint a bucket). The limiter is worker-local, so a
 * renewal burst is diluted by the HTTP worker count — same documented-as-
 * spec nuance as every other in-memory bucket. A throttled renewal throws
 * {@see RateLimitException}, which the central Application dispatch catch
 * maps to 429 + Retry-After (the route handler only maps
 * InvalidArgumentException, so the throw is the canonical 429 path here).
 *
 * Audit (tunnel-05): every successful mint writes ONE durable audit row
 * (event {@see self::EVENT}) directly through {@see AuditLogRepository} —
 * success-only per the hub__exploiter M1 law (refusals stay file-log only;
 * attacker-paced rows must not grow the table). A down database degrades
 * the record, not the renewal: the INSERT is guarded and failure lands in
 * the app log instead of failing the mint.
 *
 * @package Phlix\Hub\Hub
  *
 * @api Test seam: substituted by createMock()/hand-written subclasses in tests/.
 */
class RenewHandler
{
    /** Renewal throttle window in seconds (10 attempts / 60s per server). */
    public const int RENEW_RATE_WINDOW_SECONDS = 60;

    /** Renewal throttle budget inside one window, per server. */
    public const int RENEW_RATE_MAX_ATTEMPTS = 10;

    /** Durable audit slug written once per successful enrollment-JWT mint. */
    public const string EVENT = 'enrollment_renewed';

    private readonly RateLimiterInterface $rateLimiter;

    private readonly AuditLogRepository $auditRepo;

    /**
     * @param Connection                  $db          MySQL connection.
     * @param EnrollmentJwtService        $jwtService  JWT validation/minting service.
     * @param StructuredLogger            $logger      Application logger.
     * @param RateLimiterInterface|null   $rateLimiter Throttle bucket source; defaults to a
     *                                                  worker-local 10/60s limiter. Injectable
     *                                                  for tests and for a future named
     *                                                  rate_limiter.renew profile.
     * @param AuditLogRepository|null     $auditRepo   Durable audit writer; defaults to one
     *                                                  bound to $db (same table as
     *                                                  AuditLogger, second writer not second
     *                                                  mechanism — Alexa auditor precedent).
     */
    public function __construct(
        private readonly Connection $db,
        private readonly EnrollmentJwtService $jwtService,
        private readonly StructuredLogger $logger,
        ?RateLimiterInterface $rateLimiter = null,
        ?AuditLogRepository $auditRepo = null,
    ) {
        $this->rateLimiter = $rateLimiter ?? new RateLimiter(
            windowSeconds: self::RENEW_RATE_WINDOW_SECONDS,
            maxAttempts: self::RENEW_RATE_MAX_ATTEMPTS,
        );
        $this->auditRepo = $auditRepo ?? new AuditLogRepository($db);
    }

    /**
     * Validate the presented enrollment JWT and mint a fresh one.
     *
     * @param string $serverId       Server UUID from the path.
     * @param string $enrollmentJwt The server's current enrollment JWT.
     *
     * @return string The freshly minted enrollment JWT.
     *
     * @throws InvalidArgumentException When JWT is refused (401 — the message is the
     *                                  truthful reason string, see
     *                                  {@see self::enrollmentRejection()}) or server
     *                                  not found (404).
     * @throws RateLimitException When the server exhausted its 10/60s renewal window (429).
     */
    public function handle(string $serverId, string $enrollmentJwt): string
    {
        $tokenKid = JwtHeader::kid($enrollmentJwt);
        $payload = $this->jwtService->validateEnrollmentJwt($enrollmentJwt, $tokenKid ?? '');
        if ($payload === null) {
            throw new InvalidArgumentException($this->enrollmentRejection($serverId, $enrollmentJwt, $tokenKid));
        }

        if (($payload['server_id'] ?? '') !== $serverId) {
            throw new InvalidArgumentException('SERVER_NOT_FOUND');
        }

        // tunnel-05 / HB-4.6c keying: consume the bucket only after the JWT has
        // PROVEN this server id, so an unproven id can never mint a bucket.
        $state = $this->rateLimiter->hit('renew:' . $serverId);
        if ($state->limited) {
            throw new RateLimitException(resetAt: $state->resetAt, remaining: 0);
        }

        /** @var list<array<string, mixed>> $rows */
        $rows = $this->db->query(
            'SELECT id FROM servers WHERE id = :id LIMIT 1',
            ['id' => $serverId],
        );

        if (empty($rows)) {
            throw new InvalidArgumentException('SERVER_NOT_FOUND');
        }

        $newToken = $this->jwtService->createEnrollmentJwt($serverId);

        $this->logger->info('Enrollment JWT renewed', [
            'server_id' => $serverId,
        ]);

        // Durable audit row per successful mint. A down database degrades the
        // record, not the renewal (Alexa auditor precedent).
        try {
            $this->auditRepo->log(
                event: self::EVENT,
                resource: $serverId,
                success: true,
                context: ['server_id' => $serverId],
            );
        } catch (Throwable $e) {
            $this->logger->warning('Enrollment renewal audit row could not be persisted', [
                'server_id' => $serverId,
                'error' => $e->getMessage(),
            ]);
        }

        return $newToken;
    }

    /**
     * Truthful rejection reason for a refused enrollment JWT
     * (hub-tunnel-039 / S-tunnel-023).
     *
     * Only a token that genuinely aged out reports `ENROLLMENT_TOKEN_EXPIRED`;
     * a forged signature, an unknown kid, or a malformed token report the
     * existing `ENROLLMENT_TOKEN_INVALID` — the same pair
     * {@see \Phlix\Hub\Http\Middleware\EnrollmentJwtMiddleware} already
     * speaks, so no new wire codes are minted. The granular
     * {@see EnrollmentJwtService::classifyEnrollmentJwt()} verdict is logged
     * server-side, which is what ends the "operators chase expiry when the
     * key is the problem" symptom: the log names the exact reason even though
     * the wire carries the two-string vocabulary.
     *
     * @param string|null $tokenKid The header kid, or null when no kid could
     *                              be parsed at all — there is nothing to
     *                              classify against, so the granular reason
     *                              is 'malformed' by construction.
     */
    private function enrollmentRejection(string $serverId, string $enrollmentJwt, ?string $tokenKid): string
    {
        $reason = $tokenKid === null
            ? 'malformed'
            : $this->jwtService->classifyEnrollmentJwt($enrollmentJwt, $tokenKid);
        $this->logger->warning('Enrollment JWT rejected at renewal', [
            'server_id' => $serverId,
            'reason'    => $reason,
        ]);

        return $reason === 'expired' ? 'ENROLLMENT_TOKEN_EXPIRED' : 'ENROLLMENT_TOKEN_INVALID';
    }
}
