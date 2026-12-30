<?php

/**
 * Phlix hub test support: Database.
 *
 * A REAL connection to the hub test schema that logs every statement it
 * forwards, so a test can count what a query actually cost instead of
 * counting the method calls that produced it (the S-identity-002 law: a
 * call-sequence pin is satisfied by a reshuffled call graph, an end-state
 * statement count is not).
 *
 * Unlike {@see RecordingConnection} this double is not socket-free: it is
 * meant for the Integration corpus, where the schema has to be real for the
 * read being counted to mean anything. Every statement goes to MySQL
 * untouched — the recorder only observes, it never answers.
 *
 * @package Phlix\Hub\Tests\Support
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Support;

use Workerman\MySQL\Connection;

/**
 * Statement-recording connection for the users-row read-count pins.
 *
 * @copyright Copyright (c) 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */
final class UsersSelectCountConnection extends Connection
{
    /** @var list<string> Every statement forwarded through this connection, in order. */
    public array $statements = [];

    /**
     * Record, then forward verbatim.
     *
     * @param string                        $query
     * @param array<int|string, mixed>|null $params
     * @param int                           $fetchmode
     * @return mixed
     */
    #[\Override]
    public function query($query = '', $params = null, $fetchmode = \PDO::FETCH_ASSOC)
    {
        $this->statements[] = (string) $query;

        return parent::query($query, $params, $fetchmode);
    }

    /** Forget everything recorded so far; recording resumes empty. */
    public function resetRecorded(): void
    {
        $this->statements = [];
    }

    /**
     * SELECTs whose FROM names the `users` table — the reads the one-SELECT
     * law counts. A DELETE/UPDATE against users is not a read, and a SELECT
     * on `auth_token_sessions` (or any other table) is not a users read.
     *
     * @return list<string>
     */
    public function usersSelects(): array
    {
        return $this->matching('/^SELECT\b.*\bFROM\s+users\b/i');
    }

    /**
     * SELECTs that re-read a users row by primary key — the exact shape of
     * the discarded-row defect: the request already holds the row and asks
     * the database for it again.
     *
     * @return list<string>
     */
    public function idKeyedUsersSelects(): array
    {
        return $this->matching('/^SELECT\b.*\bFROM\s+users\s+WHERE\s+id\s*=/i');
    }

    /**
     * @return list<string>
     */
    private function matching(string $pattern): array
    {
        $out = [];
        foreach ($this->statements as $sql) {
            if (preg_match($pattern, $sql) === 1) {
                $out[] = $sql;
            }
        }

        return $out;
    }
}
