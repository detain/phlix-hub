<?php

/**
 * Phlix hub component: Commands.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Console\Commands\Concerns;

use Phlix\Hub\Common\Logger\AuditLogger;

/**
 * Shared lazy audit sink for the mutating `bin/phlix` admin commands
 * (S-hub-identity-09, finding phlix-hub-identity-007).
 *
 * Before this, `user:create`, `user:promote`, `user:delete`,
 * `oauth:client:register` and `oauth:client:disable` changed auth-critical
 * state through a path that wrote NOTHING to `audit_logs` — the trail the
 * admin activity feed and `GET /api/v1/me/audit-logs` read — so a CLI account
 * mint, an admin grant or a client disable left no permanent record at all.
 * The HTTP twins already emit `admin_action` rows; this closes the CLI side of
 * the same vocabulary.
 *
 * Design notes:
 *
 *  - The sink is injected as a LAZY `callable(): AuditLogger` factory, the
 *    exact shape every other CLI dependency uses (bin/phlix registers
 *    commands before any database exists; a factory invoked at construction
 *    would break `php bin/phlix list` on a host with no DB).
 *  - The factory is OPTIONAL and defaults to unbound: unit tests construct
 *    these commands positionally with only their repository/registry
 *    factories, and the byte-matrix suites must keep passing untouched. The
 *    production entry point `bin/phlix` always binds a real sink — that
 *    composition is pinned by the subprocess legs in
 *    `tests/Unit/Console/CliCommandRegistrationTest.php`.
 *  - Emission belongs on the SUCCESS path, after the write committed, before
 *    the render; a refused guard or a thrown repository writes neither the
 *    mutation nor the audit row.
 *
 * @package Phlix\Hub\Console\Commands\Concerns
 */
trait CliAudit
{
    /** @var \Closure(): AuditLogger|null Lazy audit sink, unbound by default. */
    private ?\Closure $auditFactory = null;

    /**
     * Bind the lazy audit sink from a command constructor.
     *
     * @param callable(): AuditLogger|null $auditFactory Factory resolving the
     *        {@see AuditLogger} only when a mutation actually committed.
     */
    private function bindAuditFactory(?callable $auditFactory): void
    {
        $this->auditFactory = $auditFactory === null ? null : \Closure::fromCallable($auditFactory);
    }

    /**
     * Persist one `admin_action` audit row for a committed CLI mutation.
     *
     * No-ops when this instance was constructed without a sink (test seams);
     * production wiring in `bin/phlix` always binds one. The actor identity
     * (`cli:<posix-user>`), the PII redaction net and the file-channel twin
     * are {@see AuditLogger::logCliAction()}'s single protocol — commands must
     * not hand-roll any of them.
     *
     * @param string               $action   Machine-friendly tag, e.g. "user.created".
     * @param string               $resource Resource id the mutation targeted.
     * @param array<string, mixed> $context  PII-free structured context (plaintext
     *        identifiers are fingerprinted at the call site per S-hub-once-08 law).
     */
    final protected function auditCli(string $action, string $resource, array $context = []): void
    {
        $factory = $this->auditFactory;
        if ($factory === null) {
            return;
        }

        $factory()->logCliAction($action, $resource, $context);
    }
}
