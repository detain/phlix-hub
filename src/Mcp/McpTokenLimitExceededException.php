<?php

/**
 * Phlix hub component: Mcp.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Mcp;

use RuntimeException;

/**
 * The user's standing-MCP-token ceiling rejected a mint (S-hub-identity-04).
 *
 * Thrown by {@see McpTokenService::mint()} instead of returning a nullable
 * sentinel, so a caller cannot accidentally treat a refused mint as a
 * success and hand out a plaintext that was never stored. The controller
 * catches this type LOCALLY and maps it onto the already-registered
 * `quota.exceeded` 409 frame; had it escaped to the central dispatch it
 * would flatten into a 500, which is the wrong answer for a
 * user-correctable ceiling.
 */
final class McpTokenLimitExceededException extends RuntimeException
{
}
