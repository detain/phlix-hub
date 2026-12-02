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
 * The reset token presented on the confirm leg is not a live credential —
 * unknown, expired, and already-spent all collapse to this one type with
 * one message, so the endpoint is not a token-state oracle (mirrors the
 * CurrentPasswordInvalidException pattern).
 *
 * A distinct type is what lets PasswordResetController map the failure to
 * the 401 `auth.invalid_credentials` frame (same mapping login uses for a
 * bad proof) instead of the 400 `validation_failed` frame every OTHER
 * InvalidArgumentException on this surface produces — the caller's policy
 * typo and the attacker's token probe must not share a status code, and
 * neither may hint at WHY the token lost.
 *
 * @package Phlix\Hub\Auth
 */
final class PasswordResetInvalidException extends RuntimeException
{
}
