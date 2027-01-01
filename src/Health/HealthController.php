<?php

/**
 * Phlix hub component: Health.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Health;

use Phlix\Hub\Auth\JwtHandler;
use Phlix\Hub\Auth\SignupWindow;
use Phlix\Hub\Auth\TokenSessionRepository;
use Phlix\Hub\Auth\UserRepository;
use Phlix\Hub\Http\Request;
use Phlix\Hub\Version;
use Phlix\Shared\Version as SharedVersion;

/**
 * Liveness/readiness endpoint for `phlix-hub`.
 *
 * Returns a small JSON-serializable array describing service identity, package
 * versions, the current Unix timestamp, and — since S312 — the state of the
 * dedicated maintenance worker.
 *
 * ## Why a health probe answered by the HTTP workers reports on ANOTHER fork
 *
 * Until S312 this controller had no DB and no filesystem dependency at all, on
 * purpose, so the endpoint stayed answerable while the rest of the stack was
 * starting up. That property was also the defect. Measured on master @ 65763eb
 * under `docker run --network none`: the maintenance worker was being killed
 * and re-forked every 60 seconds (its process `etime` 0:39 against the
 * container master's 4:41) while this endpoint answered `{"status":"ok"}` and
 * `docker inspect` reported `healthy` with `RestartCount=0`. The probe was
 * green because it is answered by the HTTP workers, **a different fork**, which
 * were genuinely fine.
 *
 * So the probe now reads one small file that the maintenance worker writes for
 * itself — see {@see MaintenanceHeartbeat}, which explains why that file is
 * stamped by the SWEEP rather than by a timer of its own, and why a re-forking
 * worker cannot renew its own grace period.
 *
 * ⚠ This is deliberately NOT "is any worker alive". That would trade one
 * uninformative green for another: every arm of the measured failure had six
 * healthy workers. The assertion is specifically that the maintenance worker
 * completed a maintenance sweep recently.
 *
 * ## Why `status` stays two-valued
 *
 * `status` is the PROBE VERDICT — HAProxy and the container `HEALTHCHECK` both
 * consume it, and a third value would silently read as "not ok" to one and "not
 * unhealthy" to the other. It is `ok` on 200 and `unhealthy` on 503. Everything
 * finer-grained lives in `maintenance.status`, which carries `degraded` for the
 * alive-but-failing case (an unreachable database, most often) precisely so
 * that condition is visible WITHOUT pulling a reachable hub out of a pool.
 *
 * ## Two arms: public liveness, admin-gated detail (S-hub-edge-33)
 *
 * Finding phlix-hub-edge-042: the body disclosed `version`, `phlixShared`,
 * `maintenance.consecutive_failures` and the `channel_broker` probe verdict
 * to every unauthenticated caller. Package versions map a hub to known CVEs,
 * and the broker verdict plus a failure counter sketch the internals — a
 * public probe does not need any of it, and neither does `curl -fsS`.
 *
 * The payload therefore splits on the PRESENCE of an admin credential:
 *
 * - **Liveness arm (anonymous):** `status`, `service`, `timestamp`,
 *   `maintenance` — everything HAProxy, the container `HEALTHCHECK` and the
 *   boot smokes already read, and the basis of the 503 verdict, unchanged.
 *   `maintenance.consecutive_failures` is WITHHELD (key absent, not a
 *   sentinel): the failure-count trajectory is crash-loop forensics, not
 *   liveness.
 * - **Detail arm (admin bearer):** the full pre-split body — `version`,
 *   `phlixShared`, `consecutive_failures`, and the `channel_broker` probe.
 *   The broker probe now runs ONLY on this arm: an anonymous scrape must not
 *   open a TCP connect per request against the broker port.
 *
 * `statusCodeFor()` semantics are untouched: a crash-looping worker answers
 * 503 to everyone, admin or not. The gate is fail-CLOSED in every direction
 * — no injected gate, a gate that refuses, or a gate that throws all serve
 * the liveness arm, so this split can never 500 the endpoint it guards.
 *
 * The read is failure-proof by construction: {@see MaintenanceHeartbeat} never
 * throws, and an absent or malformed record is reported as `down`, not as an
 * exception. A missing heartbeat dependency (a container built without one)
 * degrades to the pre-S312 payload rather than to a 500.
 *
 * @package Phlix\Hub\Health
 */
final class HealthController
{
    /**
     * @param MaintenanceHeartbeat|null $maintenance The maintenance worker's liveness record. Nullable so
     *                                               a bare `new HealthController()` still answers, which is
     *                                               what several boot paths and tests do.
     * @param (\Closure(): bool)|null $channelProbe HUB-28: answers "is the cross-process channel broker
     *                                               accepting connections?". Null (a bare controller) omits
     *                                               the `channel_broker` key entirely. Informational only:
     *                                               it never flips `status`, same precedent as
     *                                               `maintenance.status = degraded`. S-hub-edge-33: the probe
     *                                               runs ONLY on the detail arm — an anonymous request never
     *                                               opens the TCP connect.
     * @param (\Closure(Request): bool)|null $adminGate S-hub-edge-33: decides whether a request earns the
     *                                               detail arm. Null (a bare controller) means NO request
     *                                               ever does — the fail-closed default, mirroring the
     *                                               S312 explicitness lesson above. Production wires
     *                                               {@see self::bearerAdminGate()}.
     * @param SignupWindow|null $signupWindow S-hub-edge-35: the open-signup
     *                                               time-box, rendered in the DETAIL arm only as
     *                                               `signup_window` while it is still armed (finding
     *                                               phlix-hub-edge-053: the operator needs a live answer to
     *                                               "is this hub still joinable by strangers, and for how
     *                                               long", and /health is the surface monitors already
     *                                               poll). Null — a bare controller — omits the key, the
     *                                               same "absent, not a sentinel" law as
     *                                               `channel_broker`; the window is a disclosure-bearing
     *                                               posture field, so it is never served anonymously, and
     *                                               an opted-out or already-expired box is likewise
     *                                               absent because the answer to "open signups?" is no.
     */
    public function __construct(
        private readonly ?MaintenanceHeartbeat $maintenance = null,
        private readonly ?\Closure $channelProbe = null,
        private readonly ?\Closure $adminGate = null,
        private readonly ?SignupWindow $signupWindow = null,
    ) {
    }

    /**
     * TCP-connect probe for the channel broker on loopback (HUB-28).
     *
     * Application only logs a broker bind failure; without this the hub
     * answers `ok` while every relay-proxy round trip times out.
     *
     * @return \Closure(): bool
     */
    public static function tcpChannelProbe(string $host, int $port): \Closure
    {
        return static function () use ($host, $port): bool {
            $errno = 0;
            $errstr = '';
            $sock = @stream_socket_client("tcp://{$host}:{$port}", $errno, $errstr, 0.25);
            if ($sock === false) {
                return false;
            }
            fclose($sock);

            return true;
        };
    }

    /**
     * The production admin gate (S-hub-edge-33).
     *
     * Grants the detail arm to an ACCESS token presented as a BEARER
     * credential that is (a) cryptographically valid and unexpired, (b) still
     * inside a live CP-029 session family when it carries a `sid` claim, and
     * (c) whose subject is an active admin per
     * {@see UserRepository::findAdminById()} — the same admission
     * AdminMiddleware applies to `/admin` routes.
     *
     * Deliberately bearer-only: no cookie fallback. `/health` detail answers
     * to monitors and operators, and an ambient browser session must never
     * silently upgrade a scrape endpoint into version disclosure — the same
     * posture reasoning behind the SH-061 redaction of `last_error`.
     *
     * @return \Closure(Request): bool
     */
    public static function bearerAdminGate(
        JwtHandler $jwt,
        UserRepository $users,
        TokenSessionRepository $sessions,
    ): \Closure {
        return static function (Request $request) use ($jwt, $users, $sessions): bool {
            $token = $request->bearerToken;
            if (!is_string($token) || $token === '') {
                return false;
            }

            $lineage = $jwt->validateAccessTokenWithSession($token);
            if ($lineage === null) {
                return false;
            }

            $sessionId = $lineage['session_id'];
            if ($sessionId !== null && !$sessions->isSessionActive($sessionId)) {
                return false;
            }

            return $users->findAdminById($lineage['claims']->sub) !== null;
        };
    }

    /**
     * The production admin gate, with the DB-backed repos deferred (S-hub-edge-33).
     *
     * Behaves identically to {@see self::bearerAdminGate()} from the first
     * credential-bearing request onward, but the repository factories are not
     * invoked until a request actually carries a bearer token. That keeps
     * `get(HealthController::class)` resolvable in containers whose connection
     * pool is not initialized yet (boot order, and the S312 wiring test): the
     * anonymous monitor scrapes that make up the overwhelming majority of
     * `/health` traffic never touch the DB path at all. Once a bearer attempt
     * appears, the repos resolve once and the eager gate is memoized behind it.
     *
     * @param \Closure(): UserRepository           $usersFactory   Lazy repo accessor.
     * @param \Closure(): TokenSessionRepository   $sessionsFactory Lazy repo accessor.
     *
     * @return \Closure(Request): bool
     */
    public static function deferredBearerAdminGate(
        JwtHandler $jwt,
        \Closure $usersFactory,
        \Closure $sessionsFactory,
    ): \Closure {
        $gate = null;

        return static function (Request $request) use ($jwt, $usersFactory, $sessionsFactory, &$gate): bool {
            $token = $request->bearerToken;
            if (!is_string($token) || $token === '') {
                return false;
            }

            $gate ??= self::bearerAdminGate($jwt, $usersFactory(), $sessionsFactory());

            return $gate($request);
        };
    }

    /**
     * Build the health payload.
     *
     * S-hub-edge-33: the `$request` decides the arm. Carrying an admin
     * credential per the injected gate yields the full body; anything else
     * (no request, no gate, a refusal, a throwing gate) yields the liveness
     * arm — `status`, `service`, `timestamp`, and `maintenance` without
     * `consecutive_failures`. `status` and the 503 verdict are IDENTICAL on
     * both arms.
     *
     * @param Request|null $request The live HTTP request; null keeps the
     *                              non-HTTP callers (CLI, tests) on the
     *                              liveness arm.
     *
     * @return array{
     *     status: string,
     *     service: string,
     *     version?: string,
     *     phlixShared?: string,
     *     timestamp: int,
     *     channel_broker?: string,
     *     signup_window?: array{timebox: string, open: bool, until: string|null, seconds_remaining: int|null},
     *     maintenance: array{
     *         status: string,
     *         reason: string,
     *         task: string|null,
     *         pid: int|null,
     *         incarnations: int|null,
     *         age_seconds: int|null,
     *         consecutive_failures?: int|null,
     *         last_error: string|null,
     *         stale_after_seconds: int
     *     }
     * }
     *
     */
    public function __invoke(?Request $request = null): array
    {
        $gate = $this->adminGate;
        $detail = $request !== null
            && $gate !== null
            && $this->gateAllowsDetail($request, $gate);

        $maintenance = $this->maintenance?->snapshot() ?? [
            'status' => MaintenanceHeartbeat::STATUS_DISABLED,
            'reason' => 'no_heartbeat_configured',
            'task' => null,
            'pid' => null,
            'incarnations' => null,
            'age_seconds' => null,
            'consecutive_failures' => null,
            'last_error' => null,
            'stale_after_seconds' => MaintenanceHeartbeat::DEFAULT_STALE_AFTER_SECONDS,
        ];

        if (!$detail) {
            // Crash-loop forensics ride the detail arm only (S-hub-edge-33):
            // absent key, not a sentinel — a withheld field must not look
            // like a measured zero.
            unset($maintenance['consecutive_failures']);
        }

        $payload = [
            'status' => MaintenanceHeartbeat::isProbeFailure($maintenance) ? 'unhealthy' : 'ok',
            'service' => 'phlix-hub',
        ];
        if ($detail) {
            $payload['version'] = Version::VERSION;
            $payload['phlixShared'] = SharedVersion::VERSION;
        }
        $payload['timestamp'] = time();
        $payload['maintenance'] = $maintenance;

        // HUB-28 probe, S-hub-edge-33 arm: detail requests only. An anonymous
        // scrape never opens the loopback connect.
        if ($detail && $this->channelProbe !== null) {
            try {
                $up = ($this->channelProbe)();
            } catch (\Throwable) {
                $up = false;
            }
            $payload['channel_broker'] = $up ? 'up' : 'down';
        }

        // S-hub-edge-35: the open-signup flag, detail arm only, and only while
        // the window says the door is open (finding phlix-hub-edge-053). An
        // EXPIRED box is absent because the answer to "can a stranger still
        // join?" is no — the same "withheld, not a sentinel" law
        // `channel_broker` and `consecutive_failures` follow above. An
        // OPTED-OUT box is PRESENT and says so (`timebox: opted_out`,
        // `until: null`): that is the state this field exists to make loud, an
        // operator who removed the safety net on purpose, and a monitor that
        // cannot see it cannot alert on it. A present `signup_window` is
        // therefore itself the alarm, and it carries the deadline and the
        // seconds left beside it.
        // The verdict comes from the WINDOW's own clock (isOpen()), not a
        // local time() comparison, so a test that advances the seam makes the
        // field disappear exactly when the gate starts refusing.
        if ($detail && $this->signupWindow !== null && $this->signupWindow->isOpen()) {
            $payload['signup_window'] = $this->signupWindow->describe();
        }

        return $payload;
    }

    /**
     * Run the admin gate fail-closed: anything but an unambiguous true —
     * including a gate that throws, e.g. its admin lookup hitting a down
     * database — serves the liveness arm. A disclosure decision must never
     * break the endpoint it guards.
     */
    private function gateAllowsDetail(Request $request, \Closure $gate): bool
    {
        try {
            return (bool) $gate($request);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * HTTP status for a payload built by {@see __invoke()}.
     *
     * 503, not 500: the hub is reachable and the process is up, but a component
     * it needs is not serving. `curl -fsS` — which is what the image's
     * `HEALTHCHECK` runs — fails on 503, so `docker inspect` flips to
     * `unhealthy`, which is the whole point of S312.
     *
     * @param array{status: string, ...} $payload A {@see __invoke()} result.
     */
    public static function statusCodeFor(array $payload): int
    {
        return $payload['status'] === 'ok' ? 200 : 503;
    }
}
