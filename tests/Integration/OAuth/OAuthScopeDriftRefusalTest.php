<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Integration\OAuth;

use Phlix\Hub\Auth\UserRepository;
use Phlix\Hub\Common\Logger\AuditLogger;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Common\Support\Ids;
use Phlix\Hub\Http\Controllers\OAuthController;
use Phlix\Hub\Http\Request;
use Phlix\Hub\Http\Response;
use Phlix\Hub\OAuth\AuthorizationCodeService;
use Phlix\Hub\OAuth\ConsentScreen;
use Phlix\Hub\OAuth\ConsentTicketService;
use Phlix\Hub\OAuth\OAuthClientRegistry;
use Phlix\Hub\OAuth\OAuthError;
use Phlix\Hub\OAuth\OAuthScopes;
use Phlix\Hub\OAuth\OAuthTokenService;
use Phlix\Hub\OAuth\Pkce;
use Phlix\Hub\Tests\Support\Narrow;
use Phlix\Hub\Tests\Support\RealDatabaseTestCase;
use PHPUnit\Framework\Attributes\Group;

use function hash;
use function json_decode;

/**
 * hub-identity-015 — a stored grant whose scopes no longer resolve is a REFUSAL
 * at consume time, on both OAuth stores, against a REAL MySQL.
 *
 * ## The landmine this is written against
 *
 * `OAuthScopes::parse()` drops unknown values, so a row written by an older
 * build — a scope since retired from the vocabulary — parses to `[]`. The
 * fail-closed law in `OAuthScopes` says `[]` must never read as "the usual
 * grant": this estate shipped the permissive shape twice (a rating cap built
 * from an empty list emitted no `WHERE` clause at all; S261's MCP token with
 * no `scopes` field received the WRITE scope). Both stores therefore refuse a
 * row whose stored grant resolves to nothing:
 *
 *  - `ConsentTicketService::consume()` — after the atomic ticket claim, a
 *    `parse()` of `[]` returns a null verdict, and a null verdict means the
 *    controller mints no authorization code;
 *  - `AuthorizationCodeService::consume()` — the same check inside the code
 *    exchange, where a null verdict becomes an `invalid_grant` 400 and,
 *    crucially, ZERO tokens minted.
 *
 * Those two `if ($parsedScopes === []) return null;` arms had no integration
 * coverage: nothing on disk would notice their deletion. This file is what
 * notices. Each leg seeds a LIVE row (unexpired, unconsumed) whose `scopes`
 * column holds `retired.scope` — a value no build ever granted, which is how
 * a retired scope looks to today's parser — using the direct-`INSERT` idiom of
 * `OAuthPruneTimerTest::plantRowsThatMustSurvive()`, so the drift is PROVISIONED
 * rather than waited out. Every refusal is asserted BESIDE a succeeding control
 * that differs in exactly the `scopes` column: a null verdict with no control
 * could equally mean "this row shape never consumes".
 *
 * ## Why the exchange leg runs through the real controller
 *
 * The acceptance contract is `invalid_grant` + zero tokens — that mapping
 * lives in `OAuthController::token()`, not in the service. ⚠ One honest detail
 * the pin records rather than hides: the scope check runs AFTER the claiming
 * `UPDATE`, so the refused row is left consumed, and the controller's
 * `replayedCodeId()` probe then finds it — the refusal is audited under the
 * `oauth.token.code_replayed` reason even though the code was never redeemed.
 * The wire answer is the same 400 `invalid_grant` either way, and no token
 * exists to revoke, so `revokeForCode()` is a no-op; the assertions below pin
 * the observable contract (status, error code, token-table emptiness), which
 * is exactly what changes if the refusal is deleted: the exchange then runs
 * to completion and mints two tokens with an empty scope string.
 *
 * ⚠ PHPUnit never enters a Swoole coroutine, so nothing here is evidence
 * about coroutine-scheduled behaviour. What it does prove is MySQL-backed
 * claim semantics and the controller's decision tree.
 *
 * @package Phlix\Hub\Tests\Integration\OAuth
 *
 */
#[Group('integration')]
final class OAuthScopeDriftRefusalTest extends RealDatabaseTestCase
{
    /** The retired value seeded into the `scopes` column of each refused row. */
    private const RETIRED_SCOPE = 'retired.scope';

    private const REDIRECT = 'https://drift.example.test/cb';

    private const CLIENT_ID = 'scope-drift-client';

    private const SECRET = 'scope-drift-client-secret';

    private const USER = 'user-0000-0000-0000-000000000001';

    private const VERIFIER = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';

    private OAuthController $controller;

    private ConsentTicketService $tickets;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $loggerConfig = [
            'handlers'   => ['stream' => ['type' => 'stream', 'path' => 'php://memory', 'level' => 'debug']],
            'processors' => [],
        ];

        $log = new StructuredLogger('test-scope-drift', $loggerConfig);

        $clients = new OAuthClientRegistry($this->db, $log);
        $codes   = new AuthorizationCodeService($this->db);
        $tokens  = new OAuthTokenService($this->db);
        $this->tickets = new ConsentTicketService($this->db);

        // The exchange path ends at a user-liveness probe (S-hub-identity-028),
        // so the control needs a real users row. resetAllTableData() empties
        // `users` between tests, so this insert cannot collide.
        $this->db->query(
            'INSERT INTO users (id, username, email, password_hash, display_name, is_admin)'
                . ' VALUES (:id, :username, :email, :hash, :displayName, 0)',
            [
                'id'          => self::USER,
                'username'    => 'drift-user',
                'email'       => 'drift-user@example.test',
                'hash'        => 'seeded-hash-not-authenticated-here',
                'displayName' => 'Drift User',
            ],
        );

        $this->controller = new OAuthController(
            $clients,
            $this->tickets,
            $codes,
            $tokens,
            new AuditLogger(new StructuredLogger('test-drift-audit', $loggerConfig)),
            $log,
            new UserRepository($this->db),
        );

        $clients->register(
            self::CLIENT_ID,
            'Scope Drift Probe',
            [self::REDIRECT],
            [OAuthScopes::PROFILE_READ],
            self::SECRET,
        );
    }

    // =====================================================================
    // 1. Consent store: consume-time refusal, null verdict, no code minted
    // =====================================================================

    /**
     * 🔴 A live consent row carrying only a retired scope must refuse the
     * ticket at consume: a null verdict from the service the finding names,
     * and — driven through the code-MINTING controller action — a 400 that
     * leaves no authorization code anywhere in the database.
     *
     * Two layers are pinned because the seat's contract has two halves. The
     * service `assertNull` is the direct pin of the `parse() === []` refusal
     * and is the one with teeth against deleting it (a deleted refusal makes
     * `consume()` hand back a `PendingAuthorization` carrying an empty grant).
     * The controller half is what makes "no code issued" a NON-vacuous
     * assertion: `consume()` never mints a code itself, so a zero-code count
     * after a bare service call would be green for the wrong reason; only the
     * `POST /oauth/authorize` path can mint one, and the control below proves
     * it does when the scope is live.
     */
    public function testALiveConsentRowWithRetiredScopesIsRefusedAtConsume(): void
    {
        // Layer 1: the service refusal itself.
        $driftTicket = Ids::token();
        $this->seedConsentRow($driftTicket, self::RETIRED_SCOPE);

        self::assertNull(
            $this->tickets->consume($driftTicket),
            'a stored grant that parses to nothing must be a refusal, never a verdict',
        );

        // Layer 2: the same drift through the code-minting endpoint. A fresh
        // ticket, because consume() claims the row atomically before the
        // scope check and the call above already burned the first one.
        $driftTicket2 = Ids::token();
        $this->seedConsentRow($driftTicket2, self::RETIRED_SCOPE);

        $refused = $this->controller->consent($this->consentPost($driftTicket2));
        self::assertSame(400, $refused->statusCode);
        self::assertSame(
            0,
            $this->countRows('oauth_authorization_codes'),
            'the refused consent left an authorization code behind',
        );

        // Control: an identical live row with a live scope runs through the
        // SAME action and DOES mint a code — so the zero above means "the
        // refusal fired", not "this endpoint never mints".
        $okTicket = Ids::token();
        $this->seedConsentRow($okTicket, OAuthScopes::PROFILE_READ);

        $allowed = $this->controller->consent($this->consentPost($okTicket));
        self::assertSame(302, $allowed->statusCode);
        self::assertSame(1, $this->countRows('oauth_authorization_codes'));
    }

    // =====================================================================
    // 2. Code store: exchange refusal, invalid_grant, zero tokens minted
    // =====================================================================

    /**
     * 🔴 A live code row carrying only a retired scope must refuse the
     * exchange with 400 `invalid_grant` and mint ZERO tokens — asserted by
     * counting `oauth_tokens`, not just by reading the response body, because
     * the contract is the absence of the side effect.
     *
     * Every other binding on the refused request is correct — client, secret,
     * redirect, PKCE verifier, live user — so the ONLY discriminator between
     * the refusal and the control is the `scopes` column. That is what makes
     * deleting the refusal in `AuthorizationCodeService::consume()` land here:
     * the exchange would run to completion and write two token rows.
     */
    public function testALiveCodeRowWithRetiredScopesIsRefusedAtExchangeWithZeroTokens(): void
    {
        $driftCode = Ids::token();
        $this->seedCodeRow($driftCode, self::RETIRED_SCOPE);

        $response = $this->controller->token($this->tokenRequest($driftCode));
        self::assertSame(400, $response->statusCode);
        $payload = self::json($response);
        self::assertSame(OAuthError::INVALID_GRANT, $payload['error']);
        self::assertArrayNotHasKey('access_token', $payload);
        self::assertArrayNotHasKey('refresh_token', $payload);

        self::assertSame(
            0,
            $this->countRows('oauth_tokens'),
            'the refused exchange minted tokens — an empty grant reached a live credential',
        );

        // Control: the same fully-correct exchange against a live-scope row
        // mints exactly the two token rows the refusal above withheld.
        $okCode = Ids::token();
        $this->seedCodeRow($okCode, OAuthScopes::PROFILE_READ);

        $control = $this->controller->token($this->tokenRequest($okCode));
        self::assertSame(200, $control->statusCode, 'the control exchange failed — the refusal pin is unattributed');
        self::assertSame(2, $this->countRows('oauth_tokens'));
    }

    // =====================================================================
    // Helpers
    // =====================================================================

    /**
     * One LIVE consent row (unexpired, unconsumed) with the given stored
     * scopes — the OAuthPruneTimerTest direct-INSERT idiom, so the scope
     * drift is provisioned rather than waited out.
     */
    private function seedConsentRow(string $ticket, string $scopes): void
    {
        $this->db->query(
            'INSERT INTO oauth_consent_requests'
                . ' (id, ticket_hash, user_id, client_id, redirect_uri, scopes, code_challenge, expires_at)'
                . ' VALUES (:id, :hash, :user, :client, :uri, :scopes, :challenge,'
                . ' NOW() + INTERVAL 10 MINUTE)',
            [
                'id'        => Ids::uuidV4(),
                'hash'      => hash('sha256', $ticket),
                'user'      => self::USER,
                'client'    => self::CLIENT_ID,
                'uri'       => self::REDIRECT,
                'scopes'    => $scopes,
                'challenge' => Pkce::challengeFor(self::VERIFIER),
            ],
        );
    }

    /**
     * A POST to `/oauth/authorize` submitting the ALLOW decision for the given
     * ticket, in the session that rendered it. This is the ONLY path that mints
     * an authorization code from a consent ticket, so it is the path that makes
     * the consent leg's zero-code assertion mean something.
     */
    private function consentPost(string $ticket): Request
    {
        $request         = new Request();
        $request->method = 'POST';
        $request->path   = '/oauth/authorize';
        $request->body   = [
            ConsentScreen::FIELD_TICKET   => $ticket,
            ConsentScreen::FIELD_DECISION => ConsentScreen::DECISION_ALLOW,
        ];
        $request->userId = self::USER;

        return $request;
    }

    /**
     * One LIVE authorization-code row (unexpired, unconsumed) with the given
     * stored scopes, bound to exactly the client/redirect/verifier the
     * token request below will present.
     */
    private function seedCodeRow(string $code, string $scopes): void
    {
        $this->db->query(
            'INSERT INTO oauth_authorization_codes'
                . ' (id, code_hash, client_id, user_id, redirect_uri, scopes, code_challenge, expires_at)'
                . ' VALUES (:id, :hash, :client, :user, :uri, :scopes, :challenge,'
                . ' NOW() + INTERVAL 60 SECOND)',
            [
                'id'        => Ids::uuidV4(),
                'hash'      => hash('sha256', $code),
                'client'    => self::CLIENT_ID,
                'user'      => self::USER,
                'uri'       => self::REDIRECT,
                'scopes'    => $scopes,
                'challenge' => Pkce::challengeFor(self::VERIFIER),
            ],
        );
    }

    /**
     * A fully-correct `POST /oauth/token` for the given code: right client,
     * right secret, right redirect, right verifier. The `scopes` column of
     * the seeded row is the only thing that can make this exchange fail.
     */
    private function tokenRequest(string $code): Request
    {
        $request         = new Request();
        $request->method = 'POST';
        $request->path   = '/oauth/token';
        $request->body   = [
            'grant_type'    => 'authorization_code',
            'client_id'     => self::CLIENT_ID,
            'client_secret' => self::SECRET,
            'code'          => $code,
            'redirect_uri'  => self::REDIRECT,
            'code_verifier' => self::VERIFIER,
        ];
        $request->userId = null;

        return $request;
    }

    /**
     * @return array<string, mixed>
     */
    private static function json(Response $response): array
    {
        /** @var mixed $decoded */
        $decoded = json_decode($response->body, true);
        self::assertIsArray($decoded, 'the response body was not a JSON object');

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * Count rows in one of the S92 tables.
     */
    private function countRows(string $table): int
    {
        // The table name is a literal from this file, never input.
        $rows = $this->db->query('SELECT COUNT(*) AS n FROM `' . $table . '`');
        $rows = Narrow::rows($rows);
        self::assertArrayHasKey(0, $rows);

        return Narrow::castInt($rows[0]['n']);
    }
}
