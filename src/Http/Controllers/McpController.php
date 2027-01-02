<?php

/**
 * Phlix hub component: Controllers.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Http\Controllers;

use JsonException;
use Phlix\Hub\Auth\RateLimitException;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Common\RateLimit\RateLimiterInterface;
use Phlix\Hub\Http\ControllerErrorFrames;
use Phlix\Hub\Http\ControllerRequests;
use Phlix\Hub\Http\Request;
use Phlix\Hub\Http\Response;
use Phlix\Hub\Mcp\JsonRpc;
use Phlix\Hub\Mcp\McpInvalidArgumentsException;
use Phlix\Hub\Mcp\McpProtocol;
use Phlix\Hub\Mcp\McpRequestValidator;
use Phlix\Hub\Mcp\McpSseConcurrencyGauge;
use Phlix\Hub\Mcp\McpSseStream;
use Phlix\Hub\Mcp\McpToken;
use Phlix\Hub\Mcp\McpTokenService;
use Phlix\Hub\Mcp\McpToolContext;
use Phlix\Hub\Mcp\McpToolRegistry;
use Phlix\Hub\Version;
use Phlix\Shared\Support\Json;
use Workerman\Connection\TcpConnection;

use function array_is_list;
use function array_key_exists;
use function explode;
use function is_array;
use function is_int;
use function is_string;
use function strlen;
use function strtolower;
use function trim;

/**
 * `POST /mcp` + `GET /mcp` — the hub's Model Context Protocol endpoint (S62/S63).
 *
 * An MCP Streamable HTTP endpoint served by the EXISTING `:8800` HTTP worker
 * (not a sidecar, not a new port), authenticated with a personal access token
 * minted by {@see McpTokenController}. `POST` carries client→server JSON-RPC;
 * `GET` opens the server→client SSE channel ({@see McpSseStream}, S63).
 *
 * ## Why this route is registered with NO middleware
 *
 * `AuthMiddleware` authenticates a hub USER SESSION — an HS256 access JWT
 * carried as a bearer token, or (since CP-011) the same JWT in the HttpOnly
 * session cookie, with the CP-012 Origin guard on that lineage. An MCP client has neither; it has a PAT. So this
 * controller authenticates itself, exactly as `RelayController`,
 * `ClientMountController` and `SubdomainController` already do for their own
 * (Ed25519 enrollment) credential. `ApplicationRouteCompositionTest` pins the
 * ungated set, so the absence of a gate here is declared, not accidental.
 *
 * The credential is accepted ONLY from the `Authorization: Bearer` header. There
 * is deliberately no `?token=` query fallback: Workerman never populates `$_GET`
 * (S237 removed the last query-string credential in this repository), query
 * strings land in access logs, and an MCP client can always set a header.
 *
 * ## Ordering, and why it is this ordering
 *
 *  1. **Extract the bearer token.** Absent ⇒ 401 with `WWW-Authenticate`, and no
 *     limiter bucket is minted — an unauthenticated flood must not be able to
 *     fill the rate-limit table (the same reasoning as
 *     {@see ServerProxyController::proxy()}'s cheap-401-before-limiter note).
 *  2. **Rate-limit exactly the way login does.** `peek()` first and throw if the
 *     window is already spent; `hit()` only on a FAILED validation;
 *     `reset()` on success. That is
 *     {@see \Phlix\Hub\Auth\AuthManager}'s login flow verbatim, on the shared
 *     DB-backed limiter, because brute-forcing a PAT is the same threat as
 *     brute-forcing a password and deserves the same globally-counted budget —
 *     not a second, weaker, per-worker mechanism invented here.
 *  3. **Validate the PAT** ⇒ {@see McpToken}. Failure ⇒ 401.
 *  4. **Build the {@see McpToolContext} once**, from the validated token.
 *  5. **Only then** parse the JSON-RPC envelope and dispatch.
 *
 * Step 4 before step 5 is the structural half of this step's acceptance
 * criterion: the identity a tool runs as is fixed from the token BEFORE any
 * caller-controlled JSON is looked at, so nothing in the envelope can influence
 * it. The context exposes no way to change it afterwards.
 *
 * ## Protocol version: two checks that are not the same check (S63)
 *
 *  - `initialize.params.protocolVersion` is NEGOTIATED
 *    ({@see McpProtocol::negotiate()}): the revision is echoed when supported
 *    and otherwise downgraded to {@see McpProtocol::LATEST}, which is what the
 *    lifecycle spec asks for. A mismatch here is not an error.
 *  - the `MCP-Protocol-Version` HTTP HEADER on later requests is VERIFIED, not
 *    negotiated ({@see protocolVersionRefusal()}): it asserts a revision already
 *    agreed, so an unsupported value is a `400`. Downgrading it silently would
 *    be re-negotiating behind the client's back mid-session.
 *
 * ## What is still deliberately NOT here
 *
 * Batch requests (rejected by name — MCP removed batching in its 2025-06-18
 * revision), MCP SESSIONS (`Mcp-Session-Id`: the hub keeps no per-session state,
 * so minting an id would promise resumability it does not have), resumable
 * streams (`Last-Event-ID`), and the full OAuth authorization server (S92 builds
 * it; PAT auth is adopted onto it later).
 *
 * @package Phlix\Hub\Http\Controllers
 * @since   S62 (MCP core route/dispatcher/tools + PAT auth)
 */
final class McpController
{
    /**
     * The newest MCP protocol revision this build implements.
     *
     * Kept as an alias of {@see McpProtocol::LATEST} rather than a second
     * literal: S63 moved the revision set into {@see McpProtocol} and two
     * copies of a version string is how a negotiator ends up disagreeing with
     * the thing it negotiates for.
     */
    public const string PROTOCOL_VERSION = McpProtocol::LATEST;

    /**
     * The HTTP header carrying the already-negotiated revision on every request
     * after `initialize` (MCP 2025-06-18 transport section).
     */
    private const string PROTOCOL_VERSION_HEADER = 'MCP-Protocol-Version';

    /** Limiter bucket key prefix. Mirrors `auth:login:<ip>`. */
    private const string RATE_LIMIT_KEY_PREFIX = 'mcp:auth:';

    /**
     * Largest JSON-RPC body accepted, in bytes.
     *
     * A tool call is a handful of short arguments; anything approaching this is
     * not a legitimate MCP request. Bounded here rather than left to the worker
     * so a large body is refused before it is parsed.
     */
    private const int MAX_BODY_BYTES = 262144;

    /**
     * S-identity-017 (finding hub-identity-020): hub-private audit reason for
     * an over-nested request body — nesting beyond the shared inbound-depth
     * ceiling ({@see Json::MAX_INBOUND_DEPTH}). The JSON-RPC error CODE stays
     * the already-registered {@see JsonRpc::PARSE_ERROR}; what was silent is
     * now logged under this named reason, so a depth refusal is tellable apart
     * from an honest typo in the log. Promoting it to a shared enum case is
     * owner-gated (precedent: identity-015's `refresh_legacy_sid_missing`
     * stayed a hub-side private const), so it lives here.
     */
    private const string REFUSAL_REASON_OVER_NESTED_BODY = 'mcp_body_over_nested';

    /**
     * @param McpTokenService       $tokens      Validates the presented PAT.
     * @param McpToolRegistry       $registry    The tool catalogue + invoker.
     * @param ServerProxyController $proxy       Production relay proxy; the ONLY
     *        route a tool has to a media server, and the holder of the ownership
     *        and browse-scope gates this endpoint relies on.
     * @param ServerListController  $serverList  Production server-list controller.
     * @param RateLimiterInterface  $rateLimiter The `rate_limiter.mcp` profile
     *        (shared DB-backed, like login).
     * @param StructuredLogger      $logger      Auth channel logger.
     * @param McpSseStream          $sse         The `GET /mcp` SSE transport
     *        (S63). One shared instance: it holds no per-stream state.
     * @param McpSseConcurrencyGauge $sseGauge  Per-token live-stream gauge
     *        (S-identity-008). One shared instance for the same reason as
     *        `$sse` — the controller itself is constructed ONCE per worker
     *        (`Application::boot()` memoises `resolveMcpController()`), so the
     *        gauge's counts span every stream this worker admits.
     */
    public function __construct(
        private readonly McpTokenService $tokens,
        private readonly McpToolRegistry $registry,
        private readonly ServerProxyController $proxy,
        private readonly ServerListController $serverList,
        private readonly RateLimiterInterface $rateLimiter,
        private readonly StructuredLogger $logger,
        private readonly McpSseStream $sse,
        private readonly McpSseConcurrencyGauge $sseGauge,
    ) {
    }

    /**
     * `POST /mcp`.
     *
     * @param Request               $request The inbound HTTP request.
     * @param array<string, string> $params  Unused; the route has no parameters.
     *
     * @return Response A JSON-RPC response, a 400/401, or a 202 for a notification.
     *
     * @throws RateLimitException When the client IP has spent its PAT-auth budget.
     */
    public function handle(Request $request, array $params = []): Response
    {
        $token = $this->authenticate($request);
        if ($token instanceof Response) {
            return $token;
        }

        $refusal = $this->protocolVersionRefusal($request);
        if ($refusal !== null) {
            return $refusal;
        }

        // S-edge-014: the TRUSTED client IP, not the raw TCP peer. The hub is
        // fronted by HAProxy over loopback, so `$request->remoteIp` here IS the
        // front end (127.0.0.1). McpToolContext stamps the IP it is handed onto
        // every sub-request it mints as that request's peer, and the proxy leg
        // then resolves it into the forwarded `X-Forwarded-For` — so carrying
        // the raw peer made every MCP tool call reach the media server wearing
        // the front-end's address, poisoning the server-side audit and
        // rate-limit identity the proxy's own S-hub-edge-07 law exists to keep
        // truthful. The raw peer still does its job: it is the address
        // getTrustedClientIp() reasons about to decide trust — it just no
        // longer travels on as the client identity.
        $context = new McpToolContext(
            $token,
            $this->proxy,
            $this->serverList,
            $request->getTrustedClientIp(),
        );

        return $this->dispatchJsonRpc($request, $context);
    }

    /**
     * `GET /mcp` — open the server→client SSE stream (S63).
     *
     * Authenticated and rate-limited by exactly the same {@see authenticate()}
     * as `POST`, so a PAT is as necessary to open a stream as it is to call a
     * tool, and a token guesser gets one shared budget across both verbs rather
     * than a second, fresh one on the verb nobody thought about.
     *
     * `Accept: text/event-stream` is REQUIRED: the MCP transport says the client
     * must send it, and answering `text/event-stream` to a client that asked for
     * JSON would hand a browser or a curl script an unterminated response it
     * will sit on until it times out. A `406` names the problem in one round
     * trip. (This is why a bare `curl http://…/mcp` — which sends a wildcard
     * `Accept` — is refused: pass `-H 'Accept: text/event-stream'`.)
     *
     * ## Concurrency admission (S-identity-008, finding hub-identity-008)
     *
     * AFTER auth, protocol and `Accept` are settled and BEFORE the head is
     * written, the per-token gauge gets its vote. The order is the whole point:
     * a refusal below is a plain buffered JSON frame, which is only writable
     * while no byte of the stream head has gone out — once
     * {@see McpSseStream::open()} has written the 200 there is no status left
     * to answer with, only a socket to reset. So the cap is enforced at
     * admission, never after it.
     *
     * The over-cap answer is `503` + `Retry-After`, not `429`: this is not the
     * auth budget (that is the shared `mcp:auth:<ip>` limiter, and it still
     * 429s), it is capacity — and the recovery is genuinely bounded, because
     * every live stream this worker admitted carries the {@see McpSseStream}
     * lifetime ceiling. `Retry-After` therefore ships that ceiling verbatim: it
     * is the latest moment a slot MUST free, whatever the clients do. The code
     * is the registered `stream.limit` (the hub's concurrent-stream-cap
     * vocabulary; {@see ServerProxyController} answers the same concept for
     * relay streams) — a new machine code would mean a `@phlix/contracts`
     * registry change, which is owner-gated, not a fix-lane dial.
     *
     * Revocation law (finding phlix-hub-identity-020): the token validated
     * here authorizes OPENING the stream only. A PAT revoked afterwards keeps
     * its live socket until {@see McpSseStream::DEFAULT_MAX_SECONDS} — safe
     * because the stream is comment-only, so that revoked window discloses
     * nothing, while `POST /mcp` 401s on the next call regardless. Any future
     * server-initiated payload on this channel must re-check revocation per
     * write; the law and its test pins live on {@see McpSseStream}'s class
     * docblock.
     *
     * @param Request               $request The inbound HTTP request.
     * @param array<string, string> $params  Unused; the route has no parameters.
     *
     * @return Response A streaming response, or a 400/401/406/503.
     *
     * @throws RateLimitException When the client IP has spent its PAT-auth budget.
     */
    public function stream(Request $request, array $params = []): Response
    {
        $token = $this->authenticate($request);
        if ($token instanceof Response) {
            return $token;
        }

        $refusal = $this->protocolVersionRefusal($request);
        if ($refusal !== null) {
            return $refusal;
        }

        if (!self::acceptsEventStream($request->getHeader('Accept'))) {
            return (new Response())->error(406, 'mcp.sse_not_acceptable', 'Not Acceptable', [
                'message' => 'GET /mcp opens a Server-Sent Events stream. Send '
                    . 'Accept: text/event-stream, or use POST /mcp for JSON-RPC.',
            ]);
        }

        // S-identity-008: concurrency admission, BEFORE the head. `tryAdmit()`
        // reserves on success, so a refusal below never counted and an
        // admission below always owns exactly one release.
        if (!$this->sseGauge->tryAdmit($token->id)) {
            $this->logger->info('MCP: refused SSE stream — per-token concurrency cap reached', [
                'token_id' => $token->id,
                'live_streams' => $this->sseGauge->liveStreams($token->id),
                'max_streams' => $this->sseGauge->maxStreamsPerToken(),
            ]);

            // `Retry-After` is set BEFORE the encode so it precedes the JSON
            // defaults in the wire header order — the same ordering law the
            // canonical 429 frame pins (EnvelopeWireCorpusTest).
            return (new Response())
                ->header('Retry-After', (string) $this->sse->maxSeconds())
                ->error(503, 'stream.limit', 'Too many live MCP event streams for this token', [
                    'message' => 'This token already holds the maximum number of open '
                        . 'GET /mcp streams (' . $this->sseGauge->maxStreamsPerToken() . '). '
                        . 'Close a stream, or wait for one to reach its lifetime ceiling.',
                ]);
        }

        $sse = $this->sse;
        // The once-guarded release rides DOWN with the connection: every
        // teardown path in McpSseStream (hang-up, failed write, ceiling,
        // fail-closed refusal) calls it, and the guard makes the finish+onClose
        // pair that can both run for one stream decrement exactly once. It is
        // handed out here — after admission — so a refused request can never
        // release a slot it never took.
        $release = $this->sseGauge->releaseOnce($token->id);

        return (new Response())->status(200)->stream(
            static function (TcpConnection $connection) use ($sse, $release): void {
                $sse->open($connection, $release);
            },
        );
    }

    /**
     * Whether an `Accept` header asks for an event stream.
     *
     * Two rules, both deliberate:
     *
     *  - A wildcard is NOT acceptance. `*` + `/` + `*` is what every generic
     *    HTTP client sends by default, so honouring it would open a never-ending
     *    stream to callers that have no SSE parser — a hung client rather than
     *    an error, which is far harder to diagnose.
     *  - The comparison is on the parsed MEDIA TYPE, never `str_contains` over
     *    the raw header. `text/event-streamX` contains `text/event-stream` as a
     *    substring, so a substring test accepts a media type nobody defined —
     *    the same over-match that has bitten pattern assertions elsewhere in
     *    this repository. Parameters (`;q=0.9`) are stripped, the list is split
     *    on commas, and each entry is compared for equality.
     */
    private static function acceptsEventStream(?string $accept): bool
    {
        if ($accept === null) {
            return false;
        }

        foreach (explode(',', strtolower($accept)) as $entry) {
            $mediaType = trim(explode(';', $entry, 2)[0]);
            if ($mediaType === 'text/event-stream') {
                return true;
            }
        }

        return false;
    }

    /**
     * Refuse a request whose `MCP-Protocol-Version` header names a revision this
     * build does not speak (S63).
     *
     * Absence is NOT a refusal: the header did not exist before revision
     * `2025-03-26`, so a request without it is assumed to be using
     * {@see McpProtocol::ASSUMED_WHEN_HEADER_ABSENT} — the value the spec names
     * for exactly this case.
     *
     * The refusal is a plain HTTP `400`, not a JSON-RPC error, because the
     * disagreement is about the TRANSPORT: there is no agreed wire revision in
     * which to frame a JSON-RPC reply the client is guaranteed to understand.
     */
    private function protocolVersionRefusal(Request $request): ?Response
    {
        $presented = trim($request->getHeader(self::PROTOCOL_VERSION_HEADER) ?? '');
        if ($presented === '' || McpProtocol::isSupported($presented)) {
            return null;
        }

        return (new Response())->error(400, 'mcp.unsupported_protocol_version', 'Bad Request', [
            'message' => 'This hub does not implement MCP protocol revision "' . $presented
                . '". Re-run initialize and use the revision it returns.',
            'supported' => McpProtocol::SUPPORTED,
        ]);
    }

    // ------------------------------------------------------------------
    // Authentication
    // ------------------------------------------------------------------

    /**
     * Resolve the presented PAT, or the 401 to answer with.
     *
     * @return McpToken|Response The validated identity, or the refusal.
     *
     * @throws RateLimitException When the window is already spent.
     */
    private function authenticate(Request $request): McpToken|Response
    {
        $presented = trim($request->bearerToken ?? '');
        if ($presented === '') {
            // No limiter bucket is minted for a credential-less request: this
            // 401 is cheaper than a limiter write, and letting an anonymous
            // flood create rows would turn the limiter into the amplifier.
            return ControllerErrorFrames::mcpUnauthorized('auth.required', 'An MCP personal access token is required.');
        }

        $key = self::RATE_LIMIT_KEY_PREFIX . $request->getTrustedClientIp();

        // Login's flow, verbatim: peek and refuse before doing any work, so a
        // spent window costs a lookup rather than a token hash + a query.
        $state = $this->rateLimiter->peek($key);
        if ($state->limited) {
            throw new RateLimitException(resetAt: $state->resetAt, remaining: 0);
        }

        $token = $this->tokens->validate($presented);
        if ($token === null) {
            // Count the FAILURE, as login does — a successful call must never
            // consume budget, or a busy agent would lock itself out.
            $this->rateLimiter->hit($key);
            $this->logger->info('MCP: rejected token', [
                'shaped_as_mcp_token' => McpTokenService::looksLikeMcpToken($presented),
            ]);

            return ControllerErrorFrames::mcpUnauthorized(
                'auth.invalid_token',
                McpTokenService::looksLikeMcpToken($presented)
                    ? 'This MCP token is unknown, expired, or revoked.'
                    : 'This is not an MCP personal access token. Mint one at '
                        . 'POST /api/v1/me/mcp-tokens and present it as a Bearer token.',
            );
        }

        // S-hub-identity-01 (finding phlix-hub-identity-024): success does NOT
        // reset the bucket. The old reset here laundered the IP leg — other
        // tenants' pending failures recorded against the same shared
        // `mcp:auth:<ip>` bucket (the IP may be a CGNAT/NAT eon shared by many
        // members) were wiped whenever any single member authenticated. A
        // successful call now neither consumes nor clears budget: prior
        // failures stand until the window expires.
        $this->tokens->touch($token->id);

        return $token;
    }


    // ------------------------------------------------------------------
    // JSON-RPC
    // ------------------------------------------------------------------

    /**
     * Parse the envelope and route it to a method handler.
     */
    private function dispatchJsonRpc(Request $request, McpToolContext $context): Response
    {
        $raw = $request->rawBody;

        if ($raw === '') {
            return $this->rpc(JsonRpc::error(null, JsonRpc::INVALID_REQUEST, 'Empty request body.'));
        }
        if (strlen($raw) > self::MAX_BODY_BYTES) {
            return $this->rpc(JsonRpc::error(
                null,
                JsonRpc::INVALID_REQUEST,
                'Request body exceeds ' . self::MAX_BODY_BYTES . ' bytes.',
            ));
        }

        try {
            /** @var mixed $decoded */
            $decoded = Json::decodeInbound($raw);
        } catch (JsonException) {
            // Depth exhaustion is a structural impossibility, not a bad-payload
            // verdict (S-identity-017): logged under its own reason and named
            // distinctly on the wire, where the pre-seam default-depth call
            // collapsed it into the same 'not valid JSON' null arm as a typo.
            $this->logger->warning('MCP: refused over-nested request body', [
                'reason' => self::REFUSAL_REASON_OVER_NESTED_BODY,
                'bytes' => strlen($raw),
                'max_depth' => Json::MAX_INBOUND_DEPTH,
            ]);

            return $this->rpc(JsonRpc::error(
                null,
                JsonRpc::PARSE_ERROR,
                'Request body exceeds the JSON nesting limit.',
            ));
        }
        if ($decoded === null) {
            // The seam's documented null arm: malformed syntax or invalid
            // UTF-8. Disclosed nuance: the literal document `null` decodes to
            // the same null here and now answers PARSE_ERROR where the old
            // call answered 'Request must be a JSON object.' — both ride the
            // same HTTP 200 + id:null error frame, and the seam states that
            // this distinction lives at the transport layer, not in it.
            return $this->rpc(JsonRpc::error(null, JsonRpc::PARSE_ERROR, 'Request body is not valid JSON.'));
        }

        if (!is_array($decoded)) {
            return $this->rpc(JsonRpc::error(null, JsonRpc::INVALID_REQUEST, 'Request must be a JSON object.'));
        }

        if ($decoded !== [] && array_is_list($decoded)) {
            // A non-empty JSON array at the top level is a JSON-RPC BATCH. MCP
            // removed batching in its 2025-06-18 revision, and a batch silently
            // treated as one malformed request would look to the client like the
            // hub ignoring half its work. Name it. (`[]` and `{}` both decode to
            // the same empty array, so the empty case is left to the
            // missing-"method" branch below rather than guessed at here.)
            return $this->rpc(JsonRpc::error(
                null,
                JsonRpc::INVALID_REQUEST,
                'Batched JSON-RPC requests are not supported; send one request per POST.',
            ));
        }

        /** @var mixed $rawId */
        $rawId = $decoded['id'] ?? null;
        $id = is_string($rawId) || is_int($rawId) ? $rawId : null;
        $isNotification = !array_key_exists('id', $decoded);

        // S63: the envelope is schema-checked before anything reads it. The
        // notification question is settled FIRST, because §4.1 forbids answering
        // a notification even to say it was malformed — and `id`-absence is
        // knowable however wrong the rest of the object is.
        $envelopeError = McpRequestValidator::envelopeError($decoded);
        if ($envelopeError !== null) {
            if ($isNotification) {
                return $this->accepted();
            }

            return $this->rpc(JsonRpc::error(
                $id,
                $envelopeError['code'],
                $envelopeError['message'],
                $envelopeError['data'],
            ));
        }

        // envelopeError() has established this is a non-empty string.
        /** @var string $rawMethod */
        $rawMethod = $decoded['method'];

        // A notification expects no response body at all, ever — not even an
        // error. `notifications/initialized` is the one an MCP client actually
        // sends after `initialize`; anything else is ignored just as quietly,
        // which is what JSON-RPC 2.0 §4.1 requires.
        if ($isNotification) {
            return $this->accepted();
        }

        /** @var mixed $rawParams */
        $rawParams = $decoded['params'] ?? null;

        // Params are validated only for methods this endpoint implements, so
        // `Method not found` still wins over `Invalid params` for an unknown one
        // (JSON-RPC §5.1) — see McpRequestValidator::KNOWN_METHODS.
        $paramsError = McpRequestValidator::paramsError($rawMethod, $rawParams);
        if ($paramsError !== null) {
            return $this->rpc(JsonRpc::error(
                $id,
                $paramsError['code'],
                $paramsError['message'],
                $paramsError['data'],
            ));
        }

        // NOTE the absent `?? []`: an omitted `params` reaches stringKeyed() as
        // `null` and is collapsed there. Defaulting to `[]` here instead would
        // leave stringKeyed()'s `!is_array()` branch unreachable from
        // production — a live guard that nothing runs, which is the shape this
        // codebase keeps mistaking for coverage.
        $params = ControllerRequests::stringKeyedParams($rawParams);

        try {
            return match ($rawMethod) {
                'initialize' => $this->rpc(JsonRpc::result($id, $this->initializeResult($params))),
                'ping' => $this->rpc(JsonRpc::result($id, [])),
                'tools/list' => $this->rpc(JsonRpc::result($id, ['tools' => $this->registry->describe()])),
                'tools/call' => $this->rpc(JsonRpc::result($id, $this->callTool($params, $context))),
                default => $this->rpc(JsonRpc::error(
                    $id,
                    JsonRpc::METHOD_NOT_FOUND,
                    'Unknown method "' . $rawMethod . '".',
                )),
            };
        } catch (McpInvalidArgumentsException $e) {
            return $this->rpc(JsonRpc::error($id, JsonRpc::INVALID_PARAMS, $e->getMessage()));
        }
    }

    /**
     * The `initialize` result, with the revision NEGOTIATED (S63).
     *
     * `params.protocolVersion` is guaranteed to be a non-empty string here:
     * {@see McpRequestValidator::paramsError()} refused the call otherwise, so
     * this method never has to invent a version for a client that sent none.
     *
     * @param array<string, mixed> $params Client-supplied initialize params.
     *
     * @return array<string, mixed>
     */
    private function initializeResult(array $params): array
    {
        /** @var mixed $requested */
        $requested = $params['protocolVersion'] ?? null;
        $requestedVersion = is_string($requested) ? $requested : self::PROTOCOL_VERSION;
        $negotiated = McpProtocol::negotiate($requestedVersion);

        /** @var array<string, mixed> $result */
        $result = [
            'protocolVersion' => $negotiated,
            'capabilities' => [
                // `listChanged: false` is the honest answer: the tool set is
                // fixed at container-build time, so the hub will never send a
                // list-changed notification. Claiming otherwise would have a
                // client waiting for one.
                'tools' => ['listChanged' => false],
            ],
            'serverInfo' => [
                'name' => 'phlix-hub',
                'version' => Version::VERSION,
            ],
            'instructions' => 'Call list_servers first to get a server_id, then list_libraries or '
                . 'search_media against that server. Every call runs as the account that minted this '
                . 'token and can only reach servers that account has claimed.',
        ];

        if ($negotiated !== $requestedVersion) {
            // The client asked for a revision this build does not implement, so
            // it was offered the latest one instead. The spec allows exactly
            // this, and the client decides whether to proceed — but it can only
            // decide if it is TOLD, and `protocolVersion` alone does not say
            // whether the value is an echo or a substitute.
            $result['_meta'] = [
                'phlix/protocolVersionRequested' => $requestedVersion,
                'phlix/protocolVersionNegotiated' => false,
                'phlix/protocolVersionsSupported' => McpProtocol::SUPPORTED,
            ];
        }

        return $result;
    }

    /**
     * Handle `tools/call`.
     *
     * @param array<string, mixed> $params  JSON-RPC params (`name`, `arguments`).
     * @param McpToolContext       $context Built from the validated PAT.
     *
     * @return array<string, mixed> The MCP `CallToolResult`.
     *
     * @throws McpInvalidArgumentsException When a tool rejects its arguments.
     */
    private function callTool(array $params, McpToolContext $context): array
    {
        /** @var mixed $rawName */
        $rawName = $params['name'] ?? null;
        // S63: `name` is already guaranteed a non-empty string —
        // {@see McpRequestValidator::paramsError()} refused the call otherwise,
        // with a stricter rule than the one that used to live here (it also
        // rejects an all-whitespace name). This is a type narrowing for the
        // analysers, not a second validation; the `''` fallback cannot be
        // reached, and if it somehow were, the registry answers
        // `mcp.unknown_tool` rather than dispatching anything.
        $name = is_string($rawName) ? $rawName : '';

        // Also deliberately without `?? []` — see dispatchJsonRpc(). An absent
        // `arguments`, and an explicit `"arguments": null`, both arrive here as
        // `null` and collapse in stringKeyed().
        $arguments = ControllerRequests::stringKeyedParams($params['arguments'] ?? null);

        $outcome = $this->registry->call($name, $arguments, $context);

        return self::toolResult($outcome['status'], $outcome['payload']);
    }

    /**
     * Render a tool outcome as an MCP `CallToolResult`.
     *
     * A tool that returns an upstream 4xx/5xx is NOT a JSON-RPC error: the call
     * itself succeeded, the answer was "no". MCP models that as `isError: true`
     * on a normal result so the model can read the reason and adjust, which is
     * exactly what should happen when the answer is "you do not own that
     * server". Turning it into a transport-level error would hide the reason.
     *
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    private static function toolResult(int $status, array $payload): array
    {
        $text = Json::encodePretty($payload);

        return [
            'content' => [
                ['type' => 'text', 'text' => $text],
            ],
            // Same `{}`-not-`[]` rule as JsonRpc::result() — `structuredContent`
            // is an OBJECT in the MCP schema, and an upstream server that
            // answered with an empty body would otherwise put a JSON array here
            // and fail the client's schema check. `content` above is genuinely a
            // list and must stay one.
            'structuredContent' => $payload === [] ? new \stdClass() : $payload,
            'isError' => $status >= 400,
            '_meta' => ['phlix/httpStatus' => $status],
        ];
    }

    /**
     * Wrap a JSON-RPC envelope in an HTTP 200.
     *
     * A JSON-RPC ERROR still rides a 200: the HTTP status describes the
     * transport, and the transport worked. The two statuses that are NOT 200 —
     * 401 and 429 — are the ones where no JSON-RPC processing happened at all.
     *
     * @param array<string, mixed> $envelope
     */
    private function rpc(array $envelope): Response
    {
        return (new Response())->status(200)->json($envelope);
    }

    /**
     * The empty 202 a JSON-RPC notification gets.
     */
    private function accepted(): Response
    {
        return (new Response())->status(202);
    }
}
