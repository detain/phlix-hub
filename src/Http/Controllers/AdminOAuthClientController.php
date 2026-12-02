<?php

/**
 * Phlix hub component: Controllers.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Http\Controllers;

use Phlix\Hub\Common\Logger\AuditLogger;
use Phlix\Hub\Http\ControllerErrorFrames;
use Phlix\Hub\Http\ControllerRequests;
use Phlix\Hub\Http\Request;
use Phlix\Hub\Http\Response;
use Phlix\Hub\OAuth\OAuthClientRegistry;
use Phlix\Hub\OAuth\OAuthScopes;

use function array_diff;
use function array_key_exists;
use function array_values;
use function bin2hex;
use function implode;
use function is_array;
use function is_bool;
use function is_string;
use function random_bytes;
use function trim;

/**
 * Admin JSON API for OAuth client registration (S-hub-once-17).
 *
 * Before this surface existed, provisioning an OAuth client required shell
 * access: the only path to `oauth_clients` was the `bin/phlix
 * oauth:client:{list,register,disable}` trio. An operator managing a hosted
 * hub from the admin console could not onboard a client (Alexa skill, future
 * MCP client) without logging into the machine — the exact finding
 * phlix-hub-once-066 names. This controller exposes the SAME three verbs
 * behind `/api/v1/admin/oauth-clients*`:
 *
 *  - `GET  /api/v1/admin/oauth-clients`            — parity `oauth:client:list`
 *  - `POST /api/v1/admin/oauth-clients`            — parity `oauth:client:register`
 *  - `POST /api/v1/admin/oauth-clients/{id}/disable` — parity `oauth:client:disable`
 *
 * It is deliberately the CLI surface lifted onto HTTP, not a wider CRUD:
 * there is no per-row GET (the list projection already carries every
 * non-secret column), no update (the CLI's update path IS re-running register
 * with the same `client_id` — the registry upserts and clears `disabled_at`),
 * and no hard delete (neither the registry nor the CLI can delete a row;
 * disable is the supported end-of-life). See `docs/oauth-client-admin.md`
 * for the parity table and the three documented divergences.
 *
 * ## Secret handling (the reason this used to be CLI-only)
 *
 * The pre-S17 argument against an HTTP surface was secret exposure: a client
 * secret exists in plaintext exactly once. The CLI keeps that by printing it
 * once to the terminal. Here the same rule is kept by RETURNING it exactly
 * once — in the `201` body when the hub generated it — and never storing,
 * echoing, or logging it otherwise:
 *
 *  - a SUPPLIED `client_secret` (parity `--secret=value`) is never echoed
 *    back: the caller already holds it, and repeating it would place it in
 *    browser caches and proxy logs for zero benefit;
 *  - a GENERATED secret rides only this one response (64 hex chars — the same
 *    32 bytes of entropy as the CLI);
 *  - the audit context records the action, the label and the confidentiality
 *    flag — never a secret or a hash; the registry persists only the SHA-256
 *    hash and `listAll()` never selects it.
 *
 * ## Wiring
 *
 * Unlike its siblings this controller has NO explicit `HubServicesProvider`
 * binding — deliberately. Its two constructor arguments are required, typed,
 * already-bound services (`OAuthClientRegistry`, `AuditLogger`), so
 * PHP-DI's enabled autowiring resolves it exactly as it resolves the
 * `ClaimRequestHandler` family named in the provider's header comment.
 * The S269 hazard that made explicit bindings the house habit is OPTIONAL
 * parameters skipped by `autowire()`; this constructor has none, and adding a
 * binding file here would widen the step's lock set for no law. If this
 * controller ever grows an optional or scalar parameter, it gains an explicit
 * binding at the same time.
 *
 * All three routes are gated by {@see \Phlix\Hub\Http\Middleware\AuthMiddleware}
 * + {@see \Phlix\Hub\Http\Middleware\AdminMiddleware} (wired in
 * {@see \Phlix\Hub\Application::registerAdminOAuthClientRoutes()}), so this
 * controller assumes an already-authenticated admin and reads the acting id
 * from {@see Request::$userId} purely for the audit trail.
 *
 * @package Phlix\Hub\Http\Controllers
 */
final class AdminOAuthClientController
{
    /**
     * Bytes of entropy in a generated client secret. 32 bytes → 64 hex chars.
     * Same figure as {@see \Phlix\Hub\Console\Commands\OAuthClientRegisterCommand}.
     */
    private const int SECRET_BYTES = 32;

    /**
     * @param OAuthClientRegistry $clients Registry backing list/register/disable.
     * @param AuditLogger         $audit   Records register and disable as admin events.
     */
    public function __construct(
        private readonly OAuthClientRegistry $clients,
        private readonly AuditLogger $audit,
    ) {
    }

    /**
     * `GET /api/v1/admin/oauth-clients` — every client, disabled ones included.
     *
     * The rows are the registry's operator projection ({@see
     * OAuthClientRegistry::listAll()}): seven keys per client, secrets absent
     * by construction — the listing exists to expose the half-provisioned and
     * disabled rows an operator most needs to see, so it must not fail closed
     * over them.
     */
    public function list(Request $request): Response
    {
        return (new Response())->json(['clients' => $this->clients->listAll()]);
    }

    /**
     * `POST /api/v1/admin/oauth-clients` — register (or re-register) a client.
     *
     * Body: `{"client_id": "…", "name": "…", "redirect_uris": ["https://…"],
     * "allowed_scopes": ["phlix:profile:read"], "confidential": true,
     * "client_secret": "…"}`. `client_secret` is optional — when `confidential`
     * is true and no secret is supplied the hub GENERATES one and returns it
     * in this response exactly once.
     *
     * Validation mirrors the CLI law rather than inventing a second one: at
     * least one redirect URI and at least one scope are required, and an
     * UNKNOWN scope is refused loudly here rather than being dropped by
     * {@see OAuthScopes::parse()} silently — the same argument
     * {@see \Phlix\Hub\Console\Commands\OAuthClientRegisterCommand} makes at
     * its own gate (a typo would otherwise shrink the ceiling behind the
     * operator's back). Per the admin family's SH-078 law every field problem
     * answers in ONE 400 carrying `field_errors`.
     *
     * Re-registering an existing `client_id` REPLACES the row and RE-ENABLES a
     * disabled client — parity with re-running the CLI, pinned by the
     * registry's `disabled_at = NULL` upsert.
     *
     * @param Request $request The inbound HTTP request.
     */
    public function create(Request $request): Response
    {
        $body = $request->body;

        $clientId = trim(ControllerRequests::stringField($request, 'client_id'));
        $name     = trim(ControllerRequests::stringField($request, 'name'));

        /** @var array<string, string> $fieldErrors */
        $fieldErrors = [];
        if ($clientId === '') {
            $fieldErrors['client_id'] = 'client_id is required and must be a non-empty string';
        }
        if ($name === '') {
            $fieldErrors['name'] = 'name is required and must be a non-empty string';
        }

        $redirectUris = self::stringListField($body, 'redirect_uris');
        if ($redirectUris === null) {
            $fieldErrors['redirect_uris'] = 'redirect_uris is required and must be a non-empty array of strings';
        }

        $requestedScopes = self::stringListField($body, 'allowed_scopes');
        /** @var list<string> $scopes */
        $scopes = [];
        if ($requestedScopes === null) {
            $fieldErrors['allowed_scopes'] = 'allowed_scopes is required and must be a non-empty array of strings';
        } else {
            // Refuse an UNKNOWN scope loudly, exactly as the CLI does: a typo
            // dropped by parse() would produce a client whose ceiling is
            // narrower than the operator believes.
            $scopes  = OAuthScopes::parse(implode(' ', $requestedScopes));
            $unknown = array_values(array_diff($requestedScopes, $scopes));
            if ($unknown !== []) {
                $fieldErrors['allowed_scopes'] = 'Unknown scope(s): ' . implode(', ', $unknown)
                    . '. Known scopes: ' . implode(', ', OAuthScopes::all());
            }
        }

        $confidential = filter_var($body['confidential'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $secret       = self::suppliedSecret($body, $fieldErrors);

        if ($fieldErrors !== []) {
            return (new Response())->error(400, 'validation_failed', 'Validation failed', [
                'field_errors' => $fieldErrors,
            ]);
        }

        /** @var list<string> $uris */
        $uris = $redirectUris;

        // The one divergence from the CLI, made deliberately: an explicit
        // `client_secret` is accepted from a caller that already holds it, and
        // is NEVER echoed back — a generated secret is the only one that
        // rides the response, once.
        $generated = false;
        if ($secret === null && $confidential) {
            $secret    = bin2hex(random_bytes(self::SECRET_BYTES));
            $generated = true;
        }

        try {
            $client = $this->clients->register($clientId, $name, $uris, $scopes, $secret);
        } catch (\InvalidArgumentException $e) {
            // The registry's own permissiveness refusals (delimiter inside a
            // URI, contradictory confidential-without-hash) surface as one
            // 400 with the operator-facing reason — the HTTP voice of the
            // CLI's `Refused: <message>` line. Registered `invalid_request`
            // only; no new wire code.
            return ControllerErrorFrames::errorFrame(400, 'invalid_request', $e->getMessage());
        }

        // Audit context carries label + capability shape only. Never a secret,
        // never a hash — the plaintext is a one-time value and the hash is a
        // credential verifier, and neither belongs in `audit_logs`.
        $this->audit->logAdminAction(
            $request->userId ?? '',
            'oauth_client.register',
            $client->clientId,
            [
                'name'            => $client->name,
                'is_confidential' => $client->requiresSecret(),
            ],
        );

        $payload = [
            'client_id'      => $client->clientId,
            'name'           => $client->name,
            'redirect_uris'  => $client->redirectUris,
            'allowed_scopes' => $client->allowedScopes,
            'is_confidential' => $client->requiresSecret(),
            'message'        => 'OAuth client registered',
        ];
        if ($generated) {
            $payload['client_secret'] = $secret;
            $payload['secret_note']   = 'Only the SHA-256 hash is stored. This is the ONE time the'
                . ' secret is returned — copy it now.';
        }

        return (new Response())->status(201)->json($payload);
    }

    /**
     * `POST /api/v1/admin/oauth-clients/{id}/disable` — stop NEW grants.
     *
     * Existing tokens are NOT revoked here — that remains
     * {@see \Phlix\Hub\OAuth\OAuthTokenService::revokeForClient()}'s job, the
     * split S92 drew on purpose (disable answers the CLI's default; cutting
     * live sessions stays the explicit `--revoke-tokens` leg, reachable only
     * from the shell). The response says so rather than leaving it implied.
     *
     * Disabling an already-disabled client is idempotent and answers 200; a
     * `client_id` that has NEVER been provisioned answers 404 — the one
     * documented divergence from the CLI, which reports "was resolvable: no"
     * on stdout and still exits 0. A console operator sees that note while
     * typing; an API caller needs a status code to branch on.
     *
     * @param Request               $request The inbound HTTP request.
     * @param array<string, string> $params  Path params; expects `id`.
     */
    public function disable(Request $request, array $params): Response
    {
        $clientId = trim($params['id'] ?? '');

        if ($clientId === '' || !self::knownClient($clientId)) {
            return ControllerErrorFrames::errorFrame(404, 'not_found', 'OAuth client not found');
        }

        $this->clients->disable($clientId);

        $this->audit->logAdminAction(
            $request->userId ?? '',
            'oauth_client.disable',
            $clientId,
            [],
        );

        return (new Response())->json([
            'client_id'     => $clientId,
            'disabled'      => true,
            'tokens_revoked' => false,
            'message'       => 'OAuth client disabled. Tokens already issued to this client remain'
                . ' valid until they expire; revoke them from the shell with --revoke-tokens.',
        ]);
    }

    /**
     * Whether `oauth_clients` holds a row for this id — disabled ones count.
     *
     * {@see OAuthClientRegistry::find()} fails CLOSED for disabled and
     * half-provisioned rows, which is right at an endpoint and wrong for a
     * 404 decision here: the row an operator is most likely to disable IS the
     * unresolvable one. `listAll()` is the admin view that sees every row.
     */
    private function knownClient(string $clientId): bool
    {
        foreach ($this->clients->listAll() as $row) {
            if ($row['client_id'] === $clientId) {
                return true;
            }
        }

        return false;
    }

    /**
     * Read a required non-empty list-of-strings body field, or null.
     *
     * @param array<string, mixed> $body Decoded request body.
     *
     * @return list<string>|null
     */
    private static function stringListField(array $body, string $key): ?array
    {
        /** @var mixed $raw */
        $raw = $body[$key] ?? null;
        if (!is_array($raw) || $raw === []) {
            return null;
        }

        $out = [];
        foreach ($raw as $item) {
            if (!is_string($item)) {
                return null;
            }
            $out[] = $item;
        }

        return $out;
    }

    /**
     * Resolve an explicitly supplied secret, or null.
     *
     * Mirrors the CLI's refuse-empty law: an explicit `"client_secret": ""`
     * is a caller that asked to dictate a secret and handed nothing — it is
     * refused (and collected into the shared `field_errors` 400) rather than
     * silently downgrading a confidential registration to a public one.
     *
     * @param array<string, mixed>  $body         Decoded request body.
     * @param array<string, string> $fieldErrors  Accumulated problems (mutated).
     */
    private static function suppliedSecret(array $body, array &$fieldErrors): ?string
    {
        if (!array_key_exists('client_secret', $body)) {
            return null;
        }

        /** @var mixed $raw */
        $raw = $body['client_secret'];

        if (is_bool($raw)) {
            // A JSON `true`/`false` is a type mistake, not a secret — report
            // it instead of hashing the literal "1"/"" that a cast would hide.
            $fieldErrors['client_secret'] = 'client_secret must be a string when supplied';
            return null;
        }

        $secret = ControllerRequests::stringOf($raw);
        if ($secret === '') {
            $fieldErrors['client_secret'] = 'An empty client_secret is refused rather than'
                . ' downgrading the client to public; omit the field for a public client';
            return null;
        }

        return $secret;
    }
}
