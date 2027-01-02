<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Auth;

use Phlix\Hub\Auth\AuthManager;
use Phlix\Hub\Auth\JwtHandler;
use Phlix\Hub\Auth\PasswordHasher;
use Phlix\Hub\Auth\PasswordResetService;
use Phlix\Hub\Auth\TokenSessionRepository;
use Phlix\Hub\Auth\UserRepository;
use Phlix\Hub\Common\Logger\AuditLogger;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Common\RateLimit\RateLimiter;
use Phlix\Hub\Console\Commands\UserDeleteCommand;
use Phlix\Hub\Mcp\McpScopes;
use Phlix\Hub\Mcp\McpTokenService;
use Phlix\Hub\OAuth\OAuthGrant;
use Phlix\Hub\OAuth\OAuthScopes;
use Phlix\Hub\OAuth\OAuthTokenService;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Workerman\MySQL\Connection;

/**
 * S-hub-identity-03 / S-hub-identity-03b: user deletion transactionally
 * revokes EVERY credential the account ever minted — OAuth grants, MCP
 * personal access tokens, and login session families.
 *
 * The finding: deleting a hub account left its OAuth tokens live until the
 * TTL — a ghost identity kept rotating refresh tokens for thirty days
 * ({@see OAuthTokenService::REFRESH_TTL_SECONDS}) — while its MCP personal
 * access tokens stayed valid for ninety ({@see McpTokenService::DEFAULT_TTL_SECONDS})
 * because mcp_tokens carries no FK to users, and the login family only went
 * dark through the 055 FK CASCADE, invisible to the service-level law. The
 * cure rides the S-hub-identity-07 transaction: the delete arms of
 * {@see UserRepository::deleteGuardingLastAdmin()} run
 * {@see UserRepository::revokeAllCredentialsForUser()} — OAuth revoke, MCP
 * revoke, family revoke — as the persist's first legs, so BEGIN → LOCK →
 * guard → REVOKE × 3 → DELETE → COMMIT makes identity and credentials go
 * dark together, or neither does. S-identity-005 promoted that trio from a
 * private delete-only helper to the estate's one revoke-all SSOT and made
 * the reason a parameter, so both password doors now run the identical
 * primitive with their own reason; the two cases at the end of this file
 * pin the primitive standalone and the delete path's zero-behavior
 * delegation to it.
 *
 * Unlike {@see LastAdminAtomicGuardTest} — whose store models `users` only
 * and pins the transaction SHAPE — this recorder keeps live `oauth_tokens`,
 * `mcp_tokens`, `auth_token_sessions` and `users` tables with the same
 * predicate semantics the real UPDATEs carry (`revoked_at IS NULL`,
 * `expires_at > NOW()`, `status = 'active'`) — and models the MCP liveness
 * JOIN's predicate (`u.id = m.user_id` over committed users) too, so it can
 * assert each revoke's EFFECT: real service code, real
 * {@see UserDeleteCommand}, refresh consumption actually refused after the
 * delete. Every SQL string is matched by exact equality against the src
 * literals (duplicated here as the tripwire — a stripped leg or a widened
 * predicate lands in the unclassified-SQL throw or fails an assertion,
 * mirroring the B2 precedent).
 *
 * Each leg is also pinned surgically at the store: pre-revoked rows keep
 * their original stamp, another user's rows are never touched, and an empty
 * user id issues no query at all.
 *
 * S-tunnel-25 extends the seam: the delete primitive now also hard-purges
 * the user's client_relay_tokens / relay_user_quotas /
 * federation_admin_delegations rows inside the same transaction, and this
 * recorder models those three stores so the ordering and the rollback
 * atomicity of the purge legs are pinned the same way the revoke legs are.
 *
 * S-identity-027 (finding hub-identity-030) adds the fifth leg: the delete
 * primitive also purges any `auth_signup_guard` election row naming the
 * deleted user, so a vanished first-admin can never strand the mutex and
 * block every future self-election. The recorder models that store too —
 * the leg's ORDER, its surgical `user_id =` predicate (a non-holder delete
 * sweeps nothing) and its rollback atomicity are pinned exactly as the
 * other purge legs are.
 *
 * @package Phlix\Hub\Tests\Unit\Auth
 */
final class UserDeletionCredentialTeardownTest extends TestCase
{
    // --- users-side SQL (verbatim src/Auth/UserRepository.php) ------------
    private const SQL_LOCK = 'SELECT id FROM users WHERE is_admin = 1 FOR UPDATE';
    private const SQL_COUNT = 'SELECT COUNT(*) AS c FROM users WHERE is_admin = 1';
    private const SQL_DELETE = 'DELETE FROM users WHERE id = :id';
    private const SQL_FIND_BY_USERNAME = 'SELECT id, username, email, password_hash, display_name, is_admin'
        . ', created_at, updated_at FROM users WHERE username = :username';
    private const SQL_FIND_BY_EMAIL = 'SELECT id, username, email, password_hash, display_name, is_admin'
        . ', created_at, updated_at FROM users WHERE email = :email';
    private const SQL_FIND_BY_ID = 'SELECT id, username, email, password_hash, display_name, is_admin'
        . ', created_at, updated_at FROM users WHERE id = :id';
    // The rotation write both password doors run before the revoke handoff
    // (verbatim src/Auth/UserRepository.php::update() for a password-only
    // payload, S-identity-005).
    private const SQL_UPDATE_PASSWORD = 'UPDATE users SET password_hash = :password_hash WHERE id = :id';

    // --- oauth-side SQL (verbatim src/OAuth/OAuthTokenService.php) --------
    private const SQL_REVOKE_USER = 'UPDATE oauth_tokens SET revoked_at = NOW()'
        . ' WHERE user_id = :user_id AND revoked_at IS NULL';
    private const SQL_CONSUME_UPDATE = 'UPDATE oauth_tokens SET revoked_at = NOW()'
        . ' WHERE token_hash = :token_hash AND kind = :kind'
        . ' AND revoked_at IS NULL AND expires_at > NOW()';
    private const SQL_CONSUME_SELECT = 'SELECT id, kind, client_id, user_id, scopes, code_id FROM oauth_tokens'
        . ' WHERE token_hash = :token_hash LIMIT 1';
    private const SQL_LOOKUP_ACTIVE = 'SELECT id, kind, client_id, user_id, scopes, code_id FROM oauth_tokens'
        . ' WHERE token_hash = :token_hash AND kind = :kind'
        . ' AND revoked_at IS NULL AND expires_at > NOW() LIMIT 1';

    // --- mcp-side SQL (verbatim src/Mcp/McpTokenService.php) --------------
    private const SQL_MCP_REVOKE = 'UPDATE mcp_tokens SET revoked_at = NOW()'
        . ' WHERE user_id = :user_id AND revoked_at IS NULL';
    private const SQL_MCP_VALIDATE = 'SELECT m.id, m.user_id, m.scopes FROM mcp_tokens m'
        . ' JOIN users u ON u.id = m.user_id'
        . ' WHERE m.token_hash = :token_hash'
        . ' AND m.revoked_at IS NULL'
        . ' AND m.expires_at > NOW()'
        . ' LIMIT 1';

    // --- session-side SQL (verbatim src/Auth/TokenSessionRepository.php) --
    private const SQL_SESSION_REVOKE = "UPDATE auth_token_sessions SET status = 'revoked', revoke_reason = :reason,"
        . " revoked_at = NOW() WHERE user_id = :user_id AND status = 'active'";

    // --- relay-identity SQL (verbatim src/Auth/UserRepository.php, S-tunnel-25) --
    private const SQL_RELAY_PURGE = 'DELETE FROM client_relay_tokens WHERE user_id = :user_id';
    private const SQL_QUOTA_PURGE = 'DELETE FROM relay_user_quotas WHERE user_id = :user_id';
    private const SQL_DELEGATION_PURGE = 'DELETE FROM federation_admin_delegations WHERE user_id = :user_id';

    // --- auth_signup_guard SQL (verbatim src/Auth/UserRepository.php, S-identity-027) --
    private const SQL_GUARD_PURGE = 'DELETE FROM auth_signup_guard WHERE user_id = :user_id';

    /** Marker `revoked_at` on a pre-revoked seed — must survive untouched. */
    private const PRE_REVOKED_AT = 123;

    /** @var array<string, array<string, mixed>> committed users, keyed by username */
    private array $committed = [];

    /** @var array<string, array<string, mixed>> oauth_tokens rows, keyed by row id */
    private array $tokens = [];

    /** @var array<string, array<string, mixed>> mcp_tokens rows, keyed by row id */
    private array $mcpTokens = [];

    /** @var array<string, array<string, mixed>> auth_token_sessions rows, keyed by session id */
    private array $sessions = [];

    /** @var array<string, array<string, mixed>> client_relay_tokens rows, keyed by row id */
    private array $relayTokens = [];

    /** @var array<string, array<string, mixed>> relay_user_quotas rows, keyed by row id */
    private array $quotas = [];

    /** @var array<string, array<string, mixed>> federation_admin_delegations rows, keyed by row id */
    private array $delegations = [];

    /** @var array<string, array<string, mixed>> auth_signup_guard rows, keyed by guard_key (the real PRIMARY KEY) */
    private array $guardRows = [];

    /** @var list<string> transaction-protocol events (BEGIN/LOCK/REVOKE/MCP_REVOKE/FAMILY_REVOKE/RELAY_PURGE/QUOTA_PURGE/DELEGATION_PURGE/GUARD_PURGE/WRITE/COMMIT/ROLLBACK) */
    private array $events = [];

    /** @var list<callable(): void> writes staged inside the open transaction */
    private array $pending = [];

    private bool $inTx = false;

    private bool $failNextWrite = false;

    /** Every query() call is counted so "no query at all" is assertable. */
    private int $queryCount = 0;

    private int $tokenSeq = 0;

    private int $mcpSeq = 0;

    private int $relaySeq = 0;

    private Connection $db;

    #[\Override]
    protected function setUp(): void
    {
        $this->committed = [];
        $this->tokens = [];
        $this->mcpTokens = [];
        $this->sessions = [];
        $this->relayTokens = [];
        $this->quotas = [];
        $this->delegations = [];
        $this->guardRows = [];
        $this->events = [];
        $this->pending = [];
        $this->inTx = false;
        $this->failNextWrite = false;
        $this->queryCount = 0;
        $this->tokenSeq = 0;
        $this->mcpSeq = 0;
        $this->relaySeq = 0;
        $this->db = $this->makeRecorder();
    }

    /**
     * Control leg: without it every post-delete refusal below could be
     * vacuous (a fake that refuses everything passes the "gone" assertions).
     * This pins that the SAME real service accepts the pair before the
     * delete, including the single-use refresh rotation itself.
     */
    public function testGrantsAreLiveAndRotationWorksBeforeTheDelete(): void
    {
        $this->seedUser('u-1', 'alice', 1);
        $this->seedUser('u-2', 'bob', 1);
        $this->seedUser('u-3', 'carol', 0);
        [$access, $refresh] = $this->seedGrant('u-3', 'client-1');

        $service = new OAuthTokenService($this->db);

        $grant = $service->validateAccess($access);
        self::assertInstanceOf(OAuthGrant::class, $grant);
        self::assertSame('u-3', $grant->userId);
        self::assertSame('client-1', $grant->clientId);

        $rotated = $service->consumeRefresh($refresh);
        self::assertInstanceOf(OAuthGrant::class, $rotated);
        self::assertSame('u-3', $rotated->userId);
        // Strictly single-use: the consume UPDATE stamped revoked_at, so the
        // re-presentation must already be refused. Proves the fake models
        // revocation, not just hash lookup.
        self::assertNull($service->consumeRefresh($refresh));
    }

    /**
     * THE acceptance test: the CLI delete orders BEGIN → LOCK → REVOKE →
     * MCP_REVOKE → FAMILY_REVOKE → RELAY_PURGE → QUOTA_PURGE →
     * DELEGATION_PURGE → GUARD_PURGE → WRITE → COMMIT and, afterwards, every
     * credential of the deleted user is dark — access validation and the
     * 30-day rotation chain refuse, the 90-day MCP personal access token
     * refuses, the whole login family reads revoked, and the user's three
     * relay-identity tables hold ZERO rows for her (S-tunnel-25) — while
     * another user's grant, token, family, tokens, quotas and delegations
     * on the same stores stay live (surgical).
     */
    public function testDeleteViaCommandRevokesEveryGrantBeforeRemovingUser(): void
    {
        $this->seedUser('u-1', 'alice', 1);
        $this->seedUser('u-2', 'bob', 1);
        $this->seedUser('u-3', 'carol', 0);
        $this->seedUser('u-9', 'dave', 0);
        [$access1, $refresh1] = $this->seedGrant('u-3', 'client-1');
        [$access2, $refresh2] = $this->seedGrant('u-3', 'client-2');
        [$daveAccess, $daveRefresh] = $this->seedGrant('u-9', 'client-1');
        [$carolPat, ] = $this->seedMcpToken('u-3');
        [$davePat, ] = $this->seedMcpToken('u-9');
        $this->seedSession('s-carol-1', 'u-3');
        $this->seedSession('s-carol-2', 'u-3');
        $this->seedSession('s-dave-1', 'u-9');
        $this->seedRelayToken('u-3');
        $this->seedRelayToken('u-3');
        $this->seedRelayToken('u-9');
        $this->seedQuota('u-3');
        $this->seedQuota('u-3');
        $this->seedQuota('u-9');
        $this->seedDelegation('u-3');
        $this->seedDelegation('u-9');
        // carol IS the elected first admin (holds the mutex); dave holds an
        // unrelated guard row under a different key — the table's PRIMARY
        // KEY is guard_key, so two holders cannot share one key.
        $this->seedGuardRow('u-3');
        $this->seedGuardRow('u-9', 'unrelated-election');

        $service = new OAuthTokenService($this->db);
        $mcp = new McpTokenService($this->db);
        self::assertNotNull($service->validateAccess($access2));
        self::assertNotNull($service->validateAccess($daveAccess));
        // Controls (anti-vacuity): the fake serves live PATs and live
        // families before the delete, exactly as the real store does.
        self::assertNotNull($mcp->validate($carolPat));
        self::assertNotNull($mcp->validate($davePat));
        self::assertSame('active', $this->sessions['s-carol-1']['status']);
        // Controls for the S-tunnel-25 legs: the relay stores really carry
        // the seeded rows before the delete (the purge assertions below are
        // not vacuous against an empty store).
        self::assertCount(2, $this->relayRowsOf('u-3'));
        self::assertCount(2, $this->quotaRowsOf('u-3'));
        self::assertCount(1, $this->delegationRowsOf('u-3'));
        self::assertCount(1, $this->guardRowsOf('u-3'));
        self::assertCount(1, $this->guardRowsOf('u-9'));

        $tester = $this->deleteTester();
        $exit = $tester->execute(['user' => 'carol', '--force' => true]);

        self::assertSame(Command::SUCCESS, $exit);
        self::assertSame('Deleted user "carol" (u-3).', trim($tester->getDisplay()));
        // The six teardown legs order strictly before the WRITE (the user
        // DELETE), each after the OAuth leg: dropping one, or reordering it
        // after the row dies, reddens this exact-match (and that leg's
        // post-delete refusals below).
        self::assertSame(
            ['BEGIN', 'LOCK', 'REVOKE', 'MCP_REVOKE', 'FAMILY_REVOKE',
                'RELAY_PURGE', 'QUOTA_PURGE', 'DELEGATION_PURGE', 'GUARD_PURGE', 'WRITE', 'COMMIT'],
            $this->events
        );

        self::assertArrayNotHasKey('carol', $this->committed);
        // Both of carol's grants go dark — access AND the rotation door:
        // consuming her refresh post-delete is the ghost-30-day bug.
        self::assertNull($service->validateAccess($access1));
        self::assertNull($service->validateAccess($access2));
        self::assertNull($service->consumeRefresh($refresh1));
        self::assertNull($service->consumeRefresh($refresh2));
        // Her MCP personal access token goes dark with the account — the
        // ghost-90-day bug. mcp_tokens carries no FK to users, so this
        // service leg is the ONLY revocation that fires at all.
        self::assertNull($mcp->validate($carolPat));
        // The login family is stamped revoked at the service level, reason
        // and stamp included — the 055 CASCADE alone would leave the rows
        // readable through any path that skips the FK (and the cascade does
        // not carry a reason).
        self::assertSame('revoked', $this->sessions['s-carol-1']['status']);
        self::assertSame('revoked', $this->sessions['s-carol-2']['status']);
        self::assertSame('user_deleted', $this->sessions['s-carol-1']['revoke_reason']);
        self::assertNotNull($this->sessions['s-carol-1']['revoked_at']);
        // Surgical: dave shares client-1 with carol and must be untouched —
        // a revoke predicate that dropped `user_id =` would go red here.
        self::assertNotNull($service->validateAccess($daveAccess));
        self::assertInstanceOf(
            OAuthGrant::class,
            $service->consumeRefresh($daveRefresh),
            'another user rotation on the same client must survive the teardown'
        );
        self::assertNotNull($mcp->validate($davePat));
        self::assertSame('active', $this->sessions['s-dave-1']['status']);
        // S-tunnel-25 acceptance: the deleted user leaves ZERO rows in the
        // three relay-identity tables — hard deletes, staged at COMMIT with
        // the rest of the teardown. A purge leg that dropped its user_id
        // predicate, or that stamped revoked_at instead of deleting, would
        // leave rows here (the store keeps no tombstones to hide behind).
        self::assertSame([], $this->relayRowsOf('u-3'), 'deleted user must leave no relay tokens');
        self::assertSame([], $this->quotaRowsOf('u-3'), 'deleted user must leave no quota rows');
        self::assertSame([], $this->delegationRowsOf('u-3'), 'deleted user must leave no delegations');
        // S-identity-027 acceptance: the deleted holder leaves NO guard row
        // — a stranded row is the permanent self-election block this finding
        // is about (the store keeps no tombstones to hide behind).
        self::assertSame([], $this->guardRowsOf('u-3'), 'deleted holder must leave no guard row');
        // Surgical across the new legs too: dave's rows in every store live on.
        self::assertCount(1, $this->relayRowsOf('u-9'));
        self::assertCount(1, $this->quotaRowsOf('u-9'));
        self::assertCount(1, $this->delegationRowsOf('u-9'));
        self::assertCount(1, $this->guardRowsOf('u-9'), 'a non-holder delete must sweep no other user election');
    }

    /**
     * The failing-persist arm: when the user DELETE throws mid-transaction,
     * the rollback must discard ALL THREE staged revokes exactly as it
     * discards the row removal — no half-deleted state where the identity
     * lives with its credentials dark.
     */
    public function testPersistFailureRollbackDiscardsTheRevoke(): void
    {
        $this->seedUser('u-1', 'alice', 1);
        $this->seedUser('u-2', 'bob', 1);
        $this->seedUser('u-3', 'carol', 0);
        [$access, $refresh] = $this->seedGrant('u-3', 'client-1');
        [$carolPat, ] = $this->seedMcpToken('u-3');
        $this->seedSession('s-carol-1', 'u-3');
        $this->seedRelayToken('u-3');
        $this->seedQuota('u-3');
        $this->seedDelegation('u-3');
        $this->seedGuardRow('u-3');

        $mcp = new McpTokenService($this->db);
        self::assertNotNull($mcp->validate($carolPat));

        $this->failNextWrite = true;

        $tester = $this->deleteTester();
        $exit = $tester->execute(['user' => 'carol', '--force' => true]);

        self::assertSame(Command::FAILURE, $exit);
        self::assertSame('User deletion failed: db down', trim($tester->getDisplay()));
        self::assertSame(
            ['BEGIN', 'LOCK', 'REVOKE', 'MCP_REVOKE', 'FAMILY_REVOKE',
                'RELAY_PURGE', 'QUOTA_PURGE', 'DELEGATION_PURGE', 'GUARD_PURGE', 'WRITE', 'ROLLBACK'],
            $this->events
        );

        // All legs were attempted and none landed:
        self::assertArrayHasKey('carol', $this->committed);
        $service = new OAuthTokenService($this->db);
        self::assertNotNull($service->validateAccess($access));
        self::assertInstanceOf(OAuthGrant::class, $service->consumeRefresh($refresh));
        self::assertNotNull($mcp->validate($carolPat));
        self::assertSame('active', $this->sessions['s-carol-1']['status']);
        self::assertNull($this->sessions['s-carol-1']['revoked_at']);
        // The staged relay purges roll back with everything else (S-tunnel-25):
        // a half-deleted state where the user row lives but her live tunnel
        // token was already swept is exactly the inconsistency this pin holds
        // shut.
        self::assertCount(1, $this->relayRowsOf('u-3'));
        self::assertCount(1, $this->quotaRowsOf('u-3'));
        self::assertCount(1, $this->delegationRowsOf('u-3'));
        // S-identity-027 atomicity pin: the staged guard purge rolls back
        // with the DELETE — the user row and her election row survive (or
        // vanish) together, never one without the other.
        self::assertCount(1, $this->guardRowsOf('u-3'), 'rolled-back teardown must restore the guard row');
    }

    /**
     * CLI refusal arm of the last-admin guard: the advisory count fires
     * first, so the transaction (and with it any revoke) never starts and
     * the sole admin's grants stay live.
     */
    public function testSoleAdminCliRefusalStartsNoTransactionAndWritesNoRevoke(): void
    {
        $this->seedUser('u-1', 'alice', 1);
        [$access, $refresh] = $this->seedGrant('u-1', 'client-1');

        $tester = $this->deleteTester();
        $exit = $tester->execute(['user' => 'alice', '--force' => true]);

        self::assertSame(Command::FAILURE, $exit);
        self::assertSame('Cannot delete the last admin.', trim($tester->getDisplay()));
        self::assertSame([], $this->events);

        $service = new OAuthTokenService($this->db);
        self::assertNotNull($service->validateAccess($access));
        self::assertNotNull($service->consumeRefresh($refresh));
    }

    /**
     * Repository-level arm: the locked guard refuses the sole admin before
     * the persist closure runs, so the REVOKE never even appears in the
     * transaction — the refusal is zero-write, revoke included.
     */
    public function testSoleAdminGuardRefusalSkipsTheRevokeBeforePersist(): void
    {
        $this->seedUser('u-1', 'alice', 1);
        [$access, $refresh] = $this->seedGrant('u-1', 'client-1');

        self::assertFalse((new UserRepository($this->db))->deleteGuardingLastAdmin('u-1'));
        self::assertSame(['BEGIN', 'LOCK', 'ROLLBACK'], $this->events);

        $service = new OAuthTokenService($this->db);
        self::assertNotNull($service->validateAccess($access));
        self::assertNotNull($service->consumeRefresh($refresh));
    }

    /**
     * Direct store semantics of the new service leg: exact predicate.
     * Only the named user's rows go dark, only rows not already revoked,
     * the count reports what was stamped, and the empty-user guard issues
     * NO query at all (a bare '' must never become `user_id = ''` surgery).
     */
    public function testRevokeForUserIsSurgicalAtTheStore(): void
    {
        [$carolAccess, $carolRefresh] = $this->seedGrant('u-3', 'client-1');
        $preRevokedId = $this->seedTokenRow('u-3', OAuthTokenService::KIND_ACCESS, 'client-1', self::PRE_REVOKED_AT);
        [$daveAccess, $daveRefresh] = $this->seedGrant('u-9', 'client-2');

        $service = new OAuthTokenService($this->db);

        self::assertSame(0, $service->revokeForUser(''));
        self::assertSame(0, $this->queryCount, 'the empty-user guard must issue no query');

        self::assertSame(2, $service->revokeForUser('u-3'));

        self::assertNull($service->validateAccess($carolAccess));
        self::assertNull($service->consumeRefresh($carolRefresh));
        // A row already revoked keeps its original stamp — the predicate's
        // `revoked_at IS NULL` half is load-bearing for the count and for
        // not clobbering forensic timestamps.
        self::assertSame(
            self::PRE_REVOKED_AT,
            $this->tokens[$preRevokedId]['revoked_at'],
            'pre-revoked rows must not be re-stamped'
        );
        // Untouched neighbour — different user, and the shared-client case
        // lives in the command test above:
        self::assertNotNull($service->validateAccess($daveAccess));
        self::assertInstanceOf(OAuthGrant::class, $service->consumeRefresh($daveRefresh));
    }

    /**
     * Direct store semantics of the MCP leg (S-hub-identity-03b): exact
     * predicate. Only the named user's live rows go dark, the count reports
     * what was stamped, and the empty-user guard issues NO query at all.
     */
    public function testMcpRevokeAllForUserIsSurgicalAtTheStore(): void
    {
        $this->seedUser('u-3', 'carol', 0);
        $this->seedUser('u-9', 'dave', 0);
        [$carolPat, ] = $this->seedMcpToken('u-3');
        [, $preRevokedId] = $this->seedMcpToken('u-3', self::PRE_REVOKED_AT);
        [$davePat, ] = $this->seedMcpToken('u-9');

        $service = new McpTokenService($this->db);

        self::assertSame(0, $service->revokeAllForUser(''));
        self::assertSame(0, $this->queryCount, 'the empty-user guard must issue no query');

        self::assertSame(1, $service->revokeAllForUser('u-3'));

        self::assertNull($service->validate($carolPat));
        // A row already revoked keeps its original stamp — the predicate's
        // `revoked_at IS NULL` half is load-bearing for the count and for
        // not clobbering forensic timestamps.
        self::assertSame(
            self::PRE_REVOKED_AT,
            $this->mcpTokens[$preRevokedId]['revoked_at'],
            'pre-revoked rows must not be re-stamped'
        );
        self::assertNotNull($service->validate($davePat));
    }

    /**
     * Direct store semantics of the session-family leg (S-hub-identity-03b):
     * exact predicate. Only the named user's ACTIVE rows flip, the reason
     * rides the UPDATE, an already-revoked member keeps its original forensic
     * stamp and reason, and the empty-user guard issues no query at all.
     */
    public function testSessionRevokeAllForUserIsSurgicalAtTheStore(): void
    {
        $this->seedSession('s-1', 'u-3');
        $this->seedSession('s-2', 'u-3');
        $this->seedSession('s-3', 'u-3', 'revoked', self::PRE_REVOKED_AT, 'logout');
        $this->seedSession('s-4', 'u-9');

        $repo = new TokenSessionRepository($this->db);

        self::assertSame(0, $repo->revokeAllForUser('', 'user_deleted'));
        self::assertSame(0, $this->queryCount, 'the empty-user guard must issue no query');

        self::assertSame(2, $repo->revokeAllForUser('u-3', 'user_deleted'));

        self::assertSame('revoked', $this->sessions['s-1']['status']);
        self::assertSame('user_deleted', $this->sessions['s-1']['revoke_reason']);
        self::assertNotNull($this->sessions['s-1']['revoked_at']);
        self::assertSame('revoked', $this->sessions['s-2']['status']);
        self::assertSame(self::PRE_REVOKED_AT, $this->sessions['s-3']['revoked_at']);
        self::assertSame('logout', $this->sessions['s-3']['revoke_reason']);
        self::assertSame('active', $this->sessions['s-4']['status']);
    }

    /**
     * The second belt of S-hub-identity-03b: a PAT whose owning user row is
     * gone (or never existed — e.g. a raw-SQL deletion that skipped the
     * service legs) is refused by the liveness JOIN alone, while the row
     * itself is otherwise clean. The control (a live user's PAT through the
     * same arm) pins that the fake models user LIVENESS, not emptiness.
     */
    public function testGhostPatIsRefusedByTheLivenessArmAlone(): void
    {
        $this->seedUser('u-3', 'carol', 0);
        [$ghostPat, ] = $this->seedMcpToken('u-nope');
        [$livePat, ] = $this->seedMcpToken('u-3');

        $service = new McpTokenService($this->db);

        self::assertNull($service->validate($ghostPat));
        self::assertNotNull($service->validate($livePat));
    }

    /**
     * S-identity-005, the SSOT law: the trio that used to be a private
     * delete-only helper is now the ONE public primitive
     * {@see UserRepository::revokeAllCredentialsForUser()}, and the reason
     * is a parameter so both password doors run the identical code with
     * their own vocabulary. Driving it directly over the recorder proves
     * the primitive fires ALL THREE legs — OAuth revokeForUser, MCP
     * revokeAllForUser, session revokeAllForUser — in that order, and the
     * session leg carries the CALLER's reason (not a hardcoded
     * 'user_deleted'), which is exactly the widening the doors depend on.
     */
    public function testRevokeAllCredentialsPrimitiveFiresAllThreeLegsWithTheCallersReason(): void
    {
        $this->seedUser('u-3', 'carol', 0);
        $this->seedUser('u-9', 'dave', 0);
        [$carolAccess, $carolRefresh] = $this->seedGrant('u-3', 'client-1');
        [$daveAccess, ] = $this->seedGrant('u-9', 'client-1');
        [$carolPat, ] = $this->seedMcpToken('u-3');
        [$davePat, ] = $this->seedMcpToken('u-9');
        $this->seedSession('s-carol-1', 'u-3');
        $this->seedSession('s-dave-1', 'u-9');

        $repo = new UserRepository($this->db);

        // A door reason, not the delete reason — the primitive is the door's
        // tool now, so the session leg must stamp THIS word.
        $repo->revokeAllCredentialsForUser('u-3', 'password_changed');

        self::assertSame(
            ['REVOKE', 'MCP_REVOKE', 'FAMILY_REVOKE'],
            $this->events,
            'the primitive is the whole trio in the delete order — dropping or reordering a leg is caught here',
        );

        // All three families of carol go dark, each through its real service
        // leg (the recorder serves the real UPDATE SQL).
        $oauth = new OAuthTokenService($this->db);
        $mcp = new McpTokenService($this->db);
        self::assertNull($oauth->validateAccess($carolAccess), 'OAuth leg fired');
        self::assertNull($oauth->consumeRefresh($carolRefresh), 'OAuth leg fired across the refresh door too');
        self::assertNull($mcp->validate($carolPat), 'MCP leg fired');
        self::assertSame('revoked', $this->sessions['s-carol-1']['status'], 'session leg fired');
        self::assertSame(
            'password_changed',
            $this->sessions['s-carol-1']['revoke_reason'],
            'the session leg carries the caller reason, not the delete reason — the door widening is load-bearing',
        );

        // Surgical: dave shares client-1 and lives on across all three stores.
        self::assertNotNull($oauth->validateAccess($daveAccess));
        self::assertNotNull($mcp->validate($davePat));
        self::assertSame('active', $this->sessions['s-dave-1']['status']);
    }

    /**
     * S-identity-005, the zero-behavior differential: the delete seam now
     * DELEGATES to the primitive instead of holding its own inline trio, so
     * the legs it fires must be byte-identical to a direct primitive call —
     * same three events, same order, and the session leg still stamped
     * 'user_deleted' (the delete seam's reason is unchanged by the
     * extraction). A delegation that dropped a leg, reordered one, or lost
     * the delete reason reddens this against the shape the primitive alone
     * produces above.
     */
    public function testDeletePathDelegatesToThePrimitiveWithZeroBehaviorChange(): void
    {
        // Arm B first: a direct primitive call over a fresh recorder captures
        // the exact trio the primitive emits. setUp() rebuilds the recorder
        // and every store, so the two arms never share a ledger.
        $this->seedUser('u-3', 'carol', 0);
        $this->seedSession('s-carol-direct', 'u-3');
        $this->seedGrant('u-3', 'client-1');
        $this->seedMcpToken('u-3');
        (new UserRepository($this->db))->revokeAllCredentialsForUser('u-3', 'user_deleted');
        $directLegs = $this->events;
        self::assertSame(['REVOKE', 'MCP_REVOKE', 'FAMILY_REVOKE'], $directLegs);

        // Arm A: the delete seam (guarded path) on a clean recorder — reason
        // must stay 'user_deleted' and the revoke legs must be the same trio.
        $this->setUp();
        $this->seedUser('u-1', 'alice', 1);
        $this->seedUser('u-3', 'carol', 0);
        $this->seedSession('s-carol-del', 'u-3');
        $this->seedGrant('u-3', 'client-1');
        $this->seedMcpToken('u-3');
        (new UserRepository($this->db))->deleteGuardingLastAdmin('u-3');

        $deleteRevokeLegs = array_values(array_filter(
            $this->events,
            static fn (string $e): bool => in_array($e, ['REVOKE', 'MCP_REVOKE', 'FAMILY_REVOKE'], true),
        ));

        self::assertSame(
            $directLegs,
            $deleteRevokeLegs,
            'the delete path fires the primitive trio exactly — the extraction is zero-behavior',
        );
        self::assertSame('user_deleted', $this->sessions['s-carol-del']['revoke_reason']);
    }

    /**
     * S-identity-005 (relocated from the door): the primitive's session leg
     * is cap-free by construction — the user-keyed bulk UPDATE carries no
     * LIMIT — so a 201-family account dies whole. The doors depend on this
     * because they now route through the primitive; the end-state proof
     * lives here (real SQL over the recorder) rather than behind a mocked
     * store, so a capped predicate reintroduced into the primitive is caught
     * at its source.
     */
    public function testPrimitiveSessionLegIsCapFreeAcrossTheWholeAccount(): void
    {
        $this->seedUser('u-3', 'carol', 0);
        for ($n = 1; $n <= 201; $n++) {
            $this->seedSession('s-' . $n, 'u-3');
        }

        (new UserRepository($this->db))->revokeAllCredentialsForUser('u-3', 'password_reset');

        $survivors = array_keys(array_filter(
            $this->sessions,
            static fn (array $row): bool => ($row['user_id'] ?? null) === 'u-3' && $row['status'] === 'active',
        ));
        self::assertSame([], $survivors, 'no family may outlive the primitive — the 201st included');
        self::assertCount(201, array_filter(
            $this->sessions,
            static fn (array $row): bool => ($row['user_id'] ?? null) === 'u-3' && $row['status'] === 'revoked',
        ));
    }

    // ------------------------------------------------------------------ //

    /**
     * S-identity-005 acceptance, the changePassword door end-to-end: drive
     * the REAL {@see AuthManager::changePassword()} over a REAL
     * {@see UserRepository} on the recorder, so the pin judges the whole
     * chain — after a successful change, OAuth revokeForUser, MCP
     * revokeAllForUser AND session revokeAllForUser all fired (all three
     * legs in the delete order) with THIS door's reason 'password_changed',
     * and the credentials really went dark while another user's stay live.
     * This is the door-side twin of the primitive test above: it proves the
     * door hands off to the SSOT rather than firing a lone session leg.
     */
    public function testChangePasswordDoorFiresAllThreeLegsWithItsReasonEndToEnd(): void
    {
        $this->seedUserWithPassword('u-3', 'carol', 0, 'current-secret');
        $this->seedUser('u-9', 'dave', 0);
        [$access, $refresh] = $this->seedGrant('u-3', 'client-1');
        [$daveAccess, ] = $this->seedGrant('u-9', 'client-1');
        [$pat, ] = $this->seedMcpToken('u-3');
        [$davePat, ] = $this->seedMcpToken('u-9');
        $this->seedSession('s-carol-1', 'u-3');
        $this->seedSession('s-dave-1', 'u-9');

        $manager = $this->managerOverRecorder();

        $manager->changePassword('u-3', 'current-secret', 'brand-new-secret', '203.0.113.50');

        self::assertSame(
            ['WRITE', 'REVOKE', 'MCP_REVOKE', 'FAMILY_REVOKE'],
            $this->events,
            'the change door runs the write then the whole trio through the SSOT',
        );

        $oauth = new OAuthTokenService($this->db);
        $mcp = new McpTokenService($this->db);
        self::assertNull($oauth->validateAccess($access), 'OAuth leg fired on the change door');
        self::assertNull($oauth->consumeRefresh($refresh), 'OAuth refresh door dark on the change door');
        self::assertNull($mcp->validate($pat), 'MCP leg fired on the change door');
        self::assertSame('revoked', $this->sessions['s-carol-1']['status'], 'session leg fired on the change door');
        self::assertSame('password_changed', $this->sessions['s-carol-1']['revoke_reason']);

        // Surgical: dave untouched.
        self::assertNotNull($oauth->validateAccess($daveAccess));
        self::assertNotNull($mcp->validate($davePat));
        self::assertSame('active', $this->sessions['s-dave-1']['status']);
    }

    /**
     * S-identity-005 acceptance, the completePasswordReset door
     * end-to-end: the same three-leg SSOT handoff with THIS door's reason
     * 'password_reset'. The reset-token store is mocked (its spend/retire
     * legs are PasswordResetService's own contract); everything downstream —
     * the rotation write and the complete credential cut — runs over the
     * recorder, so the pin judges the door's real teardown shape.
     */
    public function testCompletePasswordResetDoorFiresAllThreeLegsWithItsReasonEndToEnd(): void
    {
        $this->seedUser('u-3', 'carol', 0);
        $this->seedUser('u-9', 'dave', 0);
        [$access, $refresh] = $this->seedGrant('u-3', 'client-1');
        [$daveAccess, ] = $this->seedGrant('u-9', 'client-1');
        [$pat, ] = $this->seedMcpToken('u-3');
        [$davePat, ] = $this->seedMcpToken('u-9');
        $this->seedSession('s-carol-1', 'u-3');
        $this->seedSession('s-dave-1', 'u-9');

        $resets = $this->createMock(PasswordResetService::class);
        $resets->method('findByToken')->with('good-token')->willReturn(['id' => 'r-1', 'user_id' => 'u-3']);
        $resets->method('consume')->with('r-1')->willReturn(true);
        $resets->method('revokeOutstandingFor')->with('u-3');

        $manager = $this->managerOverRecorder($resets);

        $manager->completePasswordReset('good-token', 'brand-new-secret', '203.0.113.50');

        self::assertSame(
            ['WRITE', 'REVOKE', 'MCP_REVOKE', 'FAMILY_REVOKE'],
            $this->events,
            'the reset door runs the write then the whole trio through the SSOT',
        );

        $oauth = new OAuthTokenService($this->db);
        $mcp = new McpTokenService($this->db);
        self::assertNull($oauth->validateAccess($access), 'OAuth leg fired on the reset door');
        self::assertNull($oauth->consumeRefresh($refresh), 'OAuth refresh door dark on the reset door');
        self::assertNull($mcp->validate($pat), 'MCP leg fired on the reset door');
        self::assertSame('revoked', $this->sessions['s-carol-1']['status'], 'session leg fired on the reset door');
        self::assertSame('password_reset', $this->sessions['s-carol-1']['revoke_reason']);

        self::assertNotNull($oauth->validateAccess($daveAccess));
        self::assertNotNull($mcp->validate($davePat));
        self::assertSame('active', $this->sessions['s-dave-1']['status']);
    }

    // ------------------------------------------------------------------ //

    /**
     * A real AuthManager over the recorder's UserRepository (audit + logger
     * mocked; the login limiter is the in-memory profile the door suites
     * use). tokenSessions is deliberately NOT injected — since S-identity-005
     * the doors cut through the repository SSOT, which builds its own
     * session store over the SAME recorder connection, so the revoke SQL
     * still lands in the recorder.
     */
    private function managerOverRecorder(?PasswordResetService $resets = null): AuthManager
    {
        return new AuthManager(
            new UserRepository($this->db),
            new JwtHandler('an-extra-long-test-secret-with-32-bytes-min'),
            $this->createMock(AuditLogger::class),
            $this->createMock(StructuredLogger::class),
            new RateLimiter(windowSeconds: 900, maxAttempts: 5, cap: 1000),
            passwordResets: $resets,
        );
    }

    /**
     * Seed a user whose password_hash is a REAL canonical Argon2id mint of
     * $password, so the change door's verifyPassword proof passes against
     * the recorder and needsRehash stays false (no re-mint UPDATE leg).
     */
    private function seedUserWithPassword(string $id, string $username, int $isAdmin, string $password): void
    {
        $this->seedUser($id, $username, $isAdmin);
        $this->committed[$username]['password_hash'] = PasswordHasher::hash($password);
    }

    private function deleteTester(): CommandTester
    {
        $application = new Application();
        $application->add(new UserDeleteCommand(fn(): UserRepository => new UserRepository($this->db)));

        return new CommandTester($application->find('user:delete'));
    }

    private function seedUser(string $id, string $username, int $isAdmin): void
    {
        $this->committed[$username] = [
            'id' => $id,
            'username' => $username,
            'email' => $username . '@example.com',
            'password_hash' => 'hash',
            'display_name' => '',
            'is_admin' => $isAdmin,
            'created_at' => '2026-01-01 00:00:00',
            'updated_at' => '2026-01-01 00:00:00',
        ];
    }

    /**
     * Seed one consented grant: the live access/refresh pair a real
     * {@see OAuthTokenService::issue()} would persist, stored directly in
     * the fake table with hashed plaintexts (the fake never serves INSERT).
     *
     * @return array{0: string, 1: string} plaintext [access, refresh]
     */
    private function seedGrant(string $userId, string $clientId): array
    {
        $access = OAuthTokenService::ACCESS_TOKEN_PREFIX . bin2hex(random_bytes(8));
        $refresh = OAuthTokenService::REFRESH_TOKEN_PREFIX . bin2hex(random_bytes(8));
        $codeId = 'code-' . (++$this->tokenSeq);

        $this->storeToken($access, OAuthTokenService::KIND_ACCESS, $clientId, $userId, $codeId, null);
        $this->storeToken($refresh, OAuthTokenService::KIND_REFRESH, $clientId, $userId, $codeId, null);

        return [$access, $refresh];
    }

    /**
     * Seed one row with a chosen revokedAt (already-dark row).
     *
     * @return string the row id, so assertions can read the store directly.
     */
    private function seedTokenRow(string $userId, string $kind, string $clientId, int $revokedAt): string
    {
        $plaintext = 'seed-' . $kind . '-' . $userId . '-' . hash('sha256', (string) $this->tokenSeq);

        return $this->storeToken($plaintext, $kind, $clientId, $userId, 'code-seed', $revokedAt);
    }

    /**
     * Direct table seed — plaintext is hashed on the way in exactly as the
     * real INSERT would persist it, so the service's lookup paths hit it.
     *
     * @return string the generated row id.
     */
    private function storeToken(
        string $plaintext,
        string $kind,
        string $clientId,
        string $userId,
        string $codeId,
        ?int $revokedAt,
    ): string {
        $id = 't-' . (++$this->tokenSeq);
        $this->tokens[$id] = [
            'id' => $id,
            'token_hash' => hash('sha256', $plaintext),
            'kind' => $kind,
            'client_id' => $clientId,
            'user_id' => $userId,
            'scopes' => OAuthScopes::toStorage([OAuthScopes::PROFILE_READ]),
            'code_id' => $codeId,
            'revoked_at' => $revokedAt,
            'expires_at' => time() + 3600,
        ];

        return $id;
    }

    /**
     * Seed one mcp_tokens row, hashed exactly as the real INSERT persists
     * it (sha256 over the plaintext) so the service's lookup paths hit it.
     *
     * @return array{0: string, 1: string} plaintext [token, row id]
     */
    private function seedMcpToken(string $userId, ?int $revokedAt = null): array
    {
        $plaintext = McpTokenService::TOKEN_PREFIX . bin2hex(random_bytes(8));
        $id = 'm-' . (++$this->mcpSeq);
        $this->mcpTokens[$id] = [
            'id' => $id,
            'token_hash' => hash('sha256', $plaintext),
            'user_id' => $userId,
            'scopes' => McpScopes::toStorage([McpScopes::SERVERS_READ]),
            'revoked_at' => $revokedAt,
            'expires_at' => time() + 3600,
        ];

        return [$plaintext, $id];
    }

    /**
     * Seed one auth_token_sessions row (login-family member) in the shape
     * the store keeps: status / revoke_reason / revoked_at.
     */
    private function seedSession(
        string $id,
        string $userId,
        string $status = 'active',
        ?int $revokedAt = null,
        string $reason = '',
    ): void {
        $this->sessions[$id] = [
            'id' => $id,
            'user_id' => $userId,
            'status' => $status,
            'revoke_reason' => $reason,
            'revoked_at' => $revokedAt,
        ];
    }

    /**
     * Seed one client_relay_tokens row for a user (S-tunnel-25). The fake
     * only needs the ownership column the purge predicate reads plus a
     * distinguishing id — token_hash/expires_at are validated by the real
     * service in its own suite, not here.
     */
    private function seedRelayToken(string $userId): string
    {
        $id = 'crt-' . ++$this->relaySeq;
        $this->relayTokens[$id] = [
            'id' => $id,
            'user_id' => $userId,
            'token_hash' => hash('sha256', $id),
        ];

        return $id;
    }

    /** Seed one relay_user_quotas accounting row for a user. */
    private function seedQuota(string $userId): string
    {
        $id = 'ruq-' . ++$this->relaySeq;
        $this->quotas[$id] = [
            'id' => $id,
            'user_id' => $userId,
            'period_start' => '2026-11-01 00:00:00',
        ];

        return $id;
    }

    /** Seed one federation_admin_delegations row for a user. */
    private function seedDelegation(string $userId): string
    {
        $id = 'fad-' . ++$this->relaySeq;
        $this->delegations[$id] = [
            'id' => $id,
            'user_id' => $userId,
            'peer_id' => 'peer-1',
        ];

        return $id;
    }

    /**
     * Seed one auth_signup_guard election row for a user (S-identity-027).
     * Keyed by guard_key exactly like the real PRIMARY KEY; the default key
     * is the literal AuthManager elects on ('first-admin-election').
     */
    private function seedGuardRow(string $userId, string $guardKey = 'first-admin-election'): string
    {
        $this->guardRows[$guardKey] = [
            'guard_key' => $guardKey,
            'user_id' => $userId,
        ];

        return $guardKey;
    }

    /**
     * @return list<string> ids of every client_relay_tokens row a user owns
     */
    private function relayRowsOf(string $userId): array
    {
        return $this->ownedRows($this->relayTokens, $userId);
    }

    /**
     * @return list<string> ids of every relay_user_quotas row a user owns
     */
    private function quotaRowsOf(string $userId): array
    {
        return $this->ownedRows($this->quotas, $userId);
    }

    /**
     * @return list<string> ids of every federation_admin_delegations row a user owns
     */
    private function delegationRowsOf(string $userId): array
    {
        return $this->ownedRows($this->delegations, $userId);
    }

    /**
     * @return list<string> guard_keys of every auth_signup_guard row naming a user
     */
    private function guardRowsOf(string $userId): array
    {
        return $this->ownedRows($this->guardRows, $userId);
    }

    /**
     * @param array<string, array<string, mixed>> $store
     * @return list<string>
     */
    private function ownedRows(array $store, string $userId): array
    {
        $ids = [];
        foreach ($store as $id => $row) {
            if (self::rowString($row, 'user_id') === $userId) {
                $ids[] = (string) $id;
            }
        }

        return $ids;
    }

    /**
     * The `JOIN users u ON u.id = m.user_id` predicate of the MCP liveness
     * arm: only rows referencing a COMMITTED user join. Staged deletes are
     * invisible until COMMIT, matching InnoDB read semantics the fake
     * already models for the LOCK arm.
     */
    private function userCommitted(string $userId): bool
    {
        foreach ($this->committed as $row) {
            if (self::rowString($row, 'id') === $userId) {
                return true;
            }
        }

        return false;
    }

    private function makeRecorder(): Connection
    {
        $db = $this->createMock(Connection::class);
        $db->method('beginTrans')->willReturnCallback(function (): bool {
            $this->events[] = 'BEGIN';
            $this->inTx = true;

            return true;
        });
        $db->method('commitTrans')->willReturnCallback(function (): bool {
            $this->events[] = 'COMMIT';
            foreach ($this->pending as $operation) {
                $operation();
            }
            $this->pending = [];
            $this->inTx = false;

            return true;
        });
        $db->method('rollBackTrans')->willReturnCallback(function (): bool {
            $this->events[] = 'ROLLBACK';
            $this->pending = [];
            $this->inTx = false;

            return true;
        });
        $db->method('query')->willReturnCallback(function (string $sql, mixed $params = null): array|bool|int {
            return $this->recordQuery($sql, $params);
        });

        return $db;
    }

    /**
     * @param mixed $params
     * @return array<array<string, mixed>>|bool|int
     */
    private function recordQuery(string $sql, mixed $params): array|bool|int
    {
        $this->queryCount++;

        // --- users table (delete path) ------------------------------------
        if ($sql === self::SQL_LOCK) {
            // A locking read sees only committed state (S-hub-identity-07 law).
            $this->events[] = 'LOCK';
            $rows = [];
            foreach ($this->committed as $row) {
                if (self::rowInt($row, 'is_admin') === 1) {
                    $rows[] = ['id' => self::rowString($row, 'id')];
                }
            }

            return $rows;
        }

        if ($sql === self::SQL_COUNT) {
            $count = 0;
            foreach ($this->committed as $row) {
                if (self::rowInt($row, 'is_admin') === 1) {
                    $count++;
                }
            }

            return [['c' => $count]];
        }

        if ($sql === self::SQL_FIND_BY_USERNAME || $sql === self::SQL_FIND_BY_EMAIL) {
            if (!is_array($params)) {
                throw new RuntimeException('expected bound params for user finder');
            }
            $field = $sql === self::SQL_FIND_BY_USERNAME ? 'username' : 'email';
            $value = self::paramString($params, $field);
            foreach ($this->committed as $row) {
                if (self::rowString($row, $field) === $value) {
                    return [$row];
                }
            }

            return [];
        }

        // The changePassword proof read (verifyPassword's findById leg,
        // S-identity-005 end-to-end door pins).
        if ($sql === self::SQL_FIND_BY_ID) {
            if (!is_array($params)) {
                throw new RuntimeException('expected bound params for id finder');
            }
            $id = self::paramString($params, 'id');
            foreach ($this->committed as $row) {
                if (self::rowString($row, 'id') === $id) {
                    return [$row];
                }
            }

            return [];
        }

        // The rotation write both password doors run before the revoke
        // handoff (S-identity-005): password_hash re-minted on the committed
        // row, staged like every other in-txn write.
        if ($sql === self::SQL_UPDATE_PASSWORD) {
            if (!is_array($params)) {
                throw new RuntimeException('expected bound params for password update');
            }
            $id = self::paramString($params, 'id');
            $hash = self::paramString($params, 'password_hash');
            $this->stageWrite();
            $this->applyWrite(function () use ($id, $hash): void {
                foreach ($this->committed as $key => $row) {
                    if (self::rowString($row, 'id') === $id) {
                        $row['password_hash'] = $hash;
                        $this->committed[$key] = $row;
                    }
                }
            });

            return true;
        }

        if ($sql === self::SQL_DELETE) {
            if (!is_array($params)) {
                throw new RuntimeException('expected bound params for user DELETE');
            }
            $id = self::paramString($params, 'id');
            $this->stageWrite();
            $this->applyWrite(function () use ($id): void {
                foreach ($this->committed as $key => $row) {
                    if (self::rowString($row, 'id') === $id) {
                        unset($this->committed[$key]);
                    }
                }
            });

            return true;
        }

        // --- oauth_tokens table -------------------------------------------
        if ($sql === self::SQL_REVOKE_USER) {
            if (!is_array($params)) {
                throw new RuntimeException('expected bound params for OAuth revoke');
            }
            $userId = self::paramString($params, 'user_id');
            $this->events[] = 'REVOKE';
            // The count reflects rows dark NOW (staged at COMMIT inside a
            // transaction) — the store truth behind revokeForUser(): int.
            $affected = [];
            foreach ($this->tokens as $id => $row) {
                if (self::rowString($row, 'user_id') === $userId && $row['revoked_at'] === null) {
                    $affected[] = $id;
                }
            }
            $this->applyWrite(function () use ($affected): void {
                $now = time();
                foreach ($affected as $id) {
                    $row = $this->tokens[$id];
                    $row['revoked_at'] = $now;
                    $this->tokens[$id] = $row;
                }
            });

            return count($affected);
        }

        // --- mcp_tokens table (S-hub-identity-03b) ------------------------
        if ($sql === self::SQL_MCP_REVOKE) {
            if (!is_array($params)) {
                throw new RuntimeException('expected bound params for MCP revoke');
            }
            $userId = self::paramString($params, 'user_id');
            $this->events[] = 'MCP_REVOKE';
            // Same "dark NOW, staged at COMMIT" accounting as the OAuth leg.
            $affected = [];
            foreach ($this->mcpTokens as $id => $row) {
                if (self::rowString($row, 'user_id') === $userId && $row['revoked_at'] === null) {
                    $affected[] = $id;
                }
            }
            $this->applyWrite(function () use ($affected): void {
                $now = time();
                foreach ($affected as $id) {
                    $row = $this->mcpTokens[$id];
                    $row['revoked_at'] = $now;
                    $this->mcpTokens[$id] = $row;
                }
            });

            return count($affected);
        }

        if ($sql === self::SQL_MCP_VALIDATE) {
            if (!is_array($params)) {
                throw new RuntimeException('expected bound params for MCP validate');
            }
            $hash = self::paramString($params, 'token_hash');
            foreach ($this->mcpTokens as $row) {
                // The `userCommitted()` half models the liveness JOIN
                // (`u.id = m.user_id` over committed users) — the second
                // belt S-hub-identity-03b ships beside the revoke legs.
                if (
                    self::rowString($row, 'token_hash') === $hash
                    && $row['revoked_at'] === null
                    && self::rowInt($row, 'expires_at') > time()
                    && $this->userCommitted(self::rowString($row, 'user_id'))
                ) {
                    return [[
                        'id' => $row['id'],
                        'user_id' => $row['user_id'],
                        'scopes' => $row['scopes'],
                    ]];
                }
            }

            return [];
        }

        // --- auth_token_sessions table (S-hub-identity-03b) ---------------
        if ($sql === self::SQL_SESSION_REVOKE) {
            if (!is_array($params)) {
                throw new RuntimeException('expected bound params for session-family revoke');
            }
            $userId = self::paramString($params, 'user_id');
            $reason = self::paramString($params, 'reason');
            $this->events[] = 'FAMILY_REVOKE';
            $affected = [];
            foreach ($this->sessions as $id => $row) {
                if (self::rowString($row, 'user_id') === $userId && self::rowString($row, 'status') === 'active') {
                    $affected[] = $id;
                }
            }
            $this->applyWrite(function () use ($affected, $reason): void {
                $now = time();
                foreach ($affected as $id) {
                    $row = $this->sessions[$id];
                    $row['status'] = 'revoked';
                    $row['revoke_reason'] = $reason;
                    $row['revoked_at'] = $now;
                    $this->sessions[$id] = $row;
                }
            });

            return count($affected);
        }

        // --- client_relay_tokens table (S-tunnel-25) ----------------------
        if ($sql === self::SQL_RELAY_PURGE) {
            if (!is_array($params)) {
                throw new RuntimeException('expected bound params for relay token purge');
            }
            $userId = self::paramString($params, 'user_id');
            $this->events[] = 'RELAY_PURGE';
            // Unlike the revoke legs, a PURGE sweeps every row the user owns
            // — live, expired, revoked, all of them. The affected set is the
            // whole user span, staged exactly like the other in-txn legs.
            $affected = [];
            foreach ($this->relayTokens as $id => $row) {
                if (self::rowString($row, 'user_id') === $userId) {
                    $affected[] = $id;
                }
            }
            $this->applyWrite(function () use ($affected): void {
                foreach ($affected as $id) {
                    unset($this->relayTokens[$id]);
                }
            });

            return count($affected);
        }

        // --- relay_user_quotas table (S-tunnel-25) ------------------------
        if ($sql === self::SQL_QUOTA_PURGE) {
            if (!is_array($params)) {
                throw new RuntimeException('expected bound params for relay quota purge');
            }
            $userId = self::paramString($params, 'user_id');
            $this->events[] = 'QUOTA_PURGE';
            $affected = [];
            foreach ($this->quotas as $id => $row) {
                if (self::rowString($row, 'user_id') === $userId) {
                    $affected[] = $id;
                }
            }
            $this->applyWrite(function () use ($affected): void {
                foreach ($affected as $id) {
                    unset($this->quotas[$id]);
                }
            });

            return count($affected);
        }

        // --- federation_admin_delegations table (S-tunnel-25) -------------
        if ($sql === self::SQL_DELEGATION_PURGE) {
            if (!is_array($params)) {
                throw new RuntimeException('expected bound params for delegation purge');
            }
            $userId = self::paramString($params, 'user_id');
            $this->events[] = 'DELEGATION_PURGE';
            $affected = [];
            foreach ($this->delegations as $id => $row) {
                if (self::rowString($row, 'user_id') === $userId) {
                    $affected[] = $id;
                }
            }
            $this->applyWrite(function () use ($affected): void {
                foreach ($affected as $id) {
                    unset($this->delegations[$id]);
                }
            });

            return count($affected);
        }

        // --- auth_signup_guard table (S-identity-027) ---------------------
        if ($sql === self::SQL_GUARD_PURGE) {
            if (!is_array($params)) {
                throw new RuntimeException('expected bound params for signup-guard purge');
            }
            $userId = self::paramString($params, 'user_id');
            $this->events[] = 'GUARD_PURGE';
            // Surgical by predicate: only rows NAMING this user go. The
            // whole user span is swept (live election or not — the mutex
            // has no liveness column), staged like every other in-txn leg.
            $affected = [];
            foreach ($this->guardRows as $key => $row) {
                if (self::rowString($row, 'user_id') === $userId) {
                    $affected[] = $key;
                }
            }
            $this->applyWrite(function () use ($affected): void {
                foreach ($affected as $key) {
                    unset($this->guardRows[$key]);
                }
            });

            return count($affected);
        }

        if ($sql === self::SQL_CONSUME_UPDATE) {
            if (!is_array($params)) {
                throw new RuntimeException('expected bound params for refresh consume');
            }
            $hash = self::paramString($params, 'token_hash');
            $kind = self::paramString($params, 'kind');
            $match = null;
            foreach ($this->tokens as $id => $row) {
                if (
                    self::rowString($row, 'token_hash') === $hash
                    && self::rowString($row, 'kind') === $kind
                    && $row['revoked_at'] === null
                    && self::rowInt($row, 'expires_at') > time()
                ) {
                    $match = $id;
                    break;
                }
            }
            if ($match === null) {
                return 0;
            }
            $this->applyWrite(function () use ($match): void {
                $row = $this->tokens[$match];
                $row['revoked_at'] = time();
                $this->tokens[$match] = $row;
            });

            return 1;
        }

        if ($sql === self::SQL_CONSUME_SELECT) {
            if (!is_array($params)) {
                throw new RuntimeException('expected bound params for consume follow-up');
            }
            $hash = self::paramString($params, 'token_hash');
            foreach ($this->tokens as $row) {
                if (self::rowString($row, 'token_hash') === $hash) {
                    return [self::project($row)];
                }
            }

            return [];
        }

        if ($sql === self::SQL_LOOKUP_ACTIVE) {
            if (!is_array($params)) {
                throw new RuntimeException('expected bound params for active lookup');
            }
            $hash = self::paramString($params, 'token_hash');
            $kind = self::paramString($params, 'kind');
            foreach ($this->tokens as $row) {
                if (
                    self::rowString($row, 'token_hash') === $hash
                    && self::rowString($row, 'kind') === $kind
                    && $row['revoked_at'] === null
                    && self::rowInt($row, 'expires_at') > time()
                ) {
                    return [self::project($row)];
                }
            }

            return [];
        }

        throw new RuntimeException('unclassified SQL: ' . $sql);
    }

    /**
     * The projection the real hydrate() reads (src select lists, verbatim
     * columns); revoked_at/expires_at/token_hash stay out because the real
     * SELECTs leave them out too — a service bug that started reading them
     * would land in the unclassified throw via a changed SQL string.
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function project(array $row): array
    {
        return [
            'id' => $row['id'],
            'kind' => $row['kind'],
            'client_id' => $row['client_id'],
            'user_id' => $row['user_id'],
            'scopes' => $row['scopes'],
            'code_id' => $row['code_id'],
        ];
    }

    private function stageWrite(): void
    {
        $this->events[] = 'WRITE';
        if ($this->failNextWrite) {
            $this->failNextWrite = false;
            throw new RuntimeException('db down');
        }
    }

    /**
     * Inside an open transaction the write is staged and becomes visible
     * only on COMMIT (ROLLBACK discards it); outside one it lands directly,
     * matching MySQL autocommit — the consume/revoke-outside-tx arms run
     * this way.
     */
    private function applyWrite(callable $operation): void
    {
        if ($this->inTx) {
            $this->pending[] = $operation;

            return;
        }

        $operation();
    }

    /**
     * Typed narrowing for the recorder (same discipline as
     * LastAdminAtomicGuardTest): a shape violation means the recorder's own
     * expectations drifted, so it fails loudly instead of coercing.
     *
     * @param array<string, mixed> $row
     */
    private static function rowInt(array $row, string $key): int
    {
        $value = $row[$key] ?? null;
        if (is_int($value)) {
            return $value;
        }

        throw new RuntimeException('expected int row field ' . $key);
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function rowString(array $row, string $key): string
    {
        $value = $row[$key] ?? null;
        if (is_string($value)) {
            return $value;
        }

        throw new RuntimeException('expected string row field ' . $key);
    }

    /**
     * @param array<array-key, mixed> $params
     */
    private static function paramString(array $params, string $key): string
    {
        $value = $params[$key] ?? null;
        if (is_string($value)) {
            return $value;
        }

        throw new RuntimeException('expected string bound param ' . $key);
    }
}
