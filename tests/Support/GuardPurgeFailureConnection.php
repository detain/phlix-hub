<?php

/**
 * Phlix hub test support: Database.
 *
 * A REAL connection to the hub test schema that records every statement it
 * forwards and FAILS on the users DELETE — the statement that runs
 * immediately after the signup-guard purge inside
 * {@see \Phlix\Hub\Auth\UserRepository::delete()}. The S-identity-027
 * atomicity pin needs both halves, and this double serves both:
 *
 *  - the RECORD proves placement: the guard DELETE must appear in the
 *    statement log BEFORE the failing parent DELETE, i.e. inside the open
 *    transaction. A mutant that moves the purge after COMMIT convicts
 *    itself here — the transaction dies on the armed statement before any
 *    commit, so the post-commit purge never runs and the record shows no
 *    guard DELETE at all;
 *  - the FAILURE proves atomicity: mutateRemovingAdmin() catches the throw,
 *    rolls the whole teardown back and rethrows, so the END STATE must hold
 *    BOTH the user row and the guard row — never a purged holder on a
 *    surviving user, never a vanished user on a stranded election mutex.
 *
 * Unlike {@see RecordingConnection} this double is not socket-free: it is
 * meant for the Integration corpus, where the rollback has to be real
 * InnoDB rollback for the end state to mean anything. Every statement
 * except the one armed DELETE goes to MySQL untouched — the recorder
 * observes, and the armed statement refuses; it never answers.
 *
 * @package Phlix\Hub\Tests\Support
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Support;

use PDO;
use RuntimeException;
use Workerman\MySQL\Connection;

/**
 * Statement-recording connection with one armed failure: the users DELETE.
 *
 * @copyright Copyright (c) 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */
final class GuardPurgeFailureConnection extends Connection
{
    /** Verbatim src/Auth/UserRepository.php::delete() parent statement. */
    public const SQL_USERS_DELETE = 'DELETE FROM users WHERE id = :id';

    /** Verbatim src/Auth/UserRepository.php signup-guard purge leg. */
    public const SQL_GUARD_PURGE = 'DELETE FROM auth_signup_guard WHERE user_id = :user_id';

    /** @var list<string> Every statement forwarded through this connection, in order. */
    public array $statements = [];

    /** When armed, the users DELETE throws instead of executing. */
    public bool $failUsersDelete = false;

    /**
     * Record, then forward — except the one armed statement.
     *
     * @param string                        $query
     * @param array<int|string, mixed>|null $params
     * @param int                           $fetchmode
     * @return mixed
     */
    #[\Override]
    public function query($query = '', $params = null, $fetchmode = PDO::FETCH_ASSOC)
    {
        $sql = (string) $query;
        $this->statements[] = $sql;

        if ($this->failUsersDelete && $sql === self::SQL_USERS_DELETE) {
            throw new RuntimeException('forced post-guard-purge failure (test arm)');
        }

        return parent::query($query, $params, $fetchmode);
    }
}
