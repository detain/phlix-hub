<?php

/**
 * Phlix hub component: Providers.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Common\Container\Providers;

use DI\ContainerBuilder;
use Phlix\Hub\Alexa\AlexaAccountLink;
use Phlix\Hub\Alexa\AlexaRejectionAuditorInterface;
use Phlix\Hub\Alexa\AsyncCertChainFetcherInterface;
use Phlix\Hub\Alexa\AuditLogAlexaRejectionAuditor;
use Phlix\Hub\Alexa\CertChainFetcherInterface;
use Phlix\Hub\Alexa\CurlCertChainFetcher;
use Phlix\Hub\Auth\JwtHandler;
use Phlix\Hub\Auth\TokenSessionRepository;
use Phlix\Hub\Auth\UserRepository;
use Phlix\Hub\Common\Http\CoroutineArrTransport;
use Phlix\Hub\Federation\FederationAdminDelegationConsent;
use Phlix\Hub\Federation\FederationAdminDelegationRepository;
use Phlix\Hub\Federation\FederationAdminDelegationRequestRepository;
use Phlix\Hub\Federation\FederationConnectionManager;
use Phlix\Hub\Federation\FederationFrameHandler;
use Phlix\Hub\Federation\FederationHubRepository;
use Phlix\Hub\Federation\FederationLibraryShareRepository;
use Phlix\Hub\Federation\FederationMasterPusher;
use Phlix\Hub\Federation\FederationPeerManager;
use Phlix\Hub\Federation\FederationPushBridge;
use Phlix\Hub\Federation\FederationPushDispatcher;
use Phlix\Hub\Federation\FederationSessionManager;
use Phlix\Hub\Health\MaintenanceHeartbeat;
use Phlix\Hub\Http\Controllers\AdminDashboardController;
use Phlix\Hub\Http\Controllers\AlexaSkillController;
use Phlix\Hub\Http\Controllers\AdminUserController;
use Phlix\Hub\Http\Controllers\AuditLogController;
use Phlix\Hub\Http\Controllers\FederationController;
use Phlix\Hub\Http\Controllers\LogController;
use Phlix\Hub\Http\Controllers\HubRestartController;
use Phlix\Hub\Hub\AuditLogRepository;
use Phlix\Hub\Hub\ClaimRequestHandler;
use Phlix\Hub\Hub\HubSettingsResolvers;
use Phlix\Hub\Hub\ClientRelayTokenService;
use Phlix\Hub\Hub\DeregisterHandler;
use Phlix\Hub\Hub\DnsAliasManager;
use Phlix\Hub\Hub\Dns\StaticZoneManager;
use Phlix\Hub\Hub\Ed25519KeyManager;
use Phlix\Hub\Hub\EnrollmentJwtService;
use Phlix\Hub\Hub\HeartbeatHandler;
use Phlix\Hub\Hub\RenewHandler;
use Phlix\Hub\Hub\HubSettingsRepository;
use Phlix\Hub\Hub\InviteLinkHandler;
use Phlix\Hub\Hub\LibrarySharingHandler;
use Phlix\Hub\Hub\RelayServerHandler;
use Phlix\Hub\Hub\RelaySessionManager;
use Phlix\Hub\ServerReaper;
use Phlix\Hub\Relay\FrameDecoder;
use Phlix\Hub\Relay\FrameEncoder;
use Phlix\Hub\Relay\IdleReaper;
use Phlix\Hub\Relay\RelayProxyBridge;
use Phlix\Hub\Relay\RelayProxyManager;
use Phlix\Hub\Relay\RelayProxyProtocol;
use Phlix\Hub\Relay\TunnelInterface;
use Phlix\Hub\Relay\TunnelManager;
use Phlix\Hub\Relay\TunnelManagerInterface;
use Phlix\Hub\Runtime\CoroutineHooks;
use Phlix\Hub\SyncPlay\ChannelPendingCommandPusher;
use Phlix\Hub\SyncPlay\PendingCommandPusherInterface;
use Phlix\Hub\Hub\ServerInfoHandler;
use Phlix\Hub\Hub\TlsCertificateManager;
use Phlix\Hub\Hub\Updates\AsyncVersionMarkerFetcher;
use Phlix\Hub\Hub\StatsRepository;
use Phlix\Hub\Hub\Updates\CoreUpdateCheckService;
use Phlix\Hub\Hub\Updates\CoreUpdateCheckWorker;
use Phlix\Shared\Updates\VersionMarkerFetcherInterface;
use Phlix\Hub\Http\Controllers\AdminUpdatesController;
use Phlix\Hub\Version;
use Phlix\Hub\Common\Container\ServiceProviderInterface;
use Phlix\Hub\Common\Database\ConnectionPool;
use Phlix\Hub\Common\RateLimit\DbRateLimiter;
use Phlix\Hub\Common\RateLimit\RateLimiterInterface;
use Phlix\Hub\Common\RateLimit\RateLimitProfiles;
use Phlix\Hub\Common\Logger\LogChannels;
use Phlix\Hub\Common\Logger\LoggerFactory;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Common\Logger\AuditLogger;
use Phlix\Hub\Http\Controllers\HubJwksController;
use Phlix\Hub\Http\Controllers\HubSettingsController;
use Phlix\Hub\Http\Controllers\InviteLinkController;
use Phlix\Hub\Http\Controllers\LibraryController;
use Phlix\Hub\Http\Controllers\LibraryShareController;
use Phlix\Hub\Http\Controllers\ClientMountController;
use Phlix\Hub\Http\Controllers\ClientRelayTokenController;
use Phlix\Hub\Http\Controllers\FederationRelayController;
use Phlix\Hub\Http\Controllers\RelayController;
use Phlix\Hub\Http\Controllers\Stats\MetricsController;
use Phlix\Hub\Relay\FederationWorker;
use Phlix\Hub\Http\Controllers\RequestController;
use Phlix\Hub\Auth\AuthManager;
use Phlix\Hub\Http\Controllers\UserPasswordController;
use Phlix\Hub\Http\Controllers\UserQuotaController;
use Phlix\Hub\Stats\Metrics\MetricsCollector;
use Phlix\Hub\Stats\Metrics\MetricsRepositoryInterface;
use Phlix\Hub\Http\Controllers\ServerClaimController;
use Phlix\Hub\Http\Controllers\ServerController;
use Phlix\Hub\Http\Controllers\ServerDetailController;
use Phlix\Hub\Http\Controllers\McpController;
use Phlix\Hub\Http\Controllers\McpTokenController;
use Phlix\Hub\Http\Controllers\ServerListController;
use Phlix\Hub\Http\Controllers\ServerProxyController;
use Phlix\Hub\Mcp\McpSseConcurrencyGauge;
use Phlix\Hub\Mcp\McpSseStream;
use Phlix\Hub\Mcp\McpStreamTimers;
use Phlix\Hub\Mcp\McpTokenService;
use Phlix\Hub\Mcp\McpToolInterface;
use Phlix\Hub\Mcp\McpToolRegistry;
use Phlix\Hub\Mcp\Tools\GetMediaTool;
use Phlix\Hub\Mcp\Tools\GetPlaybackInfoTool;
use Phlix\Hub\Mcp\Tools\ListLibrariesTool;
use Phlix\Hub\Mcp\Tools\ListServersTool;
use Phlix\Hub\Mcp\Tools\PlaybackControlTool;
use Phlix\Hub\Mcp\Tools\SearchMediaTool;
use Phlix\Hub\Mcp\WorkermanStreamTimers;
use Phlix\Hub\Http\Controllers\OAuthController;
use Phlix\Hub\Http\Controllers\OAuthUserInfoController;
use Phlix\Hub\OAuth\AuthorizationCodeService;
use Phlix\Hub\OAuth\ConsentTicketService;
use Phlix\Hub\OAuth\OAuthClientRegistry;
use Phlix\Hub\OAuth\OAuthScopes;
use Phlix\Hub\OAuth\OAuthTokenService;
use Phlix\Hub\Http\Controllers\SubdomainController;
use Phlix\Hub\Http\Middleware\AlexaSignatureMiddleware;
use Phlix\Hub\Http\Middleware\EnrollmentJwtMiddleware;
use Phlix\Hub\Http\Middleware\HubProtocolMiddleware;
use Phlix\Hub\Http\Middleware\OAuthResourceMiddleware;
use Phlix\Hub\Requests\RequestManager;
use Phlix\Hub\Requests\RequestNotification;
use Phlix\Shared\Arr\ArrClientFactory;
use Phlix\Shared\Relay\RelayWireCodecInterface;
use Psr\Container\ContainerInterface;
use Workerman\MySQL\Connection;
use Workerman\Timer;

use function DI\factory;
use function DI\get;

/**
 * Registers the Hub layer (server registry, claim handling, enrollment JWT).
 *
 * Bindings:
 *  - {@see Ed25519KeyManager}       → singleton from config/hub-signing-key.pem
 *  - {@see EnrollmentJwtService}    → singleton with hub_base_url
 *  - {@see ClaimRequestHandler}    → autowired with Connection + KeyManager + Logger
 *  - {@see HeartbeatHandler}        → autowired with Connection + JwtService + Logger
 *  - {@see ServerInfoHandler}        → autowired with Connection
 *  - {@see DeregisterHandler}        → autowired with Connection + JwtService + Logger
 *  - {@see EnrollmentJwtMiddleware} → singleton
 *  - {@see HubProtocolMiddleware}   → singleton
 *  - {@see AlexaSignatureMiddleware} → singleton (holds the per-worker chain cache
 *    and, since S91, the per-worker rate-limit buckets)
 *  - {@see AlexaRejectionAuditorInterface} → {@see AuditLogAlexaRejectionAuditor}
 *  - {@see AlexaAccountLink}         → singleton
 *  - {@see PendingCommandPusherInterface} → {@see ChannelPendingCommandPusher},
 *    singleton per worker (S93 — its reply-event subscription is bound to ONE
 *    instance in `Application::run()`'s HTTP `onWorkerStart`)
 *  - {@see AlexaSkillController}     → singleton
 *  - {@see HubJwksController}        → singleton
 *  - {@see ServerClaimController}    → singleton
 *  - {@see ServerController}         → singleton
 *
 * @package Phlix\Hub\Common\Container\Providers
 */
final class HubServicesProvider implements ServiceProviderInterface
{
    /**
     * Period of the nightly invite/share retention sweep (S-tunnel-029).
     *
     * Once a day on the count=1 maintenance worker. The sweep's batch bound
     * (1000 rows per table per tick) is what makes a large backlog converge
     * over successive nights rather than one long lock-holding pass.
     */
    public const NIGHTLY_RETENTION_SWEEP_SECONDS = 86400;

    /**
     * How often the nightly retention sweep's DUE GATE is re-examined.
     *
     * This is the maintenance worker's existing cadence (see
     * {@see IdleReaper::DEFAULT_INTERVAL_SECONDS}), not a new timer of its own:
     * the sweep rides the 60-second tick and {@see self::runRetentionSweepIfDue()}
     * decides when a pass is due. A `Timer::add(86400, …)` would instead fire
     * its first tick a day after boot and therefore NEVER on a hub restarted
     * more often than daily — the law {@see IdleReaper::reapDbMaintenance()}
     * states twice and {@see \Phlix\Hub\Tests\Integration\OAuth\OAuthPruneTimerTest}
     * pins. 60 s is what makes the boot catch-up structural.
     */
    public const NIGHTLY_RETENTION_SWEEP_TICK_SECONDS = 60;

    /**
     * @inheritDoc
     */
    #[\Override]
    public function register(ContainerBuilder $builder, array $appConfig): void
    {
        $keyPath = self::stringOr(
            $appConfig,
            'hub_signing_key_path',
            dirname(__DIR__, 4) . '/config/hub-signing-key.pem',
        );
        $hubBaseUrl = self::stringOr($appConfig, 'hub_base_url', 'http://localhost:8800');

        // W5 boot fallbacks for settings without a row / unreachable store.
        // Each config file is `require`d directly (start.php's $appConfig is
        // config/server.php only; TunnelManager's grace default set at :724
        // uses the same precedent). Values feed HubSettingsResolvers'
        // fail-safe chain ONLY — live rows win whenever they exist.
        /** @var array<string, mixed> $federationBoot */
        $federationBoot = require dirname(__DIR__, 4) . '/config/federation.php';
        /** @var array<string, mixed> $requestsBoot */
        $requestsBoot = require dirname(__DIR__, 4) . '/config/requests.php';
        /** @var array<string, mixed> $inviteBoot */
        $inviteBoot = require dirname(__DIR__, 4) . '/config/invite.php';
        $federationEnabledBoot = ($federationBoot['enabled'] ?? true) !== false;
        /** @var mixed $federationAutoConsentRaw */
        $federationAutoConsentRaw = $federationBoot['admin_delegation_auto_consent'] ?? null;
        // S-tunnel-011: absent/garbage resolves to GATED (false), never to the
        // permissive side — the same fail-closed reading the consumer applies
        // to an unwired resolver.
        $federationAdminDelegationAutoConsentBoot = $federationAutoConsentRaw === true;
        $autoApproveBoot = ($requestsBoot['auto_approve'] ?? false) === true;
        $inviteExpiryBoot = is_numeric($inviteBoot['default_expiry_seconds'] ?? null)
            ? max(0, min(31536000, (int) $inviteBoot['default_expiry_seconds']))
            : 604800;
        $maxServersBoot = is_numeric($appConfig['max_servers_per_user'] ?? null)
            ? max(0, min(1000, (int) $appConfig['max_servers_per_user']))
            : 0;
        $maxUsersBoot = is_numeric($appConfig['max_users_per_server'] ?? null)
            ? max(0, min(10000, (int) $appConfig['max_users_per_server']))
            : 0;
        // S-tunnel-029: raw dial for the invite/share retention sweeps. The
        // literal mirrors InviteLinkHandler::DEFAULT_RETENTION_GRACE_DAYS and
        // LibrarySharingHandler::DEFAULT_RETENTION_GRACE_DAYS (config files
        // must stay loadable without class autoload). Forwarded VERBATIM —
        // both handlers clamp through the shared
        // ServerReaper::normalizeRetentionDays() belt at construction, so a
        // mis-set 0 can never arm the delete-everything sweep (the
        // audit_retention_days / relay_session_retention_days posture).
        $sharingGraceBoot = is_int($appConfig['sharing_retention_grace_days'] ?? null)
            ? (int) $appConfig['sharing_retention_grace_days']
            : 30;
        /** @var array<array-key, mixed> $arrBootConfig */
        $arrBootConfig = is_array($appConfig['arr'] ?? null) ? $appConfig['arr'] : [];

        // SH-050. The skill-identity half of the Alexa gate. Resolved HERE at
        // container build (not lazily per request) so the value the middleware
        // pins envelopes against is fixed for the process lifetime, and the
        // fail-closed posture is decided where every other fail-loud boot
        // posture lives. `alexa_application_id` is nullable by design
        // (config/server.php); dev/PHPUnit keeps it OPTIONAL, a non-dev boot
        // without it rejects EVERY request at the gate — an unset identity is
        // an unset half of a signature check, not a pass-through.
        $alexaApplicationId = is_string($appConfig['alexa_application_id'] ?? null)
            && $appConfig['alexa_application_id'] !== ''
            ? (string) $appConfig['alexa_application_id']
            : null;
        $alexaIdentityRequired = !self::alexaIdentityOptional();

        // 🐛 S269 — the comment that used to sit here claimed "AuditLogRepository
        // must be registered before AuditLogger so PHP-DI can auto-inject it as
        // the optional nullable constructor param". That was wrong on both
        // counts and it is deleted rather than reworded, because it is what kept
        // the defect invisible:
        //
        //  1. PHP-DI does not auto-inject anything into an explicit `factory()`
        //     closure — the closure IS the construction, autowiring is bypassed.
        //     AuthServicesProvider's AuditLogger binding is such a closure, so
        //     for as long as it passed one argument the repository was `null`.
        //  2. Registration ORDER is irrelevant here anyway: PHP-DI merges every
        //     provider's definitions before it resolves any of them, so a
        //     `get(AuditLogRepository::class)` from AuthServicesProvider (which
        //     registers first) resolves this entry perfectly well.
        //
        // AuthServicesProvider now passes the repository explicitly. This entry
        // stays where it is; it just no longer carries a false explanation.
        $builder->addDefinitions([
            AuditLogRepository::class => factory(static function (
                Connection $db,
            ): AuditLogRepository {
                return new AuditLogRepository($db);
            })->parameter('db', get(Connection::class)),

            // Dashboard counters behind a repository (review hub Major 32):
            // AdminDashboardController was the last controller holding a raw
            // Connection to run its own COUNTs.
            StatsRepository::class => factory(static function (
                Connection $db,
            ): StatsRepository {
                return new StatsRepository($db);
            })->parameter('db', get(Connection::class)),
        ]);

        $builder->addDefinitions([
            Ed25519KeyManager::class => factory(static function () use ($keyPath): Ed25519KeyManager {
                return new Ed25519KeyManager($keyPath);
            }),

            // The ONE construction path for EnrollmentJwtService (finding
            // hub-tunnel-071): the minter is a container singleton and is
            // constructor-injected into every consumer, including
            // ClaimRequestHandler below — no handler may `new` its own, or
            // the key material / settings seam wired here is bypassed.
            //
            // The HubSettingsRepository is injected so createEnrollmentJwt()
            // resolves the EFFECTIVE `server.enrollment_ttl` per mint (admin
            // override → config default) instead of a hardcoded 7 days. That
            // is what keeps the setting's `restart: false` flag honest.
            EnrollmentJwtService::class => factory(static function (
                Ed25519KeyManager $keyManager,
                HubSettingsRepository $settings,
            ) use ($hubBaseUrl): EnrollmentJwtService {
                return new EnrollmentJwtService($keyManager, $hubBaseUrl, $settings);
            })->parameter('keyManager', get(Ed25519KeyManager::class))
                ->parameter('settings', get(HubSettingsRepository::class)),

            ClaimRequestHandler::class => factory(static function (
                EnrollmentJwtService $jwtService,
                AuditLogger $audit,
            ) use (
                $hubBaseUrl,
                $maxServersBoot,
            ): ClaimRequestHandler {
                return new ClaimRequestHandler(
                    // Dedicated 'txn' connection: isolates the claim transaction
                    // from the cid<0 maintenance reapers on 'mysql' that would
                    // otherwise trip 2014 / "already active transaction" (see
                    // config/database.php).
                    ConnectionPool::getConnection('txn'),
                    $jwtService,
                    LoggerFactory::get(LogChannels::HUB),
                    $audit,
                    $hubBaseUrl,
                    // LIVE server.max_servers_per_user (0 = unlimited).
                    HubSettingsResolvers::int('server.max_servers_per_user', $maxServersBoot, 0, 1000),
                );
            })->parameter('jwtService', get(EnrollmentJwtService::class))
                ->parameter('audit', get(AuditLogger::class)),

            HeartbeatHandler::class => factory(static function (
                EnrollmentJwtService $jwtService,
                RateLimiterInterface $rateLimiter,
            ): HeartbeatHandler {
                // Dedicated 'txn' connection (see ClaimRequestHandler above).
                return new HeartbeatHandler(
                    ConnectionPool::getConnection('txn'),
                    $jwtService,
                    LoggerFactory::get(LogChannels::HUB),
                    $rateLimiter,
                );
            })->parameter('jwtService', get(EnrollmentJwtService::class))
                ->parameter('rateLimiter', get(RateLimitProfiles::HEARTBEAT)),

            HubSettingsRepository::class => factory(static function (
                Connection $db,
            ): HubSettingsRepository {
                return new HubSettingsRepository($db);
            })->parameter('db', get(Connection::class)),

            ServerInfoHandler::class => factory(static function (
                Connection $db,
            ): ServerInfoHandler {
                return new ServerInfoHandler($db);
            })->parameter('db', get(Connection::class)),

            // Per-user, server-scoped, revocable client relay token store
            // (Step S2a). TTL configurable via `relay_token_ttl` (seconds);
            // defaults to one hour. Only the SHA-256 hash is persisted.
            ClientRelayTokenService::class => factory(static function (
                Connection $db,
            ) use ($appConfig): ClientRelayTokenService {
                $ttl = is_int($appConfig['relay_token_ttl'] ?? null)
                    ? (int) $appConfig['relay_token_ttl']
                    : ClientRelayTokenService::DEFAULT_TTL_SECONDS;
                return new ClientRelayTokenService($db, $ttl);
            })->parameter('db', get(Connection::class)),

            ClientRelayTokenController::class => factory(static function (
                ClientRelayTokenService $tokens,
                ServerInfoHandler $serverInfo,
                AuditLogger $audit,
                RateLimiterInterface $mintLimiter,
            ): ClientRelayTokenController {
                return new ClientRelayTokenController($tokens, $serverInfo, $audit, $mintLimiter);
            })->parameter('tokens', get(ClientRelayTokenService::class))
                ->parameter('serverInfo', get(ServerInfoHandler::class))
                ->parameter('audit', get(AuditLogger::class))
                // M-HUB-22: mint budget binds to the dedicated profile — the
                // loop in CommonServicesProvider registers it from
                // RateLimitProfiles::defaults().
                ->parameter('mintLimiter', get(RateLimitProfiles::CLIENT_RELAY_TOKEN)),

            // --- OAuth 2.0 Authorization Server (S92) -----------------------
            // Built once and shared: nothing wired here is Alexa-specific. The
            // Alexa skill is one row in `oauth_clients`; MCP's future
            // spec-correct mode (S63) is another, and `OAuthScopes` already
            // re-exports every `mcp:*` scope so that adoption needs no new
            // vocabulary and no re-issued tokens.
            //
            // The four services are separate bindings rather than one god-object
            // because each owns exactly one table and one lifetime rule, and the
            // token endpoint must be able to consume a code WITHOUT being able to
            // mint one — a single service would put both on the same object.
            OAuthClientRegistry::class => factory(static function (
                Connection $db,
            ): OAuthClientRegistry {
                return new OAuthClientRegistry($db, LoggerFactory::get(LogChannels::AUTH));
            })->parameter('db', get(Connection::class)),

            // TTL configurable via `oauth_consent_ttl` (seconds); defaults to 10
            // minutes. Only the SHA-256 hash of the ticket is persisted.
            ConsentTicketService::class => factory(static function (
                Connection $db,
            ) use ($appConfig): ConsentTicketService {
                $ttl = is_int($appConfig['oauth_consent_ttl'] ?? null)
                    ? (int) $appConfig['oauth_consent_ttl']
                    : ConsentTicketService::DEFAULT_TTL_SECONDS;
                return new ConsentTicketService($db, $ttl);
            })->parameter('db', get(Connection::class)),

            // TTL configurable via `oauth_code_ttl` (seconds); defaults to 60.
            // ⚠ Raising this widens the window in which a leaked code is still
            // redeemable. RFC 6749 §4.1.2 permits up to 10 minutes; the exchange
            // is a server-to-server call that happens within a second.
            AuthorizationCodeService::class => factory(static function (
                Connection $db,
            ) use ($appConfig): AuthorizationCodeService {
                $ttl = is_int($appConfig['oauth_code_ttl'] ?? null)
                    ? (int) $appConfig['oauth_code_ttl']
                    : AuthorizationCodeService::DEFAULT_TTL_SECONDS;
                return new AuthorizationCodeService($db, $ttl);
            })->parameter('db', get(Connection::class)),

            OAuthTokenService::class => factory(static function (
                Connection $db,
            ) use ($appConfig): OAuthTokenService {
                $accessTtl = is_int($appConfig['oauth_access_token_ttl'] ?? null)
                    ? (int) $appConfig['oauth_access_token_ttl']
                    : OAuthTokenService::ACCESS_TTL_SECONDS;
                $refreshTtl = is_int($appConfig['oauth_refresh_token_ttl'] ?? null)
                    ? (int) $appConfig['oauth_refresh_token_ttl']
                    : OAuthTokenService::REFRESH_TTL_SECONDS;
                return new OAuthTokenService($db, $accessTtl, $refreshTtl);
            })->parameter('db', get(Connection::class)),

            OAuthController::class => factory(static function (
                OAuthClientRegistry $clients,
                ConsentTicketService $tickets,
                AuthorizationCodeService $codes,
                OAuthTokenService $tokens,
                AuditLogger $audit,
                UserRepository $users,
                RateLimiterInterface $limiter,
            ): OAuthController {
                return new OAuthController(
                    $clients,
                    $tickets,
                    $codes,
                    $tokens,
                    $audit,
                    LoggerFactory::get(LogChannels::AUTH),
                    $users,
                    $limiter,
                );
            })->parameter('clients', get(OAuthClientRegistry::class))
                ->parameter('tickets', get(ConsentTicketService::class))
                ->parameter('codes', get(AuthorizationCodeService::class))
                ->parameter('tokens', get(OAuthTokenService::class))
                ->parameter('audit', get(AuditLogger::class))
                ->parameter('users', get(UserRepository::class))
                // S-hub-identity-11: the token endpoint's failure budget
                // (RateLimitProfiles::OAUTH_TOKEN, per-worker like its
                // mint/ceremony siblings).
                ->parameter('limiter', get(RateLimitProfiles::OAUTH_TOKEN)),

            // --- OAuth resource server (S286) -------------------------------
            // The consumer S92 never had. Until this binding existed an OAuth
            // access token could be minted, rotated and revoked and authorised
            // NOTHING, because no middleware anywhere read one.
            //
            // ⚠ The required-scope list is a CONSTRUCTOR argument, not a route
            // annotation, and `OAuthResourceMiddleware` throws when it
            // normalises to nothing. So a typo here — or an empty array — stops
            // the hub from booting instead of registering `/oauth/userinfo`
            // behind a gate that demands no scope at all. That is the S261 /
            // empty-allow-list failure shape, and this is where it is closed.
            //
            // ⚠ Explicit `->parameter()` lines for BOTH services. PHP-DI's
            // autowiring does not reach into an explicit `factory()` closure at
            // all, which is precisely how S269 shipped an `AuditLogger` with a
            // null repository for months.
            OAuthResourceMiddleware::class => factory(static function (
                OAuthTokenService $tokens,
                UserRepository $users,
            ): OAuthResourceMiddleware {
                return new OAuthResourceMiddleware(
                    $tokens,
                    $users,
                    [OAuthScopes::PROFILE_READ],
                );
            })->parameter('tokens', get(OAuthTokenService::class))
                ->parameter('users', get(UserRepository::class)),

            OAuthUserInfoController::class => factory(static function (
                UserRepository $users,
            ): OAuthUserInfoController {
                return new OAuthUserInfoController($users);
            })->parameter('users', get(UserRepository::class)),

            // --- MCP (S62) --------------------------------------------------
            // Personal access tokens for `POST /mcp`. TTL configurable via
            // `mcp_token_ttl` (seconds); defaults to 90 days. Only the SHA-256
            // hash is persisted, exactly as for the relay token above.
            McpTokenService::class => factory(static function (
                Connection $db,
            ) use ($appConfig): McpTokenService {
                $ttl = is_int($appConfig['mcp_token_ttl'] ?? null)
                    ? (int) $appConfig['mcp_token_ttl']
                    : McpTokenService::DEFAULT_TTL_SECONDS;
                return new McpTokenService($db, $ttl);
            })->parameter('db', get(Connection::class)),

            // S261: the SAME `playback_control` flag that gates registration
            // below also decides what `GET /api/v1/me/mcp-tokens` advertises in
            // `available_scopes`. One reader, one comparison — the token
            // controller must not grow a second interpretation of the flag, or
            // the create form and the tool catalogue can disagree about whether
            // the write capability exists.
            McpTokenController::class => factory(static function (
                McpTokenService $tokens,
                AuditLogger $audit,
            ) use ($appConfig): McpTokenController {
                return new McpTokenController($tokens, $audit, self::mcpPlaybackControlEnabled($appConfig));
            })->parameter('tokens', get(McpTokenService::class))
                ->parameter('audit', get(AuditLogger::class)),

            // The tool catalogue. Listed EXPLICITLY rather than discovered by
            // scanning the Tools/ directory: a scanner would silently publish
            // whatever a future commit happens to drop in there, and the set of
            // capabilities a PAT can reach is not something that should widen by
            // accident. McpToolRegistry throws on a duplicate name or an unknown
            // required scope, so a mis-wired tool fails at container build.
            //
            // S63: `playback_control` is the ONE conditional entry, and the flag
            // gates REGISTRATION rather than invocation. That is the stronger of
            // the two shapes: an unregistered tool is absent from `tools/list`,
            // so a model never sees a capability it cannot use and never spends a
            // turn discovering that. A registered-but-refusing tool would
            // advertise a write the operator has switched off.
            //
            // Default OFF. `mcp.playback_control_enabled` must be `true` — a
            // truthy string, a `1`, or an absent key all leave it off, because
            // `=== true` is the comparison and `config/server.php` resolves the
            // env var to a real bool before it gets here.
            McpToolRegistry::class => factory(static function () use ($appConfig): McpToolRegistry {
                /** @var list<McpToolInterface> $tools */
                $tools = [
                    new ListServersTool(),
                    new ListLibrariesTool(),
                    new SearchMediaTool(),
                    new GetMediaTool(),
                    new GetPlaybackInfoTool(),
                ];

                if (self::mcpPlaybackControlEnabled($appConfig)) {
                    $tools[] = new PlaybackControlTool();
                }

                return new McpToolRegistry($tools);
            }),

            // The SSE transport behind `GET /mcp` (S63). ONE shared instance:
            // it holds no per-stream state (every stream's timers and closed
            // flag live in closures created per connection), so a singleton is
            // correct and a per-request instance would only add allocations in a
            // resident-memory worker.
            McpStreamTimers::class => factory(static fn (): McpStreamTimers => new WorkermanStreamTimers()),

            McpSseStream::class => factory(static function (McpStreamTimers $timers) use ($appConfig): McpSseStream {
                $keepalive = is_int($appConfig['mcp_sse_keepalive_seconds'] ?? null)
                    ? (int) $appConfig['mcp_sse_keepalive_seconds']
                    : McpSseStream::DEFAULT_KEEPALIVE_SECONDS;
                $maxSeconds = is_int($appConfig['mcp_sse_max_seconds'] ?? null)
                    ? (int) $appConfig['mcp_sse_max_seconds']
                    : McpSseStream::DEFAULT_MAX_SECONDS;

                return new McpSseStream($timers, $keepalive, $maxSeconds);
            })->parameter('timers', get(McpStreamTimers::class)),

            // S-identity-008 (finding hub-identity-008): per-token live-stream
            // gauge for `GET /mcp`. ONE shared instance, same resident-memory
            // posture as the stream itself — the controller is built once per
            // worker and memoised at boot, so a gauge on this graph counts
            // every stream the worker admits. The cap is an operator dial
            // (`HUB_MCP_SSE_MAX_STREAMS_PER_TOKEN`, default 4); `0` is a
            // legitimate kill switch, so a non-int config value falls back to
            // the documented default rather than silently disabling.
            McpSseConcurrencyGauge::class => factory(static function () use ($appConfig): McpSseConcurrencyGauge {
                $cap = is_int($appConfig['mcp_sse_max_streams_per_token'] ?? null)
                    ? (int) $appConfig['mcp_sse_max_streams_per_token']
                    : McpSseConcurrencyGauge::DEFAULT_MAX_STREAMS_PER_TOKEN;

                return new McpSseConcurrencyGauge($cap);
            }),

            // The MCP endpoint itself. It is handed the PRODUCTION
            // ServerProxyController and ServerListController — not copies, not
            // repositories — because their ownership and browse-scope gates are
            // what make a PAT unable to see another user's servers. Anything
            // narrower here would be a second implementation of that check.
            McpController::class => factory(static function (
                McpTokenService $tokens,
                McpToolRegistry $registry,
                ServerProxyController $proxy,
                ServerListController $serverList,
                RateLimiterInterface $rateLimiter,
                McpSseStream $sse,
                McpSseConcurrencyGauge $sseGauge,
            ): McpController {
                return new McpController(
                    $tokens,
                    $registry,
                    $proxy,
                    $serverList,
                    $rateLimiter,
                    LoggerFactory::get(LogChannels::AUTH),
                    $sse,
                    $sseGauge,
                );
            })->parameter('tokens', get(McpTokenService::class))
                ->parameter('registry', get(McpToolRegistry::class))
                ->parameter('proxy', get(ServerProxyController::class))
                ->parameter('serverList', get(ServerListController::class))
                ->parameter('rateLimiter', get(RateLimitProfiles::MCP))
                ->parameter('sse', get(McpSseStream::class))
                ->parameter('sseGauge', get(McpSseConcurrencyGauge::class)),

            DeregisterHandler::class => factory(static function (
                Connection $db,
                EnrollmentJwtService $jwtService,
                RelaySessionManager $sessions,
                AuditLogger $audit,
                ClientRelayTokenService $tokens,
            ): DeregisterHandler {
                // hub-tunnel-069 (S-tunnel-049): the deregister success path
                // writes its durable audit row through this AuditLogger —
                // passed explicitly because the closure form bypasses PHP-DI
                // autowiring (the S269 lesson in the AuditLogger docblock).
                //
                // hub-tunnel-008 (S-tunnel-008): $tokens is the credential-sever
                // leg. It is NULLABLE on the constructor (the test posture) and
                // so is exactly the parameter PHP-DI would skip — pinned at the
                // definition by DeregisterTokenSeverWiringTest, the same S62 law
                // that governs the mint limiter below.
                return new DeregisterHandler(
                    $db,
                    $jwtService,
                    LoggerFactory::get(LogChannels::HUB),
                    $sessions,
                    null,
                    $audit,
                    $tokens,
                );
            })->parameter('db', get(Connection::class))
                ->parameter('jwtService', get(EnrollmentJwtService::class))
                ->parameter('sessions', get(RelaySessionManager::class))
                ->parameter('audit', get(AuditLogger::class))
                ->parameter('tokens', get(ClientRelayTokenService::class)),

            RenewHandler::class => factory(static function (
                Connection $db,
                EnrollmentJwtService $jwtService,
            ): RenewHandler {
                return new RenewHandler($db, $jwtService, LoggerFactory::get(LogChannels::HUB));
            })->parameter('db', get(Connection::class))
                ->parameter('jwtService', get(EnrollmentJwtService::class)),

            EnrollmentJwtMiddleware::class => factory(static function (
                EnrollmentJwtService $jwtService,
            ): EnrollmentJwtMiddleware {
                return new EnrollmentJwtMiddleware($jwtService);
            })->parameter('jwtService', get(EnrollmentJwtService::class)),

            HubProtocolMiddleware::class => factory(static function (): HubProtocolMiddleware {
                return new HubProtocolMiddleware();
            }),

            // --- Alexa (S90 gate + S91 skill) --------------------------------
            // The rejection auditor. Bound to its INTERFACE so the DB write is
            // substitutable in a unit test that has no database, and given the
            // AuditLogRepository DIRECTLY rather than the shared AuditLogger.
            //
            // S269 reconciliation: when S91 wrote this binding, the direct
            // injection was a WORKAROUND — AuditLogger's own repository argument
            // was never supplied, so routing through it would have written
            // nothing. That is fixed; AuditLogger now persists. The direct
            // injection nevertheless STAYS, for a different and now-accurate
            // reason: AuditLogger exposes one method per fixed event slug and
            // none of them accepts `ipAddress`/`userAgent`, which an Alexa
            // signature rejection must record, nor can any of them emit the
            // `alexa_rejected` slug the dashboard filters on. Giving AuditLogger
            // such a method would be "adding a new audit event", explicitly out
            // of S269's scope. These are two writers to one table, not two
            // mechanisms for one job.
            AlexaRejectionAuditorInterface::class => factory(static function (
                AuditLogRepository $auditLogs,
            ): AlexaRejectionAuditorInterface {
                return new AuditLogAlexaRejectionAuditor(
                    $auditLogs,
                    LoggerFactory::get(LogChannels::AUTH),
                );
            })->parameter('auditLogs', get(AuditLogRepository::class)),

            // S90. Registered as a singleton on purpose: the middleware holds
            // the per-worker cache of VERIFIED certificate chains, so a
            // per-request instance would silently turn every Alexa request back
            // into a blocking https fetch inside the worker — AND, since S91, the
            // per-worker rate-limit buckets, which a per-request instance would
            // reset on every call and thereby delete the limit entirely.
            //
            // ⚠ Do NOT let PHP-DI autowire this. `autowire()` SKIPS optional
            // constructor parameters, which would leave $caBundlePaths at its
            // default silently; here the default IS the production value ([] =
            // the system trust store) and it is passed explicitly so that a
            // future non-empty value cannot be lost the same way.
            AlexaSignatureMiddleware::class => factory(static function (
                RateLimiterInterface $rateLimiter,
                AlexaRejectionAuditorInterface $auditor,
            ) use (
                $alexaApplicationId,
                $alexaIdentityRequired,
            ): AlexaSignatureMiddleware {
                // S-identity-019 (hub-identity-022): boot must not wire a
                // sync-only fetcher into a Swoole worker. A cold-cache cert
                // fetch on the sync contract is a blocking syscall that
                // freezes EVERY coroutine on the process for its whole
                // timeout window. The middleware now REFUSES that leg under a
                // live coroutine, but a steady refusal is not a loud boot, so
                // the wiring itself is checked here too: a future edit that
                // swaps in a sync-only transport fails the container build.
                return new AlexaSignatureMiddleware(
                    self::requireAsyncCertChainFetcher(new CurlCertChainFetcher()),
                    LoggerFactory::get(LogChannels::AUTH),
                    $rateLimiter,
                    $auditor,
                    [],
                    AlexaSignatureMiddleware::CACHE_TTL_SECONDS,
                    $alexaApplicationId,
                    $alexaIdentityRequired,
                );
            })->parameter('rateLimiter', get(RateLimitProfiles::ALEXA))
                ->parameter('auditor', get(AlexaRejectionAuditorInterface::class)),

            // S91. The seam a later step replaces when the hub issues its own
            // OAuth tokens: everything downstream depends on the resolved hub
            // user id, not on how the token was validated.
            // CP-029 (D-1a hub twin): account linking rides the SAME live
            // family check as the HTTP middleware — a token from a revoked
            // family must unlink (resolve() returns null). The explicit
            // ->parameter pin mirrors the block's existing belt style; the
            // container-cached binding guarantees identity with AuthManager's
            // store (wiring guard pins it).
            AlexaAccountLink::class => factory(static function (
                JwtHandler $jwtHandler,
                UserRepository $users,
                TokenSessionRepository $tokenSessions,
            ): AlexaAccountLink {
                return new AlexaAccountLink($jwtHandler, $users, $tokenSessions);
            })->parameter('jwtHandler', get(JwtHandler::class))
                ->parameter('users', get(UserRepository::class))
                ->parameter('tokenSessions', get(TokenSessionRepository::class)),

            // S91. Handed the PRODUCTION ServerProxyController and
            // ServerListController — not copies, not repositories — for the same
            // reason McpController is: their ownership and browse-scope gates are
            // what stop an Alexa slot value reaching another user's server, and
            // anything narrower here would be a second implementation of that
            // check. Nothing was added to the proxy's allowlist for this skill.
            // S93. The HTTP-worker half of the pending-command push.
            //
            // ⚠ MUST be a singleton per worker, for the same class of reason
            // AlexaSignatureMiddleware above is (see its comment): this object
            // owns a UNIQUE reply event and the `$pending` map of in-flight
            // pushes keyed against it, and `Application::run()`'s HTTP
            // `onWorkerStart` subscribes ONE instance's `replyEvent()` to the
            // channel broker. A per-request instance would mint a fresh event
            // nobody publishes on and keep a `$pending` entry nobody can ever
            // resolve, so every push would time out and report 0 delivered —
            // a silent, permanent "you have no app open" for every user.
            // PHP-DI caches a `factory()` definition's result per container, and
            // the container is per worker process, so this binding IS that
            // singleton.
            PendingCommandPusherInterface::class => factory(
                static function (): PendingCommandPusherInterface {
                    return new ChannelPendingCommandPusher(LoggerFactory::get(LogChannels::RELAY));
                },
            ),

            AlexaSkillController::class => factory(static function (
                AlexaAccountLink $accountLink,
                ServerProxyController $proxy,
                ServerListController $serverList,
                PendingCommandPusherInterface $pendingCommands,
            ) use ($hubBaseUrl): AlexaSkillController {
                return new AlexaSkillController(
                    $accountLink,
                    $proxy,
                    $serverList,
                    $pendingCommands,
                    LoggerFactory::get(LogChannels::AUTH),
                    $hubBaseUrl,
                );
            })->parameter('accountLink', get(AlexaAccountLink::class))
                ->parameter('proxy', get(ServerProxyController::class))
                ->parameter('serverList', get(ServerListController::class))
                ->parameter('pendingCommands', get(PendingCommandPusherInterface::class)),

            HubJwksController::class => factory(static function (
                Ed25519KeyManager $keyManager,
                RateLimiterInterface $rateLimiter,
            ): HubJwksController {
                return new HubJwksController($keyManager, $rateLimiter);
            })->parameter('keyManager', get(Ed25519KeyManager::class))
                ->parameter('rateLimiter', get(RateLimitProfiles::JWKS)),

            ServerClaimController::class => factory(static function (
                ClaimRequestHandler $handler,
                RateLimiterInterface $claimsLimiter,
                AuditLogger $audit,
            ): ServerClaimController {
                // M12: the pairing surfaces ship WITH the budget guard and the
                // transition-audit writer — the nullable params on the
                // controller are a unit-test seam, not a production option
                // (pinned by ServerClaimRateLimitWiringTest).
                return new ServerClaimController($handler, $claimsLimiter, $audit);
            })->parameter('handler', get(ClaimRequestHandler::class))
                ->parameter('claimsLimiter', get(RateLimitProfiles::SERVER_CLAIMS))
                ->parameter('audit', get(AuditLogger::class)),

            ServerController::class => factory(static function (
                HeartbeatHandler $heartbeatHandler,
                ServerInfoHandler $serverInfoHandler,
                DeregisterHandler $deregisterHandler,
                RenewHandler $renewHandler,
            ): ServerController {
                return new ServerController(
                    $heartbeatHandler,
                    $serverInfoHandler,
                    $deregisterHandler,
                    $renewHandler,
                );
            })->parameter('heartbeatHandler', get(HeartbeatHandler::class))
                ->parameter('serverInfoHandler', get(ServerInfoHandler::class))
                ->parameter('deregisterHandler', get(DeregisterHandler::class))
                ->parameter('renewHandler', get(RenewHandler::class)),

            RelaySessionManager::class => factory(static function (
                Connection $db,
            ) use ($appConfig): RelaySessionManager {
                // S-hub-edge-29: forward the owner's relay-session retention
                // window (env HUB_RELAY_SESSION_RETENTION_DAYS, default
                // keep-90-days). Raw dial on purpose — the consumer clamps:
                // RelaySessionManager normalizes through the shared
                // ServerReaper::normalizeRetentionDays() belt, same posture as
                // audit_retention_days below.
                /** @var int $relaySessionRetentionDays */
                $relaySessionRetentionDays = is_int($appConfig['relay_session_retention_days'] ?? null)
                    ? (int) $appConfig['relay_session_retention_days']
                    : RelaySessionManager::DEFAULT_RELAY_SESSION_RETENTION_DAYS;

                return new RelaySessionManager(
                    $db,
                    LoggerFactory::get(LogChannels::RELAY),
                    $relaySessionRetentionDays,
                );
            })->parameter('db', get(Connection::class)),

            RelayServerHandler::class => factory(static function (
                RelaySessionManager $sessionManager,
                EnrollmentJwtService $jwtService,
            ): RelayServerHandler {
                return new RelayServerHandler(
                    $sessionManager,
                    $jwtService,
                    LoggerFactory::get(LogChannels::RELAY),
                    'hub-relay-handler',
                );
            })->parameter('sessionManager', get(RelaySessionManager::class))
                ->parameter('jwtService', get(EnrollmentJwtService::class)),

            RelayController::class => factory(static function (
                EnrollmentJwtService $jwtService,
            ): RelayController {
                return new RelayController($jwtService);
            })->parameter('jwtService', get(EnrollmentJwtService::class)),

            ClientMountController::class => factory(static function (): ClientMountController {
                // Stateless since M2 (review hub__asphp): the HTTP handle() is a
                // steer stub (426/501 + available:false) and the :8803 WS mount
                // refuses structurally — nothing is resolved from a container.
                // The REAL client-mount rate limit lives on the :8803
                // ClientRelayWorker WS surface (HB-4.6f).
                return new ClientMountController();
            }),

            FrameDecoder::class => factory(static function (): FrameDecoder {
                return new FrameDecoder();
            }),

            FrameEncoder::class => factory(static function (
                FrameDecoder $decoder,
            ): FrameEncoder {
                return new FrameEncoder($decoder);
            })->parameter('decoder', get(FrameDecoder::class)),

            RelayWireCodecInterface::class => factory(static function (
                FrameDecoder $decoder,
            ): RelayWireCodecInterface {
                return $decoder;
            })->parameter('decoder', get(FrameDecoder::class)),

            TunnelManager::class => factory(static function (
                RelaySessionManager $sessionManager,
                RelayWireCodecInterface $codec,
                EnrollmentJwtService $jwtService,
            ): TunnelManager {
                /** @var array<string, mixed> $serverConfig */
                $serverConfig = require dirname(__DIR__, 4) . '/config/server.php';
                /** @var array<string, mixed> $relayConfig */
                $relayConfig = is_array($serverConfig['relay'] ?? null) ? $serverConfig['relay'] : [];
                $graceSeconds = is_numeric($relayConfig['reconnect_drain_grace_seconds'] ?? null)
                    ? (float) $relayConfig['reconnect_drain_grace_seconds']
                    : TunnelManager::DEFAULT_RECONNECT_DRAIN_GRACE_SECONDS;

                return new TunnelManager(
                    $sessionManager,
                    $codec,
                    LoggerFactory::get(LogChannels::RELAY),
                    $jwtService,
                    $graceSeconds,
                    // LIVE server.relay.reconnect_drain_grace_seconds (0..300).
                    HubSettingsResolvers::float(
                        'server.relay.reconnect_drain_grace_seconds',
                        $graceSeconds,
                        0.0,
                        300.0,
                    ),
                );
            })->parameter('sessionManager', get(RelaySessionManager::class))
                ->parameter('codec', get(RelayWireCodecInterface::class))
                ->parameter('jwtService', get(EnrollmentJwtService::class)),

            RelayProxyManager::class => factory(static function (
                TunnelManagerInterface $tunnelManager,
                MetricsCollector $metrics,
            ): RelayProxyManager {
                // The metrics collector is the per-worker SHARED singleton
                // (MetricsServicesProvider) — the SAME instance the relay worker's
                // flush timer drains — so the pending-gauge / reply-drop / latency /
                // 503 / 504 the proxy manager records land in the drained registry.
                // The collector no-ops every record call when metrics are disabled,
                // so injecting it unconditionally is safe.
                return new RelayProxyManager(
                    $tunnelManager,
                    LoggerFactory::get(LogChannels::RELAY),
                    metrics: $metrics,
                );
            })->parameter('tunnelManager', get(TunnelManagerInterface::class))
                ->parameter('metrics', get(MetricsCollector::class)),

            RelayProxyBridge::class => factory(static function (
                MetricsCollector $metrics,
            ): RelayProxyBridge {
                // Same per-worker SHARED MetricsCollector singleton the relay
                // worker's flush timer drains (MetricsServicesProvider) — so the
                // channel-push reply-drop the bridge records in dropReply() lands
                // in the drained relay_reply_drops counter (migration 036). The
                // collector no-ops every record when metrics are disabled, so
                // injecting it unconditionally is safe.
                return new RelayProxyBridge(
                    LoggerFactory::get(LogChannels::RELAY),
                    metrics: $metrics,
                );
            })->parameter('metrics', get(MetricsCollector::class)),

            // Alias the interface to the concrete TunnelManager so callers
            // that depend on the abstraction (RelayWorker, ClientRelayWorker,
            // IdleReaper) all resolve the *same* singleton tunnel registry
            // within their process. M2 (review hub__asphp): ClientMountController
            // no longer appears in this list — it is stateless and resolves no
            // TunnelManager at all (the :8803 mount refuses before lookup).
            // Without this binding the relay workers would fail to resolve
            // TunnelManagerInterface at runtime.
            TunnelManagerInterface::class => factory(static function (
                TunnelManager $tunnelManager,
            ): TunnelManagerInterface {
                return $tunnelManager;
            })->parameter('tunnelManager', get(TunnelManager::class)),

            IdleReaper::class => factory(static function (
                TunnelManager $tunnelManager,
                RelaySessionManager $sessionManager,
                HeartbeatHandler $heartbeatHandler,
                ClientRelayTokenService $clientRelayTokenService,
                Ed25519KeyManager $keyManager,
                McpTokenService $mcpTokenService,
                OAuthTokenService $oauthTokenService,
                AuthorizationCodeService $oauthCodeService,
                ConsentTicketService $oauthTicketService,
                TokenSessionRepository $tokenSessions,
            ) use ($appConfig): IdleReaper {
                /** @var int $interval */
                $interval = is_int($appConfig['relay_idle_reaper_interval'] ?? null)
                    ? (int) $appConfig['relay_idle_reaper_interval']
                    : IdleReaper::DEFAULT_INTERVAL_SECONDS;
                /** @var int $staleThreshold */
                $staleThreshold = is_int($appConfig['relay_stale_threshold'] ?? null)
                    ? (int) $appConfig['relay_stale_threshold']
                    : IdleReaper::DEFAULT_STALE_THRESHOLD_SECONDS;

                return new IdleReaper(
                    $tunnelManager,
                    LoggerFactory::get(LogChannels::RELAY),
                    $interval,
                    $staleThreshold,
                    $sessionManager,
                    $heartbeatHandler,
                    $clientRelayTokenService,
                    $keyManager,
                    $mcpTokenService,
                    $oauthTokenService,
                    $oauthCodeService,
                    $oauthTicketService,
                    $tokenSessions,
                );
            })->parameter('tunnelManager', get(TunnelManager::class))
                ->parameter('sessionManager', get(RelaySessionManager::class))
                ->parameter('heartbeatHandler', get(HeartbeatHandler::class))
                ->parameter('clientRelayTokenService', get(ClientRelayTokenService::class))
                ->parameter('keyManager', get(Ed25519KeyManager::class))
                // S62: explicit, like every sibling above. PHP-DI's `autowire()`
                // SKIPS optional constructor parameters, so a nullable dependency
                // added without a `->parameter()` line here resolves to null and
                // the pruner silently never runs.
                ->parameter('mcpTokenService', get(McpTokenService::class))
                // S286: the same rule, three more nullable dependencies. Without
                // these lines the OAuth pruners resolve to null and
                // `reapDbMaintenance()` null-safe-chains straight past all three
                // — a wiring omission that reads exactly like working code, and
                // that only a CONTAINER-RESOLUTION test can see (S269).
                ->parameter('oauthTokenService', get(OAuthTokenService::class))
                ->parameter('oauthCodeService', get(AuthorizationCodeService::class))
                ->parameter('oauthTicketService', get(ConsentTicketService::class))
                // phlix-hub-identity-004: same silent-null law again — the
                // revoked-session retention sweep resolves to null without
                // this line and simply never runs.
                ->parameter('tokenSessions', get(TokenSessionRepository::class)),

            ServerReaper::class => factory(static function (
                Connection $db,
            ) use ($appConfig): ServerReaper {
                /** @var int $interval */
                $interval = is_int($appConfig['server_reaper_interval'] ?? null)
                    ? (int) $appConfig['server_reaper_interval']
                    : ServerReaper::DEFAULT_INTERVAL_SECONDS;
                /** @var int $offlineThreshold */
                $offlineThreshold = is_int($appConfig['server_offline_threshold'] ?? null)
                    ? (int) $appConfig['server_offline_threshold']
                    : ServerReaper::DEFAULT_OFFLINE_THRESHOLD_SECONDS;
                /** @var int $retention */
                $retention = is_int($appConfig['heartbeat_retention_days'] ?? null)
                    ? (int) $appConfig['heartbeat_retention_days']
                    : ServerReaper::DEFAULT_HEARTBEAT_RETENTION_DAYS;
                /** @var int $auditRetention */
                $auditRetention = is_int($appConfig['audit_retention_days'] ?? null)
                    ? (int) $appConfig['audit_retention_days']
                    : ServerReaper::DEFAULT_AUDIT_RETENTION_DAYS;

                return new ServerReaper(
                    $db,
                    LoggerFactory::get(LogChannels::HUB),
                    $interval,
                    $offlineThreshold,
                    $retention,
                    $auditRetention,
                );
            })->parameter('db', get(Connection::class)),

            StaticZoneManager::class => factory(static function () use ($appConfig): StaticZoneManager {
                $zoneDir = self::stringOr($appConfig, 'dns_zone_dir', '/home/phlix/data/dns/zones');
                return new StaticZoneManager($zoneDir);
            }),

            TlsCertificateManager::class => factory(static function () use ($appConfig): TlsCertificateManager {
                $certsDir = self::stringOr($appConfig, 'tls_certs_dir', '/home/phlix/data/tls');
                return new TlsCertificateManager($certsDir);
            }),

            DnsAliasManager::class => factory(static function (
                Connection $db,
                StaticZoneManager $zoneManager,
            ) use ($appConfig): DnsAliasManager {
                $providerType = self::stringOr($appConfig, 'dns_provider', 'static');
                return new DnsAliasManager(
                    $db,
                    $zoneManager,
                    LoggerFactory::get(LogChannels::HUB),
                    $providerType,
                );
            })->parameter('db', get(Connection::class))
                ->parameter('zoneManager', get(StaticZoneManager::class)),

            SubdomainController::class => factory(static function (
                DnsAliasManager $dnsAliasManager,
                TlsCertificateManager $certManager,
                EnrollmentJwtService $jwtService,
            ): SubdomainController {
                return new SubdomainController($dnsAliasManager, $certManager, $jwtService);
            })->parameter('dnsAliasManager', get(DnsAliasManager::class))
                ->parameter('certManager', get(TlsCertificateManager::class))
                ->parameter('jwtService', get(EnrollmentJwtService::class)),

            LibrarySharingHandler::class => factory(static function (
                UserRepository $users,
                AuditLogger $audit,
            ) use (
                $maxUsersBoot,
                $sharingGraceBoot,
            ): LibrarySharingHandler {
                return new LibrarySharingHandler(
                    // Dedicated 'txn' connection (SH-052, mirroring the
                    // ClaimRequestHandler binding above): shareLibrary wraps its
                    // check-then-write window in an explicit transaction, so it
                    // must not run on the 'mysql' pool where the cid<0
                    // maintenance reapers would trip 2014 / "already active
                    // transaction" mid-window (see config/database.php). The
                    // remaining methods are single-statement autocommit
                    // reads/writes — exactly what the 'txn' facade serves well.
                    ConnectionPool::getConnection('txn'),
                    $users,
                    LoggerFactory::get(LogChannels::HUB),
                    // LIVE server.max_users_per_server (0 = unlimited).
                    HubSettingsResolvers::int('server.max_users_per_server', $maxUsersBoot, 0, 10000),
                    // hub-tunnel-069 (S-tunnel-049): durable grant/revoke rows.
                    // Passed explicitly — the closure form bypasses autowiring.
                    $audit,
                    // S-tunnel-029: the nightly retention prune's grace window.
                    // Raw dial, clamped by the handler itself (see the
                    // $sharingGraceBoot note in register()).
                    $sharingGraceBoot,
                );
            })->parameter('users', get(UserRepository::class))
                ->parameter('audit', get(AuditLogger::class)),

            LibraryShareController::class => factory(static function (
                LibrarySharingHandler $handler,
                RateLimiterInterface $createLimiter,
            ): LibraryShareController {
                return new LibraryShareController($handler, $createLimiter);
            })->parameter('handler', get(LibrarySharingHandler::class))
                // S-edge-010 (finding phlix-hub-edge-010): the share-create
                // probe budget. Passed EXPLICITLY — the closure form bypasses
                // autowiring and PHP-DI skips the defaulted parameter, so a
                // missing line here would ship the enumeration surface with no
                // budget at all while every hand-wired unit test stayed green
                // (the RequestCreateLimiterWiringTest law, pinned in
                // LibraryShareControllerTest).
                ->parameter('createLimiter', get(RateLimitProfiles::CLIENT_SHARE_CREATE)),

            InviteLinkHandler::class => factory(static function (
                Connection $db,
                LibrarySharingHandler $sharingHandler,
                AuditLogger $audit,
            ) use (
                $hubBaseUrl,
                $sharingGraceBoot,
            ): InviteLinkHandler {
                return new InviteLinkHandler(
                    $db,
                    $sharingHandler,
                    LoggerFactory::get(LogChannels::HUB),
                    $hubBaseUrl,
                    // S-tunnel-029: the prune's durable attribution trail.
                    // Passed explicitly — the closure form bypasses autowiring
                    // (the S269 law: a nullable dependency without this line
                    // resolves to null and every deleted row silently loses
                    // its audit record).
                    $audit,
                    // S-tunnel-029: nightly retention prune's grace window.
                    $sharingGraceBoot,
                );
            })->parameter('db', get(Connection::class))
                ->parameter('sharingHandler', get(LibrarySharingHandler::class))
                ->parameter('audit', get(AuditLogger::class)),

            InviteLinkController::class => factory(static function (
                InviteLinkHandler $handler,
                RateLimiterInterface $redeemLimiter,
                AuditLogger $audit,
            ) use ($inviteExpiryBoot): InviteLinkController {
                return new InviteLinkController(
                    $handler,
                    // LIVE invite.default_expiry_seconds (used only when the
                    // request body omits `expires_in`).
                    HubSettingsResolvers::int(
                        'invite.default_expiry_seconds',
                        $inviteExpiryBoot,
                        0,
                        31536000,
                    ),
                    // M-HUB-21: per-member redeem budget + once-per-window audit.
                    $redeemLimiter,
                    $audit,
                );
            })->parameter('handler', get(InviteLinkHandler::class))
                ->parameter('redeemLimiter', get(RateLimitProfiles::INVITE_REDEEM))
                ->parameter('audit', get(AuditLogger::class)),

            LibraryController::class => factory(static function (
                LibrarySharingHandler $sharingHandler,
            ): LibraryController {
                return new LibraryController($sharingHandler);
            })->parameter('sharingHandler', get(LibrarySharingHandler::class)),

            // S-hub-edge-02 — the hub DOES own an async Arr transport (supersedes
            // the S425 adjudication that deferred it). The S425 premise that the
            // resident workers yield curl is FALSE on the current runtime: start.php
            // enables the CURATED hook mask from SwooleRuntime::resolveHookFlags(),
            // whose allowlist excludes both curl hooks (Workerman\Events\Swoole's
            // constructor re-installs ALL hooks, but onWorkerStart re-asserts the
            // curated mask and the HookDelivery probe proves the re-assert sticks).
            // So shared's blocking CurlArrTransport does not yield here — it is a
            // plain WORKER STALL of up to its 30 s total timeout on every approval
            // that reaches an *arr. CoroutineArrTransport is coroutine-native
            // (Swoole\Coroutine\Http\Client consults no hook flags), so an *arr
            // round-trip suspends one coroutine and the worker keeps serving.
            // Degraded hosts (ext-swoole absent) fail loud BEFORE any socket is
            // touched; RequestManager's best-effort approval catch then keeps the
            // row pending with a warning — an honest refusal, never the silent
            // stall the stale note guaranteed on exactly those hosts.
            // The container memoizes this one instance; it is injected into BOTH
            // ArrClientFactory surfaces below, and RequestManager forwards the
            // same instance into every effective-config factory rebuild (its old
            // 'no transport getter to copy from' excuse is retired by the seam).
            // allow_insecure is fail-closed: only a literal true in the arr boot
            // config permits plaintext http to non-loopback hosts (key-leak law).
            CoroutineArrTransport::class => factory(static function () use ($arrBootConfig): CoroutineArrTransport {
                return new CoroutineArrTransport(
                    allowInsecure: ($arrBootConfig['allow_insecure'] ?? null) === true,
                );
            }),

            ArrClientFactory::class => factory(static function (
                CoroutineArrTransport $arrTransport,
            ) use ($appConfig): ArrClientFactory {
                /** @var array{sonarr?: array{url?: string, api_key?: string, enabled?: bool}, radarr?: array{url?: string, api_key?: string, enabled?: bool}} $arrConfig */
                $arrConfig = is_array($appConfig['arr'] ?? null) ? $appConfig['arr'] : [];
                return new ArrClientFactory($arrConfig, $arrTransport);
            })->parameter('arrTransport', get(CoroutineArrTransport::class)),

            RequestManager::class => factory(static function (
                Connection $db,
                ArrClientFactory $arrClientFactory,
                CoroutineArrTransport $arrTransport,
                RequestNotification $notification,
            ) use (
                $autoApproveBoot,
                $arrBootConfig,
            ): RequestManager {
                return new RequestManager(
                    $db,
                    $arrClientFactory,
                    LoggerFactory::get(LogChannels::HUB),
                    // LIVE requests.auto_approve (default false = queue as pending).
                    HubSettingsResolvers::bool('requests.auto_approve', $autoApproveBoot),
                    // LIVE effective arr config: boot section (api keys stay
                    // env-only per DENIED_KEYS) with the four exposed knobs
                    // overridden per approval. The root_folder /
                    // quality_profile_id pair (S-hub-edge-37) is boot-only —
                    // the admin-settings leg is held until phlix-shared
                    // registers the keys — so this resolver threads the config
                    // file values verbatim and RequestManager logs a NOTICE
                    // naming any fallback it has to take when they are null.
                    static function () use ($arrBootConfig): array {
                        /** @var array<array-key, mixed> $sonarrBoot */
                        $sonarrBoot = is_array($arrBootConfig['sonarr'] ?? null) ? $arrBootConfig['sonarr'] : [];
                        /** @var array<array-key, mixed> $radarrBoot */
                        $radarrBoot = is_array($arrBootConfig['radarr'] ?? null) ? $arrBootConfig['radarr'] : [];

                        /** @var mixed $sonarrUrlRaw */
                        $sonarrUrlRaw = $sonarrBoot['url'] ?? null;
                        /** @var mixed $radarrUrlRaw */
                        $radarrUrlRaw = $radarrBoot['url'] ?? null;
                        /** @var mixed $sonarrKeyRaw */
                        $sonarrKeyRaw = $sonarrBoot['api_key'] ?? null;
                        /** @var mixed $radarrKeyRaw */
                        $radarrKeyRaw = $radarrBoot['api_key'] ?? null;

                        $sonarrUrl = is_string($sonarrUrlRaw) ? $sonarrUrlRaw : 'http://localhost:8989';
                        $radarrUrl = is_string($radarrUrlRaw) ? $radarrUrlRaw : 'http://localhost:7878';
                        $sonarrKey = is_string($sonarrKeyRaw) ? $sonarrKeyRaw : '';
                        $radarrKey = is_string($radarrKeyRaw) ? $radarrKeyRaw : '';

                        // Long on one line inside the return arrays below;
                        // computed here so the corpus gate stays warning-free.
                        $sonarrProfileId = self::nullableIntPreference($sonarrBoot['quality_profile_id'] ?? null);
                        $radarrProfileId = self::nullableIntPreference($radarrBoot['quality_profile_id'] ?? null);

                        return [
                            'sonarr' => [
                                'url'     => HubSettingsResolvers::string('server.arr.sonarr.url', $sonarrUrl)(),
                                'api_key' => $sonarrKey,
                                'enabled' => HubSettingsResolvers::bool(
                                    'server.arr.sonarr.enabled',
                                    ($sonarrBoot['enabled'] ?? false) === true,
                                )(),
                                'root_folder' => self::nullableStringPreference($sonarrBoot['root_folder'] ?? null),
                                'quality_profile_id' => $sonarrProfileId,
                            ],
                            'radarr' => [
                                'url'     => HubSettingsResolvers::string('server.arr.radarr.url', $radarrUrl)(),
                                'api_key' => $radarrKey,
                                'enabled' => HubSettingsResolvers::bool(
                                    'server.arr.radarr.enabled',
                                    ($radarrBoot['enabled'] ?? false) === true,
                                )(),
                                'root_folder' => self::nullableStringPreference($radarrBoot['root_folder'] ?? null),
                                'quality_profile_id' => $radarrProfileId,
                            ],
                        ];
                    },
                    // Same memoized transport the boot factory carries — the
                    // effective-config rebuild must forward it (S-hub-edge-02).
                    $arrTransport,
                    // Member-facing lifecycle sink (S-hub-once-18): markAvailable
                    // funnels availability events through it.
                    $notification,
                );
            })->parameter('db', get(Connection::class))
                ->parameter('arrClientFactory', get(ArrClientFactory::class))
                ->parameter('arrTransport', get(CoroutineArrTransport::class))
                ->parameter('notification', get(RequestNotification::class)),

            RequestNotification::class => factory(static function (
                AuditLogRepository $auditLogs,
            ): RequestNotification {
                return new RequestNotification(
                    LoggerFactory::get(LogChannels::HUB),
                    $auditLogs,
                );
            })->parameter('auditLogs', get(AuditLogRepository::class)),

            RequestController::class => factory(static function (
                RequestManager $manager,
                RequestNotification $notification,
                UserRepository $users,
                AuditLogger $audit,
            ): RequestController {
                return new RequestController($manager, $notification, $users, $audit);
            })->parameter('manager', get(RequestManager::class))
                ->parameter('notification', get(RequestNotification::class))
                ->parameter('users', get(UserRepository::class))
                ->parameter('audit', get(AuditLogger::class))
                // M-HUB-23: create budget binds to the dedicated profile — the
                // loop in CommonServicesProvider registers it from
                // RateLimitProfiles::defaults(). PHP-DI skips the defaulted
                // ctor param, so the explicit binding is load-bearing
                // (S62 law; pinned by RequestCreateLimiterWiringTest).
                ->parameter('createLimiter', get(RateLimitProfiles::CLIENT_REQUEST_CREATE)),

            ServerDetailController::class => factory(static function (
                ServerInfoHandler $serverInfo,
                RelaySessionManager $relayManager,
                HeartbeatHandler $heartbeat,
                TlsCertificateManager $tls,
            ): ServerDetailController {
                return new ServerDetailController($serverInfo, $relayManager, $heartbeat, $tls);
            })->parameter('serverInfo', get(ServerInfoHandler::class))
                ->parameter('relayManager', get(RelaySessionManager::class))
                ->parameter('heartbeat', get(HeartbeatHandler::class))
                ->parameter('tls', get(TlsCertificateManager::class)),

            ServerProxyController::class => factory(static function (
                ServerInfoHandler $serverInfo,
                RelayProxyBridge $bridge,
                RelaySessionManager $sessionManager,
                RateLimiterInterface $rateLimiter,
            ): ServerProxyController {
                return new ServerProxyController(
                    $serverInfo,
                    $bridge,
                    LoggerFactory::get(LogChannels::RELAY),
                    $sessionManager,
                    $rateLimiter,
                );
            })->parameter('serverInfo', get(ServerInfoHandler::class))
                ->parameter('bridge', get(RelayProxyBridge::class))
                ->parameter('sessionManager', get(RelaySessionManager::class))
                ->parameter('rateLimiter', get(RateLimitProfiles::PROXY)),

            HubSettingsController::class => factory(static function (
                HubSettingsRepository $settings,
                AuditLogger $audit,
            ): HubSettingsController {
                return new HubSettingsController($settings, $audit);
            })->parameter('settings', get(HubSettingsRepository::class))
                ->parameter('audit', get(AuditLogger::class)),

            // --- Core update check (S75 / phlix-docs docs/old/updates.md #48) -------------------
            // The fetcher is bound to its INTERFACE so the service can never
            // acquire a blocking implementation by accident; the concrete
            // class is the only thing that touches the network, and it does so
            // through workerman/http-client's callback API (event-loop driven,
            // never blocking, no coroutine fork).
            VersionMarkerFetcherInterface::class => factory(
                static function (): AsyncVersionMarkerFetcher {
                    // S-tunnel-046 (finding hub-tunnel-031): the marker dial
                    // shares the federation leaf dial's shape — Workerman
                    // dials only the first getaddrinfo answer, so a
                    // black-holed AAAA poisons every fetch regardless of the
                    // A record. Wire the SAME system resolver the federation
                    // dial uses (one resolver implementation, two cure sites)
                    // so a transport error rotates to the next family,
                    // bounded, with the TLS identity pinned by peer_name.
                    return new AsyncVersionMarkerFetcher(
                        self::updatesInt('timeout_seconds', 10),
                        null,
                        [FederationPeerManager::class, 'systemDialAddresses'],
                    );
                },
            ),

            CoreUpdateCheckService::class => factory(static function (
                HubSettingsRepository $settings,
                VersionMarkerFetcherInterface $fetcher,
            ): CoreUpdateCheckService {
                return new CoreUpdateCheckService(
                    $settings,
                    $fetcher,
                    LoggerFactory::get(LogChannels::HUB),
                    self::updatesString(
                        'marker_url',
                        'https://raw.githubusercontent.com/detain/phlix-hub/master/VERSION',
                    ),
                    self::updatesString(
                        'update_command',
                        'curl -fsSL https://raw.githubusercontent.com/detain/phlix-hub/master/scripts/install.sh'
                        . ' | sudo bash -s -- --update -y',
                    ),
                    Version::VERSION,
                    // S308 backstop deadline. NOT the same value as
                    // `timeout_seconds`: that one is the vendor client's socket
                    // timeout, which cannot bound a hooked DNS resolution that
                    // never returns.
                    self::updatesInt(
                        'deadline_seconds',
                        CoreUpdateCheckService::DEFAULT_DEADLINE_SECONDS,
                    ),
                );
            })->parameter('settings', get(HubSettingsRepository::class))
                ->parameter('fetcher', get(VersionMarkerFetcherInterface::class)),

            CoreUpdateCheckWorker::class => factory(static function (
                CoreUpdateCheckService $service,
            ): CoreUpdateCheckWorker {
                return new CoreUpdateCheckWorker(
                    $service,
                    LoggerFactory::get(LogChannels::HUB),
                    self::updatesInt('poll_seconds', CoreUpdateCheckWorker::DEFAULT_INTERVAL_SECONDS),
                    self::updatesInt('sweep_seconds', CoreUpdateCheckWorker::DEFAULT_SWEEP_SECONDS),
                );
            })->parameter('service', get(CoreUpdateCheckService::class)),

            AdminUpdatesController::class => factory(static function (
                CoreUpdateCheckService $updates,
                UserRepository $users,
                AuditLogger $audit,
            ): AdminUpdatesController {
                return new AdminUpdatesController($updates, $users, $audit);
            })->parameter('updates', get(CoreUpdateCheckService::class))
                ->parameter('users', get(UserRepository::class))
                ->parameter('audit', get(AuditLogger::class)),

            // Phase 10: graceful hub reload via SIGUSR2 (POST /api/v1/admin/restart).
            // The pid path MUST be the config/server.php value — start.php assigns
            // Worker::$pidFile from the very same key, so writer and reader cannot
            // drift. The fallback mirrors start.php's own fallback (install var/),
            // never /var/run, which nothing creates under the hardened unit.
            HubRestartController::class => factory(static function (
                ContainerInterface $c,
            ): HubRestartController {
                /** @var array<string, mixed> $appConfig */
                $appConfig = $c->get('app.config');
                /** @var non-empty-string $pidFile */
                $pidFile = is_string($appConfig['pid_file'] ?? null) && $appConfig['pid_file'] !== ''
                    ? $appConfig['pid_file']
                    : dirname(__DIR__, 4) . '/var/hub.pid';
                return new HubRestartController($pidFile, LoggerFactory::get(LogChannels::HUB));
            }),

            // Per-user relay bandwidth quota + concurrent-stream cap HTTP surface
            // (HB-3.4 G5). Self usage under /api/v1/me/bandwidth; admin set/view
            // under /api/v1/admin/users/{id}/{quota,bandwidth}. Gated
            // [auth]/[auth, admin] at the route group in
            // Application::registerUserQuotaRoutes(), plus the controller's own
            // requireAdmin() defence-in-depth.
            UserQuotaController::class => factory(static function (
                RelaySessionManager $sessionManager,
                UserRepository $users,
                AuditLogger $audit,
            ): UserQuotaController {
                return new UserQuotaController($sessionManager, $users, $audit);
            })->parameter('sessionManager', get(RelaySessionManager::class))
                ->parameter('users', get(UserRepository::class))
                ->parameter('audit', get(AuditLogger::class)),

            // Self-service password change (M-HUB-07): `POST /api/v1/me/password`
            // for the authenticated owner, gated [auth] at the route group in
            // Application::registerUserPasswordRoutes(). All proof/policy/audit
            // logic lives in AuthManager::changePassword(); this controller is
            // the frame mapper only.
            UserPasswordController::class => factory(static function (
                AuthManager $auth,
            ): UserPasswordController {
                return new UserPasswordController($auth);
            })->parameter('auth', get(AuthManager::class)),

            // Shared admin console user-management API. Reuses
            // the existing UserRepository and AuditLogger, and since
            // S-edge-015 the AuthManager session-family cut seam the
            // password reset fires; gated [auth, admin]
            // at the route group in Application::registerAdminUserRoutes().
            AdminUserController::class => factory(static function (
                UserRepository $users,
                AuditLogger $audit,
                AuthManager $auth,
            ): AdminUserController {
                return new AdminUserController($users, $audit, $auth);
            })->parameter('users', get(UserRepository::class))
                ->parameter('audit', get(AuditLogger::class))
                ->parameter('auth', get(AuthManager::class)),

            AuditLogController::class => factory(static function (
                AuditLogRepository $repo,
            ): AuditLogController {
                return new AuditLogController($repo);
            })->parameter('repo', get(AuditLogRepository::class)),

            // Shared admin console dashboard API. Injects the
            // StatsRepository for the summary counters and reuses
            // AuditLogRepository for the activity feed; gated [auth, admin] at
            // the route group in Application::registerAdminDashboardRoutes().
            AdminDashboardController::class => factory(static function (
                StatsRepository $stats,
                AuditLogRepository $auditLogs,
            ): AdminDashboardController {
                return new AdminDashboardController($stats, $auditLogs);
            })->parameter('stats', get(StatsRepository::class))
                ->parameter('auditLogs', get(AuditLogRepository::class)),

            // Admin log viewer (mirrors phlix-server). Resolves to the hub's
            // .logs/ directory — the same dir config/logger.php writes to. The
            // path is resolved + jailed inside LogController so traversal and
            // symlinks cannot escape it.
            LogController::class => factory(static function (): LogController {
                return new LogController(dirname(__DIR__, 4) . '/.logs');
            }),

            FederationHubRepository::class => factory(static function (
                Connection $db,
            ): FederationHubRepository {
                return new FederationHubRepository($db);
            })->parameter('db', get(Connection::class)),

            FederationSessionManager::class => factory(static function (
                Connection $db,
                StructuredLogger $logger,
            ): FederationSessionManager {
                return new FederationSessionManager($db, $logger);
            })->parameter('db', get(Connection::class))
                ->parameter('logger', get(StructuredLogger::class)),

            FederationLibraryShareRepository::class => factory(static function (
                Connection $db,
                StructuredLogger $logger,
            ): FederationLibraryShareRepository {
                // The logger is the M-HUB-29 offer-refusal channel: the sink
                // must name the peer whose frames it is dropping.
                return new FederationLibraryShareRepository($db, $logger);
            })->parameter('db', get(Connection::class))
                ->parameter('logger', get(StructuredLogger::class)),

            FederationAdminDelegationRepository::class => factory(static function (
                Connection $db,
            ): FederationAdminDelegationRepository {
                return new FederationAdminDelegationRepository($db);
            })->parameter('db', get(Connection::class)),

            // S-tunnel-011: the leaf-side consent store. An inbound master
            // grant lands HERE (pending) and only a local confirm writes
            // federation_admin_delegations.
            FederationAdminDelegationRequestRepository::class => factory(static function (
                Connection $db,
            ): FederationAdminDelegationRequestRepository {
                return new FederationAdminDelegationRequestRepository($db);
            })->parameter('db', get(Connection::class)),

            // S-tunnel-011: the confirm door itself — the only surface that
            // turns a pending request into a privilege row.
            FederationAdminDelegationConsent::class => factory(static function (
                FederationAdminDelegationRequestRepository $requests,
                FederationAdminDelegationRepository $delegations,
                AuditLogger $audit,
            ): FederationAdminDelegationConsent {
                return new FederationAdminDelegationConsent($requests, $delegations, $audit);
            })->parameter('requests', get(FederationAdminDelegationRequestRepository::class))
                ->parameter('delegations', get(FederationAdminDelegationRepository::class))
                ->parameter('audit', get(AuditLogger::class)),

            FederationConnectionManager::class => factory(static function (): FederationConnectionManager {
                return new FederationConnectionManager();
            }),

            // HTTP-side half of the cross-process federation push. ⚠ MUST stay a
            // per-container singleton like ChannelPendingCommandPusher above: it
            // owns a UNIQUE reply event plus the in-flight map keyed against it,
            // and Application::boot()'s HTTP onWorkerStart subscribes exactly ONE
            // instance's replyEvent() to the broker. A per-request instance would
            // publish pushes whose replies land on an event nobody listens to —
            // every master push would silently time out to "not delivered".
            FederationPushBridge::class => factory(static function (): FederationPushBridge {
                return new FederationPushBridge(LoggerFactory::get(LogChannels::RELAY));
            }),

            // :8805-side half: resolved through the SAME container the WS
            // callbacks use, so it holds the process-real
            // FederationConnectionManager whose registrations carry the H-4
            // verified stamps — and (review hub__asphp) the process-real
            // FederationPeerManager too: the leaf lifecycle commands the
            // dispatcher executes must run on the instance bootstrap-
            // claimed ownership of, which only THIS container's singleton
            // ever is.
            FederationPushDispatcher::class => factory(static function (
                FederationConnectionManager $connMgr,
                FederationPeerManager $peerManager,
            ): FederationPushDispatcher {
                return new FederationPushDispatcher(
                    LoggerFactory::get(LogChannels::RELAY),
                    $connMgr,
                    null,
                    $peerManager,
                );
            })->parameter('connMgr', get(FederationConnectionManager::class))
                ->parameter('peerManager', get(FederationPeerManager::class)),

            FederationMasterPusher::class => factory(static function (
                FederationHubRepository $hubRepo,
                FederationConnectionManager $connMgr,
                FederationPushBridge $bridge,
            ): FederationMasterPusher {
                return new FederationMasterPusher($hubRepo, $connMgr, $bridge);
            })->parameter('hubRepo', get(FederationHubRepository::class))
                ->parameter('connMgr', get(FederationConnectionManager::class))
                ->parameter('bridge', get(FederationPushBridge::class)),

            FederationFrameHandler::class => factory(static function (
                FederationHubRepository $hubRepo,
                FederationSessionManager $sessions,
                FederationLibraryShareRepository $libraryShares,
                FederationConnectionManager $connMgr,
                AuditLogger $audit,
                Ed25519KeyManager $keyManager,
            ) use ($federationEnabledBoot): FederationFrameHandler {
                return new FederationFrameHandler(
                    $hubRepo,
                    $sessions,
                    $libraryShares,
                    $connMgr,
                    $audit,
                    $keyManager,
                    // LIVE federation.enabled (default true = always-on, the
                    // pre-setting behavior) gates inbound peer traffic.
                    HubSettingsResolvers::bool('federation.enabled', $federationEnabledBoot),
                );
            })->parameter('hubRepo', get(FederationHubRepository::class))
                ->parameter('sessions', get(FederationSessionManager::class))
                ->parameter('libraryShares', get(FederationLibraryShareRepository::class))
                ->parameter('connMgr', get(FederationConnectionManager::class))
                ->parameter('audit', get(AuditLogger::class))
                ->parameter('keyManager', get(Ed25519KeyManager::class)),

            FederationRelayController::class => factory(static function (
                FederationFrameHandler $frameHandler,
                FederationConnectionManager $connMgr,
            ): FederationRelayController {
                return new FederationRelayController($frameHandler, $connMgr);
            })->parameter('frameHandler', get(FederationFrameHandler::class))
                ->parameter('connMgr', get(FederationConnectionManager::class)),

            FederationController::class => factory(static function (
                FederationHubRepository $hubRepo,
                FederationSessionManager $sessions,
                FederationLibraryShareRepository $libraryShares,
                FederationAdminDelegationRepository $adminDel,
                FederationPushBridge $leafRequests,
                AuditLogger $audit,
                FederationMasterPusher $masterPusher,
            ) use ($federationEnabledBoot): FederationController {
                return new FederationController(
                    $hubRepo,
                    $sessions,
                    $libraryShares,
                    $adminDel,
                    // Review hub__asphp: the admin path only REQUESTS leaf
                    // link work; the bridge carries the intent to the :8805
                    // worker, which executes it on its own claimed
                    // FederationPeerManager. The controller no longer holds
                    // (and could not correctly use) one here.
                    $audit,
                    $leafRequests,
                    $masterPusher,
                    // LIVE federation.enabled gates ADMIN MUTATIONS only.
                    HubSettingsResolvers::bool('federation.enabled', $federationEnabledBoot),
                );
            })->parameter('hubRepo', get(FederationHubRepository::class))
                ->parameter('sessions', get(FederationSessionManager::class))
                ->parameter('libraryShares', get(FederationLibraryShareRepository::class))
                ->parameter('adminDel', get(FederationAdminDelegationRepository::class))
                ->parameter('leafRequests', get(FederationPushBridge::class))
                ->parameter('audit', get(AuditLogger::class))
                ->parameter('masterPusher', get(FederationMasterPusher::class)),

            FederationPeerManager::class => factory(static function (
                FederationHubRepository $hubRepo,
                FederationSessionManager $sessions,
                FederationLibraryShareRepository $libraryShares,
                FederationAdminDelegationRepository $adminDel,
                AuditLogger $audit,
                Ed25519KeyManager $keyManager,
                UserRepository $users,
                FederationAdminDelegationRequestRepository $delegationRequests,
            ) use (
                $federationEnabledBoot,
                $federationAdminDelegationAutoConsentBoot,
            ): FederationPeerManager {
                return new FederationPeerManager(
                    $hubRepo,
                    $sessions,
                    $libraryShares,
                    $adminDel,
                    $audit,
                    $keyManager,
                    // LIVE federation.enabled gates OUTBOUND dials. Re-check
                    // law (BEHAVIOR lane, lifts the 5a048a6 one-shot-death
                    // limitation): the reconnect tick PARKS at the ≤60s cap
                    // while the gate is closed — one gated re-check per cap,
                    // zero TCP attempts — so re-enabling re-dials a link
                    // dropped off-window automatically within one capped
                    // tick; a refused explicit dial arms the same parked
                    // probe. Surviving links still re-admit frames instantly
                    // (per-frame gates); the enabled-path backoff ladder is
                    // unchanged. Explicit triggers (FederationController::
                    // putHubConfig role change / ::toggleRelay enable) reach
                    // this instance through the worker's leaf commands, via
                    // the push bridge — review hub__asphp: the HTTP process's
                    // own instance of this class REFUSES every lifecycle call
                    // (no rogue second link, no disconnect theater); only the
                    // :8805 worker's bootstrap-claimed one may dial.
                    HubSettingsResolvers::bool('federation.enabled', $federationEnabledBoot),
                    // Slot 8 (tlsExtensionProbe): null = read the real
                    // extension state (the seam is for unit tests only).
                    null,
                    // R17-07: admin-delegation payloads resolve their user_id
                    // against THIS hub's users table before any write; the
                    // consumer fails closed when unwired, so production must
                    // (and here does) wire it.
                    static fn (string $userId): bool => $users->userExists($userId),
                    // S-tunnel-046 (finding hub-tunnel-031): the leaf dial
                    // rotates to the NEXT ADDRESS FAMILY when the first
                    // getaddrinfo answer fails or black-holes (bounded,
                    // TLS posture pinned per-peer by the tunnel-003 mandate
                    // across every leg). Production resolves through the
                    // class's own system resolver.
                    [FederationPeerManager::class, 'systemDialAddresses'],
                    // S-tunnel-011 slot 11 (adminDelegationConsentResolver):
                    // the LEAF's own posture on inbound grants. Boot-resolved
                    // from config/federation.php and deliberately NOT a
                    // hub_settings twin — who may hand this hub admin rights is
                    // an operator decision, not something the settings API a
                    // delegated admin can reach should flip. It rides the
                    // resolver SHAPE (not the value) so a future lane can make
                    // it editable without touching the consumer; reading
                    // `federation.enabled` here would have been a bug — that key
                    // gates whether federation dials at all, not whether this
                    // leaf consents to a peer's grant.
                    static fn (): bool => $federationAdminDelegationAutoConsentBoot,
                    // S-tunnel-011 slot 12 (delegationRequests): production MUST
                    // wire the store — the gated grant path fails closed without
                    // it (refusal + audit reason), the same law R17-07 ratified
                    // for the user probe above.
                    $delegationRequests,
                );
            })->parameter('hubRepo', get(FederationHubRepository::class))
                ->parameter('sessions', get(FederationSessionManager::class))
                ->parameter('libraryShares', get(FederationLibraryShareRepository::class))
                ->parameter('adminDel', get(FederationAdminDelegationRepository::class))
                ->parameter('audit', get(AuditLogger::class))
                ->parameter('keyManager', get(Ed25519KeyManager::class))
                ->parameter('users', get(UserRepository::class))
                ->parameter('delegationRequests', get(FederationAdminDelegationRequestRepository::class)),

            // Metrics API controller (S4). Read by Application::registerMetricsRoutes().
            MetricsController::class => factory(static function (
                MetricsRepositoryInterface $repo,
            ): MetricsController {
                return new MetricsController($repo);
            })->parameter('repo', get(MetricsRepositoryInterface::class)),
        ]);
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function stringOr(array $config, string $key, string $default): string
    {
        /** @var mixed $value */
        $value = $config[$key] ?? null;
        return is_string($value) && $value !== '' ? $value : $default;
    }

    /**
     * S-hub-edge-37: normalize an arr root-folder preference to its wire shape.
     * Only null / '' (unset, or an env knob deliberately blanked) count as
     * NOT configured; any other non-empty string is passed through verbatim,
     * whitespace included — the path is the operator's, not ours to tidy.
     */
    private static function nullableStringPreference(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * S-hub-edge-37: normalize an arr quality-profile id. A profile id is
     * load-bearing only when it is a positive integer; 0, negatives and
     * non-numeric junk all mean NOT configured (the 0 case was the actual
     * silent-invention hazard: (int) false / (int) 'x' both land on 0, and a
     * 0-valued profile would have been POSTed happily).
     */
    private static function nullableIntPreference(mixed $value): ?int
    {
        return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
    }

    /**
     * The cert-chain transport the Alexa gate is wired with, or a boot failure
     * (S-identity-019, curing hub-identity-022).
     *
     * The Alexa signature gate runs inside a resident Swoole worker, and a
     * fetcher that can only honour the SYNC contract performs a blocking https
     * call — a syscall that freezes every coroutine on that process for the
     * fetch's whole timeout window. That is precisely the stall S-hub-edge-20
     * moved the production fetch off the request path to prevent, so it must
     * never come back through a wiring edit.
     *
     * The parameter is declared against the SYNC contract on purpose: the
     * question "can this transport fetch without blocking?" has to stay a real
     * runtime check rather than a statically provable tautology, which is what
     * gives this guard its teeth for a future edit. The return type is the
     * INTERSECTION of both contracts: the middleware constructor takes the sync
     * one, and the async capability is what this method just proved, so the
     * caller can hand back a value that satisfies both. The middleware carries
     * the same law as a per-request refusal; this makes it a loud boot instead.
     *
     * @throws \LogicException when the transport cannot fetch asynchronously.
     */
    private static function requireAsyncCertChainFetcher(
        CertChainFetcherInterface $fetcher,
    ): CertChainFetcherInterface&AsyncCertChainFetcherInterface {
        if (!$fetcher instanceof AsyncCertChainFetcherInterface) {
            throw new \LogicException(
                'AlexaSignatureMiddleware requires an async-capable cert-chain fetcher; '
                . get_class($fetcher) . ' would block the Swoole worker on a cold-cache '
                . 'chain fetch (S-identity-019).',
            );
        }

        return $fetcher;
    }

    /**
     * SH-050: is this boot a place where the Alexa skill-identity gate may
     * stay unconfigured?
     *
     * The membership test mirrors `config/database.php`'s dev-fallback closure
     * and `AuthServicesProvider::isTestEnvironment()` — the same three families
     * (dev env names, an explicit test env, PHPUnit's own marker constants) —
     * so a hub that devolves onto permissive behaviour does so only where the
     * JWT secret and the dev DB password already do. Any other boot REQUIRES
     * the configured application id or the gate rejects every request.
     */
    private static function alexaIdentityOptional(): bool
    {
        foreach (['HUB_ENV', 'APP_ENV'] as $name) {
            $value = getenv($name);
            if (is_string($value) && in_array(strtolower(trim($value)), ['dev', 'development', 'local'], true)) {
                return true;
            }
        }

        foreach (['HUB_ENV', 'APP_ENV', 'PHLIX_ENV'] as $name) {
            if (getenv($name) === 'test') {
                return true;
            }
        }

        return defined('PHPUNIT_COMPOSER_INSTALL') || defined('__PHPUNIT_PHAR__');
    }

    /**
     * The `playback_control` operator flag (S63) — DEFAULT OFF.
     *
     * The one MCP tool that can change server-side state is off unless an
     * operator has deliberately turned it on. `=== true` is the comparison, not
     * a truthiness test: `config/server.php` resolves
     * `HUB_MCP_PLAYBACK_CONTROL` through `FILTER_VALIDATE_BOOLEAN` before it
     * reaches here, so anything that is not a real `true` — a missing key, the
     * string `"maybe"`, a stray `0` — leaves the write tool unregistered. A
     * loose check would let a mistyped env value publish it.
     *
     * ⚠ This is the whole gate. There is no second check inside the tool, on
     * purpose: two places to switch a feature off is two places for one of them
     * to be wrong, and this one is upstream of everything (the tool is never
     * constructed, never registered, never listed, never callable).
     *
     * 🚨 **Flipping this to `true` is a retroactive grant** (S261). Every MCP
     * token minted before S261 that carries `mcp:playback:control` — which,
     * because the scope used to be the DEFAULT, is most of them — becomes able
     * to drive playback the instant this returns `true`, with no re-mint and no
     * audit event. S261 chose not to strip those rows; the reasoning and the
     * review query an operator should run first are written out in
     * `config/server.php` beside the setting itself, which is where somebody
     * turning it on is actually looking.
     *
     * @param array<string, mixed> $config The `server` config array.
     */
    private static function mcpPlaybackControlEnabled(array $config): bool
    {
        /** @var mixed $value */
        $value = $config['mcp_playback_control_enabled'] ?? null;

        return $value === true;
    }

    /**
     * Decoded `config/updates.php`, memoised per process (S75).
     *
     * Shared read-only config, not request data, so caching it on the class is
     * resident-memory-safe. `null` marks "the file is absent or unusable" and
     * every reader then falls back to its own literal default, so a missing
     * config file degrades the update check rather than breaking boot.
     *
     * @var array<array-key, mixed>|null
     */
    private static ?array $updatesConfig = null;

    /** Whether {@see $updatesConfig} has been resolved yet. */
    private static bool $updatesConfigLoaded = false;

    /**
     * Load (once) and return `config/updates.php`.
     *
     * @return array<array-key, mixed>
     */
    private static function updatesConfig(): array
    {
        if (!self::$updatesConfigLoaded) {
            self::$updatesConfigLoaded = true;
            $path = dirname(__DIR__, 4) . '/config/updates.php';
            if (is_file($path)) {
                /** @var mixed $loaded */
                $loaded = include $path;
                self::$updatesConfig = is_array($loaded) ? $loaded : null;
            }
        }

        return self::$updatesConfig ?? [];
    }

    /**
     * A string entry of `config/updates.php`, or `$default`.
     *
     * @param string $key     Config key.
     * @param string $default Fallback when absent/blank.
     */
    private static function updatesString(string $key, string $default): string
    {
        /** @var mixed $value */
        $value = self::updatesConfig()[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : $default;
    }

    /**
     * A positive-int entry of `config/updates.php`, or `$default`.
     *
     * @param string $key     Config key.
     * @param int    $default Fallback when absent/non-positive.
     */
    private static function updatesInt(string $key, int $default): int
    {
        /** @var mixed $value */
        $value = self::updatesConfig()[$key] ?? null;

        return is_int($value) && $value > 0 ? $value : $default;
    }

    /**
     * PSR-11 container instance used during boot.
     *
     * @var ContainerInterface|null
     */
    private static ?ContainerInterface $container = null;

    /**
     * Set the static container instance used by boot().
     *
     * @param ContainerInterface $container PSR-11 container.
     *
     * @return void
     */
    public static function setContainer(ContainerInterface $container): void
    {
        self::$container = $container;
    }

    /**
     * Boot the hub services that must be wired in the MASTER process, before
     * {@see \Workerman\Worker::runAll()} forks the workers.
     *
     * That is limited to work which genuinely belongs pre-fork: creating the
     * {@see FederationWorker} (a Worker must be constructed before runAll).
     * The leaf→master link bootstrap deliberately does NOT belong here — the
     * master has no event loop, so the dial boots from the federation
     * worker's own onWorkerStart (see the inline note in the body).
     *
     * The periodic maintenance timers are deliberately NOT armed here — see the
     * inline note below. They are split by data locality (HB-2.6): the in-memory
     * tunnel reapers ({@see startInMemoryReapers()}) run on the relay worker and
     * the DB-only reapers ({@see startDbMaintenanceTimers()}) on the maintenance
     * worker.
     *
     * @return void
     */
    public static function boot(): void
    {
        $container = self::$container;
        if ($container === null) {
            return;
        }

        // The periodic maintenance timers (idle-tunnel reaper, server offline /
        // heartbeat-retention reaper, tunnel heartbeat, federation-session
        // reaper) are deliberately NOT armed here. boot() runs in the MASTER
        // process, where Workerman\Timer::add has no event loop yet and falls
        // back to the pcntl signal scheduler, so the callbacks fire with NO
        // Swoole coroutine context (cid<0). At cid<0 PhlixMySQLConnection::query()
        // BYPASSES its per-connection mutex, so a reaper query lands mid-flight on
        // the shared socket a request coroutine holds a transaction on → 2014 /
        // "There is already an active transaction" → heartbeat/claim/auth 500s.
        // They are armed instead — ONCE, at cid>=0 — from within a running
        // worker's event loop, split by data locality (HB-2.6): the in-memory
        // tunnel reaper + keepalive heartbeat by {@see startInMemoryReapers()} in
        // {@see \Phlix\Hub\Relay\RelayWorker::onWorkerStart()} (which owns the
        // live tunnel registry), and the DB-only reapers by
        // {@see startDbMaintenanceTimers()} on the dedicated maintenance worker.

        // Start the federation WebSocket worker for hub-to-hub connections. This
        // creates a Worker, which MUST happen in the master before runAll().
        // The channel coordinates are the SAME broker Application::boot() starts
        // and the HTTP workers join (single `channel_port` config key, parsed
        // with the same idiom there), so the push dispatcher subscribed in the
        // :8805 worker always sees the commands the HTTP bridges publish.
        try {
            /** @var mixed $appConfig */
            $appConfig = $container->get('app.config');
            /** @var mixed $channelPortRaw */
            $channelPortRaw = is_array($appConfig)
                ? ($appConfig['channel_port'] ?? RelayProxyProtocol::DEFAULT_CHANNEL_PORT)
                : RelayProxyProtocol::DEFAULT_CHANNEL_PORT;
            $channelPort = is_int($channelPortRaw)
                ? $channelPortRaw
                : (int) (is_numeric($channelPortRaw) ? $channelPortRaw : RelayProxyProtocol::DEFAULT_CHANNEL_PORT);

            // R14-15: the listen port is a real config key now (HUB_FEDERATION_PORT
            // via config/server.php), parsed with the same idiom as the channel
            // coordinates above; FederationWorker::DEFAULT_PORT stays the fallback
            // so behavior with the key unset is byte-identical.
            /** @var mixed $federationPortRaw */
            $federationPortRaw = is_array($appConfig)
                ? ($appConfig['federation_port'] ?? FederationWorker::DEFAULT_PORT)
                : FederationWorker::DEFAULT_PORT;
            $federationPort = is_int($federationPortRaw)
                ? $federationPortRaw
                : (int) (is_numeric($federationPortRaw) ? $federationPortRaw : FederationWorker::DEFAULT_PORT);

            // M22 (review hub__secnet M-3): the :8805 listener's TLS trio +
            // fail-closed mandate, read with the same idiom Application::boot()
            // uses for the :8802 relay keys. TLS flag/cert/key default to the
            // constructor's own off values; the mandate's absent-key fallback
            // is TRUE since S-tunnel-003 — the shipped template default is
            // armed, so a config that never carries the key still refuses the
            // plaintext bind. The opt-out (key/env false) says so once per
            // boot on the dated [phlix-hub] TLS-MANDATE-OPT-OUT line.
            /** @var bool $federationTls */
            $federationTls = (bool) (is_array($appConfig) ? ($appConfig['federation_tls'] ?? false) : false);
            /** @var string|null $federationTlsCert */
            $federationTlsCert = is_array($appConfig) ? ($appConfig['federation_tls_cert'] ?? null) : null;
            /** @var string|null $federationTlsKey */
            $federationTlsKey = is_array($appConfig) ? ($appConfig['federation_tls_key'] ?? null) : null;
            /** @var bool $federationRequireTls */
            $federationRequireTls = is_array($appConfig)
                ? FederationPeerManager::federationMandateFromConfig($appConfig)
                : true;

            // Listen host (HUB_FEDERATION_BIND); default 0.0.0.0 = historical literal.
            /** @var mixed $federationBindRaw */
            $federationBindRaw = is_array($appConfig) ? ($appConfig['federation_bind_host'] ?? null) : null;
            $federationBindHost = is_string($federationBindRaw) && $federationBindRaw !== ''
                ? $federationBindRaw
                : '0.0.0.0';

            // :8805 shares the governed trio's pre-upgrade deadline
            // (relay.ws_handshake_timeout_seconds / HUB_RELAY_WS_HANDSHAKE_TIMEOUT_SECONDS).
            /** @var mixed $federationRelayCfg */
            $federationRelayCfg = is_array($appConfig) ? ($appConfig['relay'] ?? []) : [];
            $federationHandshakeTimeout = \Phlix\Hub\Relay\InboundHandshakeGuard::resolveTimeoutSeconds(
                is_array($federationRelayCfg) ? ($federationRelayCfg['ws_handshake_timeout_seconds'] ?? null) : null,
            );

            // S-tunnel-043 (hub-tunnel-033): the :8805 per-listener max-
            // connections cap (federation_max_connections / HUB_FEDERATION_-
            // MAX_CONNECTIONS) + the shared aggregate in-flight byte budget
            // (relay.inflight_byte_budget). Read with the same boundary-parse
            // law as the port dial above: an absent/garbage cap falls back to
            // FederationWorker::DEFAULT_MAX_CONNECTIONS (64 — the tightest of
            // the four, since every accepted connect pays a peers SELECT +
            // HELLO ceremony); the budget falls back to the seam's default
            // and a <= 0 value legitimately DISABLES it (off-switch), so it
            // is passed through as-is once it is an int.
            /** @var mixed $federationMaxConnRaw */
            $federationMaxConnRaw = is_array($appConfig) ? ($appConfig['federation_max_connections'] ?? null) : null;
            $federationMaxConnections = is_int($federationMaxConnRaw) && $federationMaxConnRaw > 0
                ? $federationMaxConnRaw
                : FederationWorker::DEFAULT_MAX_CONNECTIONS;
            /** @var mixed $federationInFlightBudgetRaw */
            $federationInFlightBudgetRaw = is_array($federationRelayCfg)
                ? ($federationRelayCfg['inflight_byte_budget'] ?? null)
                : null;
            $federationInFlightByteBudget = is_int($federationInFlightBudgetRaw)
                ? $federationInFlightBudgetRaw
                : \Phlix\Hub\Relay\InFlightByteBudget::DEFAULT_BUDGET_BYTES;

            $federationWorker = new FederationWorker(
                $container,
                $federationPort,
                1,
                '127.0.0.1',
                $channelPort,
                $federationTls,
                $federationTlsCert,
                $federationTlsKey,
                $federationRequireTls,
                $federationBindHost,
                $federationHandshakeTimeout,
                // S-tunnel-043: named trailing params (per-listener cap + the
                // process-global budget the ctor installs).
                maxConnections: $federationMaxConnections,
                inFlightByteBudget: $federationInFlightByteBudget,
            );
            // R14-01/R16-01: prepend the curated coroutine-hook step to this
            // worker's class-owned onWorkerStart. The wrap itself is master-
            // side composition only — apply() runs at child worker-start, well
            // outside this try, so a delivery failure still escapes loudly.
            CoroutineHooks::wrap($federationWorker->start(), is_array($appConfig) ? $appConfig : []);
        } catch (\Throwable $e) {
            // R14-17: the skip stays (tests and stripped contexts construct this
            // worker without federation's deps), but it is no longer silent — an
            // operator who expects :8805 and gets nothing previously had zero
            // evidence of why. error_log writes to stderr under the daemon, which
            // is where Workerman's own output goes.
            // M22 note: the require_tls plaintext refusal (FederationWorker::
            // start() → RuntimeException) also exits through here — the mandate
            // holds as fail-closed (no cleartext listener is ever bound; the
            // refusal text itself names the skip), while the hub keeps serving
            // its other surfaces, the boot() law federation may never take the
            // hub down. The logged line carries the full actionable refusal.
            error_log('[phlix-hub] Federation worker skipped: ' . $e->getMessage());
        }

        // Metrics flush timer: deliberately NOT armed here. boot() runs in the
        // MASTER process (pre-fork), so a flush timer + collector resolved here
        // would drain a different registry instance than the per-worker request
        // and connection hooks populate. Each producing worker instead resolves
        // its own collector AND arms its own flush timer inside onWorkerStart
        // (see Application::run()'s HTTP worker and RelayWorker::onWorkerStart()).

        // The leaf→master federation link is deliberately NOT bootstrapped
        // here either (2026-10-05 lane). The master has no event loop
        // (Worker::$globalEvent is children-only), so a pre-fork
        // connectToMaster() either died at AsyncTcpConnection::connect()
        // while parking an untickable pcntl-table chain in the master —
        // poisoning every child's reconnectScheduled latch through the fork —
        // or (wss peers, before the https→ws+transport=ssl mapping shipped in
        // FederationPeerManager::buildMasterDialPlan()) threw from the
        // connection constructor into this method's swallow with no chain and
        // no log at all. The dial now
        // boots from FederationWorker::onWorkerStart() — a count=1 child with
        // a real loop — see
        // {@see \Phlix\Hub\Federation\FederationPeerManager::bootstrapFromWorker()}.
    }

    /**
     * Arm the hub's IN-MEMORY periodic reapers from WITHIN the RELAY worker's
     * event loop.
     *
     * These tasks operate on state that lives ONLY in the relay-worker process
     * (:8802): the live {@see TunnelManager} registry of {@see Tunnel} objects
     * and the per-session byte/last-frame accumulators inside
     * {@see \Phlix\Hub\Hub\RelaySessionManager}. They therefore MUST be armed
     * here — {@see \Phlix\Hub\Relay\RelayWorker::onWorkerStart()} — and NOT on
     * the dedicated maintenance worker, whose separate fork owns an EMPTY
     * TunnelManager + empty accumulators. (HB-2.6 originally moved ALL reapers to
     * the maintenance worker, which silently broke HB-0.1's idle/half-open
     * tunnel reaping and the tunnel keepalive heartbeat + byte/last-frame
     * persistence, because those scan the live registry that the maintenance
     * fork does not have — this method restores them to the owning process.)
     *
     * Armed from within the running worker's loop so {@see \Workerman\Timer::add()}
     * takes the Swoole event-loop path and callbacks fire inside a coroutine
     * (cid>=0), keeping DB writes serialised behind
     * {@see \Phlix\Hub\Common\Database\PhlixMySQLConnection}'s per-connection
     * mutex (the 2026-06/07 "already active transaction" incident — never arm in
     * the master {@see boot()} at cid<0).
     *
     * Call this ONCE: the relay worker is count=1 (so each timer runs once
     * hub-wide) and it owns the {@see TunnelManager} both timers scan.
     *
     * The DB-only reapers/pruners are armed separately on the maintenance worker
     * by {@see startDbMaintenanceTimers()}.
     *
     * Each timer is armed independently and guarded, so one unavailable service
     * never blocks the others — and the heartbeat sweep's BODY is guarded too,
     * per tunnel, via {@see tickTunnelHeartbeats()} (same catches-reports-returns
     * law as {@see IdleReaper}'s own tick).
     *
     * @param ContainerInterface $container Relay-worker-local PSR-11 container.
     *
     * @return void
     */
    public static function startInMemoryReapers(ContainerInterface $container): void
    {
        $logger = LoggerFactory::get(LogChannels::RELAY);

        // Idle-tunnel reaper (HB-0.1): closes tunnels idle past the stale window
        // and flushes the in-memory byte/last-frame accumulators. Scans the live
        // TunnelManager registry — relay-worker-resident.
        try {
            /** @var mixed $idleReaper */
            $idleReaper = $container->get(IdleReaper::class);
            if ($idleReaper instanceof IdleReaper) {
                $idleReaper->start();
            }
        } catch (\Throwable $e) {
            $logger->error('Maintenance: failed to start IdleReaper timer', ['error' => $e->getMessage()]);
        }

        // Tunnel keepalive heartbeat: ping every active tunnel every 30s so the
        // server receives an inbound hub frame well within its stale window (X9).
        // Iterates the live registry — relay-worker-resident.
        try {
            /** @var mixed $tunnelManager */
            $tunnelManager = $container->get(TunnelManager::class);
            if ($tunnelManager instanceof TunnelManager) {
                Timer::add(
                    30,
                    static function () use ($tunnelManager, $logger): void {
                        self::tickTunnelHeartbeats($tunnelManager->allTunnels(), $logger);
                    },
                );
            }
        } catch (\Throwable $e) {
            $logger->error('Maintenance: failed to start tunnel-heartbeat timer', ['error' => $e->getMessage()]);
        }
    }

    /**
     * One :8802 tunnel-keepalive sweep: ping every live tunnel (X9).
     *
     * The try/catch is PER TUNNEL and sits INSIDE the sweep on purpose: the
     * {@see IdleReaper} law (a timer callback catches, reports and returns)
     * applies to the timer BODY as well as to its arming — one tunnel whose
     * send throws (dead socket, half-closed handle, framer fault) must never
     * abort the callback and starve the sibling tunnels' keepalives that
     * share this tick, nor surface an uncaught error into the event loop.
     *
     * Extracted from the {@see startInMemoryReapers()} closure so the guard
     * is unit-testable without a running event loop.
     *
     * @param iterable<TunnelInterface> $tunnels Live-registry view from {@see TunnelManagerInterface::allTunnels()}.
     * @param StructuredLogger          $logger  Relay channel the sweep reports on.
     *
     * @return int Count of tunnels pinged successfully (telemetry/tests).
     */
    public static function tickTunnelHeartbeats(iterable $tunnels, StructuredLogger $logger): int
    {
        $pinged = 0;

        foreach ($tunnels as $tunnel) {
            try {
                $tunnel->sendHeartbeat();
                $pinged++;
            } catch (\Throwable $e) {
                $logger->error('Maintenance: tunnel-heartbeat tick failed for one tunnel', [
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $pinged;
    }

    /**
     * Arm the hub's DB-ONLY periodic reapers/pruners from WITHIN the dedicated
     * maintenance worker's event loop.
     *
     * These tasks are entirely database-backed and do NOT depend on the live
     * tunnel registry or the in-memory accumulators, so they run correctly on
     * the maintenance worker's own DB connection — the whole point of HB-2.6 is
     * to keep this DB latency off the relay worker's frame-processing loop
     * (H-A3/H-A4/H-D5). The in-memory reapers that DO need the live registry are
     * armed on the relay worker by {@see startInMemoryReapers()}.
     *
     * Armed from within the maintenance worker's loop (cid>=0), same coroutine /
     * per-connection-mutex rationale as {@see startInMemoryReapers()}.
     *
     * Each timer is armed independently and guarded, so one unavailable service
     * never blocks the others.
     *
     * @param ContainerInterface $container Maintenance-worker-local PSR-11 container.
     *
     * @return void
     */
    public static function startDbMaintenanceTimers(ContainerInterface $container): void
    {
        $logger = LoggerFactory::get(LogChannels::RELAY);

        // S312 — the maintenance worker's cross-process liveness record.
        //
        // `arm()` writes it once, here, BEFORE any sweep is due, so /health has
        // something to read during the first interval instead of reporting a
        // missing worker. It continues an existing lineage when the record on
        // disk is still fresh, which is what stops a re-forking worker from
        // handing itself a new startup grace every minute.
        $heartbeat = null;
        try {
            /** @var mixed $resolved */
            $resolved = $container->get(MaintenanceHeartbeat::class);
            if ($resolved instanceof MaintenanceHeartbeat) {
                $heartbeat = $resolved;
                $heartbeat->arm();
            }
        } catch (\Throwable $e) {
            $logger->error(
                'Maintenance: failed to arm the maintenance heartbeat',
                ['error' => $e->getMessage()],
            );
        }

        // Each sweep reports its own outcome. The record advances ONLY from
        // inside a completed sweep — see MaintenanceHeartbeat's docblock for why
        // a heartbeat on a timer of its own would be an uninformative green.
        $reporter = static function (string $task) use ($heartbeat): ?\Closure {
            if ($heartbeat === null) {
                return null;
            }

            return static function (?\Throwable $error) use ($heartbeat, $task): void {
                $heartbeat->recordSweep($task, $error);
            };
        };

        // Idle-reaper DB-maintenance sweep: stale-session reap + heartbeat/token
        // prune (HB-4.2/HB-4.3). DB-only — no tunnel-registry access.
        try {
            /** @var mixed $idleReaper */
            $idleReaper = $container->get(IdleReaper::class);
            if ($idleReaper instanceof IdleReaper) {
                $idleReaper->startDbMaintenance($reporter('idle_reaper_db'));
            }
        } catch (\Throwable $e) {
            $logger->error(
                'Maintenance: failed to start IdleReaper DB-maintenance timer',
                ['error' => $e->getMessage()],
            );
        }

        // Server offline-reaper + heartbeat-retention sweep (B2 + P2 on one timer).
        try {
            /** @var mixed $serverReaper */
            $serverReaper = $container->get(ServerReaper::class);
            if ($serverReaper instanceof ServerReaper) {
                $serverReaper->start($reporter('server_reaper'));
            }
        } catch (\Throwable $e) {
            $logger->error('Maintenance: failed to start ServerReaper timer', ['error' => $e->getMessage()]);
        }

        // Federation session reaper: drop federation sessions with no heartbeat
        // for 60s, swept every 60s.
        //
        // ⚠ S312: the try/catch INSIDE the callback is not decoration. Until
        // S312 this closure called `reapDeadSessions(60)` bare, and with no
        // reachable database the PDOException it threw escaped into the event
        // loop, where Workerman's `Worker::run()` error handler turned it into
        // `Worker::stopAll(250, $e)` and killed the entire maintenance worker.
        // The outer try/catch below only guards the ARMING; it has never been
        // able to see a tick.
        try {
            /** @var mixed $federationSessionMgr */
            $federationSessionMgr = $container->get(FederationSessionManager::class);
            if ($federationSessionMgr instanceof FederationSessionManager) {
                $onSweep = $reporter('federation_session_reaper');
                Timer::add(
                    60,
                    static function () use ($federationSessionMgr, $onSweep, $logger): void {
                        self::runGuardedSweep(
                            'federation-session reaper',
                            static function () use ($federationSessionMgr): void {
                                $federationSessionMgr->reapDeadSessions(60);
                            },
                            $onSweep,
                            $logger,
                        );
                    },
                );
            }
        } catch (\Throwable $e) {
            $logger->error(
                'Maintenance: failed to start federation-session reaper timer',
                ['error' => $e->getMessage()],
            );
        }

        // Login-rate-limit expired-row sweep (S-hub-edge-14): reclaim stale
        // login_rate_limit rows OFF the auth hot path. The sweep DELETE is
        // table-wide, so this one timer reclaims the rows of every DB-backed
        // surface sharing the table (login/MCP/signup); the LOGIN profile
        // instance is only the door in. Same S312 law as every arm above: the
        // tick is guarded INSIDE the callback (runGuardedSweep), and the outer
        // try/catch only guards the arming.
        try {
            /** @var mixed $loginLimiter */
            $loginLimiter = $container->get(RateLimitProfiles::LOGIN);
            if ($loginLimiter instanceof DbRateLimiter) {
                $onSweep = $reporter('rate_limit_sweep');
                Timer::add(
                    DbRateLimiter::DEFAULT_SWEEP_INTERVAL_SECONDS,
                    static function () use ($loginLimiter, $onSweep, $logger): void {
                        self::runGuardedSweep(
                            'login-rate-limit expired-row',
                            static function () use ($loginLimiter): void {
                                $loginLimiter->sweepExpired();
                            },
                            $onSweep,
                            $logger,
                        );
                    },
                );
            }
        } catch (\Throwable $e) {
            $logger->error(
                'Maintenance: failed to start login-rate-limit sweep timer',
                ['error' => $e->getMessage()],
            );
        }

        // S-tunnel-029 (findings hub-tunnel-045 + hub-tunnel-046): the NIGHTLY
        // retention sweep over the two soft-delete-only sharing tables.
        //
        // `invite_links` and `library_shares` stamp a terminal state
        // (`revoked_at` / a lapsed `expires_at`) and keep the row forever —
        // for shares that retention is deliberate (migration 064's permanent
        // server-scoped UNIQUE tuple is what the re-grant path reactivates),
        // but neither table had an exit, so both grew one dead row per revoke
        // and migration 066's `idx_invite_revoked_at` was an index with no
        // reader. These two prunes are that reader.
        //
        // ⚠ WHY A 60-SECOND TICK WITH A DUE GATE, AND NOT `Timer::add(86400, …)`.
        // The estate measured this exact shape and wrote the law down twice:
        // see IdleReaper::reapDbMaintenance()'s S62/S286 notes and
        // tests/Integration/OAuth/OAuthPruneTimerTest.php — a daily timer armed
        // at boot fires its FIRST tick a day later, so on a hub restarted more
        // often than once a day (deploy, update, reboot) it fires NEVER, and the
        // tables it was meant to bound grow exactly as if the timer had not been
        // written. So the arm rides the maintenance worker's 60-second cadence
        // and {@see runRetentionSweepIfDue()} decides when a pass is actually
        // due: the first tick after every boot prunes (structural boot catch-up,
        // no gap to miss), and afterwards at most one pass per
        // NIGHTLY_RETENTION_SWEEP_SECONDS.
        //
        // One timer for BOTH tables, not two: they share one grace dial
        // (`sharing_retention_grace_days`) and one retention law, and a
        // half-swept night — invites retired while revoked grants pile up — is
        // the worst of both. Each pass is batch-bounded (1000 rows per table)
        // and idempotent, so a backlog converges over successive nights.
        //
        // The two handlers are resolved INDEPENDENTLY, each under its own
        // guard, so one unavailable service cannot hide the other from the
        // recording wiring test — but the timer arms only when BOTH landed
        // (the pairing above is the contract).
        //
        // ⚠ Same S312 law as every arm above: the tick is guarded INSIDE the
        // callback (runGuardedSweep) — the outer try/catch only guards the
        // arming, and an uncaught PDOException in a callback is
        // `Worker::stopAll(250, $e)`, i.e. the maintenance worker killed once
        // per interval, silently.
        $retentionInvites = null;
        try {
            /** @var mixed $resolvedInvites */
            $resolvedInvites = $container->get(InviteLinkHandler::class);
            if ($resolvedInvites instanceof InviteLinkHandler) {
                $retentionInvites = $resolvedInvites;
            }
        } catch (\Throwable $e) {
            $logger->error(
                'Maintenance: failed to resolve InviteLinkHandler for the retention sweep',
                ['error' => $e->getMessage()],
            );
        }

        $retentionShares = null;
        try {
            /** @var mixed $resolvedShares */
            $resolvedShares = $container->get(LibrarySharingHandler::class);
            if ($resolvedShares instanceof LibrarySharingHandler) {
                $retentionShares = $resolvedShares;
            }
        } catch (\Throwable $e) {
            $logger->error(
                'Maintenance: failed to resolve LibrarySharingHandler for the retention sweep',
                ['error' => $e->getMessage()],
            );
        }

        if ($retentionInvites !== null && $retentionShares !== null) {
            try {
                $onRetentionSweep = $reporter('invite_share_retention');
                // The by-reference cell IS the nightly gate: it lives in this
                // count=1 worker's closure, so it needs no process-global
                // static and no test-only reset seam.
                $lastRetentionSweepAt = null;
                Timer::add(
                    self::NIGHTLY_RETENTION_SWEEP_TICK_SECONDS,
                    static function () use (
                        &$lastRetentionSweepAt,
                        $retentionInvites,
                        $retentionShares,
                        $onRetentionSweep,
                        $logger,
                    ): void {
                        self::runRetentionSweepIfDue(
                            $lastRetentionSweepAt,
                            $retentionInvites,
                            $retentionShares,
                            $onRetentionSweep,
                            $logger,
                        );
                    },
                );
            } catch (\Throwable $e) {
                $logger->error(
                    'Maintenance: failed to start invite/share retention sweep timer',
                    ['error' => $e->getMessage()],
                );
            }
        }

        // Core update check (S75, reshaped by S308): a 60-second DUE-GATED
        // sweep of the remote VERSION marker. `start()` performs NO fetch — it
        // arms a timer and returns.
        //
        // ⚠ S308: it used to run one check synchronously here, on the boot
        // path. Measured in a container with no route out, the Swoole-hooked
        // DNS resolution never returned, so this method BLOCKED at this line:
        // `Updates: core update check worker started` was never logged, the
        // poll timer was never armed, and an onWorkerStart coroutine was parked
        // for the life of the process. Nothing armed after this point would
        // have run at all. Do not reintroduce network I/O into a timer-arming
        // path.
        //
        // It belongs on THIS worker (count=1, its own DB connection, its own
        // event loop) rather than the HTTP workers: the poll is once-hub-wide,
        // it writes hub_settings rows, and it must never share a tick with a
        // request. It is DB+HTTP only — no tunnel-registry access — so the
        // maintenance fork's empty TunnelManager is irrelevant to it.
        try {
            /** @var mixed $updateWorker */
            $updateWorker = $container->get(CoreUpdateCheckWorker::class);
            if ($updateWorker instanceof CoreUpdateCheckWorker) {
                $updateWorker->start();
            }
        } catch (\Throwable $e) {
            $logger->error(
                'Maintenance: failed to start core update check timer',
                ['error' => $e->getMessage()],
            );
        }
    }

    /**
     * Run the nightly invite/share retention sweep IF (and only if) one is due.
     *
     * ## Why the gate is a named method taking its stamp by reference
     *
     * The tick that calls this fires every
     * {@see self::NIGHTLY_RETENTION_SWEEP_TICK_SECONDS} seconds (the law behind
     * that cadence is in {@see self::startDbMaintenanceTimers()} and in
     * {@see IdleReaper::reapDbMaintenance()}), so the sweep needs a place to
     * decide "nightly" from "every minute". A `Timer::add()` callback cannot be
     * reached by a unit test, so a gate written inline would be pinned by
     * nothing but a container run — the same S312 reasoning that put
     * {@see self::runGuardedSweep()} outside its closures. Written here, both
     * halves of the contract are callable directly: the first tick after boot
     * must sweep, and a tick immediately after a sweep must not.
     *
     * The stamp is a by-reference cell owned by the arming closure. It lives in
     * ONE worker's closure, which is exactly the scope the cadence needs (the
     * sweep is armed on the count=1 maintenance worker), so there is no
     * process-global static to leak between tests and no test-only reset seam
     * to keep honest.
     *
     * ⚠ The stamp records the ATTEMPT, taken before the work runs, not its
     * success. A failed sweep is retried on the next night, not retried every
     * minute for the rest of the process: an unguarded retry loop against a
     * database that is refusing writes is how a maintenance worker becomes the
     * outage. The failure is not silent either — {@see self::runGuardedSweep()}
     * logs it and reports it to the liveness closure, so `/health` sees the red
     * tick while the gate keeps the retry cadence nightly.
     *
     * @param int|null                 $lastSweepAt By-reference stamp of the last
     *                                              attempt; null until the first
     *                                              pass after this boot.
     * @param-out                      int          $lastSweepAt Every path leaves
     *                                              an int: null is the INPUT-only
     *                                              "never attempted since boot"
     *                                              state, and a pass (due or not)
     *                                              stamps or keeps an int.
     * @param InviteLinkHandler        $invites     Resolved invite handler.
     * @param LibrarySharingHandler    $shares      Resolved share handler.
     * @param (\Closure(?\Throwable): void)|null $onSweep Liveness reporter, or null.
     * @param StructuredLogger         $logger      Where a failure is logged.
     *
     * @return bool True when a sweep pass ran (whether or not it succeeded).
     */
    public static function runRetentionSweepIfDue(
        ?int &$lastSweepAt,
        InviteLinkHandler $invites,
        LibrarySharingHandler $shares,
        ?\Closure $onSweep,
        StructuredLogger $logger,
    ): bool {
        if ($lastSweepAt !== null && time() - $lastSweepAt < self::NIGHTLY_RETENTION_SWEEP_SECONDS) {
            return false;
        }

        $lastSweepAt = time();

        self::runGuardedSweep(
            'invite/share retention',
            static function () use ($invites, $shares): void {
                $invites->pruneRetiredLinks();
                $shares->pruneRetiredShares();
            },
            $onSweep,
            $logger,
        );

        return true;
    }

    /**
     * Run one maintenance sweep so that NOTHING escapes to the event loop, and
     * report its outcome to the worker's liveness record.
     *
     * ## Why this is a named method and not three lines inside the closure
     *
     * ⚠ S312. A `try`/`catch` written inline in a `Timer::add()` closure is
     * reachable only by arming a real Workerman timer, which a unit test cannot
     * do, so the guard on the federation sweep — one of the three measured
     * throwers — would be pinned by nothing but the container run. Named here,
     * it is callable directly, and a mutation that deletes the `catch` is
     * killed by {@see \Phlix\Hub\Tests\Unit\MaintenanceSweepGuardTest}.
     *
     * The two reapers guard themselves (`IdleReaper::runDbMaintenanceGuarded()`,
     * `ServerReaper::runTickGuarded()`) because each owns its own log channel;
     * this is for sweeps armed from the provider.
     *
     * @param string                             $task    Human-readable sweep name, for the log line.
     * @param callable():void                    $work    The sweep.
     * @param (\Closure(?\Throwable): void)|null $onSweep Liveness reporter, or null.
     * @param StructuredLogger                   $logger  Where a failure is logged.
     *
     * @return void
     */
    public static function runGuardedSweep(
        string $task,
        callable $work,
        ?\Closure $onSweep,
        StructuredLogger $logger,
    ): void {
        $failure = null;

        try {
            $work();
        } catch (\Throwable $e) {
            $failure = $e;
            $logger->error('Maintenance: ' . $task . ' sweep failed', [
                'error' => $e->getMessage(),
                'exception' => $e::class,
            ]);
        }

        if ($onSweep !== null) {
            $onSweep($failure);
        }
    }
}
