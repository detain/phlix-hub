<?php

/**
 * Phlix hub component: Auth.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Auth;

use Phlix\Shared\Database\MysqlError;
use Throwable;

use function implode;
use function is_int;
use function is_string;
use function preg_match;
use function rtrim;
use function str_contains;
use function strpos;
use function substr;

/**
 * The shared error logic for writes that persist a credential (hub-identity-011).
 *
 * ## Why the exception message cannot be recorded
 *
 * The connection layer builds a query failure as
 * `'SQL:' . $this->lastSQL() . ' ' . $driverMessage` with the SQLSTATE cast
 * into the exception code — both `Workerman\MySQL\Connection::execute()` and
 * the estate's own {@see \Phlix\Hub\Common\Database\PhlixMySQLConnection}
 * rethrow sites do it that way. `lastSQL()` is the statement with every bound
 * value ALREADY interpolated, so on a `users`-row write the message is a
 * credential artefact: it carries the argon2id digest (an offline-cracking
 * target even though the raw password never appears) and the account email.
 * Every sink that records `$e->getMessage()` verbatim therefore persists that
 * digest into a durable store — the auth log channel (`var/logs` is tailable
 * through the admin log surface and hoarded by every backup and shipper) or
 * operator stdout.
 *
 * ## The two laws that live here
 *
 *  1. {@see duplicateRegistrationKey()} — which `users` UNIQUE index a 23000
 *     collided with. It lived as a private arm of `AuthManager::register()`
 *     only; the UPDATE path had no equivalent and answered a collision as an
 *     unmapped 500. One predicate now serves both doors, so a race loser on
 *     either write is adjudicated by the same code + message inspection.
 *  2. {@see describe()} / {@see logContext()} — the sink-safe rendering: the
 *     exception class, its SQLSTATE and its driver errno, and NOT one byte
 *     from the `SQL:` marker onward. A message with no echoed statement (the
 *     driver's own words, or a hand-built one like `db down`) passes through
 *     untouched, because the operator diagnostic there is not a secret.
 *
 * The driver errno is read through {@see MysqlError::driverCode()}, the
 * estate's canonical wire-identity parser, so nothing here re-derives a code
 * by scanning English text.
 *
 * @package Phlix\Hub\Auth
 */
final class CredentialWriteError
{
    /**
     * The marker the connection layer prepends to the interpolated statement.
     * Everything from here to the end of the message is query text.
     */
    private const string STATEMENT_MARKER = 'SQL:';

    /**
     * No instances: this is a vocabulary, not an object.
     */
    private function __construct()
    {
    }

    /**
     * Recognise a unique-index violation on the `users` registration keys.
     *
     * Moved verbatim out of `AuthManager::register()` (hub-identity-011) so
     * the UPDATE path adjudicates a collision with the same predicate the
     * signup race already used. The workerman/mysql handle re-wraps driver
     * errors as a PDOException carrying SQLSTATE (23000) as its code and the
     * full statement — digest included — in its message. We match on code +
     * the duplicate phrase + the index name (message inspection, never an
     * exception-class import of the PDO family, per hub doctrine) and return
     * only which key collided. An unrecognised duplicate (some future third
     * index) is deliberately NOT mapped — it fails loud as a server fault
     * rather than laundering an unmodelled state into a client answer.
     *
     * @return 'username'|'email'|null
     */
    public static function duplicateRegistrationKey(Throwable $e): ?string
    {
        if ((string) $e->getCode() !== MysqlError::SQLSTATE_INTEGRITY) {
            return null;
        }
        $message = $e->getMessage();
        if (!str_contains($message, MysqlError::DUPLICATE_ENTRY_PHRASE)) {
            return null;
        }
        if (str_contains($message, 'uk_users_username')) {
            return 'username';
        }
        if (str_contains($message, 'uk_users_email')) {
            return 'email';
        }

        return null;
    }

    /**
     * The sink-safe rendering of a credential-write failure.
     *
     * Use this wherever the failure reaches a record: a log line, a CLI
     * render, anything an operator (or a log shipper) will keep.
     */
    public static function describe(Throwable $e): string
    {
        $message = $e->getMessage();
        $lead = self::beforeStatement($message);
        if ($lead === $message) {
            // No echoed statement anywhere in the message: nothing to scrub,
            // and the driver's own words are what the operator needs.
            return $message;
        }

        $identity = self::identity($e);

        return $lead === '' ? $identity : $lead . ' ' . $identity;
    }

    /**
     * Log context carrying the failure's identity and nothing statement-derived.
     *
     * The identity legs are on the LEFT of the merge, so a caller can add
     * correlation legs (`user_id`, `username`) but cannot re-arm the leak by
     * handing back a raw message of its own.
     *
     * @param array<string, mixed> $context Caller legs to keep.
     *
     * @return array<string, mixed>
     */
    public static function logContext(Throwable $e, array $context = []): array
    {
        $identity = [
            'error'     => self::describe($e),
            'exception' => $e::class,
        ];

        $sqlstate = self::sqlstate($e);
        if ($sqlstate !== null) {
            $identity['sqlstate'] = $sqlstate;
        }

        $driverCode = MysqlError::driverCode($e->getMessage());
        if ($driverCode !== null) {
            $identity['driver_code'] = $driverCode;
        }

        return $identity + $context;
    }

    /**
     * `PDOException SQLSTATE[23000] driver_code=1062` — the whole identity a
     * sink may record, as one string.
     */
    private static function identity(Throwable $e): string
    {
        /** @var list<string> $legs */
        $legs = [$e::class];

        $sqlstate = self::sqlstate($e);
        if ($sqlstate !== null) {
            $legs[] = 'SQLSTATE[' . $sqlstate . ']';
        }

        $driverCode = MysqlError::driverCode($e->getMessage());
        if ($driverCode !== null) {
            $legs[] = 'driver_code=' . $driverCode;
        }

        return implode(' ', $legs);
    }

    /**
     * The five-char SQLSTATE the failure carries, or null when it carries no
     * renderable one.
     *
     * Both shapes the connection layer produces are read: the vendor re-wrap
     * hands back the `(int)` cast (`23000`), a raw PDOException re-throw keeps
     * the string (`'23000'`). Anything else — a 0 code, a non-SQLSTATE app
     * code, `HY000` — has no SQLSTATE leg to report.
     */
    private static function sqlstate(Throwable $e): ?string
    {
        /** @var mixed $code */
        $code = $e->getCode();
        if (is_int($code)) {
            $code = (string) $code;
        }

        return is_string($code) && preg_match('/\A[0-9]{5}\z/', $code) === 1 ? $code : null;
    }

    /**
     * The message with the interpolated statement span removed.
     */
    private static function beforeStatement(string $message): string
    {
        $at = strpos($message, self::STATEMENT_MARKER);
        if ($at === false) {
            return $message;
        }

        return rtrim(substr($message, 0, $at));
    }
}
