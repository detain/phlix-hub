<?php

/**
 * Phlix hub component: Requests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Requests;

use Phlix\Hub\Common\Support\Ids;
use Phlix\Hub\Common\Logger\LogChannels;
use Phlix\Hub\Common\Logger\LoggerFactory;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Shared\Arr\ArrClientFactory;
use Phlix\Shared\Arr\RadarrClient;
use Phlix\Shared\Arr\SonarrClient;
use Phlix\Shared\Arr\Transport\ArrTransportInterface;
use Phlix\Shared\Database\WriteResult;
use Throwable;
use Workerman\MySQL\Connection;

/**
 * Manages the user media-request lifecycle on the hub.
 *
 * Backs the `/api/v1/me/requests` and `/api/v1/admin/requests` endpoints
 * by persisting requests to the hub `requests` table. When a request is
 * approved, the manager talks to Sonarr/Radarr via {@see ArrClientFactory}
 * to actually pull the title.
 *
 * @package Phlix\Hub\Requests
 *
 * @phpstan-type RequestRow array{
 *     id: string,
 *     user_id: string,
 *     type: string,
 *     tmdb_id: int,
 *     title: string,
 *     poster_url: ?string,
 *     season: ?int,
 *     episode: ?int,
 *     status: string,
 *     rejection_reason: ?string,
 *     created_at: string,
 *     updated_at: string
 * }
 */
class RequestManager
{
    private StructuredLogger $logger;

    /**
     * @param Connection            $db               Hub MySQL connection.
     * @param ArrClientFactory      $arrClientFactory Factory for Sonarr/Radarr clients.
     * @param StructuredLogger|null $logger           Optional logger; defaults to HUB channel.
     * @param (callable(): bool)|null $autoApproveResolver LIVE reader of
     *        `requests.auto_approve` (HubSettingsResolvers::bool, fail-safe to
     *        the boot flag). Null (tests, unbooted pool wiring) keeps the
     *        pre-setting queue-everything-as-pending behavior.
     * @param (callable(): array<array-key, mixed>)|null $arrConfigResolver
     *        LIVE effective arr config (sonarr/radarr sections with url,
     *        api_key, enabled — boot config merged with the effective
     *        `server.arr.*` url/enabled overrides; api keys stay env-only per
     *        the DENIED_KEYS law). Null keeps the boot-time factory verbatim.
     * @param ArrTransportInterface|null $arrTransport Transport forwarded into
     *        every effective-config factory rebuild (S-hub-edge-02): the same
     *        container-memoized CoroutineArrTransport the boot factory was
     *        built with. Null (tests, unwired callers) keeps the shared
     *        default-transport posture on rebuilds.
     * @param RequestNotification|null  $notification  Lifecycle notification
     *        sink (S-hub-once-18): markAvailable funnels the availability
     *        event through it — hub log plus an audit_logs stamp attributed
     *        to the member (the audit read path is admin-gated; the
     *        member-visible surface is the request list status). Null
     *        (tests, unwired hosts) keeps the bare transition.
     */
    public function __construct(
        private readonly Connection $db,
        private readonly ArrClientFactory $arrClientFactory,
        ?StructuredLogger $logger = null,
        private readonly mixed $autoApproveResolver = null,
        private readonly mixed $arrConfigResolver = null,
        private readonly ?ArrTransportInterface $arrTransport = null,
        private readonly ?RequestNotification $notification = null,
    ) {
        $this->logger = $logger ?? LoggerFactory::get(LogChannels::HUB);
    }

    /**
     * The arr factory for THIS approval: effective-config-backed when a live
     * resolver is wired, else the boot-time factory. Built per call (a
     * stateless config wrapper) so no per-request state is retained on this
     * long-lived, resident-memory manager.
     *
     * Transport-forwarding law (S-hub-edge-02): the rebuild carries CONFIG and
     * the injected transport. Under the hub's curated hook mask the curl hooks
     * are OFF (SwooleRuntime::resolveHookFlags drops them; the delivery
     * re-assert proves it), so a default-transport rebuild would make every
     * effective-config approval a blocking-curl WORKER STALL. The container
     * memoizes one CoroutineArrTransport and hands it to both the boot
     * ArrClientFactory and this seam, so the effective factory keeps the same
     * coroutine-native posture as the boot one; a null seam (tests, unwired
     * callers) keeps the shared default-transport posture verbatim.
     *
     * @return ArrClientFactory
     */
    private function effectiveArrFactory(): ArrClientFactory
    {
        $resolver = $this->arrConfigResolver;
        if (!is_callable($resolver)) {
            return $this->arrClientFactory;
        }

        /** @var array{sonarr?: array{url?: string, api_key?: string, enabled?: bool}, radarr?: array{url?: string, api_key?: string, enabled?: bool}} $config */
        $config = $resolver();

        return new ArrClientFactory($config, $this->arrTransport);
    }

    /**
     * Whether freshly-created requests should be approved immediately
     * (`requests.auto_approve`, live). No resolver → false (the pre-setting
     * queue behavior).
     */
    private function autoApproveEnabled(): bool
    {
        $resolver = $this->autoApproveResolver;

        return is_callable($resolver) ? $resolver() : false;
    }

    /**
     * The M-HUB-23 standing cap: how many PENDING requests one member may
     * hold. Reaching it refuses new creates (409 `quota.exceeded` with the
     * `requests` discriminator) until rows leave the queue via the admin
     * approve/reject path — bounded queue pressure, not punishment: 50 is far
     * past any genuine watchlist batch and the time-window limiter already
     * caps the rate.
     */
    public const int MAX_PENDING_REQUESTS_PER_USER = 50;

    /**
     * Find a pending request by the SAME member for the SAME target
     * (type + tmdb_id + season + episode) — the M-HUB-23 dedup probe.
     *
     * NULL season/episode are matched with a COALESCE sentinel rather than
     * per-column IS-NULL arms: the vendored MySQL client forbids repeating a
     * named placeholder within one statement. A member who literally submits
     * season/episode = -2147483648 could collide with the NULL sentinel and
     * be deduped against a NULL-season row; the failure mode is a duplicate
     * being suppressed, never data loss, so the sentinel stands.
     *
     * Advisory-honest TOCTOU: two concurrent creates of the same brand-new
     * target can both miss this probe and both land (no UNIQUE index on the
     * queue — adding one is a migration beyond a minors ask). The per-member
     * time-window limiter bounds that race to a handful of rows.
     *
     * @return array<string,mixed>|null The hydrated pending row, or null when none exists.
     */
    public function findPendingDuplicate(string $userId, string $type, int $tmdbId, ?int $season, ?int $episode): ?array
    {
        /** @var mixed $rows */
        $rows = $this->db->query(
            'SELECT id, user_id, type, tmdb_id, title, poster_url, season, episode, status, rejection_reason, '
             . 'created_at, updated_at FROM requests'
             . "\n             WHERE user_id = :user_id"
             . "\n               AND type = :type"
             . "\n               AND tmdb_id = :tmdb_id"
             . "\n               AND status = 'pending'"
             . "\n               AND COALESCE(season, -2147483648) = COALESCE(:season, -2147483648)"
             . "\n               AND COALESCE(episode, -2147483648) = COALESCE(:episode, -2147483648)"
             . "\n             LIMIT 1",
            [
                'user_id' => $userId,
                'type'    => $type,
                'tmdb_id' => $tmdbId,
                'season'  => $season,
                'episode' => $episode,
            ]
        );

        /** @var mixed $firstRow */
        $firstRow = is_array($rows) ? ($rows[0] ?? null) : null;

        return is_array($firstRow) ? $this->hydrateRequest($firstRow) : null;
    }

    /**
     * Count the member's PENDING requests (M-HUB-23 standing cap).
     */
    public function countPendingForUser(string $userId): int
    {
        /** @var mixed $countRows */
        $countRows = $this->db->query(
            'SELECT COUNT(*) AS cnt FROM requests WHERE user_id = :uid AND status = \'pending\'',
            ['uid' => $userId],
        );
        /** @var mixed $firstCount */
        $firstCount = is_array($countRows) ? ($countRows[0] ?? null) : null;
        /** @var mixed $count */
        $count = is_array($firstCount) ? ($firstCount['cnt'] ?? null) : null;

        return is_numeric($count) ? (int) $count : 0;
    }

    /**
     * Create a new media request.
     *
     * @param string      $userId    User UUID submitting the request.
     * @param string      $type      Either 'movie' or 'series'.
     * @param int         $tmdbId    TMDB id of the requested media.
     * @param string      $title     Display title.
     * @param string|null $posterUrl Optional poster URL.
     * @param int|null    $season    Optional season number (series only).
     * @param int|null    $episode   Optional episode number (series only).
     *
     * @return RequestRow The newly-created request row.
     *
     * @throws \RuntimeException When the row cannot be re-read after INSERT.
     */
    public function createRequest(
        string $userId,
        string $type,
        int $tmdbId,
        string $title,
        ?string $posterUrl = null,
        ?int $season = null,
        ?int $episode = null
    ): array {
        $id = Ids::uuidV4();

        $this->db->query(
            'INSERT INTO requests
                (id, user_id, type, tmdb_id, title, poster_url, season, episode, status)
             VALUES
                (:id, :user_id, :type, :tmdb_id, :title, :poster_url, :season, :episode, \'pending\')',
            [
                'id'         => $id,
                'user_id'    => $userId,
                'type'       => $type,
                'tmdb_id'    => $tmdbId,
                'title'      => $title,
                'poster_url' => $posterUrl,
                'season'     => $season,
                'episode'    => $episode,
            ]
        );

        $rows = $this->db->query(
            'SELECT id, user_id, type, tmdb_id, title, poster_url, season, episode, status, '
             . 'rejection_reason, created_at, updated_at FROM requests WHERE id = :id',
            ['id' => $id],
        );
        if (!is_array($rows) || count($rows) === 0) {
            throw new \RuntimeException('Failed to create request: row not retrievable after insert');
        }

        $firstRow = $rows[0];
        if (!is_array($firstRow)) {
            throw new \RuntimeException('Failed to create request: invalid row returned');
        }

        $request = $this->hydrateRequest($firstRow);

        // requests.auto_approve (W5, live per create): the row ALWAYS lands
        // 'pending' first — the approval machinery (claim UPDATE, arr add,
        // revert-on-failure) then runs unmodified on top of it. Best-effort:
        // any approval failure (arr down, arr disabled, quota) leaves the
        // request pending exactly as the manual queue does today, and never
        // fails the create itself.
        if ($this->autoApproveEnabled()) {
            try {
                $approved = $this->approveRequest($request['id']) === RequestTransitionResult::Applied;
                if ($approved) {
                    // Re-read so the create response honestly carries the
                    // post-approval row (status 'approved'), not the stale
                    // 'pending' snapshot taken before the auto-approve ran.
                    /** @var list<array<array-key, mixed>> $reread */
                    $reread = $this->db->query(
                        'SELECT id, user_id, type, tmdb_id, title, poster_url, season, episode, status, '
                         . 'rejection_reason, created_at, updated_at FROM requests WHERE id = :id',
                        ['id' => $request['id']],
                    );
                    $rereadRow = $reread[0] ?? null;
                    if (is_array($rereadRow)) {
                        $request = $this->hydrateRequest($rereadRow);
                    }
                }
            } catch (\Throwable $e) {
                $this->logger->warning('Auto-approve failed; request stays pending', [
                    'request_id' => $request['id'],
                    'error'      => $e->getMessage(),
                ]);
            }
        }

        return $request;
    }

    /**
     * Approve a pending request. Triggers Sonarr/Radarr to start fetching.
     *
     * The `pending -> approved` transition is CLAIMED with a conditional
     * UPDATE before the (slow) arr round-trip so two concurrent approvals of
     * the same request can never both fire `addMovie`/`addSeries`: exactly one
     * caller flips the row (affected-rows 1); the loser sees 0 and reports
     * {@see RequestTransitionResult::NotPending} (review SH-075: the loser is
     * NOT a backend failure — the row simply isn't pending for this caller
     * anymore). If the arr call then fails the claim is released by reverting
     * the row to `pending` — best-effort, guarded on our own claim.
     *
     * @param string $requestId Request UUID to approve.
     *
     * @return RequestTransitionResult Applied only when the arr client accepted
     *         the add and the row stayed `approved`; Failed only for a real
     *         backend refusal (the caller keeps the arr blame frame for it).
     */
    public function approveRequest(string $requestId): RequestTransitionResult
    {
        $request = $this->getRequestById($requestId);
        if ($request === null) {
            return RequestTransitionResult::NotFound;
        }
        if ($request['status'] !== 'pending') {
            $this->logger->info('Request approve refused: row is no longer pending', [
                'request_id' => $requestId,
                'status'     => $request['status'],
            ]);

            return RequestTransitionResult::NotPending;
        }

        if (!$this->transitionStatus($requestId, from: 'pending', to: 'approved')) {
            $this->logger->info('Request approve refused: another actor claimed the transition', [
                'request_id' => $requestId,
            ]);

            return RequestTransitionResult::NotPending;
        }

        $success = match ($request['type']) {
            'movie'  => $this->approveMovieRequest($request),
            'series' => $this->approveSeriesRequest($request),
            default  => $this->rejectCorruptRequestType($request),
        };

        if (!$success) {
            $this->transitionStatus($requestId, from: 'approved', to: 'pending');
            return RequestTransitionResult::Failed;
        }

        return RequestTransitionResult::Applied;
    }

    /**
     * Fail loud on a row whose `type` escaped the schema's ENUM('movie','series'):
     * this is a corrupt-row witness (external SQL edit, restore from before the
     * enum), never a state a UI click can produce. The caller sees the generic
     * Failed arm — the wire carries no detail — while the log names the value.
     *
     * @param array<string, mixed> $request The already-claimed request row.
     */
    private function rejectCorruptRequestType(array $request): bool
    {
        $this->logger->error('Request row carries a type outside the schema enum', [
            'request_id' => $request['id'],
            'type'       => $request['type'],
        ]);

        return false;
    }

    /**
     * Reject a pending request with an optional human-readable reason.
     *
     * Review SH-075: the conditional UPDATE is the whole operation, so
     * affected-rows 0 is never a backend failure — it means the row left
     * `pending` (or vanished) under this click. The re-read after the losing
     * UPDATE separates the two states so the controller can answer 409 vs 404
     * honestly; only the failure path pays the extra SELECT.
     *
     * @param string $requestId Request UUID to reject.
     * @param string $reason    Optional rejection reason.
     *
     * @return RequestTransitionResult Applied, NotPending (row exists but was
     *         already acted on), or NotFound (row gone). Failed is reserved to
     *         approve's backend arm and is never returned here.
     */
    public function rejectRequest(string $requestId, string $reason = ''): RequestTransitionResult
    {
        /** @var mixed $result */
        $result = $this->db->query(
            'UPDATE requests SET status = \'rejected\', rejection_reason = :reason
             WHERE id = :id AND status = \'pending\'',
            ['reason' => $reason, 'id' => $requestId]
        );

        if (WriteResult::affectedRows($result) === 1) {
            return RequestTransitionResult::Applied;
        }

        $current = $this->getRequestById($requestId);
        if ($current === null) {
            return RequestTransitionResult::NotFound;
        }

        $this->logger->info('Request deny refused: row is no longer pending', [
            'request_id' => $requestId,
            'status'     => $current['status'],
        ]);

        return RequestTransitionResult::NotPending;
    }

    /**
     * Flip a request's status atomically: UPDATE guarded on the expected
     * current status, reporting whether this caller won the transition.
     */
    private function transitionStatus(string $requestId, string $from, string $to): bool
    {
        /** @var mixed $result */
        $result = $this->db->query(
            'UPDATE requests SET status = :to WHERE id = :id AND status = :from',
            ['to' => $to, 'id' => $requestId, 'from' => $from]
        );

        return WriteResult::affectedRows($result) === 1;
    }

    /**
     * Look up the status of a request by id.
     *
     * @param string $requestId Request UUID.
     *
     * @return string One of 'pending', 'approved', 'available', 'rejected',
     *                or 'unknown' when not found.
     */
    public function getRequestStatus(string $requestId): string
    {
        $request = $this->getRequestById($requestId);
        if ($request === null) {
            return 'unknown';
        }
        return $request['status'];
    }

    /**
     * List pending requests, optionally restricted to one user.
     *
     * @param string|null $userId Optional user UUID filter.
     *
     * @return list<RequestRow>
     */
    public function listPendingRequests(?string $userId = null): array
    {
        if ($userId !== null) {
            /** @var mixed $rows */
            $rows = $this->db->query(
                'SELECT id, user_id, type, tmdb_id, title, poster_url, season, episode, status, rejection_reason, '
                 . 'created_at, updated_at FROM requests WHERE user_id = :user_id AND status = \'pending\''
                 . "\n                 ORDER BY created_at DESC",
                ['user_id' => $userId]
            );
        } else {
            /** @var mixed $rows */
            $rows = $this->db->query(
                'SELECT id, user_id, type, tmdb_id, title, poster_url, season, episode, status, '
                . 'rejection_reason, created_at, updated_at FROM requests WHERE status = \'pending\' ORDER BY '
                . 'created_at DESC'
            );
        }
        return $this->hydrateRequests($rows);
    }

    /**
     * List requests that have been fulfilled and are now available in a library.
     *
     * @return list<RequestRow>
     */
    public function listAvailableRequests(): array
    {
        /** @var mixed $rows */
        $rows = $this->db->query(
            'SELECT id, user_id, type, tmdb_id, title, poster_url, season, episode, status, '
            . 'rejection_reason, created_at, updated_at FROM requests WHERE status = \'available\' ORDER BY '
            . 'updated_at DESC'
        );
        return $this->hydrateRequests($rows);
    }

    /**
     * List requests filtered by an explicit admin status.
     *
     * Parse-don't-validate: the status is resolved against the whitelist at
     * this boundary, so the SQL below only ever interpolates a trusted literal
     * and the caller cannot inject an arbitrary predicate.
     *
     * @param string $status One of 'pending', 'approved', 'available',
     *                       'rejected', or 'all' (no status filter).
     *
     * @return list<RequestRow>
     *
     * @throws \InvalidArgumentException On an unknown status value.
     */
    public function listRequestsByStatus(string $status): array
    {
        $where = match ($status) {
            'pending', 'approved', 'available', 'rejected' => " WHERE status = '" . $status . "'",
            'all' => '',
            default => throw new \InvalidArgumentException('Unknown request status filter: ' . $status),
        };

        /** @var mixed $rows */
        $rows = $this->db->query(
            'SELECT id, user_id, type, tmdb_id, title, poster_url, season, episode, status, '
             . 'rejection_reason, created_at, updated_at FROM requests' . $where . ' ORDER BY created_at DESC'
        );
        return $this->hydrateRequests($rows);
    }

    /**
     * List every request belonging to a single user, regardless of status.
     *
     * @param string $userId User UUID.
     *
     * @return list<RequestRow>
     */
    public function listUserRequests(string $userId): array
    {
        /** @var mixed $rows */
        $rows = $this->db->query(
            'SELECT id, user_id, type, tmdb_id, title, poster_url, season, episode, status, '
            . 'rejection_reason, created_at, updated_at FROM requests WHERE user_id = :user_id ORDER BY '
            . 'created_at DESC',
            ['user_id' => $userId]
        );
        return $this->hydrateRequests($rows);
    }

    /**
     * Look up a single request by id.
     *
     * @param string $requestId Request UUID.
     *
     * @return RequestRow|null
     */
    public function getRequestById(string $requestId): ?array
    {
        $rows = $this->db->query(
            'SELECT id, user_id, type, tmdb_id, title, poster_url, season, episode, status, '
             . 'rejection_reason, created_at, updated_at FROM requests WHERE id = :id',
            ['id' => $requestId],
        );
        if (!is_array($rows) || count($rows) === 0) {
            return null;
        }
        $firstRow = $rows[0];
        if (!is_array($firstRow)) {
            return null;
        }
        return $this->hydrateRequest($firstRow);
    }

    /**
     * Delete a request unconditionally.
     *
     * A single guarded DELETE (no check-then-delete window): the affected-rows
     * count tells the caller whether the row was still there.
     *
     * @param string $requestId Request UUID.
     *
     * @return bool True if the row existed and was removed.
     */
    public function deleteRequest(string $requestId): bool
    {
        /** @var mixed $result */
        $result = $this->db->query('DELETE FROM requests WHERE id = :id', ['id' => $requestId]);

        return WriteResult::affectedRows($result) === 1;
    }

    /**
     * Promote an approved request to 'available' — the availability funnel
     * (S-hub-once-18). The CAS transition is the source of truth; on a win
     * the notification is funneled through RequestNotification (hub log +
     * audit_logs stamp; the audit read route is admin-gated, so the member
     * learns of the promotion through the request list status, not the
     * trail). A notice failure never
     * undoes the committed transition — it degrades to a warning.
     *
     * @param string $requestId Request UUID.
     *
     * @return bool True when the row transitioned.
     */
    public function markAvailable(string $requestId): bool
    {
        if (!$this->transitionStatus($requestId, from: 'approved', to: 'available')) {
            return false;
        }

        $notification = $this->notification;
        if ($notification === null) {
            return true;
        }

        $row = $this->getRequestById($requestId);
        if ($row === null) {
            $this->logger->warning('Request marked available but the row vanished before the member notice', [
                'request_id' => $requestId,
            ]);
            return true;
        }

        try {
            $notification->notifyAvailable($row['user_id'], $row['title'], $requestId);
        } catch (Throwable $e) {
            $this->logger->warning('Request availability notice failed after the transition', [
                'request_id' => $requestId,
                'exception'  => $e->getMessage(),
            ]);
        }

        return true;
    }

    /**
     * Sweep approved requests against the arr import state and promote the
     * ones whose titles are fully imported (S-hub-once-18 — the observation
     * site that ends the "available is write-only" era: the hub previously
     * had NO transition source for approved -> available at all).
     *
     * Degrades honestly: an unconfigured or unreachable arr backend skips
     * that media type with a warning rather than failing the sweep; rows
     * without a tmdb id cannot be matched and stay approved.
     *
     * @return list<string> Request ids promoted to 'available' by this run.
     */
    public function checkAvailableRequests(): array
    {
        $approved = $this->listRequestsByStatus('approved');
        if ($approved === []) {
            return [];
        }

        $importedMovies = $this->importedMovieTmdbIds();
        $importedSeries = $this->importedSeriesTmdbIds();

        $transitioned = [];
        foreach ($approved as $request) {
            $tmdbId = $request['tmdb_id'];
            if ($tmdbId <= 0) {
                continue;
            }

            $pool = match ($request['type']) {
                'movie' => $importedMovies,
                'series' => $importedSeries,
                default => null,
            };
            if ($pool === null || !isset($pool[$tmdbId])) {
                continue;
            }

            if ($this->markAvailable($request['id'])) {
                $transitioned[] = $request['id'];
            }
        }

        if ($transitioned !== []) {
            $this->logger->info('Request availability sweep promoted imported titles', [
                'count' => count($transitioned),
            ]);
        }

        return $transitioned;
    }

    /**
     * tmdb ids Radarr reports as imported (movieFile present), as a
     * set-membership map; null when Radarr is unconfigured or unreachable.
     *
     * @return array<int, true>|null
     */
    private function importedMovieTmdbIds(): ?array
    {
        $client = $this->effectiveArrFactory()->createRadarrClient(null);
        if ($client === null) {
            $this->logger->warning('Availability sweep skipped movies: Radarr not configured');
            return null;
        }

        try {
            $movies = $client->getMovies();
        } catch (Throwable $e) {
            $this->logger->warning('Availability sweep could not read Radarr', [
                'exception' => $e->getMessage(),
            ]);
            return null;
        }

        /** @var array<int, true> $imported */
        $imported = [];
        // The vendor docblock promises array<int, array<string, mixed>>, but
        // the payload is unvalidated upstream JSON — re-annotate to mixed
        // elements so the is_array guard below stays load-bearing posture.
        /** @var array<int, mixed> $movies */
        foreach ($movies as $movie) {
            if (!is_array($movie)) {
                continue;
            }

            /** @var mixed $movieFile */
            $movieFile = $movie['movieFile'] ?? null;
            /** @var mixed $tmdbId */
            $tmdbId = $movie['tmdbId'] ?? null;
            if (is_array($movieFile) && $movieFile !== [] && is_numeric($tmdbId)) {
                $imported[(int) $tmdbId] = true;
            }
        }

        return $imported;
    }

    /**
     * tmdb ids Sonarr reports as imported (episodes on disk), as a
     * set-membership map; null when Sonarr is unconfigured or unreachable.
     *
     * @return array<int, true>|null
     */
    private function importedSeriesTmdbIds(): ?array
    {
        $client = $this->effectiveArrFactory()->createSonarrClient(null);
        if ($client === null) {
            $this->logger->warning('Availability sweep skipped series: Sonarr not configured');
            return null;
        }

        try {
            $series = $client->getSeries();
        } catch (Throwable $e) {
            $this->logger->warning('Availability sweep could not read Sonarr', [
                'exception' => $e->getMessage(),
            ]);
            return null;
        }

        /** @var array<int, true> $imported */
        $imported = [];
        // Same honesty note as the Radarr loop above: unvalidated upstream
        // payload, so mixed elements keep the is_array guard load-bearing.
        /** @var array<int, mixed> $series */
        foreach ($series as $show) {
            if (!is_array($show)) {
                continue;
            }

            /** @var mixed $statistics */
            $statistics = $show['statistics'] ?? null;
            /** @var mixed $tmdbId */
            $tmdbId = $show['tmdbId'] ?? null;
            /** @var mixed $episodesFileCount */
            $episodesFileCount = is_array($statistics) ? ($statistics['episodesFileCount'] ?? null) : null;
            if (is_numeric($episodesFileCount) && (int) $episodesFileCount > 0 && is_numeric($tmdbId)) {
                $imported[(int) $tmdbId] = true;
            }
        }

        return $imported;
    }

    /**
     * Approve a movie request by adding it to Radarr.
     *
     * @param RequestRow $request Hydrated request row.
     *
     * @return bool True when Radarr accepted the add.
     */
    private function approveMovieRequest(array $request): bool
    {
        // ArrClientFactory expects a PSR-3 LoggerInterface; StructuredLogger
        // is a Monolog wrapper without that interface, so we pass null and
        // log any failures through $this->logger ourselves.
        $radarrClient = $this->effectiveArrFactory()->createRadarrClient(null);
        if ($radarrClient === null) {
            $this->logger->warning('Cannot approve movie request: Radarr not configured', [
                'request_id' => $request['id'],
            ]);
            return false;
        }

        try {
            $qualityProfiles = $radarrClient->getQualityProfiles();
            if (empty($qualityProfiles)) {
                return false;
            }
            $firstProfile = $qualityProfiles[0];
            $qualityProfileId = isset($firstProfile['id']) && is_numeric($firstProfile['id'])
                ? (int) $firstProfile['id']
                : 1;
            $rootFolder = $this->getRadarrRootFolder($radarrClient);

            $radarrClient->addMovie($request['tmdb_id'], $qualityProfileId, $rootFolder);
            return true;
        } catch (\Throwable $e) {
            $this->logger->warning('Radarr addMovie failed', [
                'request_id' => $request['id'],
                'error'      => $e->getMessage(),
            ]);
            return false;
        }
    }

    /**
     * Approve a series request by adding it to Sonarr.
     *
     * @param RequestRow $request Hydrated request row.
     *
     * @return bool True when Sonarr accepted the add.
     */
    private function approveSeriesRequest(array $request): bool
    {
        // See approveMovieRequest() for the null-logger rationale.
        $sonarrClient = $this->effectiveArrFactory()->createSonarrClient(null);
        if ($sonarrClient === null) {
            $this->logger->warning('Cannot approve series request: Sonarr not configured', [
                'request_id' => $request['id'],
            ]);
            return false;
        }

        try {
            $qualityProfiles = $sonarrClient->getQualityProfiles();
            if (empty($qualityProfiles)) {
                return false;
            }
            $firstProfile = $qualityProfiles[0] ?? null;
            $qualityProfileId = is_array($firstProfile) && isset($firstProfile['id']) && is_numeric($firstProfile['id'])
                ? (int) $firstProfile['id']
                : 1;
            $rootFolder = $this->getSonarrRootFolder($sonarrClient);

            $sonarrClient->addSeries($request['tmdb_id'], $qualityProfileId, $rootFolder);
            return true;
        } catch (\Throwable $e) {
            $this->logger->warning('Sonarr addSeries failed', [
                'request_id' => $request['id'],
                'error'      => $e->getMessage(),
            ]);
            return false;
        }
    }

    /**
     * Inspect Radarr to pick a sensible root folder, falling back to `/movies`.
     */
    private function getRadarrRootFolder(RadarrClient $radarrClient): string
    {
        try {
            $movies = $radarrClient->getMovies();
            if (!empty($movies) && isset($movies[0]['movieFile'])) {
                /** @var mixed $movieFile */
                $movieFile = $movies[0]['movieFile'];
                if (is_array($movieFile) && isset($movieFile['path']) && is_string($movieFile['path'])) {
                    $path = $movieFile['path'];
                    if ($path !== '') {
                        return dirname($path);
                    }
                }
            }
        } catch (\Throwable) {
            // Fall through to default
        }
        return '/movies';
    }

    /**
     * Inspect Sonarr to pick a sensible root folder path, falling back to `/tv`.
     *
     * shared >= 0.55 takes the root folder as a PATH string (never an index).
     */
    private function getSonarrRootFolder(SonarrClient $sonarrClient): string
    {
        try {
            $series = $sonarrClient->getSeries();
            /** @var mixed $path */
            $path = $series[0]['path'] ?? null;
            if (is_string($path) && $path !== '') {
                $parent = dirname($path);
                if ($parent !== '.') {
                    return $parent;
                }
            }
        } catch (\Throwable) {
            // Fall through to default
        }
        return '/tv';
    }

    /**
     * Hydrate a single raw DB row into the typed shape used by callers.
     *
     * @param array<mixed, mixed> $row Raw row from {@see Connection::query()}.
     *
     * @return RequestRow
     */
    private function hydrateRequest(array $row): array
    {
        return [
            'id'               => $this->extractString($row, 'id'),
            'user_id'          => $this->extractString($row, 'user_id'),
            'type'             => $this->extractString($row, 'type'),
            'tmdb_id'          => $this->extractInt($row, 'tmdb_id'),
            'title'            => $this->extractString($row, 'title'),
            'poster_url'       => $this->extractNullableString($row, 'poster_url'),
            'season'           => $this->extractNullableInt($row, 'season'),
            'episode'          => $this->extractNullableInt($row, 'episode'),
            'status'           => $this->extractString($row, 'status', 'pending'),
            'rejection_reason' => $this->extractNullableString($row, 'rejection_reason'),
            'created_at'       => $this->extractString($row, 'created_at'),
            'updated_at'       => $this->extractString($row, 'updated_at'),
        ];
    }

    /**
     * Hydrate a list of raw DB rows.
     *
     * @param mixed $rows Raw rows from {@see Connection::query()}.
     *
     * @return list<RequestRow>
     */
    private function hydrateRequests(mixed $rows): array
    {
        if (!is_array($rows)) {
            return [];
        }
        $result = [];
        /** @var mixed $row */
        foreach ($rows as $row) {
            if (is_array($row)) {
                $result[] = $this->hydrateRequest($row);
            }
        }
        return $result;
    }

    /**
     * Coerce a raw row value to string; default when missing or non-string.
     *
     * @param array<mixed, mixed> $row
     */
    private function extractString(array $row, string $key, string $default = ''): string
    {
        /** @var mixed $val */
        $val = $row[$key] ?? null;
        return is_string($val) ? $val : $default;
    }

    /**
     * Coerce a raw row value to int; default when missing or non-numeric.
     *
     * @param array<mixed, mixed> $row
     */
    private function extractInt(array $row, string $key, int $default = 0): int
    {
        /** @var mixed $val */
        $val = $row[$key] ?? null;
        if (is_int($val)) {
            return $val;
        }
        if (is_string($val) && is_numeric($val)) {
            return (int) $val;
        }
        return $default;
    }

    /**
     * Coerce a raw row value to nullable string.
     *
     * @param array<mixed, mixed> $row
     */
    private function extractNullableString(array $row, string $key): ?string
    {
        /** @var mixed $val */
        $val = $row[$key] ?? null;
        return is_string($val) ? $val : null;
    }

    /**
     * Coerce a raw row value to nullable int.
     *
     * @param array<mixed, mixed> $row
     */
    private function extractNullableInt(array $row, string $key): ?int
    {
        /** @var mixed $val */
        $val = $row[$key] ?? null;
        if (is_int($val)) {
            return $val;
        }
        if (is_string($val) && is_numeric($val)) {
            return (int) $val;
        }
        return null;
    }
}
