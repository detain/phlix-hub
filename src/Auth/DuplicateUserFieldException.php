<?php

/**
 * Phlix hub component: Auth.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Auth;

use RuntimeException;

/**
 * Thrown by {@see UserRepository::update()} when the write itself loses a
 * UNIQUE-index race on the `users` registration keys (finding
 * hub-identity-011).
 *
 * A distinct type so the HTTP layer can map it to the conflict frame instead
 * of letting the vendor re-wrap surface as a 500. This is the write-side twin
 * of the read-side probe refusal: `update()` pre-checks username/email the
 * same way `register()` does, and a pre-check that passes is only a promise
 * the database keeps until someone else's transaction commits first. When it
 * fires, `uk_users_username` / `uk_users_email` are the arbiters, and the
 * losing caller must learn WHICH field the index rejected — never the
 * statement that carried it (see {@see CredentialWriteError}).
 *
 * The signup door deliberately does NOT throw this: `register()` maps the same
 * race onto the byte-identical `InvalidArgumentException` its probe path
 * emits, so the public signup endpoint answers one enumeration-proof 400 for
 * both ways a taken value is discovered. That is the register door's contract,
 * pinned by AuthManagerTest; this type serves the admin update surface, whose
 * probe already answers a field-keyed frame and whose status law (SH-078) is
 * "state conflicts answer 409".
 *
 * @package Phlix\Hub\Auth
 */
final class DuplicateUserFieldException extends RuntimeException
{
    /**
     * @param 'username'|'email' $field Which UNIQUE index rejected the write.
     */
    public function __construct(public readonly string $field)
    {
        parent::__construct(
            $field === 'username' ? 'Username already taken' : 'Email already registered',
        );
    }
}
