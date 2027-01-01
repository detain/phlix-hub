<?php

/**
 * Phlix hub component: Requests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Requests;

use Phlix\Hub\Common\Http\CoroutineArrTransport;
use Phlix\Hub\Common\Support\Ids;
use Phlix\Hub\Common\Logger\LogChannels;
use Phlix\Hub\Common\Logger\LoggerFactory;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Shared\Arr\ArrClientFactory;
use Phlix\Shared\Arr\RadarrClient;
use Phlix\Shared\Arr\SonarrClient;
use Phlix\Shared\Arr\Transport\ArrTransportInterface;
use Phlix\Shared\Database\MysqlError;
use Phlix\Shared\Database\WriteResult;
use PDOException;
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
 *     arr_item_id: ?int,
 *     created_at: string,
 *     updated_at: string
 * }
 *
 * @phpstan-type ArrConfig array{
 *     sonarr?: array{
 *         url?: string,
 *         api_key?: string,
 *         enabled?: bool,
 *         root_folder?: string|null,
 *         quality_profile_id?: int|null
 *     },
 *     radarr?: array{
 *         url?: string,
 *         api_key?: string,
 *         enabled?: bool,
 *         root_folder?: string|null,
 *         quality_profile_id?: int|null
 *     }
 * }
 *
 * @psalm-type ArrConfig = array{
 *     sonarr?: array{
 *         url?: string,
 *         api_key?: string,
 *         enabled?: bool,
 *         root_folder?: string|null,
 *         quality_profile_id?: int|null
 *     },
 *     radarr?: array{
 *         url?: string,
 *         api_key?: string,
 *         enabled?: bool,
 *         root_folder?: string|null,
 *         quality_profile_id?: int|null
 *     }
 * }
 *
 * @phpstan-type ArrClientConfig array{
 *     sonarr?: array{url?: string, api_key?: string, enabled?: bool},
 *     radarr?: array{url?: string, api_key?: string, enabled?: bool}
 * }
 *
 * @psalm-type ArrClientConfig = array{
 *     sonarr?: array{url?: string, api_key?: string, enabled?: bool},
 *     radarr?: array{url?: string, api_key?: string, enabled?: bool}
 * }
  *
 * @api Test seam: substituted by createMock()/hand-written subclasses in tests/.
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
     *        the DENIED_KEYS law — plus, since S-hub-edge-37, the boot-only
     *        add-target preferences root_folder / quality_profile_id, which
     *        RequestManager parses at arrPreferences()). Null keeps the
     *        boot-time factory verbatim.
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
     * The effective arr config for THIS approval/sweep: the live resolver's
     * output when one is wired, or null when the manager runs on the boot-time
     * factory only (tests, unwired hosts). Returned raw so the SAME snapshot
     * feeds both the factory rebuild and the add-target preferences below —
     * one resolver call per operation, no half-refreshed config.
     *
     * @return ArrConfig|null
     */
    private function effectiveArrConfig(): ?array
    {
        $resolver = $this->arrConfigResolver;
        if (!is_callable($resolver)) {
            return null;
        }

        /** @var ArrConfig $config */
        $config = $resolver();

        return $config;
    }

    /**
     * The arr factory for one effective-config snapshot: the boot factory when
     * no resolver ran, else a rebuild. Built per call (a stateless config
     * wrapper) so no per-request state is retained on this long-lived,
     * resident-memory manager.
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
     * The root_folder / quality_profile_id keys (S-hub-edge-37) ride in the
     * same snapshot but are hub-side add-target preferences: clientFacing-
     * ArrConfig() curates the snapshot down to the vendor-documented shape
     * (url/api_key/enabled) before construction — nothing but the shared
     * factory's own vocabulary crosses into phlix-shared.
     *
     * @param ArrConfig|null $config
     */
    private function arrFactory(?array $config): ArrClientFactory
    {
        if ($config === null) {
            return $this->arrClientFactory;
        }

        return new ArrClientFactory(self::clientFacingArrConfig($config), $this->arrTransport);
    }

    /**
     * Curate one effective-config snapshot into the shape the vendored
     * ArrClientFactory documents (S-hub-edge-37): per section only the
     * client-facing url / api_key / enabled keys, each carried ONLY when
     * present with its documented type so the vendor's own ?? defaults keep
     * their exact semantics. Hub-side preferences (root_folder,
     * quality_profile_id) are parsed by arrPreferences() and never dial into
     * the factory.
     *
     * @param ArrConfig $config
     * @return ArrClientConfig
     */
    private static function clientFacingArrConfig(array $config): array
    {
        $curated = [];

        $sonarr = $config['sonarr'] ?? null;
        if (is_array($sonarr)) {
            $curated['sonarr'] = self::clientFacingArrSection($sonarr);
        }

        $radarr = $config['radarr'] ?? null;
        if (is_array($radarr)) {
            $curated['radarr'] = self::clientFacingArrSection($radarr);
        }

        return $curated;
    }

    /**
     * @param array{
     *     url?: string,
     *     api_key?: string,
     *     enabled?: bool,
     *     root_folder?: string|null,
     *     quality_profile_id?: int|null
     * } $section
     * @return array{url?: string, api_key?: string, enabled?: bool}
     */
    private static function clientFacingArrSection(array $section): array
    {
        $client = [];

        $url = $section['url'] ?? null;
        if (is_string($url)) {
            $client['url'] = $url;
        }

        $apiKey = $section['api_key'] ?? null;
        if (is_string($apiKey)) {
            $client['api_key'] = $apiKey;
        }

        $enabled = $section['enabled'] ?? null;
        if (is_bool($enabled)) {
            $client['enabled'] = $enabled;
        }

        return $client;
    }

    /**
     * The explicit add-target preferences (S-hub-edge-37) for one section,
     * parsed at this trust boundary so every downstream arm sees typed values:
     * `root_folder` is the configured non-empty string or null;
     * `quality_profile_id` is a configured POSITIVE integer or null (0,
     * negatives and non-numeric junk mean NOT configured — a 0-valued profile
     * would otherwise be POSTed as a silent invention). A null config snapshot
     * (boot posture) yields two nulls, routing both through the logged-
     * fallback arms.
     *
     * @param ArrConfig|null $config
     *
     * @return array{root_folder: string|null, quality_profile_id: int|null}
     */
    private function arrPreferences(?array $config, string $section): array
    {
        $rootFolder = null;
        $qualityProfileId = null;

        if (is_array($config)) {
            /** @var array<array-key, mixed> $sectionConfig */
            $sectionConfig = is_array($config[$section] ?? null) ? $config[$section] : [];

            /** @var mixed $rootFolderRaw */
            $rootFolderRaw = $sectionConfig['root_folder'] ?? null;
            if (is_string($rootFolderRaw) && $rootFolderRaw !== '') {
                $rootFolder = $rootFolderRaw;
            }

            /** @var mixed $profileRaw */
            $profileRaw = $sectionConfig['quality_profile_id'] ?? null;
            if (is_numeric($profileRaw) && (int) $profileRaw > 0) {
                $qualityProfileId = (int) $profileRaw;
            }
        }

        return ['root_folder' => $rootFolder, 'quality_profile_id' => $qualityProfileId];
    }

    /**
     * Finding phlix-hub-edge-060: an arr failure frame whose message embeds
     * the FULL base URL must reach the log as origin only. The vendored
     * client's throw sites are outside this repo, so every `$e->getMessage()`
     * this manager logs about an arr dial passes through here first: each
     * scheme'd URL in the text is projected onto `scheme://host[:port]` by
     * {@see CoroutineArrTransport::maskUrlOrigin()}, dropping userinfo
     * (`user:pass@`), path and query — the legs that carry credentials and
     * identifying data. Fail-closed: if the scrub itself cannot run (a PCRE
     * engine limit), the whole message collapses to a suppression notice
     * rather than passing through unscrubbed.
     */
    private static function scrubUrlsFromLogMessage(string $message): string
    {
        $scrubbed = preg_replace_callback(
            '~[a-z][a-z0-9+.-]*://[^\s"\'<>]+~i',
            static fn (array $m): string => CoroutineArrTransport::maskUrlOrigin($m[0]),
            $message,
        );

        return is_string($scrubbed) ? $scrubbed : '(URL-bearing message suppressed)';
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
     * Documented default root folders (S-hub-edge-37). These are NOT silent
     * inventions: they are the historical `/movies` / `/tv` literals, now
     * named constants, honored only when the operator configured nothing
     * (env knobs HUB_RADARR_ROOT_FOLDER / HUB_SONARR_ROOT_FOLDER, threaded via
     * the effective-config resolver) AND the library holds nothing to infer
     * from — and every time either is used, a NOTICE names the fallback and
     * the config key that would silence it.
     */
    public const string DEFAULT_RADARR_ROOT_FOLDER = '/movies';
    public const string DEFAULT_SONARR_ROOT_FOLDER = '/tv';

    /**
     * Documented default quality-profile id (S-hub-edge-37): the seed profile
     * id both *arr instances ship. Same law as the folder defaults above —
     * used only with nothing configured and nothing advertised-with-an-id,
     * always under a naming NOTICE.
     */
    public const int DEFAULT_QUALITY_PROFILE_ID = 1;

    /**
     * Name of the UNIQUE index migration 078_requests_pending_unique adds
     * over the pending_dedup_key generated column — the discriminator that
     * tells createRequest()'s 1062 "this is the pending-dedup race" from a
     * collision on some other key.
     */
    private const string PENDING_DEDUP_KEY = 'uk_requests_pending_dedup';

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
     * The probe is the advisory fast path; the law is now enforced at the
     * database: migration 078_requests_pending_unique puts a UNIQUE over a
     * pending_dedup_key generated column, so two concurrent creates of the
     * same brand-new target can still both miss this probe but only one
     * INSERT lands — the loser surfaces through createRequest() as
     * PendingDuplicateException carrying this winner row.
     *
     * @return array<string,mixed>|null The hydrated pending row, or null when none exists.
     */
    public function findPendingDuplicate(string $userId, string $type, int $tmdbId, ?int $season, ?int $episode): ?array
    {
        /** @var mixed $rows */
        $rows = $this->db->query(
            'SELECT id, user_id, type, tmdb_id, title, poster_url, season, episode, status, rejection_reason, '
             . 'arr_item_id, created_at, updated_at FROM requests'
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
     * @param string|null $posterUrl Optional poster URL. RequestController is
     *        the sole production writer and admits values against the column
     *        truth before they reach here (S-hub-edge-36: valid http(s) URL,
     *        at most 500 characters — poster_url is VARCHAR(500), see
     *        migrations/011:17); direct callers must honour the same cap.
     * @param int|null    $season    Optional season number (series only).
     * @param int|null    $episode   Optional episode number (series only).
     *
     * @return RequestRow The newly-created request row.
     *
     * @throws \RuntimeException When the row cannot be re-read after INSERT.
     *
     * @throws PendingDuplicateException When the INSERT itself was refused by
     *         the pending-dedup UNIQUE (migration 078_requests_pending_unique)
     *         and the winning row is still pending — the race outcome, not a
     *         failure: the exception carries the winner so the controller can
     *         answer with the same 200 echo the advisory probe path gives.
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

        try {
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
        } catch (PDOException $race) {
            // S-edge-030: the advisory probe above is the fast path, not the
            // law — migration 078_requests_pending_unique made the law the
            // database's. Two concurrent same-target submits can both miss
            // the probe; exactly one INSERT lands and the loser arrives here
            // with a 1062. Wire identity first (D-16 law): only a parsed
            // driver code of 1062 is a duplicate-key rejection at all, and
            // only a 1062 naming THIS key is the pending-dedup race — the
            // key name is message text because the driver code alone cannot
            // say which index refused, so the phrase belt sits explicitly at
            // this call site for that one discrimination. Every other
            // failure rethrows untouched.
            $code = MysqlError::driverCode($race->errorInfo)
                ?? MysqlError::driverCode($race->getMessage());
            if ($code === null || !MysqlError::isDuplicateKey($code)) {
                throw $race;
            }
            if (!str_contains($race->getMessage(), self::PENDING_DEDUP_KEY)) {
                throw $race;
            }

            // The winner committed before this 1062 could fire (InnoDB
            // refuses against its index entry, not a half-written row), so
            // the probe re-read finds it — unless auto-approve already moved
            // it out of 'pending', in which case there is no pending row to
            // echo and the raw driver failure is the honest answer.
            $winner = $this->findPendingDuplicate($userId, $type, $tmdbId, $season, $episode);
            if ($winner === null) {
                throw $race;
            }

            throw new PendingDuplicateException($winner, $race);
        }

        $rows = $this->db->query(
            'SELECT id, user_id, type, tmdb_id, title, poster_url, season, episode, status, '
             . 'rejection_reason, arr_item_id, created_at, updated_at FROM requests WHERE id = :id',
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
                         . 'rejection_reason, arr_item_id, created_at, updated_at FROM requests WHERE id = :id',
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
                    'error'      => self::scrubUrlsFromLogMessage($e->getMessage()),
                ]);
            }
        }

        return $request;
    }

    /**
     * Internal outcome of an arr add attempt (edge-018). The public wire never
     * sees these values; they only decide which state the claimed row lands in.
     */
    private const int ADD_APPLIED = 1;

    private const int ADD_FAILED = 2;

    private const int ADD_UNCERTAIN = 3;

    /**
     * Message grammar proving the vendor RESPONDED and refused (or that the
     * failure happened strictly before any issue): reverting the claim is
     * safe because no add is in flight. Keep in sync with the throw sites of
     * phlix-shared AbstractArrClient and the hub/curl transport pair.
     */
    private const array ADD_DEFINITE_REFUSALS = [
        'API authentication failed',
        'API resource not found',
        'API error: HTTP ',
        'API redirect not followed',
    ];

    /** Message grammar proving the request was never issued client-side. */
    private const array ADD_PRE_ISSUE_REFUSALS = [
        'json_encode failed',
        'empty request URL',
        'empty request method',
        'malformed request URL',
        'missing URL scheme',
        'unsupported URL scheme',
        'refusing plaintext',
        'curl_init() failed',
        'requires the Swoole',
    ];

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
     * the row to `pending` — best-effort, guarded on our own claim. An add
     * whose answer the hub could not read banks `unknown` INSTEAD of
     * reverting (edge-018): the revert is the duplicate-add vector.
     *
     * @param string $requestId Request UUID to approve.
     *
     * @return RequestTransitionResult Applied when the arr backend accepted the
     *         add — including the dedup no-op on a row that already carries an
     *         `arr_item_id` — and the row stayed `approved`; Failed for a
     *         definite backend refusal (row reverted to `pending`, caller
     *         keeps the arr blame frame) AND for a transport-uncertain add
     *         (row banked `unknown`): the same wire frame, a different
     *         operational truth.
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

        $outcome = match ($request['type']) {
            'movie'  => $this->approveMovieRequest($request),
            'series' => $this->approveSeriesRequest($request),
            default  => $this->rejectCorruptRequestType($request) ? self::ADD_APPLIED : self::ADD_FAILED,
        };

        if ($outcome === self::ADD_UNCERTAIN) {
            // The add may have landed at the backend; the transport never
            // answered. Reverting to 'pending' would let the next click
            // re-issue it (edge-018), so the row banks 'unknown'. The caller
            // still sees the generic Failed frame — the wire gains no state.
            $this->transitionStatus($requestId, from: 'approved', to: 'unknown');

            return RequestTransitionResult::Failed;
        }

        if ($outcome !== self::ADD_APPLIED) {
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
     * Verdict for a throwable raised by the arr ADD call itself (edge-018).
     *
     * Three-way split, because "the add failed" was never one fact:
     *  - the shared client maps received HTTP statuses to throws
     *    ({@see self::ADD_DEFINITE_REFUSALS}) — the backend demonstrably
     *    said no, so the caller may safely revert the row to 'pending';
     *  - an undecodable 2xx body proves the backend ANSWERED after taking
     *    the add — applied, item id simply unpersistable;
     *  - a pre-flight local refusal ({@see self::ADD_PRE_ISSUE_REFUSALS})
     *    never put the request on the wire — safe revert;
     *  - anything else (a raw transport death, no status anywhere) is
     *    TRANSPORT-UNCERTAIN: the add may well have landed, and reverting
     *    to 'pending' would let the next approve click re-issue it — the
     *    duplicate-write door this method exists to close. The caller banks
     *    the row as 'unknown' instead.
     *
     * @param string $vendor    'Radarr' or 'Sonarr' — log grammar prefix.
     * @param string $operation 'addMovie' or 'addSeries'.
     * @param string $requestId The request row id, for log context.
     */
    private function classifyAddFailure(string $vendor, string $operation, string $requestId, \Throwable $e): int
    {
        $message = $e->getMessage();

        foreach (self::ADD_DEFINITE_REFUSALS as $needle) {
            if (str_contains($message, $needle)) {
                $this->logger->warning($vendor . ' ' . $operation . ' failed', [
                    'request_id' => $requestId,
                    'error'      => self::scrubUrlsFromLogMessage($message),
                ]);

                return self::ADD_FAILED;
            }
        }

        if (str_contains($message, 'Invalid JSON response from')) {
            // The backend answered 2xx: the add landed, we simply cannot read
            // the item id back. Approve without the dedup key rather than
            // revert onto a duplicate re-issue.
            $this->logger->info($vendor . ' ' . $operation . ' accepted with an unreadable body', [
                'request_id' => $requestId,
            ]);

            return self::ADD_APPLIED;
        }

        foreach (self::ADD_PRE_ISSUE_REFUSALS as $needle) {
            if (str_contains($message, $needle)) {
                $this->logger->warning($vendor . ' ' . $operation . ' failed', [
                    'request_id' => $requestId,
                    'error'      => self::scrubUrlsFromLogMessage($message),
                ]);

                return self::ADD_FAILED;
            }
        }

        // No HTTP status anywhere: the client never saw an answer.
        $this->logger->error($vendor . ' ' . $operation . ' transport-uncertain; request banked as unknown', [
            'request_id' => $requestId,
            'error'      => self::scrubUrlsFromLogMessage($message),
        ]);

        return self::ADD_UNCERTAIN;
    }

    /**
     * Persist the vendor item id returned by a successful add (dedup key).
     *
     * Best-effort by design: the add already landed, so losing the id must
     * never revert or fail an approval — the row is genuinely approved. The
     * `arr_item_id IS NULL` guard makes a racing persist idempotent.
     */
    private function persistArrItemId(string $requestId, int $itemId): void
    {
        /** @var mixed $result */
        $result = $this->db->query(
            'UPDATE requests SET arr_item_id = :arr_item_id WHERE id = :id AND arr_item_id IS NULL',
            ['arr_item_id' => $itemId, 'id' => $requestId]
        );

        if (WriteResult::affectedRows($result) !== 1) {
            $this->logger->warning('Could not persist arr item id on approved request', [
                'request_id'  => $requestId,
                'arr_item_id' => $itemId,
            ]);
        }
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
     *                or 'unknown' — 'unknown' is BOTH the not-found sentinel
     *                and the banked transport-uncertain approval state from
     *                edge-018; callers that must distinguish a missing row
     *                use {@see getRequestById()} instead.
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
     * Row ceiling every request list carries (S-edge-031, finding
     * phlix-hub-edge-038). No list arm and not the periodic availability
     * sweep had a LIMIT, so every admin queue click and every sweep loaded
     * the whole `requests` table into PHP — a table that only grows. 200 is
     * not a new number: it is the ceiling
     * {@see \Phlix\Hub\Hub\AuditLogRepository::find()} already clamps its
     * `limit` filter to, so one figure governs every truncated hub list
     * instead of each surface inventing its own.
     */
    public const int LIST_LIMIT_MAX = 200;

    /**
     * Page ceiling behind {@see self::LIST_LIMIT_MAX}. The OFFSET a page
     * addresses is `page * limit`, so the page — not the product — is what
     * gets clamped: 100 000 pages of 200 rows is twenty million rows of
     * queue, far past any deployment this table will hold, and it keeps the
     * multiplication a plain int instead of an overflow candidate.
     */
    public const int LIST_PAGE_MAX = 100_000;

    /**
     * Rows the availability sweep pulls per batch (S-edge-031). The sweep
     * still has to see EVERY approved row, so it walks a keyset cursor in
     * batches of this size rather than trading the finding for a silent
     * truncation of the queue.
     */
    private const int SWEEP_BATCH_SIZE = 200;

    /**
     * Clamp a caller-supplied page size into `1..LIST_LIMIT_MAX`.
     *
     * Public because the HTTP surface must echo the EFFECTIVE page size in
     * its envelope; one clamp shared by both sides of the seam is what keeps
     * the advertised ceiling and the enforced one from drifting apart.
     */
    public static function clampListLimit(?int $limit): int
    {
        return $limit === null ? self::LIST_LIMIT_MAX : max(1, min(self::LIST_LIMIT_MAX, $limit));
    }

    /**
     * Clamp a caller-supplied page index into `0..LIST_PAGE_MAX`.
     */
    public static function clampListPage(?int $page): int
    {
        return $page === null ? 0 : max(0, min(self::LIST_PAGE_MAX, $page));
    }

    /**
     * The bounded tail every list arm ends with (S-edge-031).
     *
     * `%d` over two clamped ints is the whole contract: nothing
     * caller-supplied reaches this fragment as SQL text — the same law
     * {@see \Phlix\Hub\Hub\AuditLogRepository::find()} pins with
     * `testLimitAndOffsetAreIntLiteralsOnly()`.
     */
    private static function pageClause(?int $page, ?int $limit): string
    {
        $rows = self::clampListLimit($limit);

        return sprintf(' LIMIT %d OFFSET %d', $rows, self::clampListPage($page) * $rows);
    }

    /**
     * List pending requests, optionally restricted to one user.
     *
     * S-edge-031: both arms are bounded. The unscoped arm is the admin queue,
     * which was the entire pending set per click; `page`/`limit` walk the cap
     * instead of leaving the caller to hope the table stays small.
     *
     * @param string|null $userId Optional user UUID filter.
     * @param int|null    $page   0-based page index; null is the first page.
     * @param int|null    $limit  Rows to fetch, clamped to 1..LIST_LIMIT_MAX.
     *
     * @return list<RequestRow>
     */
    public function listPendingRequests(?string $userId = null, ?int $page = null, ?int $limit = null): array
    {
        $clause = self::pageClause($page, $limit);

        if ($userId !== null) {
            /** @var mixed $rows */
            $rows = $this->db->query(
                'SELECT id, user_id, type, tmdb_id, title, poster_url, season, episode, status, rejection_reason, '
                 . 'arr_item_id, created_at, updated_at FROM requests WHERE user_id = :user_id AND status = \'pending\''
                 . "\n                 ORDER BY created_at DESC"
                 . $clause,
                ['user_id' => $userId]
            );
        } else {
            /** @var mixed $rows */
            $rows = $this->db->query(
                'SELECT id, user_id, type, tmdb_id, title, poster_url, season, episode, status, '
                . 'rejection_reason, arr_item_id, created_at, updated_at FROM requests '
                . 'WHERE status = \'pending\' ORDER BY '
                . 'created_at DESC'
                . $clause
            );
        }
        return $this->hydrateRequests($rows);
    }

    /**
     * List requests that have been fulfilled and are now available in a library.
     *
     * S-hub-edge-04: same optional-scope shape as {@see listPendingRequests()}
     * — the member surface (`GET /me/requests?status=available`) passes the
     * authenticated user id so one member never sees another member's
     * fulfilled titles; the admin queue keeps the unscoped view by calling
     * with null.
     *
     * S-edge-031: both arms carry the bounded page tail, the `available`
     * admin queue most of all — it was the whole fulfilled history of every
     * member on one click.
     *
     * @param string|null $userId Optional user UUID filter.
     * @param int|null    $page   0-based page index; null is the first page.
     * @param int|null    $limit  Rows to fetch, clamped to 1..LIST_LIMIT_MAX.
     *
     * @return list<RequestRow>
     */
    public function listAvailableRequests(?string $userId = null, ?int $page = null, ?int $limit = null): array
    {
        $clause = self::pageClause($page, $limit);

        if ($userId !== null) {
            /** @var mixed $rows */
            $rows = $this->db->query(
                'SELECT id, user_id, type, tmdb_id, title, poster_url, season, episode, status, '
                 . 'rejection_reason, arr_item_id, created_at, updated_at FROM requests'
                 . "\n             WHERE user_id = :user_id AND status = 'available'"
                 . "\n             ORDER BY updated_at DESC"
                 . $clause,
                ['user_id' => $userId]
            );

            return $this->hydrateRequests($rows);
        }

        /** @var mixed $rows */
        $rows = $this->db->query(
            'SELECT id, user_id, type, tmdb_id, title, poster_url, season, episode, status, '
            . 'rejection_reason, arr_item_id, created_at, updated_at FROM requests '
            . 'WHERE status = \'available\' ORDER BY updated_at DESC'
            . $clause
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
     * S-edge-031: the `all` arm was the worst of the family — no predicate at
     * all, so one admin click over the whole queue read the entire table. It
     * is bounded on the same page tail as its filtered siblings.
     *
     * @param string $status One of 'pending', 'approved', 'available',
     *                       'rejected', 'unknown', or 'all' (no status filter).
     * @param int|null $page  0-based page index; null is the first page.
     * @param int|null $limit Rows to fetch, clamped to 1..LIST_LIMIT_MAX.
     *
     * @return list<RequestRow>
     *
     * @throws \InvalidArgumentException On an unknown status value.
     */
    public function listRequestsByStatus(string $status, ?int $page = null, ?int $limit = null): array
    {
        $where = match ($status) {
            'pending', 'approved', 'available', 'rejected', 'unknown' => " WHERE status = '" . $status . "'",
            'all' => '',
            default => throw new \InvalidArgumentException('Unknown request status filter: ' . $status),
        };

        /** @var mixed $rows */
        $rows = $this->db->query(
            'SELECT id, user_id, type, tmdb_id, title, poster_url, season, episode, status, '
             . 'rejection_reason, arr_item_id, created_at, updated_at FROM requests'
             . $where . ' ORDER BY created_at DESC'
             . self::pageClause($page, $limit)
        );
        return $this->hydrateRequests($rows);
    }

    /**
     * One capped batch of APPROVED requests, walked by keyset cursor.
     *
     * This is the sweep's fetch (S-edge-031) and deliberately NOT
     * {@see self::listRequestsByStatus()}: an OFFSET walk would let a row an
     * earlier batch promoted out of `approved` shift the window under the
     * next batch, so the same id could be read twice or a neighbour skipped.
     * Ordering by the primary key and resuming at `id > :cursor` cannot: the
     * cursor is a stored value, not a count of rows that may vanish.
     *
     * `id` is CHAR(36) hex, so its byte order is a total order over the set —
     * stable, and every row is visited exactly once per walk.
     *
     * @param string|null $afterId Last id of the previous batch; null starts
     *                             the walk.
     * @param int         $limit   Rows per batch, clamped to 1..LIST_LIMIT_MAX.
     *
     * @return list<RequestRow>
     */
    public function listApprovedRequestsBatch(?string $afterId, ?int $limit = null): array
    {
        $rows = self::clampListLimit($limit);

        $sql = 'SELECT id, user_id, type, tmdb_id, title, poster_url, season, episode, status, '
             . 'rejection_reason, arr_item_id, created_at, updated_at FROM requests'
             . "\n             WHERE status = 'approved'";
        $params = [];

        if ($afterId !== null) {
            $sql .= "\n               AND id > :after_id";
            $params['after_id'] = $afterId;
        }

        /** @var mixed $result */
        $result = $this->db->query(
            $sql . "\n             ORDER BY id ASC" . sprintf(' LIMIT %d', $rows),
            $params
        );

        return $this->hydrateRequests($result);
    }

    /**
     * List every request belonging to a single user, regardless of status.
     *
     * @param string $userId User UUID.
     * @param int|null $page  0-based page index; null is the first page.
     * @param int|null $limit Rows to fetch, clamped to 1..LIST_LIMIT_MAX.
     *
     * @return list<RequestRow>
     */
    public function listUserRequests(string $userId, ?int $page = null, ?int $limit = null): array
    {
        /** @var mixed $rows */
        $rows = $this->db->query(
            'SELECT id, user_id, type, tmdb_id, title, poster_url, season, episode, status, '
            . 'rejection_reason, arr_item_id, created_at, updated_at FROM requests WHERE user_id = :user_id ORDER BY '
            . 'created_at DESC'
            . self::pageClause($page, $limit),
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
             . 'rejection_reason, arr_item_id, created_at, updated_at FROM requests WHERE id = :id',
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
        // S-edge-031: the sweep no longer reads the approved queue into PHP in
        // one unbounded statement. It walks {@see self::SWEEP_BATCH_SIZE} rows
        // at a time by keyset cursor, so the whole queue is still examined —
        // bounding the fetch must not silently truncate what the sweep sees.
        //
        // The batch is read BEFORE the arr backends are dialed, so the
        // pre-existing short circuit survives: nothing approved still means
        // no vendor call at all.
        $batch = $this->listApprovedRequestsBatch(null, self::SWEEP_BATCH_SIZE);
        if ($batch === []) {
            return [];
        }

        // One vendor snapshot per run, not per batch: the import state is the
        // same answer for every page and re-dialing Radarr/Sonarr per batch
        // would turn a queue of N into N/200 round trips.
        $importedMovies = $this->importedMovieTmdbIds();
        $importedSeries = $this->importedSeriesTmdbIds();

        $transitioned = [];

        while ($batch !== []) {
            foreach ($batch as $request) {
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

            // A short batch is the end of the table: the walk stops on the
            // fetch that could not fill its LIMIT, which is what makes the
            // cursor loop terminate without a COUNT up front.
            if (count($batch) < self::SWEEP_BATCH_SIZE) {
                break;
            }

            /** @var RequestRow $lastRow */
            $lastRow = $batch[count($batch) - 1];
            $batch = $this->listApprovedRequestsBatch($lastRow['id'], self::SWEEP_BATCH_SIZE);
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
        $client = $this->arrFactory($this->effectiveArrConfig())->createRadarrClient(null);
        if ($client === null) {
            $this->logger->warning('Availability sweep skipped movies: Radarr not configured');
            return null;
        }

        try {
            $movies = $client->getMovies();
        } catch (Throwable $e) {
            $this->logger->warning('Availability sweep could not read Radarr', [
                'exception' => self::scrubUrlsFromLogMessage($e->getMessage()),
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
        $client = $this->arrFactory($this->effectiveArrConfig())->createSonarrClient(null);
        if ($client === null) {
            $this->logger->warning('Availability sweep skipped series: Sonarr not configured');
            return null;
        }

        try {
            $series = $client->getSeries();
        } catch (Throwable $e) {
            $this->logger->warning('Availability sweep could not read Sonarr', [
                'exception' => self::scrubUrlsFromLogMessage($e->getMessage()),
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
     * @return int One of the self::ADD_* outcomes: APPLIED when the vendor
     *              accepted the add (or it was skipped as a duplicate),
     *              FAILED on a definite refusal, UNCERTAIN when the transport
     *              died without ever producing a response (edge-018 — the
     *              caller banks the row as 'unknown' instead of reverting).
     */
    private function approveMovieRequest(array $request): int
    {
        // Edge-018 dedup door: the row already carries a vendor item id, so
        // an add landed once; re-issuing addMovie would mint a duplicate
        // library entry. Idempotent no-op.
        if ($request['arr_item_id'] !== null) {
            $this->logger->info('Request already carries an arr item id; approval is an idempotent no-op', [
                'request_id'  => $request['id'],
                'arr_item_id' => $request['arr_item_id'],
            ]);
            return self::ADD_APPLIED;
        }

        // ArrClientFactory expects a PSR-3 LoggerInterface; StructuredLogger
        // is a Monolog wrapper without that interface, so we pass null and
        // log any failures through $this->logger ourselves.
        $arrConfig = $this->effectiveArrConfig();
        $radarrClient = $this->arrFactory($arrConfig)->createRadarrClient(null);
        if ($radarrClient === null) {
            $this->logger->warning('Cannot approve movie request: Radarr not configured', [
                'request_id' => $request['id'],
            ]);
            return self::ADD_FAILED;
        }

        // One snapshot feeds the factory rebuild AND the add-target
        // preferences (S-hub-edge-37) — the approval cannot straddle a
        // half-refreshed config.
        $preferences = $this->arrPreferences($arrConfig, 'radarr');

        try {
            // Profile first (the historical dial order), then the folder.
            $qualityProfileId = $this->getRadarrQualityProfileId(
                $radarrClient,
                $preferences['quality_profile_id'],
                $request['id'],
            );
            if ($qualityProfileId === null) {
                // Radarr advertises no profiles and none is configured: the
                // historical silent refusal (no add is guessed onto a
                // possibly-wrong profile).
                return self::ADD_FAILED;
            }
            $rootFolder = $this->getRadarrRootFolder(
                $radarrClient,
                $preferences['root_folder'],
                $request['id'],
            );

            // Only the add call itself is three-way classified: a probe that
            // threw never issued the add, so probe deaths keep the plain
            // revert posture (warning + FAILED) below.
            try {
                $added = $radarrClient->addMovie($request['tmdb_id'], $qualityProfileId, $rootFolder);
            } catch (\Throwable $e) {
                return $this->classifyAddFailure('Radarr', 'addMovie', $request['id'], $e);
            }
        } catch (\Throwable $e) {
            $this->logger->warning('Radarr addMovie failed', [
                'request_id' => $request['id'],
                'error'      => self::scrubUrlsFromLogMessage($e->getMessage()),
            ]);
            return self::ADD_FAILED;
        }

        // Persist the dedup key best-effort: the add landed regardless of
        // whether the id survives storage.
        $itemId = $this->extractNullableInt($added, 'id');
        if ($itemId !== null) {
            $this->persistArrItemId($request['id'], $itemId);
        }

        return self::ADD_APPLIED;
    }

    /**
     * Approve a series request by adding it to Sonarr.
     *
     * @param RequestRow $request Hydrated request row.
     *
     * @return int One of the self::ADD_* outcomes (see approveMovieRequest()).
     */
    private function approveSeriesRequest(array $request): int
    {
        // Edge-018 dedup door (identical rationale to the movie arm): a row
        // that already carries a Sonarr item id never re-issues addSeries.
        if ($request['arr_item_id'] !== null) {
            $this->logger->info('Request already carries an arr item id; approval is an idempotent no-op', [
                'request_id'  => $request['id'],
                'arr_item_id' => $request['arr_item_id'],
            ]);
            return self::ADD_APPLIED;
        }

        // See approveMovieRequest() for the null-logger rationale.
        $arrConfig = $this->effectiveArrConfig();
        $sonarrClient = $this->arrFactory($arrConfig)->createSonarrClient(null);
        if ($sonarrClient === null) {
            $this->logger->warning('Cannot approve series request: Sonarr not configured', [
                'request_id' => $request['id'],
            ]);
            return self::ADD_FAILED;
        }

        $preferences = $this->arrPreferences($arrConfig, 'sonarr');

        try {
            // Profile first (the historical dial order), then the folder.
            $qualityProfileId = $this->getSonarrQualityProfileId(
                $sonarrClient,
                $preferences['quality_profile_id'],
                $request['id'],
            );
            if ($qualityProfileId === null) {
                // Sonarr advertises no profiles and none is configured: the
                // historical silent refusal (see the movie arm above).
                return self::ADD_FAILED;
            }
            $rootFolder = $this->getSonarrRootFolder(
                $sonarrClient,
                $preferences['root_folder'],
                $request['id'],
            );

            // Only the add call itself is three-way classified (movie arm).
            try {
                $added = $sonarrClient->addSeries($request['tmdb_id'], $qualityProfileId, $rootFolder);
            } catch (\Throwable $e) {
                return $this->classifyAddFailure('Sonarr', 'addSeries', $request['id'], $e);
            }
        } catch (\Throwable $e) {
            $this->logger->warning('Sonarr addSeries failed', [
                'request_id' => $request['id'],
                'error'      => self::scrubUrlsFromLogMessage($e->getMessage()),
            ]);
            return self::ADD_FAILED;
        }

        // Persist the dedup key best-effort (movie arm rationale).
        $itemId = $this->extractNullableInt($added, 'id');
        if ($itemId !== null) {
            $this->persistArrItemId($request['id'], $itemId);
        }

        return self::ADD_APPLIED;
    }

    /**
     * Root folder for a Radarr add (S-hub-edge-37).
     *
     * A configured path wins VERBATIM and the library listing is never
     * dialed — no dirname-guessing when the operator already said where
     * movies live. Without config the historical infer-from-first-imported-
     * movie runs, then the documented default; every fallback taken is a
     * logged NOTICE naming itself and the key that would silence it.
     */
    private function getRadarrRootFolder(
        RadarrClient $radarrClient,
        ?string $configuredRootFolder,
        string $requestId,
    ): string {
        if ($configuredRootFolder !== null && $configuredRootFolder !== '') {
            return $configuredRootFolder;
        }

        try {
            $movies = $radarrClient->getMovies();
            if (!empty($movies) && isset($movies[0]['movieFile'])) {
                /** @var mixed $movieFile */
                $movieFile = $movies[0]['movieFile'];
                if (is_array($movieFile) && isset($movieFile['path']) && is_string($movieFile['path'])) {
                    $path = $movieFile['path'];
                    if ($path !== '') {
                        $this->logger->notice('Radarr root folder fallback: inferred from the existing library', [
                            'request_id'   => $requestId,
                            'config_key'   => 'server.arr.radarr.root_folder',
                            'fallback'     => 'inferred-path',
                            'root_folder'  => dirname($path),
                        ]);

                        return dirname($path);
                    }
                }
            }
        } catch (\Throwable) {
            // Fall through to the documented default below.
        }

        $this->logger->notice('Radarr root folder not configured; using the documented default', [
            'request_id'   => $requestId,
            'config_key'   => 'server.arr.radarr.root_folder',
            'fallback'     => 'documented-default',
            'root_folder'  => self::DEFAULT_RADARR_ROOT_FOLDER,
        ]);

        return self::DEFAULT_RADARR_ROOT_FOLDER;
    }

    /**
     * Root folder for a Sonarr add (S-hub-edge-37).
     *
     * Same law as {@see getRadarrRootFolder()}: configured path verbatim,
     * listing never dialed; the infer-then-default ladder logs each fallback
     * it takes. shared >= 0.55 takes the root folder as a PATH string (never
     * an index).
     */
    private function getSonarrRootFolder(
        SonarrClient $sonarrClient,
        ?string $configuredRootFolder,
        string $requestId,
    ): string {
        if ($configuredRootFolder !== null && $configuredRootFolder !== '') {
            return $configuredRootFolder;
        }

        try {
            $series = $sonarrClient->getSeries();
            /** @var mixed $path */
            $path = $series[0]['path'] ?? null;
            if (is_string($path) && $path !== '') {
                $parent = dirname($path);
                if ($parent !== '.') {
                    $this->logger->notice('Sonarr root folder fallback: inferred from the existing library', [
                        'request_id'   => $requestId,
                        'config_key'   => 'server.arr.sonarr.root_folder',
                        'fallback'     => 'inferred-path',
                        'root_folder'  => $parent,
                    ]);

                    return $parent;
                }
            }
        } catch (\Throwable) {
            // Fall through to the documented default below.
        }

        $this->logger->notice('Sonarr root folder not configured; using the documented default', [
            'request_id'   => $requestId,
            'config_key'   => 'server.arr.sonarr.root_folder',
            'fallback'     => 'documented-default',
            'root_folder'  => self::DEFAULT_SONARR_ROOT_FOLDER,
        ]);

        return self::DEFAULT_SONARR_ROOT_FOLDER;
    }

    /**
     * Quality profile for a Radarr add (S-hub-edge-37).
     *
     * A configured positive id wins VERBATIM and the profile list is never
     * dialed. Without it the historical first-advertised-profile pick (then
     * the documented seed id) runs with a logged NOTICE naming the fallback.
     * Null — no config AND no advertised profiles — keeps the historical
     * silent refusal: nothing is guessed onto an unknown profile.
     *
     * @return int|null the id to POST, or null to refuse the add.
     */
    private function getRadarrQualityProfileId(
        RadarrClient $radarrClient,
        ?int $configuredProfileId,
        string $requestId,
    ): ?int {
        if ($configuredProfileId !== null) {
            return $configuredProfileId;
        }

        $qualityProfiles = $radarrClient->getQualityProfiles();
        if (empty($qualityProfiles)) {
            return null;
        }

        /** @var mixed $firstProfile */
        $firstProfile = $qualityProfiles[0] ?? null;
        if (is_array($firstProfile) && isset($firstProfile['id']) && is_numeric($firstProfile['id'])) {
            $profileId = (int) $firstProfile['id'];
            $this->logger->notice('Radarr quality profile not configured; using the first advertised profile', [
                'request_id'          => $requestId,
                'config_key'          => 'server.arr.radarr.quality_profile_id',
                'fallback'            => 'first-advertised-profile',
                'quality_profile_id'  => $profileId,
            ]);

            return $profileId;
        }

        $this->logger->notice('Radarr quality profile not configured; using the documented default', [
            'request_id'          => $requestId,
            'config_key'          => 'server.arr.radarr.quality_profile_id',
            'fallback'            => 'documented-default',
            'quality_profile_id'  => self::DEFAULT_QUALITY_PROFILE_ID,
        ]);

        return self::DEFAULT_QUALITY_PROFILE_ID;
    }

    /**
     * Quality profile for a Sonarr add (S-hub-edge-37).
     *
     * Same law as {@see getRadarrQualityProfileId()}.
     *
     * @return int|null the id to POST, or null to refuse the add.
     */
    private function getSonarrQualityProfileId(
        SonarrClient $sonarrClient,
        ?int $configuredProfileId,
        string $requestId,
    ): ?int {
        if ($configuredProfileId !== null) {
            return $configuredProfileId;
        }

        $qualityProfiles = $sonarrClient->getQualityProfiles();
        if (empty($qualityProfiles)) {
            return null;
        }

        /** @var mixed $firstProfile */
        $firstProfile = $qualityProfiles[0] ?? null;
        if (is_array($firstProfile) && isset($firstProfile['id']) && is_numeric($firstProfile['id'])) {
            $profileId = (int) $firstProfile['id'];
            $this->logger->notice('Sonarr quality profile not configured; using the first advertised profile', [
                'request_id'          => $requestId,
                'config_key'          => 'server.arr.sonarr.quality_profile_id',
                'fallback'            => 'first-advertised-profile',
                'quality_profile_id'  => $profileId,
            ]);

            return $profileId;
        }

        $this->logger->notice('Sonarr quality profile not configured; using the documented default', [
            'request_id'          => $requestId,
            'config_key'          => 'server.arr.sonarr.quality_profile_id',
            'fallback'            => 'documented-default',
            'quality_profile_id'  => self::DEFAULT_QUALITY_PROFILE_ID,
        ]);

        return self::DEFAULT_QUALITY_PROFILE_ID;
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
            'arr_item_id'      => $this->extractNullableInt($row, 'arr_item_id'),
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
