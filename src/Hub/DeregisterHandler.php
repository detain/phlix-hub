<?php

/**
 * Phlix hub component: Hub.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Hub;

use Channel\Client as ChannelClient;
use Closure;
use InvalidArgumentException;
use Phlix\Hub\Common\Logger\AuditLogger;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Jwt\JwtHeader;
use Phlix\Hub\Relay\RelayProxyProtocol;
use Throwable;
use Workerman\MySQL\Connection;

/**
 * Handles voluntary server deregistration.
 *
 * Severing enrollment liveness (phlix-hub-tunnel-046): deleting the
 * `servers` row alone leaves any already-established :8802 tunnel alive in
 * the relay worker's process until its socket dies. Deregistration therefore
 * also publishes a hub-internal broker event that makes the relay worker run
 * {@see \Phlix\Hub\Relay\TunnelManager::closeTunnel()} for the server, and
 * (belt for broker-down) closes the `relay_sessions` row directly.
 *
 * Severing credentials (phlix-hub-tunnel-008 / S-tunnel-008): the same
 * one-row DELETE used to strand every {@see ClientRelayTokenService} token
 * minted for that server — an ACTIVE, unrevoked row whose `server_id` named
 * nothing. Deregistration revokes that scope BEFORE the row goes: unlike the
 * two best-effort sever legs above (a broker outage must not fail a completed
 * deregistration), a credential leg that cannot run ABORTS the teardown,
 * because the failure it prevents — a live token outliving its server — is
 * exactly what the other legs exist to make impossible. Migration 079 makes
 * the database refuse the residue too (FK ... ON DELETE CASCADE on server_id)
 * and {@see ClientRelayTokenService::validate()} joins the bound server row,
 * so the three layers — revoke here, cascade in the schema, join in the read —
 * are one rule at three depths, and no single layer's failure reopens it.
 *
 * The default sever leg is guarded on the process-local broker marker: the
 * vendor publish outside a Workerman event loop degrades to a blocking
 * stream_socket_client() probe (S-tunnel-19 r1 Major-1), which would emit
 * PHP warnings in fail-on-warning suites and write real bytes to any
 * listener on the configured address. Workers that never joined the broker
 * log a warning instead; injection remains the test seam.
 *
 * @package Phlix\Hub\Hub
  *
 * @api Test seam: substituted by createMock()/hand-written subclasses in tests/.
 */
class DeregisterHandler
{
    /**
     * Publishes the tunnel-sever event for a deregistered server.
     */
    private readonly \Closure $tunnelSeverer;

    /**
     * @param Connection             $db             MySQL connection.
     * @param EnrollmentJwtService   $jwtService     JWT validation service.
     * @param StructuredLogger       $logger         Application logger.
     * @param RelaySessionManager|null $sessionManager Session manager for the
     *                                                 relay-session belt close
     *                                                 (null in legacy 3-arg wiring).
     * @param callable|null          $tunnelSeverer  Seam for the sever publish;
     *                                               the default publishes
     *                                               {@see RelayProxyProtocol::TUNNEL_CLOSE_EVENT}
     *                                               only when this process
     *                                               holds a broker connection
     *                                               (see class docblock).
     * @param AuditLogger|null       $audit          Durable audit trail for the
     *                                               deregister mutation
     *                                               (hub-tunnel-069,
     *                                               S-tunnel-049). Null is the
     *                                               test/unwired posture —
     *                                               file-log only; the
     *                                               container always passes
     *                                               the bound instance.
     * @param ClientRelayTokenService|null $tokens   Credential-sever leg
     *                                               (hub-tunnel-008,
     *                                               S-tunnel-008): the scope
     *                                               whose relay tokens are
     *                                               revoked with the row. Null
     *                                               is the test/unwired posture
     *                                               and skips the leg (and its
     *                                               owner read) entirely — the
     *                                               container always passes the
     *                                               bound instance, which
     *                                               DeregisterTokenSeverWiringTest
     *                                               pins at the DEFINITION
     *                                               because PHP-DI skips a
     *                                               defaulted parameter.
     */
    public function __construct(
        private readonly Connection $db,
        private readonly EnrollmentJwtService $jwtService,
        private readonly StructuredLogger $logger,
        private readonly ?RelaySessionManager $sessionManager = null,
        ?callable $tunnelSeverer = null,
        private readonly ?AuditLogger $audit = null,
        private readonly ?ClientRelayTokenService $tokens = null,
    ) {
        $this->tunnelSeverer = Closure::fromCallable($tunnelSeverer ?? function (string $serverId) use ($logger): void {
            if (!RelayProxyProtocol::brokerConnected()) {
                $logger->warning(
                    'Server deregistered but this process holds no broker connection; '
                    . 'tunnel-sever publish skipped',
                    ['server_id' => $serverId],
                );
                return;
            }
            ChannelClient::publish(
                RelayProxyProtocol::TUNNEL_CLOSE_EVENT,
                ['server_id' => $serverId, 'reason' => 'server_deregistered'],
            );
        });
    }

    /**
     * Deregister a server (voluntary disconnect).
     *
     * @param string $serverId       Server UUID.
     * @param string $enrollmentJwt The server's enrollment JWT.
     *
     * @throws InvalidArgumentException When JWT is refused (401 — the message is the
     *                                  truthful reason string, see
     *                                  {@see self::enrollmentRejection()}) or server
     *                                  not found.
     */
    public function handle(string $serverId, string $enrollmentJwt): void
    {
        $tokenKid = JwtHeader::kid($enrollmentJwt);
        $payload = $this->jwtService->validateEnrollmentJwt($enrollmentJwt, $tokenKid ?? '');
        if ($payload === null) {
            throw new InvalidArgumentException($this->enrollmentRejection($serverId, $enrollmentJwt, $tokenKid));
        }

        if (($payload['server_id'] ?? '') !== $serverId) {
            throw new InvalidArgumentException('SERVER_NOT_FOUND');
        }

        // phlix-hub-tunnel-008 (S-tunnel-008): sever the CREDENTIALS before the
        // anchor they name. The scope is keyed on (user_id, server_id) and the
        // DELETE below removes the only row that answers "who owns this
        // server", so the owner is resolved first — and revocation runs first,
        // so a deregistration can never complete on top of a live token. That
        // ordering is deliberate and NOT the best-effort shape of the two legs
        // below it: a failed revocation aborts here (the row survives, the
        // member can retry) rather than stranding credentials whose server is
        // already gone. Nothing to revoke on a refusal either — an unresolved
        // owner means no row, which the affected-row check below reports as
        // SERVER_NOT_FOUND, so refusals still leave no side effects.
        //
        // Paid only when the leg is wired: an unwired handler issues no extra
        // read (and DeregisterTokenSeverWiringTest pins that wiring).
        if ($this->tokens !== null) {
            /** @var mixed $ownerRows */
            $ownerRows = $this->db->query(
                'SELECT user_id FROM servers WHERE id = :id LIMIT 1',
                ['id' => $serverId],
            );
            /** @var mixed $ownerRow */
            $ownerRow = is_array($ownerRows) ? ($ownerRows[0] ?? null) : null;
            /** @var mixed $ownerUserId */
            $ownerUserId = is_array($ownerRow) ? ($ownerRow['user_id'] ?? null) : null;

            if (is_string($ownerUserId) && $ownerUserId !== '') {
                $this->tokens->revokeForUserServer($ownerUserId, $serverId);
            }
        }

        // MySQL has no `DELETE ... RETURNING` (that is PostgreSQL syntax and
        // would raise ERROR 1064, surfacing as a 500 with the SQL echoed under
        // the outer catch). Run a plain DELETE and decide from the affected-row
        // count: workerman's Connection::query() returns the PDOStatement
        // rowCount (an int) for DELETE statements.
        /** @var mixed $affected */
        $affected = $this->db->query(
            'DELETE FROM servers WHERE id = :id',
            ['id' => $serverId],
        );

        if ((is_numeric($affected) ? (int) $affected : 0) !== 1) {
            throw new InvalidArgumentException('SERVER_NOT_FOUND');
        }

        // The row is gone; now sever any live tunnel the old row was backing.
        // The tunnels registry lives in the :8802 relay worker process, so the
        // HTTP worker publishes the hub-internal close event and the relay
        // worker's subscription runs closeTunnel() there (which performs the
        // full Tunnel::close() teardown, TYPE_DISCONNECTED fan-out included).
        // Best-effort: a broker outage must never fail a deregistration that
        // already succeeded — until the tunnel next (re)HELLOs, the row-gone
        // state is still enforced by the consumers' own rechecks (proxy 404,
        // mount refusal, heartbeat/renew SERVER_NOT_FOUND) and the reapers.
        try {
            ($this->tunnelSeverer)($serverId);
        } catch (Throwable $e) {
            $this->logger->warning('Server deregistered but tunnel-sever publish failed', [
                'server_id' => $serverId,
                'error' => $e->getMessage(),
            ]);
        }

        // Belt for broker-down: close the open `relay_sessions` row from this
        // side too. When the relay worker receives the sever event its
        // Tunnel::close() does this same closeSession(); if the event never
        // arrived, this prevents a stale open row until the session reaper
        // catches it. closeSession() is an idempotent UPDATE keyed on the
        // session id, so double-closing is harmless.
        if ($this->sessionManager !== null) {
            try {
                $session = $this->sessionManager->getActiveSession($serverId);
                /** @var mixed $sessionId */
                $sessionId = is_array($session) ? ($session['id'] ?? null) : null;
                if (is_string($sessionId) && $sessionId !== '') {
                    $this->sessionManager->closeSession($sessionId, 'server_deregistered');
                }
            } catch (Throwable $e) {
                $this->logger->warning('Server deregistered but relay-session belt close failed', [
                    'server_id' => $serverId,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $this->logger->info('Server deregistered', [
            'server_id' => $serverId,
        ]);

        // hub-tunnel-069 (S-tunnel-049): durable counterpart of the file line
        // above, written only after the DELETE's affected-row verdict proved
        // the row is gone — the JWT-refusal and SERVER_NOT_FOUND arms threw
        // above, so refusals leave no audit_logs row (events, not attempts).
        $this->audit?->logServerDeregister($serverId);
    }

    /**
     * Truthful rejection reason for a refused enrollment JWT
     * (hub-tunnel-039 / S-tunnel-023).
     *
     * Only a token that genuinely aged out reports `ENROLLMENT_TOKEN_EXPIRED`;
     * a forged signature, an unknown kid, or a malformed token report the
     * existing `ENROLLMENT_TOKEN_INVALID` — the same pair
     * {@see \Phlix\Hub\Http\Middleware\EnrollmentJwtMiddleware} already
     * speaks, so no new wire codes are minted. The granular
     * {@see EnrollmentJwtService::classifyEnrollmentJwt()} verdict is logged
     * server-side, which is what ends the "operators chase expiry when the
     * key is the problem" symptom: the log names the exact reason even though
     * the wire carries the two-string vocabulary.
     *
     * @param string|null $tokenKid The header kid, or null when no kid could
     *                              be parsed at all — there is nothing to
     *                              classify against, so the granular reason
     *                              is 'malformed' by construction.
     */
    private function enrollmentRejection(string $serverId, string $enrollmentJwt, ?string $tokenKid): string
    {
        $reason = $tokenKid === null
            ? 'malformed'
            : $this->jwtService->classifyEnrollmentJwt($enrollmentJwt, $tokenKid);
        $this->logger->warning('Enrollment JWT rejected at deregistration', [
            'server_id' => $serverId,
            'reason'    => $reason,
        ]);

        return $reason === 'expired' ? 'ENROLLMENT_TOKEN_EXPIRED' : 'ENROLLMENT_TOKEN_INVALID';
    }
}
