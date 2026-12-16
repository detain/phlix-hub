<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Integration\OAuth;

use Phlix\Hub\Auth\AuthManager;
use Phlix\Hub\Auth\UserRepository;
use Phlix\Hub\Common\Logger\AuditLogger;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Http\Controllers\OAuthController;
use Phlix\Hub\Http\Request;
use Phlix\Hub\Http\Response;
use Phlix\Hub\Mcp\McpScopes;
use Phlix\Hub\OAuth\AuthorizationCodeService;
use Phlix\Hub\OAuth\ConsentScreen;
use Phlix\Hub\OAuth\ConsentTicketService;
use Phlix\Hub\OAuth\OAuthClientRegistry;
use Phlix\Hub\OAuth\OAuthError;
use Phlix\Hub\OAuth\OAuthScopes;
use Phlix\Hub\OAuth\OAuthTokenService;
use Phlix\Hub\OAuth\Pkce;
use Phlix\Hub\Tests\Support\DecodedJsonAssertions;
use Phlix\Hub\Tests\Support\Narrow;
use Phlix\Hub\Tests\Support\RealDatabaseTestCase;
use Phlix\Shared\Auth\SessionFamily;
use PHPUnit\Framework\Attributes\Group;
use ReflectionClass;

use function hash;
use function is_string;
use function json_decode;
use function parse_str;
use function parse_url;

use const PHP_URL_QUERY;

/**
 * The OAuth refresh arm shares the JWT arm's grace policy (S-hub-identity-10,
 * finding phlix-hub-identity-008).
 *
 * Before this step, a rotated OAuth refresh token re-presented at ANY age cut
 * the whole lineage, while the JWT ladder (AuthManager arms (g)/(f), built on
 * SessionFamily in v0.56.0) treats a within-window replay as the benign race
 * it usually is — lost response, double tab — and refuses with a lineage cut
 * only beyond the window. Two ladders, two theft policies, one theft. The
 * OAuth arm now reads the same seam — AND the same kill-immunity: the JWT
 * arm's (d) refuses whenever the family is no longer active, so a kill is
 * irreversible; the OAuth mirror gates the grace answer on the lineage still
 * holding a LIVE refresh head, and the kill-immunity test below pins it
 * dynamically (cut the family, then present its own just-killed head — the
 * family stays dead rather than rotating on).
 *
 * The liveness gate is CORRELATED (`live.code_id = stale.code_id`), not a
 * table-wide "does anyone hold a live head": the cross-family test below pins
 * that an untouched second family's live head, present on the same table at
 * the moment of the read, can never answer for a beheaded lineage — the one
 * discriminating state no single-family test here reaches.
 *
 * Like {@see AuthorizationCodeFlowTest}, every property here is a `WHERE`
 * clause property (grace measured against the DB clock by `DATE_SUB(NOW(), ...)`)
 * and therefore runs against a REAL MySQL database.
 *
 * ⚠ The exact WINDOW-SECOND boundary is not pinned: `revoked_at` is
 * second-precision DATETIME and both product and test read the server clock,
 * so a test at exactly +GRACE would flake on a single second of wall-clock
 * drift. The arms are pinned one second INSIDE (9) and one second OUTSIDE
 * (11) of the mirror value; mutation-runs of the seam (widen/collapse) are
 * what prove those are the boundary cases, per the step's acceptance note.
 *
 * @package Phlix\Hub\Tests\Integration\OAuth
 */
#[Group('integration')]
final class OAuthRefreshGraceParityTest extends RealDatabaseTestCase
{
    use DecodedJsonAssertions;

    /**
     * Mirrors the SessionFamily grace seam ON PURPOSE: a rotation of the
     * kernel value must redden these window tests (TokenSessionFamilyMigration055RealDbTest
     * precedent), so the aged fixtures below are derived from this literal,
     * never from the live constant.
     */
    private const int GRACE_MIRROR_SECONDS = 10;

    private const REDIRECT = 'https://layla.amazon.com/api/skill/link/M2ABCDEFG';

    private const CLIENT_ID = 'alexa-skill';

    private const SECRET = 'amazon-supplied-client-secret';

    private const USER = 'user-0000-0000-0000-000000000001';

    private const VERIFIER = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';

    private OAuthController $controller;

    private OAuthTokenService $tokens;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $loggerConfig = [
            'handlers'   => ['stream' => ['type' => 'stream', 'path' => 'php://memory', 'level' => 'debug']],
            'processors' => [],
        ];

        $log = new StructuredLogger('test-grace', $loggerConfig);

        $this->tokens = new OAuthTokenService($this->db);

        $this->db->query(
            'INSERT INTO users (id, username, email, password_hash, display_name, is_admin)'
                . ' VALUES (:id, :username, :email, :hash, :displayName, 0)',
            [
                'id'          => self::USER,
                'username'    => 'grace-user',
                'email'       => 'grace-user@example.test',
                'hash'        => 'seeded-hash-not-authenticated-here',
                'displayName' => 'Grace User',
            ],
        );

        $clients = new OAuthClientRegistry($this->db, $log);

        $this->controller = new OAuthController(
            $clients,
            new ConsentTicketService($this->db),
            new AuthorizationCodeService($this->db),
            $this->tokens,
            new AuditLogger(new StructuredLogger('test-audit', $loggerConfig)),
            $log,
            new UserRepository($this->db),
        );

        $clients->register(
            self::CLIENT_ID,
            'Phlix for Alexa',
            [self::REDIRECT],
            [OAuthScopes::PROFILE_READ, McpScopes::LIBRARY_READ],
            self::SECRET,
        );
    }

    // =====================================================================
    // The grace window, both sides
    // =====================================================================

    public function testADoubleSubmitInsideTheGraceWindowReIssuesInsteadOfCutting(): void
    {
        $first = self::json($this->controller->token($this->tokenRequest($this->obtainCode())));

        $rotated = $this->controller->token($this->refreshRequest(self::stringNode($first['refresh_token'])));
        self::assertSame(200, $rotated->statusCode);
        $second = self::json($rotated);

        // Immediate replay of the token that just rotated — the race, not the
        // theft: served, with a fresh head on the SAME lineage.
        $replay = $this->controller->token($this->refreshRequest(self::stringNode($first['refresh_token'])));
        self::assertSame(200, $replay->statusCode, 'a within-grace replay was refused instead of raced');
        $third = self::json($replay);
        self::assertNotSame(
            $first['refresh_token'],
            $third['refresh_token'],
            'the grace arm re-minted the presented token verbatim',
        );
        self::assertNotSame($second['refresh_token'], $third['refresh_token']);

        // Nothing was revoked and nothing was consumed twice: exactly one dead
        // refresh row exists (the original rotation), and both access tokens
        // of the family still validate.
        self::assertSame(1, $this->countRevokedRefreshRows());
        self::assertNotNull($this->tokens->validateAccess(self::stringNode($second['access_token'])));
        self::assertNotNull($this->tokens->validateAccess(self::stringNode($third['access_token'])));

        // The raced token still can never CONSUME — the arbiter is intact.
        self::assertNull($this->tokens->consumeRefresh(self::stringNode($first['refresh_token'])));

        // The chain still rotates normally from the race's head.
        $forward = $this->controller->token($this->refreshRequest(self::stringNode($third['refresh_token'])));
        self::assertSame(200, $forward->statusCode);
        self::assertSame(2, $this->countRevokedRefreshRows());
    }

    public function testReuseOneSecondInsideTheWindowIsStillRaced(): void
    {
        $first = self::json($this->controller->token($this->tokenRequest($this->obtainCode())));
        $rotated = $this->controller->token($this->refreshRequest(self::stringNode($first['refresh_token'])));
        $second = self::json($rotated);

        $this->ageRefreshRow(self::stringNode($first['refresh_token']), self::GRACE_MIRROR_SECONDS - 1);

        $replay = $this->controller->token($this->refreshRequest(self::stringNode($first['refresh_token'])));
        self::assertSame(200, $replay->statusCode, 're-use aged to just inside the window must still be the race arm');

        self::assertSame(1, $this->countRevokedRefreshRows());
        self::assertNotNull(
            $this->tokens->validateAccess(self::stringNode($second['access_token'])),
            'the within-window replay cut the lineage',
        );
    }

    public function testReuseBeyondTheWindowStillCutsTheLineage(): void
    {
        $first = self::json($this->controller->token($this->tokenRequest($this->obtainCode())));
        $rotated = $this->controller->token($this->refreshRequest(self::stringNode($first['refresh_token'])));
        $second = self::json($rotated);

        $this->ageRefreshRow(self::stringNode($first['refresh_token']), self::GRACE_MIRROR_SECONDS + 1);

        $replay = $this->controller->token($this->refreshRequest(self::stringNode($first['refresh_token'])));
        self::assertSame(400, $replay->statusCode);
        self::assertSame(OAuthError::INVALID_GRANT, self::json($replay)['error']);

        // The theft signature: the whole family goes, head access token and
        // the current live refresh head included.
        self::assertNull(
            $this->tokens->validateAccess(self::stringNode($second['access_token'])),
            'a beyond-grace replay did not revoke the lineage',
        );
        self::assertNull($this->tokens->consumeRefresh(self::stringNode($second['refresh_token'])));
        self::assertGreaterThanOrEqual(2, $this->countRevokedRefreshRows());
    }

    // =====================================================================
    // Kill-immunity: a cut lineage is not a grace answer (JWT arm (d) twin)
    // =====================================================================

    public function testTheTheftCutIsKillImmuneTheBeheadedLineageNeverAnswers(): void
    {
        $first   = self::json($this->controller->token($this->tokenRequest($this->obtainCode())));
        $rotated = $this->controller->token($this->refreshRequest(self::stringNode($first['refresh_token'])));
        $second  = self::json($rotated);

        // The theft signature lands first: the aged burn replays beyond the
        // window and the cut revokes the WHOLE lineage — the live head, and
        // its access token, included.
        $this->ageRefreshRow(self::stringNode($first['refresh_token']), self::GRACE_MIRROR_SECONDS + 1);
        $cut = $this->controller->token($this->refreshRequest(self::stringNode($first['refresh_token'])));
        self::assertSame(400, $cut->statusCode);
        self::assertSame(OAuthError::INVALID_GRANT, self::json($cut)['error']);
        self::assertSame(0, $this->countLiveRefreshRows(), 'the theft cut left a live head behind');

        // The resurrection vector the liveness gate exists to close: the
        // just-killed head is itself revoked INSIDE the window, so a
        // window-only grace read would find it and mint a fresh pair onto
        // the family the detector had just executed — the one answer the
        // JWT arm's (d) refuses and this port had silently dropped.
        $victim = self::stringNode($second['refresh_token']);
        self::assertNull(
            $this->tokens->refreshReuseWithinGrace($victim),
            'the grace arm answered for a lineage the theft cut deliberately killed',
        );

        // End-to-end on the same dynamic the r1 probe executed: presenting
        // the victim is the beyond-window refusal path (an idempotent
        // re-cut), not a 200 with a fresh pair — and the family stays dead
        // afterwards, no revived chain rotating forward.
        $resurrect = $this->controller->token($this->refreshRequest($victim));
        self::assertSame(400, $resurrect->statusCode, 'the theft cut was resurrected by presenting its own victim');
        self::assertSame(OAuthError::INVALID_GRANT, self::json($resurrect)['error']);
        self::assertNull($this->tokens->validateAccess(self::stringNode($second['access_token'])));
        self::assertSame(0, $this->countLiveRefreshRows());
        self::assertNull($this->tokens->consumeRefresh($victim));
    }

    /**
     * The correlation half of the liveness gate: `live.code_id = stale.code_id`
     * is the whole difference between "MY lineage still has a head" and "some
     * lineage somewhere does". A de-correlated EXISTS — same kind, same
     * revoked/expires shape, no correlation — is invisible to every other test
     * in this class: the kill-immunity test above executes its cut when the
     * table holds ZERO live heads, so it refuses even against a broken oracle.
     * This test is the one state that separates the two: a beheaded family
     * A, and a live head on the table belonging to family B.
     */
    public function testALiveHeadOnAnotherFamilyNeverAnswersForTheBeheadedLineage(): void
    {
        // Family A: issue, then rotate — its birth row becomes the aged burn
        // below, its head the victim the cut will behead INSIDE the window.
        $firstA  = self::json($this->controller->token($this->tokenRequest($this->obtainCode())));
        $rotatedA = $this->controller->token($this->refreshRequest(self::stringNode($firstA['refresh_token'])));
        $secondA  = self::json($rotatedA);

        // Family B: a fresh grant for the same client and user, never touched
        // afterwards. Same user makes the hole sharpest — a cut family reading
        // a sibling family's head is a privilege drift even before it is a
        // resurrection — and the head predicate the EXISTS reads is table-wide,
        // so one live row ANYWHERE is what a de-correlated oracle would find.
        $familyB = self::json($this->controller->token($this->tokenRequest($this->obtainCode())));

        // A's theft signature lands on its own: the aged burn replays beyond
        // the window and the cut executes A's whole lineage.
        $this->ageRefreshRow(self::stringNode($firstA['refresh_token']), self::GRACE_MIRROR_SECONDS + 1);
        $cut = $this->controller->token($this->refreshRequest(self::stringNode($firstA['refresh_token'])));
        self::assertSame(400, $cut->statusCode);
        self::assertSame(OAuthError::INVALID_GRANT, self::json($cut)['error']);

        // The discriminating state, asserted BEFORE the grace read so the null
        // below cannot be bought for free from an empty table: A is beheaded
        // while the table still holds a live refresh head — family B's.
        self::assertGreaterThanOrEqual(
            1,
            $this->countLiveRefreshRows(),
            'the witness requires family B to still hold a live head',
        );

        // A's just-killed head is itself revoked INSIDE the window (the cut's
        // NOW()), so the stale-row half of the grace read matches it exactly;
        // only the correlated liveness check can refuse it. Against the
        // de-correlated EXISTS this is the red: the arm answers A's grant off
        // B's living head.
        $victim = self::stringNode($secondA['refresh_token']);
        self::assertNull(
            $this->tokens->refreshReuseWithinGrace($victim),
            'the grace arm answered for a beheaded lineage from a live head on another family',
        );

        // End-to-end on the same token: the presentation is the refusal path
        // (an idempotent re-cut of A), never a 200 minting a fresh pair onto
        // the executed lineage off a neighbour's pulse.
        $resurrect = $this->controller->token($this->refreshRequest($victim));
        self::assertSame(
            400,
            $resurrect->statusCode,
            'a beheaded lineage answered end-to-end from another family live head',
        );
        self::assertSame(OAuthError::INVALID_GRANT, self::json($resurrect)['error']);
        self::assertNull($this->tokens->consumeRefresh($victim));

        // And family B paid nothing for the cut: its access token still
        // validates and its head still rotates — the liveness that must NOT
        // be readable is still there to be misread by a broken oracle.
        self::assertNotNull(
            $this->tokens->validateAccess(self::stringNode($familyB['access_token'])),
            'the theft cut of family A reached family B',
        );
        $bRotated = $this->controller->token($this->refreshRequest(self::stringNode($familyB['refresh_token'])));
        self::assertSame(200, $bRotated->statusCode, 'a live family could not rotate after a sibling lineage was cut');
        self::assertGreaterThanOrEqual(1, $this->countLiveRefreshRows());
    }

    // =====================================================================
    // Service-level shape of the grace arm
    // =====================================================================

    public function testTheGraceArmAnswersOnlyRotatedRefreshRows(): void
    {
        $first = self::json($this->controller->token($this->tokenRequest($this->obtainCode())));

        $live    = self::stringNode($first['refresh_token']);
        $access  = self::stringNode($first['access_token']);

        // A live (never-rotated) refresh row is not the grace arm's answer.
        self::assertNull($this->tokens->refreshReuseWithinGrace($live));
        // The kind filter holds: an access token can never answer here.
        self::assertNull($this->tokens->refreshReuseWithinGrace($access));
        // A token that does not exist at all.
        self::assertNull($this->tokens->refreshReuseWithinGrace('phlix-ort-not-a-real-token'));
        // Empty input cannot reach the database at all.
        self::assertNull($this->tokens->refreshReuseWithinGrace(''));

        self::assertSame(200, $this->controller->token($this->refreshRequest($live))->statusCode);

        // Now rotated: the grace arm answers, and it consumed nothing —
        // a second grace read still answers.
        self::assertNotNull($this->tokens->refreshReuseWithinGrace($live));
        self::assertNotNull($this->tokens->refreshReuseWithinGrace($live));
        // But consume is still dead for it — the arbiter was never re-armed.
        self::assertNull($this->tokens->consumeRefresh($live));
    }

    // =====================================================================
    // One seam, both ladders
    // =====================================================================

    public function testTheJwtAndOAuthArmsReadOneGraceConstant(): void
    {
        $authManager = new ReflectionClass(AuthManager::class);
        $oauth       = new ReflectionClass(OAuthTokenService::class);

        // Both arms equal the shared kernel...
        self::assertSame(SessionFamily::ROTATION_GRACE_SECONDS, $authManager->getConstant('ROTATION_GRACE_SECONDS'));
        self::assertSame(SessionFamily::ROTATION_GRACE_SECONDS, $oauth->getConstant('REFRESH_REUSE_GRACE_SECONDS'));

        // ...by DELEGATION, not by copied literal: each const definition line
        // must name the seam. Widening either to an inline number reddens this.
        $authSource  = file_get_contents((string) $authManager->getFileName());
        $tokenSource = file_get_contents((string) $oauth->getFileName());
        self::assertIsString($authSource);
        self::assertIsString($tokenSource);
        self::assertMatchesRegularExpression(
            '/ROTATION_GRACE_SECONDS\s*=\s*SessionFamily::ROTATION_GRACE_SECONDS/',
            $authSource,
            'the JWT arm no longer delegates its grace width to the shared seam',
        );
        self::assertMatchesRegularExpression(
            '/REFRESH_REUSE_GRACE_SECONDS\s*=\s*SessionFamily::ROTATION_GRACE_SECONDS/',
            $tokenSource,
            'the OAuth arm no longer delegates its grace width to the shared seam',
        );

        // The aged fixtures above derive from the literal mirror; if the kernel
        // value rotates, the mirror redds (and the window tests move with it).
        self::assertSame(self::GRACE_MIRROR_SECONDS, SessionFamily::ROTATION_GRACE_SECONDS);
    }

    // =====================================================================
    // Helpers
    // =====================================================================

    /**
     * Full code + consent run, returning the issued code (harness mirrored
     * from {@see AuthorizationCodeFlowTest}).
     */
    private function obtainCode(): string
    {
        $request         = new Request();
        $request->method = 'GET';
        $request->path   = '/oauth/authorize';
        $request->query  = [
            'response_type'         => 'code',
            'client_id'             => self::CLIENT_ID,
            'redirect_uri'          => self::REDIRECT,
            'scope'                 => OAuthScopes::PROFILE_READ . ' ' . McpScopes::LIBRARY_READ,
            'code_challenge'        => Pkce::challengeFor(self::VERIFIER),
            'code_challenge_method' => 'S256',
            'state'                 => 'opaque-state-123',
        ];
        $request->userId = self::USER;

        $screen = $this->controller->authorize($request);
        self::assertSame(200, $screen->statusCode, 'the consent screen did not render');

        $pattern = '/name="' . ConsentScreen::FIELD_TICKET . '" value="([a-f0-9]{64})"/';
        if (preg_match($pattern, $screen->body, $m) !== 1) {
            self::fail('no consent ticket in the rendered screen');
        }

        $consent         = new Request();
        $consent->method = 'POST';
        $consent->path   = '/oauth/authorize';
        $consent->body   = [
            ConsentScreen::FIELD_TICKET   => $m[1],
            ConsentScreen::FIELD_DECISION => ConsentScreen::DECISION_ALLOW,
        ];
        $consent->userId = self::USER;

        $approved = $this->controller->consent($consent);
        self::assertSame(302, $approved->statusCode);

        $params = self::redirectParams($approved);
        self::assertArrayHasKey('code', $params, 'the approval redirect carried no code');

        return $params['code'];
    }

    /**
     * @return array<string, string>
     */
    private static function redirectParams(Response $response): array
    {
        $location = $response->headers['Location'] ?? '';
        $query    = parse_url($location, PHP_URL_QUERY);
        if (!is_string($query)) {
            return [];
        }

        $parsed = [];
        parse_str($query, $parsed);

        $out = [];
        foreach ($parsed as $key => $value) {
            if (is_string($value)) {
                $out[(string) $key] = $value;
            }
        }

        return $out;
    }

    /**
     * The authorization-code redemption POST.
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
     * The refresh-grant POST (client-authenticated, no user session).
     */
    private function refreshRequest(string $refreshToken): Request
    {
        $request         = new Request();
        $request->method = 'POST';
        $request->path   = '/oauth/token';
        $request->body   = [
            'grant_type'    => 'refresh_token',
            'client_id'     => self::CLIENT_ID,
            'client_secret' => self::SECRET,
            'refresh_token' => $refreshToken,
        ];
        $request->userId = null;

        return $request;
    }

    /**
     * Age a revoked refresh row's `revoked_at` back to the given number of
     * seconds before the DB clock.
     *
     * The interval width is interpolated from a guarded test-side int —
     * `INTERVAL ? SECOND` is the shape vendored bindMore has been bitten by
     * before (see TokenSessionRepository::findGrant()); the token hash, which
     * IS data, stays bound.
     */
    private function ageRefreshRow(string $token, int $secondsAgo): void
    {
        self::assertGreaterThan(0, $secondsAgo);
        self::assertLessThan(86400, $secondsAgo);

        $this->db->query(
            'UPDATE oauth_tokens SET revoked_at = DATE_SUB(NOW(), INTERVAL ' . $secondsAgo . ' SECOND)'
                . ' WHERE token_hash = :token_hash AND kind = :kind',
            ['token_hash' => hash('sha256', $token), 'kind' => OAuthTokenService::KIND_REFRESH],
        );
    }

    private function countRevokedRefreshRows(): int
    {
        /** @var mixed $rows */
        $rows = $this->db->query(
            'SELECT COUNT(*) AS c FROM oauth_tokens WHERE kind = :kind AND revoked_at IS NOT NULL',
            ['kind' => OAuthTokenService::KIND_REFRESH],
        );

        return Narrow::castInt(Narrow::rows($rows)[0]['c']);
    }

    /**
     * The grace arm's liveness witness: refresh rows still unrevoked and
     * unexpired (the exact head predicate of the EXISTS in
     * refreshReuseWithinGrace — a lineage with zero of these is beheaded).
     */
    private function countLiveRefreshRows(): int
    {
        /** @var mixed $rows */
        $rows = $this->db->query(
            'SELECT COUNT(*) AS c FROM oauth_tokens'
                . ' WHERE kind = :kind AND revoked_at IS NULL AND expires_at > NOW()',
            ['kind' => OAuthTokenService::KIND_REFRESH],
        );

        return Narrow::castInt(Narrow::rows($rows)[0]['c']);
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
}
