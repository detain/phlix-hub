<?php

/**
 * Phlix hub component: Database.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Common\Database;

/**
 * Thrown when {@see ConnectionPool::getConnection()} cannot answer a pool name
 * from the loaded database config.
 *
 * An unknown pool name used to read `$config[$name]` blind: PHP emitted a raw
 * undefined-key warning, the null coerced onward, and resolution silently fell
 * through to `pool_enabled = false` — the wrong socket shape with no error
 * anywhere. This named exception makes the miss fail loud at the boundary,
 * mirroring the neighbouring never-init'd guard in
 * {@see ConnectionPool::getConnection()} (findings phlix-hub-edge-048).
 *
 * It extends {@see \RuntimeException} so existing callers that catch the
 * init guard's RuntimeException keep catching this one too.
 *
 * @package Phlix\Hub\Common\Database
 */
final class ConfigException extends \RuntimeException
{
}
