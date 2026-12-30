<?php

/**
 * Phlix hub component: Hub.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Hub;

use Phlix\Hub\Auth\RateLimitException;
use Phlix\Hub\Common\Support\Ids;
use InvalidArgumentException;
use Phlix\Hub\Common\Logger\AuditLogger;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Shared\Database\WriteResult;
use Phlix\Shared\Hub\ClaimRequest;
use Phlix\Shared\Hub\ClaimResponse;
use Workerman\MySQL\Connection;
use Phlix\Shared\Database\RowMap;
use Phlix\Shared\Support\Json;

/**
 * On `handleClaimCode`:
 *   1. Looks up the claim by sha256 of the NORMALISED code — the hash column's
 *      UNIQUE index, locked FOR UPDATE (SH-049; the plaintext and its 048
 *      generated twin are retired from rest by migration 052).
 *   2. Validates not expired, not already claimed.
 *   3. Marks the row `paired` with the claiming user inside the transaction
 *      (the row itself is consumed later, by the enrollment poll below).
 *   4. Inserts servers row with status 'online'.
 *   5. Returns enrollment JWT via EnrollmentJwtService.
 *
 * On `getClaimStatus` (the headless server's poll): the row is consumed
 * DELETE-FIRST — the affected-rows answer is the single-winner arbiter, so
 * two concurrent polls mint at most one enrollment JWT (SH-049 #3).
 *
 * @package Phlix\Hub\Hub
  *
 * @api Test seam: substituted by createMock()/hand-written subclasses in tests/.
 */
class ClaimRequestHandler
{
    /**
     * Pairing-code lifetime. A pending claim row is useful for at most this
     * long; the aggregate floor's `Retry-After` honesty bound derives from it.
     */
    private const int CLAIM_TTL_SECONDS = 600;

    /**
     * Hard bound on `hostnameCandidates` count (M-HUB-13, review
     * hub__exploiter M2 — the array reached the column type-checked only).
     * 16 covers the largest realistic multi-homed advertise set — LAN IPv4,
     * global IPv6, link-local IPv6, mDNS, DDNS alias, relay alias ≈ 8 — with
     * 2× headroom, while a flood payload can no longer park an unbounded
     * list inside one INSERT. Public: the refusal frame in
     * ServerClaimController::mapError() states this number to callers, so
     * the bound ships from one source.
     */
    public const int MAX_HOSTNAME_CANDIDATES = 16;

    /**
     * Per-candidate length bound: RFC-1035 caps a text domain name at 253
     * octets (IPv6 literals need 45); anything longer is not a hostname an
     * operator typed, it is flood padding. Public with the count bound above
     * for the same reason — the refusal copy quotes both numbers.
     */
    public const int MAX_HOSTNAME_LENGTH = 253;

    /**
     * Rows the duplicate-retry window scan inspects (was `LIMIT 1`).
     * The dedupe target — a retry of THIS exact JWK — sits adjacent to the
     * newest row while retries interleave; 50 covers 49 concurrent unrelated
     * pairings at the floor-gated aggregate rate (1000 rows / 600 s ≈ 1.7/s
     * → a ~30 s window of interleaving) with 30× headroom over steady state.
     * Per-row cost is bounded by the two caps above plus the controller body
     * cap: one Json::decodeInbound of a ≤1 KB JWK column each, at the
     * explicit {@see self::STORED_JWK_MAX_DEPTH} ceiling.
     */
    private const int CLAIM_LOOKUP_WINDOW = 50;

    /**
     * Aggregate floor on TOTAL `server_claims` rows (M-HUB-13: the per-IP
     * limiter caps rate per IP per worker; a key-rotating, IP-rotating flood
     * stays under every per-IP bucket and would still grow the table without
     * bound). 1000 is the same ceiling family as `server.max_servers_per_user`
     * (shared schema clamps it 0..1000); with post-cap rows ≈ 1 KB the table
     * cost is ~1 MB — and the floor converts the pairing surface from
     * "unbounded inserts" to ≤1000 rows per 600 s window hub-wide, i.e. the
     * AGGREGATE stop the per-IP profile structurally cannot be.
     */
    private const int MAX_CLAIM_TABLE_ROWS = 1000;

    /**
     * Structural whitelist for peer-supplied JWK members (S-tunnel-20 /
     * review phlix-hub-tunnel-049): the Ed25519 key material the hub
     * actually consumes — type, curve, public scalar — plus the two
     * harmless identifiers (key id, algorithm). Everything else a peer
     * bolts on (`d` private scalar, `crit`, `use`, a conflicting `alg`)
     * is stripped before persistence: the stored column is re-served to
     * every consumer of `server_claims`/`servers.public_key_jwk`, and
     * verbatim peer-chosen extras turn that feed into an alg-confusion /
     * key-theater surface. READ COUPLING: consumers of the stored column
     * (claim path, My Servers listing, heartbeat family) can rely on this
     * exact member set for rows written from here forward.
     *
     * @var array<string, true>
     */
    private const array JWK_ALLOWED_MEMBERS = ['kty' => true, 'crv' => true, 'x' => true, 'kid' => true, 'alg' => true];

    /**
     * Depth ceiling for decoding a stored JWK column (S-tunnel-53 /
     * finding hub-tunnel-059): the canonical member set above is a FLAT
     * object of strings — one bracket level, which the seam counts with
     * its root at a depth argument of 2. 4 admits two nesting levels
     * inside a member that a pre-whitelist row could still carry (the same
     * ceiling EnrollmentJwtService's header read takes), while
     * anything deeper is the seam's structural class — never key
     * material the hub wrote, so both stored-decode sites refuse/skip
     * it instead of parsing it with PHP's 512 default.
     */
    private const int STORED_JWK_MAX_DEPTH = 4;

    /**
     * The `$maxServersResolver` seam in its stored form (hub-tunnel-065).
     *
     * It used to be a nullable-`mixed` slot that every read re-tested
     * with `is_callable()` — a type the checker could not see, so a wiring bug
     * (a resolver that is not callable at all) was indistinguishable from "no
     * cap configured" and quietly disabled the quota forever. Callability is
     * now proven ONCE, at the constructor boundary, and normalised into a
     * Closure; the readers below only ever ask whether the seam is wired.
     *
     * @var (\Closure(): int)|null
     */
    private readonly ?\Closure $maxServersResolver;

    /**
     * @param Connection          $db         MySQL connection.
     * @param EnrollmentJwtService $jwtService The hub's enrollment-JWT minter.
     *        Constructor-injected as the container singleton (finding
     *        hub-tunnel-071): the provider is the ONLY mint-service
     *        construction in the production tree (extinction-pinned by
     *        EnrollmentJwtServiceConstructionTest), so the key material,
     *        base URL and settings seam configured there cannot be
     *        bypassed by a handler-local instance. The instance is
     *        stateless per mint (TTL is re-resolved on every call via
     *        {@see EnrollmentJwtService::effectiveTtl()}) apart from its
     *        warn-once outage latch, which is deliberately process-wide.
     * @param StructuredLogger     $logger     Application logger.
     * @param AuditLogger          $audit     Audit logger for security events.
     * @param string               $hubBaseUrl Hub's public base URL.
     * @param (callable(): int)|null $maxServersResolver LIVE reader of
     *        `server.max_servers_per_user` (0 = unlimited; HubSettingsResolvers::int,
     *        clamped 0..1000, fail-safe to boot default). Null (tests, unbooted
     *        pool wiring) disables the cap — the pre-setting behavior. Typed
     *        `?callable` rather than `mixed`: the engine validates callability
     *        once here and the seam is stored as a `?\Closure` (hub-tunnel-065).
     */
    public function __construct(
        private readonly Connection $db,
        private readonly EnrollmentJwtService $jwtService,
        private readonly StructuredLogger $logger,
        private readonly AuditLogger $audit,
        private readonly string $hubBaseUrl,
        ?callable $maxServersResolver = null,
    ) {
        $this->maxServersResolver = $maxServersResolver === null
            ? null
            : \Closure::fromCallable($maxServersResolver);
    }

    /**
     * Enforce `server.max_servers_per_user` before a claim INSERTs a server.
     *
     * No resolver wired, or an effective cap of 0 → unlimited (the historical
     * behavior — and the unlimited path issues ZERO extra statements, pinned
     * by ClaimServerCapTest). Throws the wire-mapped 'SERVER_CAP_REACHED'
     * code string (ServerClaimController::mapError → 409 quota.exceeded).
     *
     * M-HUB-24 (review hub__exploiter minor #4): the count is only as honest
     * as the lock protecting it. The claim's `SELECT … FOR UPDATE` locks ONE
     * `server_claims` row — two concurrent claims of DIFFERENT codes by the
     * same user lock disjoint rows and would both count the same stale
     * servers set. This method therefore takes a lock on the user's `users`
     * PK row immediately before counting: every capped claim transaction
     * acquires that lock in the same order (claim row → user row → count),
     * so the loser of a race waits for the winner's COMMIT and its COUNT
     * (a fresh read view under both RR and RC — the read view is established
     * at this first consistent read, strictly after the lock was acquired)
     * includes the just-landed server. This repo has no other `users … FOR
     * UPDATE` writer, so the anchor cannot participate in a lock cycle.
     */
    private function assertWithinServerCap(string $userId): void
    {
        $resolver = $this->maxServersResolver;
        if ($resolver === null) {
            return;
        }

        $cap = $resolver();
        if ($cap <= 0) {
            return;
        }

        // Serialization anchor for the per-user server-count invariant (see
        // docblock). The authenticated userId always has a users row at this
        // point (AuthMiddleware resolved the session from it); if a raw-SQL
        // operator ever deleted the row mid-claim, the PK gap lock still
        // serializes same-id contenders and the count below stays honest.
        $this->db->query(
            'SELECT id FROM users WHERE id = :uid FOR UPDATE',
            ['uid' => $userId],
        );

        /** @var list<array<string, mixed>> $countRows */
        $countRows = $this->db->query(
            'SELECT COUNT(*) AS cnt FROM servers WHERE user_id = :uid',
            ['uid' => $userId],
        );
        /** @var mixed $count */
        $count = $countRows[0]['cnt'] ?? null;
        $owned = is_numeric($count) ? (int) $count : 0;

        if ($owned >= $cap) {
            $this->logger->warning('Server claim refused: per-user quota reached', [
                'user_id' => $userId,
                'owned'   => $owned,
                'cap'     => $cap,
            ]);
            throw new InvalidArgumentException('SERVER_CAP_REACHED');
        }
    }

    /**
     * Process a new server claim request.
     *
     * @param ClaimRequest $request Validated claim request from the server.
     *
     * @return ClaimResponse Response containing claim code and metadata.
     */
    public function handleNewClaim(ClaimRequest $request): ClaimResponse
    {
        $this->validateClaimRequest($request);

        // S-tunnel-20 (tunnel-049): validation ran on the RAW shape (the
        // HUB-12 non-finite guard must see every member a peer sent,
        // stripped or not); what is fingerprinted and persisted from here
        // is the canonical whitelist rebuild. Peer-chosen extras never
        // reach server_claims.
        $publicKeyJwk = self::canonicalJwk($request->publicKeysJwk);

        $existingRow = $this->findExistingPendingClaim($publicKeyJwk);
        if ($existingRow !== null) {
            /** @var array<string, mixed> $row */
            $row = $existingRow;
            $expiresAt = RowMap::int($row, 'expires_at', 0);
            $claimId = RowMap::str($row, 'id', '');
            // SH-049 (review hub__secaudit #1): re-DELIVERY of a stored code is
            // structurally gone — the row holds only its one-way hash, which is
            // exactly the point. The honest shape is ROTATION: a FRESH code
            // under the SAME claim id (the headless console polls by id, so
            // pairing continuity survives a retry), its hash rewritten in place,
            // and the REMAINING TTL carried forward — re-issuing never extends
            // the 600 s pairing window.
            $claimCode = $this->generateClaimCode();
            // hub-tunnel-037 (S-tunnel-021): race recheck on the rotation. The
            // dedupe read above is NOT a lock — handleNewClaim runs outside any
            // transaction — so between that read and this UPDATE a user can
            // complete the pairing (claimed_by set, or the row consumed by the
            // DELETE-first poll) or the row can age out. The unguarded UPDATE
            // churned the hash on that dead row and handed the console a fresh
            // code matching nothing (race-window code loss). Re-assert here
            // the two liveness predicates the dedupe read tested —
            // `claimed_by IS NULL AND expires_at > :now`, the exact pair
            // migration 070's dedupe index leads on (expires_at is INT
            // UNSIGNED since migration 030, so the cutoff rides a bound
            // time(), not NOW() — the findExistingPendingClaim precedent) —
            // and let the affected-rows answer arbitrate: exactly one row
            // rotated, or the pairing window closed under us and this request
            // is refused with the truthful existing CLAIM_CODE_* marker
            // instead of delivering a dead code.
            /** @var mixed $rotated */
            $rotated = $this->db->query(
                'UPDATE server_claims
                    SET claim_code_hash = :claim_code_hash
                  WHERE id = :id AND claimed_by IS NULL AND expires_at > :now',
                [
                    'claim_code_hash' => self::claimCodeHash(self::normalizeClaimCode($claimCode)),
                    'id' => $claimId,
                    'now' => time(),
                ],
            );
            if (WriteResult::affectedRows($rotated) !== 1) {
                throw new InvalidArgumentException($this->rotationRaceRefusal($claimId));
            }
            $this->logger->info('Re-issued claim code for duplicate pairing request', [
                // R20-04: the claim code is a 10-minute pairing bearer secret —
                // it never goes to logs or the audit trail in plaintext. The
                // sha256 fingerprint keeps records correlatable per code.
                'claim_code_fp' => self::claimCodeFingerprint($claimCode),
                'claim_id' => $claimId,
                'server_name' => $request->serverName,
            ]);
            return new ClaimResponse(
                claimCode: $claimCode,
                expiresIn: max(0, $expiresAt - time()),
                claimId: $claimId,
                hubBaseUrl: $this->hubBaseUrl,
            );
        }

        // New-row path only: the reuse arm above grows nothing. Aggregate
        // floor (M-HUB-13) — bounded table, honest 429, zero new wire codes.
        $this->assertRoomForNewClaim();

        $claimId = Ids::uuidV4();
        $claimCode = $this->generateClaimCode();
        $now = time();
        $expiresAt = $now + self::CLAIM_TTL_SECONDS;

        $this->db->query(
            'INSERT INTO server_claims
                (id, claim_code_hash, server_name, version, public_key_jwk,
                 hostname_candidates_json, protocol_version, expires_at, created_at)
             VALUES
                (:id, :claim_code_hash, :server_name, :version, :public_key_jwk,
                 :hostname_candidates_json, :protocol_version, :expires_at, :created_at)',
            [
                'id' => $claimId,
                // SH-049: the row stores sha256 of the normalised code, never
                // the code. The display form is handed to the console exactly
                // once, in the response below.
                'claim_code_hash' => self::claimCodeHash(self::normalizeClaimCode($claimCode)),
                'server_name' => $request->serverName,
                'version' => $request->version,
                'public_key_jwk' => json_encode($publicKeyJwk, JSON_THROW_ON_ERROR),
                'hostname_candidates_json' => json_encode($request->hostnameCandidates, JSON_THROW_ON_ERROR),
                'protocol_version' => $request->protocolVersion,
                'expires_at' => $expiresAt,
                'created_at' => $now,
            ],
        );

        $this->logger->info('Created new server claim', [
            'claim_id' => $claimId,
            // R20-04: fingerprint, never the plaintext code (see above).
            'claim_code_fp' => self::claimCodeFingerprint($claimCode),
            'server_name' => $request->serverName,
        ]);

        return new ClaimResponse(
            claimCode: $claimCode,
            expiresIn: self::CLAIM_TTL_SECONDS,
            claimId: $claimId,
            hubBaseUrl: $this->hubBaseUrl,
        );
    }

    /**
     * Truthful refusal marker for a lost rotation race (hub-tunnel-037).
     *
     * The guarded UPDATE matched zero rows, so between the dedupe read and
     * this write the claim either got paired (claimed_by set) or aged out —
     * re-read the two predicates WITHOUT a lock to pick which, and answer the
     * existing registered marker (CLAIM_CODE_ALREADY_CLAIMED → 409 /
     * CLAIM_CODE_EXPIRED → 410 via mapError; zero new wire codes). A row that
     * vanished entirely (the DELETE-first poll consumed it) is also an
     * expiry-class loss: there is no pending pairing left to rotate, and
     * `expired` is what the poll itself reports for a missing id
     * (getClaimStatus), so the console sees one consistent story.
     *
     * This runs ONLY on the rare race arm — the happy path pays nothing.
     */
    private function rotationRaceRefusal(string $claimId): string
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->db->query(
            'SELECT claimed_by, expires_at FROM server_claims WHERE id = :id',
            ['id' => $claimId],
        );
        /** @var array<string, mixed> $row */
        $row = $rows[0] ?? [];
        /** @var string|null $claimedBy */
        $claimedBy = $row['claimed_by'] ?? null;

        $reason = is_string($claimedBy) && $claimedBy !== ''
            ? 'CLAIM_CODE_ALREADY_CLAIMED'
            : 'CLAIM_CODE_EXPIRED';

        $this->logger->warning('Claim rotation refused: pairing window closed mid-request', [
            'claim_id' => $claimId,
            'reason'   => $reason,
        ]);

        return $reason;
    }

    /**
     * Claim a server using a claim code.
     *
     * SECURITY POSTURE (review hub__exploiter M1, M-HUB-12): this method is
     * the claim-code guess surface. Its per-attempt cost is deliberately
     * asymmetric:
     *
     *  - A REFUSED guess (empty / unknown / expired / already-claimed) writes
     *    a file-log warning ONLY. It used to write a permanent `audit_logs`
     *    row per guess through {@see AuditLogger::logFailedAuth()} — an
     *    attacker-paced INSERT rate against a retained table. The row that
     *    DOES persist is the successful claim ({@see
     *    AuditLogger::logServerClaim()}) plus the rate-limit transition
     *    (ServerClaimController), so the trail records events, not attempts.
     *  - The guess RATE is bounded upstream by the SERVER_CLAIMS limiter
     *    (`server_claims:claim:<ip>`, ServerClaimController::assertPairingBudget)
     *    before this method is ever reached.
     *  - The three refusal frames stay contract-registered-distinct (404/410/
     *    409, errors.ts claim.* trio; @phlix/ui renders distinct copy from
     *    them) but byte-identical in SHAPE — see the mapError docblock on
     *    ServerClaimController for the full oracle-disclosure.
     *
     * @param string $claimCode The claim code (e.g. "ABCD-1234").
     * @param string $userId    The user claiming the server.
     *
     * @return array{enrollment_jwt: string, hub_jwks_url: string, server_id: string}
     *
     * @throws InvalidArgumentException When code is not found, expired, or already claimed.
     */
    public function handleClaimCode(string $claimCode, string $userId): array
    {
        // Strip separators/spaces first, THEN uppercase, so lenient input
        // like "dr4q 7axb" or "dr4q-7axb" normalises to "DR4Q7AXB".
        $normalizedCode = self::normalizeClaimCode($claimCode);
        if ($normalizedCode === '') {
            // M12 de-amplification: every failed LOOKUP below is a file-log
            // warning, NOT an audit_logs row. Per-guess DB writes made the
            // grind attacker-paced on disk (one INSERT into a retained table
            // per wrong code, review hub__exploiter M1); the security-relevant
            // events that DO persist are the successful claim (logServerClaim)
            // and the first limiter trip per window (ServerClaimController).
            // Correlation per code survives via the R20-04 fingerprint in the
            // file channel; operators grep `.logs/audit.log`, the table stays
            // truthful about things that actually happened.
            $this->logger->warning('Server claim refused: empty claim code', [
                'event' => 'auth_failure',
                'reason' => 'CLAIM_CODE_INVALID',
            ]);
            throw new InvalidArgumentException('CLAIM_CODE_NOT_FOUND');
        }

        $now = time();

        // Wrap the SELECT … FOR UPDATE and the subsequent INSERT/UPDATE in an
        // explicit transaction. Without it MySQL autocommit releases the
        // FOR UPDATE row lock the instant the SELECT returns, so two
        // coroutines could both read the same unclaimed row before either
        // writes — defeating the ALREADY_CLAIMED guard (double-claim race).
        // PhlixMySQLConnection::beginTrans() additionally holds the
        // per-connection coroutine mutex for the whole transaction, so no
        // other coroutine can interleave a query onto the shared socket
        // between the read and the writes.
        $this->db->beginTrans();
        try {
            // R19-01 → SH-049: match on the sha256 hash column (migration 052).
            // The original REPLACE(claim_code,'-','') predicate could not use
            // any index, so this FOR UPDATE full-scanned and next-key-locked
            // the whole table, serialising every pairing; 048's generated
            // column fixed the lock shape but stored the code itself in
            // plaintext. Equality on hash-of-normalised-input keeps the single
            // const-access row lock on uk_server_claims_code_hash — and the
            // statement now carries no recoverable bearer material at all:
            // lenient display variants ("dr4q 7axb") normalise app-side before
            // hashing, so the collation trick is retired with the column.
            /** @var list<array<string, mixed>> $rows */
            $rows = $this->db->query(
                'SELECT id, user_id, server_name, version, '
                . 'hostname_candidates_json, protocol_version, public_key_jwk, status, expires_at, claimed_by, '
                . 'claimed_at, paired_at, paired_server_id FROM server_claims WHERE claim_code_hash = :hash FOR '
                . 'UPDATE',
                ['hash' => self::claimCodeHash($normalizedCode)],
            );

            if (empty($rows)) {
                $this->logger->warning('Server claim refused: unknown claim code', [
                    'event' => 'auth_failure',
                    'reason' => 'CLAIM_CODE_NOT_FOUND',
                    'claim_code_fp' => self::claimCodeFingerprint($normalizedCode),
                ]);
                throw new InvalidArgumentException('CLAIM_CODE_NOT_FOUND');
            }
            /** @var array<string, mixed> $row */
            $row = $rows[0];
            $expiresAt = RowMap::int($row, 'expires_at', 0);
            $claimedBy = $row['claimed_by'] ?? null;

            if ($expiresAt < $now) {
                $this->logger->warning('Server claim refused: expired claim code', [
                    'event' => 'auth_failure',
                    'reason' => 'CLAIM_CODE_EXPIRED',
                    'claim_code_fp' => self::claimCodeFingerprint($normalizedCode),
                ]);
                throw new InvalidArgumentException('CLAIM_CODE_EXPIRED');
            }
            if ($claimedBy !== null) {
                $this->logger->warning('Server claim refused: already-claimed claim code', [
                    'event' => 'auth_failure',
                    'reason' => 'CLAIM_CODE_ALREADY_CLAIMED',
                    'claim_code_fp' => self::claimCodeFingerprint($normalizedCode),
                    'claimed_by' => $claimedBy,
                ]);
                throw new InvalidArgumentException('CLAIM_CODE_ALREADY_CLAIMED');
            }

            // Per-user server quota (server.max_servers_per_user, W5). Read
            // LIVE at claim time; 0 (default) = unlimited, preserving the
            // pre-setting behavior byte-for-byte. Counted inside the claim's
            // FOR UPDATE transaction and checked against ALL status values
            // (online/offline/claiming/disabled — same denominator as the My
            // Servers listing). M-HUB-24: the cross-code race that the old
            // comment described as "documented, not defended" is now
            // defended — assertWithinServerCap() takes the claim's per-user
            // serialization lock (`users` PK row, FOR UPDATE) before the
            // count, so N concurrent claims of different codes by one user
            // serialize on that anchor and at most cap − (already committed)
            // servers land.
            $this->assertWithinServerCap($userId);

            $serverId = Ids::uuidV4();
            $nowUnix = time();

            // S-tunnel-20 (tunnel-049): the servers column is a COPY of the
            // claim column, so it inherits whatever is stored there. Rows
            // predating the write whitelist may carry peer-chosen extras —
            // rebuild canonically for this INSERT too, and fail closed (the
            // existing 400 server.key_invalid envelope via mapError) on a
            // stored column that is not a JSON object at all.
            // S-tunnel-53 (hub-tunnel-059): the read rides the shared inbound
            // seam under the named JWK cap. Malformed bytes take its null arm
            // and land in the refusal below exactly as the bare decode's false
            // did; an over-deep document is the seam's structural class, and
            // this site answers it with the same refusal — an unusable stored
            // key is unusable whichever class made it so (the JwtHeader
            // adoption precedent).
            try {
                /** @var array<array-key, mixed>|null $storedJwk */
                $storedJwk = Json::decodeInbound(RowMap::str($row, 'public_key_jwk', ''), self::STORED_JWK_MAX_DEPTH);
            } catch (\JsonException) {
                $storedJwk = null;
            }
            if (!is_array($storedJwk) || $storedJwk === [] || array_is_list($storedJwk)) {
                $this->logger->warning('Server claim refused: stored public key is malformed', [
                    'event' => 'auth_failure',
                    'reason' => 'SERVER_KEY_INVALID',
                    'claim_code_fp' => self::claimCodeFingerprint($normalizedCode),
                ]);
                throw new InvalidArgumentException('SERVER_KEY_INVALID');
            }
            /** @var array<string, mixed> $storedJwk */
            $publicKeyJwk = json_encode(self::canonicalJwk($storedJwk), JSON_THROW_ON_ERROR);
            $hostnameCandidates = RowMap::str($row, 'hostname_candidates_json', '[]');
            $serverName = RowMap::str($row, 'server_name', '');
            $version = RowMap::str($row, 'version', '');
            $claimRowId = RowMap::str($row, 'id', '');

            $this->db->query(
                'INSERT INTO servers
                    (id, user_id, server_name, version, public_key_jwk, hostname_candidates_json,
                     status, last_seen_at, created_at, enrolled_at)
                 VALUES
                    (:id, :user_id, :server_name, :version, :public_key_jwk, :hostname_candidates_json,
                     \'online\', NOW(), NOW(), :enrolled_at)',
                [
                    'id' => $serverId,
                    'user_id' => $userId,
                    'server_name' => $serverName,
                    'version' => $version,
                    'public_key_jwk' => $publicKeyJwk,
                    'hostname_candidates_json' => $hostnameCandidates,
                    // R19-04: servers.last_seen_at / created_at are DATETIME
                    // columns stamped with the DATABASE clock. last_seen_at in
                    // particular is aged against MySQL NOW() by
                    // ServerReaper::markStaleServersOffline(); writing it from
                    // PHP's timezone-formatted date() let host/DB clock skew
                    // false-flip a freshly enrolled server. (Federation
                    // already sets its own last_seen_at with NOW() — same law.)
                    // servers.enrolled_at is INT UNSIGNED (migration 012) —
                    // a Unix epoch is timezone-free, so it stays PHP-written.
                    'enrolled_at' => $nowUnix,
                ],
            );

            // Mark the claim paired and record the new server id, instead of
            // deleting the row. The headless server has no JWT yet and the
            // enrollment material is delivered to it by polling
            // GET /api/v1/server-claims/{id}; that poll regenerates the
            // enrollment JWT from paired_server_id and then consumes the row.
            $this->db->query(
                'UPDATE server_claims
                    SET status = \'paired\', claimed_by = :user_id, claimed_at = :claimed_at,
                        paired_at = :paired_at, paired_server_id = :server_id
                  WHERE id = :id',
                [
                    'user_id' => $userId,
                    'claimed_at' => $nowUnix,
                    'paired_at' => $nowUnix,
                    'server_id' => $serverId,
                    'id' => $claimRowId,
                ],
            );

            $this->db->commitTrans();
        } catch (\Throwable $e) {
            // hub-tunnel-006: when the pooled connection died first (MySQL
            // 2006/2013) rollBackTrans() itself throws — that secondary
            // failure must not mask the original, diagnosable error. Roll
            // back best-effort, announce the rollback failure, and rethrow
            // $e (mirrors AuthManager::register()'s rollback shape).
            try {
                $this->db->rollBackTrans();
            } catch (\Throwable $rollbackError) {
                $this->logger->error('Failed to roll back failed server claim', [
                    'user_id'        => $userId,
                    'rollback_error' => $rollbackError->getMessage(),
                ]);
            }

            throw $e;
        }

        // JWT minting is read-only/CPU work — do it after committing so the
        // transaction (and the per-connection coroutine mutex it holds) is
        // released as soon as the row writes land.
        $enrollmentJwt = $this->jwtService->createEnrollmentJwt($serverId);

        $this->logger->info('Server claimed successfully', [
            'server_id' => $serverId,
            'user_id' => $userId,
            // R20-04: fingerprint only — the pairing secret stays out of logs.
            'claim_code_fp' => self::claimCodeFingerprint($normalizedCode),
        ]);

        // M12: this is the ONE claim event that persists to audit_logs. The
        // failed guesses above are file-log-only by design (per-guess DB rows
        // were an attacker-paced disk-growth vector); a server attaching to
        // an account is the security-relevant transition worth keeping.
        $this->audit->logServerClaim($userId, $serverId, self::claimCodeFingerprint($normalizedCode));

        return [
            'enrollment_jwt' => $enrollmentJwt,
            'hub_jwks_url' => $this->jwtService->getHubJwksUrl(),
            'server_id' => $serverId,
        ];
    }

    /**
     * Poll the status of a claim by its id (the headless pairing flow).
     *
     * Returns `{status: pending}` while the claim is unclaimed, and once a
     * user has claimed it on the hub portal `{status: claimed}` plus a
     * freshly-minted enrollment JWT — consumption is DELETE-FIRST (SH-049 #3):
     * the DELETE's affected-rows answer is the single-winner arbiter, so the
     * JWT can't be fetched twice. Unknown or expired claims report `expired`.
     *
     * The enrollment JWT is regenerated here from paired_server_id rather
     * than stored at rest, so no bearer credential lingers in the database.
     *
     * @param string $claimId The claim id returned by handleNewClaim().
     *
     * @return array{status: string, enrollment_jwt?: string, hub_jwks_url?: string, server_id?: string}
     */
    public function getClaimStatus(string $claimId): array
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->db->query(
            'SELECT id, user_id, server_name, version, '
            . 'hostname_candidates_json, protocol_version, public_key_jwk, status, expires_at, claimed_by, '
            . 'claimed_at, paired_at, paired_server_id FROM server_claims WHERE id = :id',
            ['id' => $claimId],
        );
        if (empty($rows)) {
            return ['status' => 'expired'];
        }
        /** @var array<string, mixed> $row */
        $row = $rows[0];

        /** @var string|null $claimedBy */
        $claimedBy = $row['claimed_by'] ?? null;
        $serverId = RowMap::str($row, 'paired_server_id', '');
        $status = RowMap::str($row, 'status', 'pending');
        $expiresAt = RowMap::int($row, 'expires_at', 0);

        if ($status === 'paired' && is_string($claimedBy) && $claimedBy !== '' && $serverId !== '') {
            // SH-049 #3 (review hub__secaudit): consume BEFORE minting. The
            // DELETE's affected-rows answer is the single-winner arbiter —
            // SELECT → mint → DELETE ordered nothing, so two concurrent polls
            // of one paired row each minted their own enrollment JWT. Exactly
            // one caller wins the row (1) and mints AFTER winning; the loser
            // (0 — the row is already gone) reports `expired` with no JWT
            // material produced at all.
            /** @var mixed $consumed */
            $consumed = $this->db->query('DELETE FROM server_claims WHERE id = :id', ['id' => $claimId]);
            if (WriteResult::affectedRows($consumed) !== 1) {
                return ['status' => 'expired'];
            }

            $enrollmentJwt = $this->jwtService->createEnrollmentJwt($serverId);

            return [
                'status' => 'claimed',
                'enrollment_jwt' => $enrollmentJwt,
                'hub_jwks_url' => $this->jwtService->getHubJwksUrl(),
                'server_id' => $serverId,
            ];
        }

        if ($expiresAt > 0 && $expiresAt < time()) {
            return ['status' => 'expired'];
        }

        return ['status' => 'pending'];
    }

    /**
     * Correlation fingerprint of a claim code for logs/audit (R20-04).
     *
     * The claim code is a short-lived bearer secret that pairs a server to an
     * account; plaintext copies in logs or `audit_logs.context_json` outlive
     * the code's 10-minute TTL in every log-retention window and leak across
     * the admin audit surface. Emit instead the first 8 hex chars of its
     * SHA-256 over the NORMALISED form (separators stripped, uppercased) —
     * display variants of one code fingerprint identically, correlation per
     * code survives, and 32 bits of collision space over the tiny live-code
     * population is ample for a log tag (this is not a security boundary,
     * just a one-way label).
     */
    public static function claimCodeFingerprint(string $claimCode): string
    {
        return substr(hash('sha256', self::normalizeClaimCode($claimCode)), 0, 8);
    }

    /**
     * Canonical claim-code normalisation shared by the fingerprint, the
     * at-rest hash and the lookup predicate: strip every non-alphanumeric
     * (dashes, spaces), THEN uppercase — "dr4q 7axb" and "DR4Q-7AXB" both
     * become "DR4Q7AXB". Case-insensitive matching lives here, app-side, so
     * the stored form needs no collation help (SH-049).
     */
    private static function normalizeClaimCode(string $claimCode): string
    {
        return strtoupper((string) preg_replace('/[^a-zA-Z0-9]/', '', $claimCode));
    }

    /**
     * The at-rest bearer form: sha256 over the ALREADY-normalised code
     * (callers pass normalizeClaimCode() output or the method's own
     * normalised value — never double-normalise). One-way parity with the
     * invite-link, client-relay-token, MCP-PAT and OAuth families; display
     * variants map to one hash, so lookup equality is variant-tolerant while
     * a row dump reveals nothing pairable (SH-049, review hub__secaudit #1).
     */
    private static function claimCodeHash(string $normalizedCode): string
    {
        return hash('sha256', $normalizedCode);
    }

    /**
     * Generate a 4+4 uppercase alphanumeric claim code (no 0, O, I, 1).
     *
     * Format: ABCD-1234
     */
    public function generateClaimCode(): string
    {
        $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $code = '';
        for ($i = 0; $i < 4; $i++) {
            $code .= $chars[random_int(0, 31)];
        }
        $code .= '-';
        for ($i = 0; $i < 4; $i++) {
            $code .= $chars[random_int(0, 31)];
        }
        return $code;
    }

    /**
     * Validate the JWK structure of the claim request.
     *
     * @throws InvalidArgumentException When validation fails.
     */
    private function validateClaimRequest(ClaimRequest $request): void
    {
        if ($request->protocolVersion !== 'v1') {
            throw new InvalidArgumentException('HUB_PROTOCOL_UNSUPPORTED');
        }
        if ($request->serverName === '' || strlen($request->serverName) > 255) {
            throw new InvalidArgumentException('Invalid server_name');
        }
        if ($request->version === '' || strlen($request->version) > 32) {
            throw new InvalidArgumentException('Invalid version');
        }
        // M-HUB-13 (review hub__exploiter M2): the shared ClaimRequest parser
        // type-checks candidates as strings but bounds neither COUNT nor
        // LENGTH, and the array is json_encode'd straight into the column at
        // the INSERT below — this is the only boundary that sees the full
        // shape. Empties included: a zero-length "hostname" is not advertise
        // material, it is payload filler. Marker maps to 400 invalid_payload
        // (ServerClaimController::mapError), the endpoint's registered
        // shape-reject frame — the same family the legacy
        // 'Invalid server_name'/'Invalid version' markers joined at
        // R-HUB-14 (they used to fall through to the 500 default arm).
        if (count($request->hostnameCandidates) > self::MAX_HOSTNAME_CANDIDATES) {
            throw new InvalidArgumentException('HOSTNAME_CANDIDATES_INVALID');
        }
        foreach ($request->hostnameCandidates as $candidate) {
            // list<string> is the parser's guarantee (shared fromPayload
            // rejects non-strings); strict_types makes a hand-constructed
            // violator TypeError loudly at strlen instead of silently.
            if ($candidate === '' || strlen($candidate) > self::MAX_HOSTNAME_LENGTH) {
                throw new InvalidArgumentException('HOSTNAME_CANDIDATES_INVALID');
            }
        }
        $this->validateJwkStructure($request->publicKeysJwk);
    }

    /**
     * Bound the TOTAL size of the pairing table before an INSERT grows it.
     *
     * Economics (M-HUB-13): the SERVER_CLAIMS per-IP limiter caps the RATE of
     * any single source per worker; nothing but this floor caps the aggregate
     * row count against a botnet that keeps every individual IP under its
     * bucket while rotating keypairs (each request is a fresh JWK, so the
     * dedupe window can never reuse for it). `server_claims` is transient by
     * design — a successful claim deletes the row (handleClaimCode) and an
     * expired row answers only 'expired' to the poll — so expired rows are
     * reclaimable garbage: the floor first REAPS them, then refuses only if
     * the table is genuinely full of live pending pairings.
     *
     * The throw is a {@see RateLimitException} on purpose: it bubbles past
     * the controller's InvalidArgumentException catches into the CENTRAL
     * 429 mapping (Application::rateLimitResponse — 429 + `Retry-After` +
     * `{error:'Too Many Requests', code:'rate_limited'}`, the same registered
     * envelope assertPairingBudget trips to). Zero new wire codes; the
     * resetAt = one full claim TTL is the honest bound on when live rows
     * start freeing slots (expired rows were already reaped).
     *
     * Trip telemetry is a file-log warning only — NO audit_logs row per trip:
     * trips are attacker-paced by construction, and M-HUB-12 established
     * that retained-DB writes record events, not attempts.
     *
     * @throws RateLimitException Table at the floor with nothing left to reap.
     */
    private function assertRoomForNewClaim(): void
    {
        $pending = $this->countClaimRows();
        if ($pending < self::MAX_CLAIM_TABLE_ROWS) {
            return;
        }

        // Pressure moment: reclaim dead weight (expired pairings the poll can
        // no longer answer for) before refusing live demand.
        $this->db->query(
            'DELETE FROM server_claims WHERE expires_at <= :now',
            ['now' => time()],
        );
        $pending = $this->countClaimRows();
        if ($pending < self::MAX_CLAIM_TABLE_ROWS) {
            return;
        }

        $this->logger->warning('Server claim refused: pairing table at aggregate floor', [
            'rows' => $pending,
            'floor' => self::MAX_CLAIM_TABLE_ROWS,
        ]);
        throw new RateLimitException(
            resetAt: time() + self::CLAIM_TTL_SECONDS,
            remaining: 0,
        );
    }

    /**
     * Total rows currently parked in `server_claims` (live + not-yet-reaped).
     *
     * Non-numeric/absent aggregate degrades to 0 exactly like the
     * per-user quota reader above (assertWithinServerCap) — the count is
     * cheap, re-checked on every insert, so a lost race costs at most one
     * row past the floor, never one under.
     */
    private function countClaimRows(): int
    {
        /** @var list<array<string, mixed>> $countRows */
        $countRows = $this->db->query('SELECT COUNT(*) AS cnt FROM server_claims', []);
        /** @var mixed $count */
        $count = $countRows[0]['cnt'] ?? null;
        return is_numeric($count) ? (int) $count : 0;
    }

    /**
     * Validate Ed25519 JWK structure.
     *
     * @param array<string, mixed> $jwk JWK to validate.
     *
     * @throws InvalidArgumentException When JWK is malformed.
     */
    private function validateJwkStructure(array $jwk): void
    {
        // HUB-12: a non-finite member (e.g. {"use":1e999} decodes to INF)
        // cannot be JSON-encoded; reject it as the existing wire code
        // instead of letting json_encode fail downstream.
        if (!self::jwkMembersEncodable($jwk)) {
            throw new InvalidArgumentException('SERVER_KEY_INVALID');
        }
        if (($jwk['kty'] ?? '') !== 'OKP') {
            throw new InvalidArgumentException('SERVER_KEY_INVALID');
        }
        if (($jwk['crv'] ?? '') !== 'Ed25519') {
            throw new InvalidArgumentException('SERVER_KEY_INVALID');
        }
        if (empty($jwk['x']) || !is_string($jwk['x'])) {
            throw new InvalidArgumentException('SERVER_KEY_INVALID');
        }
        $decoded = base64_decode(strtr($jwk['x'], '-_', '+/'), true);
        if ($decoded === false || strlen($decoded) !== 32) {
            throw new InvalidArgumentException('SERVER_KEY_INVALID');
        }
        // S-tunnel-20 (tunnel-049): the algorithm is not a peer-negotiable
        // hint — when present it must state the key type actually validated
        // above. A conflicting `alg` (e.g. 'none') is exactly the confusion
        // vector the whitelist below defends at rest; refusing it here means
        // it never even reaches storage.
        if (array_key_exists('alg', $jwk) && $jwk['alg'] !== 'EdDSA') {
            throw new InvalidArgumentException('SERVER_KEY_INVALID');
        }
    }

    /**
     * Find existing pending claim for this public key fingerprint.
     *
     * M-HUB-13 (review hub__exploiter M2, retry pile-up): this used to read
     * the SINGLE newest pending row over the whole table — one interleaved
     * pairing from any other server and the retry's own row falls out of the
     * view, dedupe misses, and every retry INSERTs a fresh claim row (the
     * pile-up the review charged). The scan now covers a bounded newest-50
     * window (justification at CLAIM_LOOKUP_WINDOW) and reuses the freshest
     * fingerprint match inside it.
     *
     * ⚠ hub-tunnel-047: this runs on EVERY pairing request, and until
     * migration `070_server_claims_dedupe_index` it had no key to ride —
     * 002's `ix_server_claims_status_expires (status, expires_at)` hides
     * `expires_at` behind a status equality this scan does not carry (its
     * liveness test is `claimed_by IS NULL`, not `status = 'pending'`), so
     * each request full-scanned the table and filesorted the survivors for
     * the 50-row window. The composite `(claimed_by, expires_at)` lands the
     * read in the unclaimed region first, then ranges the expiry cutoff
     * inside it; the 1000-row floor bounds the blast radius but the floor
     * legs (assertRoomForNewClaim) only fire under pressure, while this scan
     * is per-request. The shape is pinned by
     * {@see \Phlix\Hub\Tests\Unit\Migrations\ServerClaimsDedupeIndexMigrationTest}
     * and exercised against a real InnoDB by
     * {@see \Phlix\Hub\Tests\Integration\Hub\ServerClaimsDedupeIndexRealDbTest};
     * keep the `claimed_by IS NULL AND expires_at > :now` pair if this WHERE
     * clause is ever edited, or the index stops being usable.
     *
     * @param array<string, mixed> $publicKeyJwk
     *
     * @return array<string, mixed>|null Existing row or null.
     */
    private function findExistingPendingClaim(array $publicKeyJwk): ?array
    {
        $fingerprint = $this->jwkFingerprint($publicKeyJwk);
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->db->query(
            'SELECT id, user_id, server_name, version, '
             . 'hostname_candidates_json, protocol_version, public_key_jwk, status, expires_at, '
             . 'claimed_by, claimed_at, paired_at, paired_server_id FROM server_claims'
             . "\n             WHERE claimed_by IS NULL AND expires_at > :now"
             . "\n             ORDER BY created_at DESC LIMIT " . self::CLAIM_LOOKUP_WINDOW,
            ['now' => time()],
        );

        if (empty($rows)) {
            return null;
        }

        foreach ($rows as $row) {
            /** @var array<string, mixed> $claimRow */
            $claimRow = $row;
            /** @var string|null */
            $existingJwkRaw = $claimRow['public_key_jwk'] ?? null;
            try {
                // S-tunnel-53 (hub-tunnel-059): stored-column read on the
                // shared seam with the named JWK cap; malformed arrives as
                // the null below (the !is_array skip the bare decode's false
                // already took) and depth exhaustion rethrows into the skip —
                // a document past the cap can never carry THIS retry's
                // canonical fingerprint either.
                /** @var array<string, mixed>|null $existingJwk */
                $existingJwk = is_string($existingJwkRaw)
                    ? Json::decodeInbound($existingJwkRaw, self::STORED_JWK_MAX_DEPTH)
                    : null;
                if (!is_array($existingJwk)) {
                    continue;
                }
                // S-tunnel-20 (tunnel-049): legacy rows predating the write
                // whitelist can carry peer-chosen extras — canonicalising
                // BOTH sides keeps dedupe matching (the request side enters
                // already canonical by construction in handleNewClaim).
                $existingFp = $this->jwkFingerprint(self::canonicalJwk($existingJwk));
            } catch (\JsonException) {
                continue; // unencodable / structurally impossible stored JWK can never match
            }
            if ($existingFp === $fingerprint) {
                return $claimRow;
            }
        }
        return null;
    }

    /**
     * Compute a fingerprint for a JWK (SHA-256 of canonical JSON).
     *
     * @param array<string, mixed> $jwk
     *
     * @throws \JsonException When the JWK cannot be encoded (never hashes '').
     */
    private function jwkFingerprint(array $jwk): string
    {
        ksort($jwk);
        return hash('sha256', json_encode($jwk, JSON_THROW_ON_ERROR), true);
    }

    /**
     * Reduce a JWK to {@see self::JWK_ALLOWED_MEMBERS} (S-tunnel-20 /
     * tunnel-049). Insertion order of surviving members is preserved; the
     * raw shape must already have passed {@see validateJwkStructure} (or be
     * a stored row being re-canonicalised), so a stripped member here is
     * deliberate peer-trimming, never a validation hole.
     *
     * @param array<string, mixed> $jwk
     *
     * @return array<string, mixed>
     */
    private static function canonicalJwk(array $jwk): array
    {
        return array_intersect_key($jwk, self::JWK_ALLOWED_MEMBERS);
    }

    /**
     * True when every (nested) member is JSON-encodable: no INF/NAN floats.
     *
     * @param array<mixed> $value
     */
    private static function jwkMembersEncodable(array $value): bool
    {
        /** @var mixed $member */
        foreach ($value as $member) {
            if (is_float($member) && !is_finite($member)) {
                return false;
            }
            if (is_array($member) && !self::jwkMembersEncodable($member)) {
                return false;
            }
        }
        return true;
    }
}
