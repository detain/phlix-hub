<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Support;

use Workerman\MySQL\Connection;

/**
 * Socket-free {@see Connection} double that emulates the `hub_settings` table
 * well enough for {@see \Phlix\Hub\Hub\HubSettingsRepository} to round-trip.
 *
 * WHY A ROUND-TRIPPING DOUBLE, NOT A `willReturn()` STUB — the S75 acceptance
 * criterion is that the STATUS ENDPOINT reports "update available" after a
 * newer marker is seen. That is a two-hop claim: the check WRITES and the
 * endpoint READS. A stub that simply returns a canned SELECT result would let
 * a service that never persisted anything still read green. This double stores
 * what the repository writes and serves it back to what the repository reads,
 * so the write and the read have to agree.
 *
 * It understands exactly the three statements the repository issues:
 *   - `INSERT INTO hub_settings ... ON DUPLICATE KEY UPDATE`  (upsert)
 *   - `SELECT setting_value, value_type FROM hub_settings WHERE setting_key = :setting_key`
 *   - `SELECT setting_key, setting_value, value_type FROM hub_settings`
 * Anything else fails loudly rather than silently returning `[]`.
 *
 * STRICT DIALECT (finding phlix-hub-tunnel-005): positional `?` placeholders
 * are REJECTED outright. The hub-wide DB convention is named `:param` only,
 * because the vendored `Workerman\MySQL\Connection::execute()` feeds params
 * through `bindMore()`/`PDO::bindParam()`, which cannot bind a positional
 * list at all — a `?`-bearing statement here is code that would fail against
 * a real socket, so the double refuses to emulate it away. Parameters are
 * read by NAME; a statement whose required named parameter is missing also
 * fails loudly (a positional list re-materialising can never silently match).
 *
 * @package Phlix\Hub\Tests\Support
 */
final class InMemoryHubSettingsConnection extends Connection
{
    /** @var array<string, array{setting_key: string, setting_value: string, value_type: string}> */
    public array $rows = [];

    /** @var list<string> Ordered log of statements, for assertions about I/O shape. */
    public array $statements = [];

    /**
     * Clear the statement log so the next assertion measures only the I/O of
     * the call under test. (A method, not a literal `= []` at the call site, so
     * static analysis keeps the declared list<string> shape for later reads.)
     */
    public function resetStatementLog(): void
    {
        $this->statements = [];
    }

    /**
     * @psalm-suppress MissingParentConstructorCall Intentional: never open a socket.
     */
    public function __construct()
    {
        // Deliberately NOT calling parent::__construct() — no socket in tests.
    }

    /**
     * @param string                        $query
     * @param array<int|string, mixed>|null $params
     * @param int                           $fetchmode
     *
     * @return mixed
     */
    #[\Override]
    public function query($query = '', $params = null, $fetchmode = \PDO::FETCH_ASSOC)
    {
        $this->statements[] = $query;

        if (str_contains($query, '?')) {
            throw new \RuntimeException(
                'InMemoryHubSettingsConnection: positional \'?\' placeholders are rejected — the hub '
                . 'DB dialect is named :param only (the vendored bindMore()/bindParam path cannot '
                . 'carry positional lists). Statement: ' . $query
            );
        }

        $named = self::normalizeNamedParams($params);

        if (str_contains($query, 'INSERT INTO hub_settings')) {
            $key = self::scalarParam($named, 'setting_key', $query);
            $this->rows[$key] = [
                'setting_key'   => $key,
                'setting_value' => self::scalarParam($named, 'setting_value', $query),
                'value_type'    => self::scalarParam($named, 'value_type', $query),
            ];

            return true;
        }

        if (str_contains($query, 'WHERE setting_key')) {
            $key = self::scalarParam($named, 'setting_key', $query);

            return isset($this->rows[$key]) ? [$this->rows[$key]] : [];
        }

        if (str_contains($query, 'SELECT setting_key')) {
            return array_values($this->rows);
        }

        throw new \RuntimeException('InMemoryHubSettingsConnection: unexpected statement: ' . $query);
    }

    /**
     * Accept the repo-side param shape (colon-free keys, per the vendored
     * bind()'s colon-prefixing) and tolerate colon-prefixed spellings, so
     * lookups are by bare name either way.
     *
     * @param array<int|string, mixed>|null $params
     *
     * @return array<string, mixed>
     */
    private static function normalizeNamedParams(?array $params): array
    {
        $named = [];
        foreach ($params ?? [] as $name => $value) {
            $bare = is_string($name) ? ltrim($name, ':') : (string) $name;
            $named[$bare] = $value;
        }

        return $named;
    }

    /**
     * Required scalar named parameter — missing, non-scalar, or an int key
     * (i.e. a positional list that slipped past the '?' guard) all fail loud.
     *
     * @param array<string, mixed> $named
     */
    private static function scalarParam(array $named, string $name, string $query): string
    {
        if (!array_key_exists($name, $named) || !is_scalar($named[$name])) {
            throw new \RuntimeException(
                'InMemoryHubSettingsConnection: required named parameter :' . $name
                . ' is missing from the statement params. Statement: ' . $query
            );
        }

        return (string) $named[$name];
    }
}
