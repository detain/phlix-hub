<?php

/**
 * Phlix hub component: Federation.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Federation;

use Phlix\Hub\Common\RateLimit\RateLimiterInterface;
use Phlix\Hub\Common\Support\Ids;
use Phlix\Hub\Common\Logger\AuditLogger;
use Phlix\Hub\Common\Logger\LogChannels;
use Phlix\Hub\Common\Logger\LoggerFactory;
use Phlix\Hub\Common\Time\MonotonicClock;
use Phlix\Hub\Hub\Ed25519KeyManager;
use Phlix\Hub\Relay\FrameDecoder;
use Phlix\Hub\Relay\FrameEncoder;
use Phlix\Hub\Relay\InvalidFrameTypeException;
use Phlix\Shared\Relay\RelayFrameType;
use Phlix\Shared\Support\Backoff;
use Phlix\Shared\Support\Json;
use RuntimeException;
use Throwable;
use Workerman\Connection\AsyncTcpConnection;
use Workerman\Protocols\Ws;
use Workerman\Timer;

/**
 * Manages the persistent WebSocket connection from a leaf hub to the master hub.
 *
 * On leaf hubs this class:
 *   1. Connects to master hub's WS endpoint at
 *      `{scheme}://{master-host}[:{port}]/relay/federation/{leaf_hub_id}` —
 *      scheme and port come from the configured peer URL (M-8).
 *   2. Sends the `hub_hello` JSON text frame on connect
 *   3. Handles `hub_hello_ack`: the H-4 proof is checked FIRST (below); once
 *      the signature verifies, the reported `master_hub_id` is cross-checked
 *      against the master peer's bound identity — binding it on first use
 *      when none is known — and only then is the session stored.
 *      H-4 law: the ack is CRYPTOGRAPHICALLY verified FIRST. Its Ed25519
 *      signature over the canonical {session_id, master_hub_id, nonce}
 *      string must check against the master peer row's registered public
 *      key before ANY of its claims are trusted. A forged or unsigned ack
 *      closes the link with backoff. On acceptance the leaf answers with
 *      `hub_hello_auth`, proving possession of THIS hub's registered
 *      private key over {session_id, nonce, leaf_hub_id}. The canonical
 *      strings are shared with the master via {@see FederationHandshake}.
 *   4. Sends HEARTBEAT (generic binary) every 15 seconds once verified
 *   5. Handles incoming DATA envelopes: library-share offers and
 *      revocations, and admin-delegation payloads. Three gates, in order:
 *      R2 guarded seam — every inbound frame passes the shape gate FIRST,
 *      then charges the shared :8805 frame budget
 *      ({@see self::guardIncomingFrame()}, review hub__exploiter M3)
 *      before dispatch. This is validate-then-charge: a malformed frame
 *      drops FREE and can never spend a peer's budget.
 *      H-4 leaf-side gate — payloads are refused before the channel is
 *      verified.
 *      R17-07 — admin delegations additionally run validation-before-write
 *      against the authenticated channel identity and the local users table.
 *   6. Auto-reconnects with exponential backoff on disconnect — never after
 *      a deliberate disconnectFromMaster() (M-7); while federation is
 *      disabled the chain PARKS at the capped backoff (one gated re-check
 *      per ≤60 s — the only per-wake IO is the live `federation.enabled`
 *      settings read, no TCP attempt) instead of dying, so re-enabling
 *      re-dials automatically without a restart or an explicit trigger.
 *      The boot case lives in a RUNNING worker too:
 *      {@see self::bootstrapFromWorker()} (called from FederationWorker's
 *      onWorkerStart) arms or dials in the child's real event loop — a
 *      pre-fork master dial cannot connect and its pcntl-armed chain would
 *      fork-poison every child's reconnect latch (2026-10-05 lane).
 *   7. Pushes local library share changes to master when connected — and
 *      LOUDLY (log + counted) refuses them when the link is not live and
 *      verified: review hub__asphp retired the silent no-op return, which
 *      made a leaf push that never touched a socket indistinguishable from
 *      success in the HTTP caller's seat
 *   8. Per-generation stream isolation: the binary FrameDecoder is one
 *      shared instance, so establishConnection() resets it at the head of
 *      every dial — a link that tore mid-frame must never splice its
 *      residue into the next connection's byte stream (the decoder is
 *      reset-or-replaced nowhere else, and onClose is not guaranteed on
 *      every teardown path, so the establish seam is the convergence
 *      point of all generation transitions)
 *   9. Address-family fallback (S-tunnel-046, finding hub-tunnel-031):
 *      Workerman's AsyncTcpConnection dials ONLY the first getaddrinfo
 *      answer, so a black-holed AAAA (dead IPv6 route/POP) strands the
 *      leaf link forever even though the A record is reachable. When a
 *      dial resolver is wired, a hostname target resolves its answers
 *      once per dial cycle, the FIRST answer is dialed as a pinned
 *      literal, and every connect-stage failure rotates to the next
 *      family — bounded by DIAL_FAMILY_ROTATION_MAX legs per cycle, then
 *      the normal backoff ladder. The rotation NEVER re-decides the TLS
 *      posture: every leg rides the transport + ssl stream context the
 *      mandate-built plan chose (peer_name keeps naming the configured
 *      host, so cert verification survives the address swap) — a
 *      mandated-TLS dial can never be downgraded by a family fallback.
 *
 * ## The leaf link has exactly ONE owning process (review hub__asphp Critical)
 *
 * This class is container-built per process: every HTTP worker, every CLI run
 * and the `:8805` federation worker each hold a PRIVATE instance with private
 * socket state. Only the worker's instance ever calls
 * {@see self::bootstrapFromWorker()} — and that call is the sole claim of the
 * ownership stamp below. The lifecycle doors (connectToMaster,
 * disconnectFromMaster) and the outbound pushes REFUSE LOUDLY in every
 * non-owner, because an HTTP-side call there was never a request against the
 * live link at all: it either dialed a rogue SECOND AsyncTcpConnection under
 * this hub's identity (the master's hubId-keyed registration evicts the
 * legitimate :8805 link and the two processes' backoff ladders ping-pong the
 * link between them forever) or theater-touched a dead instance's fields
 * while the real link and ladder kept running unbothered. HTTP processes
 * REQUEST leaf lifecycle and share pushes across the durable channel
 * boundary instead — {@see FederationPushBridge::dispatchLeaf()} →
 * {@see FederationPushDispatcher::onCommand()}, executed in the worker on the
 * one instance that owns the socket. The reconnect ladder needs no request:
 * it already lives in the owner and ticks itself.
 *
 * @package Phlix\Hub\Federation
  *
 * @api Test seam: substituted by createMock()/hand-written subclasses in tests/.
 */
class FederationPeerManager
{
    /**
     * Seconds to wait for `hub_hello_ack` after TCP connect before declaring the
     * link a zombie and dropping it so the reconnect path re-runs the
     * handshake (M-6 — previously isConnected() was true forever while the
     * master silently ignored a half-registered leaf). SH-048: the reaper is
     * cancelled only at ceremony success — refusal paths cancel through the
     * link teardown they perform, and the config-miss / dial-less gates in
     * handleHelloAck() deliberately leave it armed.
     */
    private const int HELLO_ACK_TIMEOUT_SECONDS = 10;

    /**
     * S-tunnel-046 (finding hub-tunnel-031): hard bound on the pinned-address
     * legs ONE dial cycle may attempt before handing the failure to the
     * normal backoff ladder. Rotation exists because Workerman's
     * AsyncTcpConnection dials ONLY the first getaddrinfo answer — a
     * black-holed AAAA would otherwise strand the link forever even though
     * the A record answers. The bound is what keeps the cure from becoming
     * an infinite retry loop when EVERY family is dead: at most this many
     * legs per cycle, then the ladder (which already caps at
     * {@see self::RECONNECT_DELAY_CAP_SECONDS}).
     */
    public const int DIAL_FAMILY_ROTATION_MAX_LEGS = 4;

    /**
     * S-tunnel-046: how long one pinned-address leg may sit un-connected
     * before it is declared a black hole and the cycle rotates to the next
     * family. A refused port fails faster than this (the vendor's own
     * CONNECT_FAIL event); this timer exists for the SYN-dropped shape,
     * which never answers at all (the OS would retry for ~2 minutes, so
     * without this bound a dead first family strands the link). The gate
     * closes at TCP establishment (markDialLegConnected fires from onConnect,
     * BEFORE the TLS/WS handshake), so this bounds the connect RTT only —
     * 5s is comfortably above a healthy master's TCP handshake (including
     * one SYN retransmit) and far below the OS black-hole timeout.
     * One-shot per leg, cancelled the moment onConnect fires.
     */
    public const float DIAL_CONNECT_TIMEOUT_SECONDS = 5.0;

    /**
     * Upper bound of the reconnect backoff ladder (seconds) — 5, 10, 20, 40,
     * then held here. ALSO the parked cadence during a
     * `federation.enabled=false` window: the reconnect tick's disabled branch
     * re-arms at exactly this delay, so a long off-window costs one wake per
     * cap — zero TCP attempts, no ladder restart (BEHAVIOR lane). The wake
     * is not literally free: each re-check performs the live
     * `federation.enabled` settings-store read (one `hub_settings` SELECT per
     * cap; the resolver's live-read law), which is everything the park does
     * besides resleeping.
     */
    private const int RECONNECT_DELAY_CAP_SECONDS = 60;

    /**
     * Leaf-side connection to master hub (null when disconnected).
     *
     * @var AsyncTcpConnection|null
     */
    private ?AsyncTcpConnection $masterConnection = null;

    /**
     * S-tunnel-046: the pinned-address legs of the CURRENT dial cycle, in
     * try order (leg 0 = the resolver's first answer, the same address
     * today's unpinned dial reaches). Empty array = a single unpinned leg
     * (no resolver wired, an IP-literal host, or a resolver miss) — exactly
     * the pre-cure shape. Every leg carries the SAME transport and
     * socket_context as the mandate-built plan: rotation swaps the ADDRESS,
     * never the TLS posture (tunnel-003 law).
     *
     * @var list<array{uri: string, transport: string, socket_context: array<string, mixed>}>
     */
    private array $dialLegs = [];

    /**
     * S-tunnel-046: index of the leg currently in flight within
     * {@see self::$dialLegs}. Reset to 0 by every new dial cycle.
     */
    private int $dialLegIndex = 0;

    /**
     * S-tunnel-046: cross-cycle rotation cursor. Each EXHAUSTED cycle (every
     * pinned leg failed at CONNECT) advances it by one, so the next cycle
     * starts at the NEXT candidate family instead of re-burning a full
     * bounded ladder on the same black-holed first answer forever. Reset to
     * 0 by a VERIFIED handshake (the cursor then points at a family that
     * demonstrably works) and by a deliberate disconnect.
     */
    private int $dialFamilyOffset = 0;

    /**
     * S-tunnel-046: count of successful family rotations this process has
     * performed (diagnostics — a rising count names a first answer that is
     * chronically dead).
     */
    private int $dialFamilyRotations = 0;

    /**
     * S-tunnel-046: the hub config row the current dial cycle rides, kept
     * so a rotated leg re-arms the same hello callback without re-reading.
     *
     * @var array<string, mixed>
     */
    private array $dialHubConfig = [];

    /**
     * S-tunnel-046: true once the CURRENT leg's onConnect fired. The
     * rotation gate: only a CONNECT-stage failure (never a link that came
     * up and later died, nor a HELLO_ACK zombie) may walk to the next
     * family.
     */
    private bool $dialHandshakeStarted = false;

    /**
     * S-tunnel-046: one-shot black-hole timer id for the current leg.
     */
    private ?int $dialConnectTimerId = null;

    /**
     * Review hub__asphp (Critical): does THIS process own the leaf link?
     *
     * Set exclusively by {@see self::bootstrapFromWorker()} — the call only
     * the `:8805` federation worker makes in its onWorkerStart, on the single
     * count=1 child that can hold a live event-loop dial. Every other
     * process's container-built instance keeps this false, which is what the
     * loud refusals in connectToMaster()/disconnectFromMaster()/the push sites
     * test. Production code outside the worker never sets it; the public
     * claim seam exists so unit harnesses (and any future testable boot
     * venue) can simulate the owner honestly.
     */
    private bool $leafLinkOwned = false;

    /**
     * Count of leaf lifecycle/push calls REFUSED because this process does not
     * own the link (review hub__asphp; diagnostics — a rising count outside the
     * `:8805` worker names a caller that forgot to cross the boundary).
     */
    private int $refusedUnownedCalls = 0;

    /**
     * Count of outbound leaf pushes refused for lacking a LIVE VERIFIED link
     * (no socket / H-4 ceremony unverified / no origin hub id). Sits beside
     * {@see self::$droppedOutboundFrames} — that one counts frames the socket
     * itself refused AFTER acceptance; this counts refusals BEFORE any frame
     * existed. Review hub__asphp: silence was the defect, this is the cure's
     * telemetry.
     */
    private int $refusedOutboundPushes = 0;

    /**
     * M-HUB-01: leaf→master frames Workerman REFUSED to take (send() ===
     * false: closing socket or the 1 MB sendBufferLimit reached). Before
     * this counter existed every such loss was invisible: all six push
     * sites discarded the verdict and the master simply never received the
     * share offer / heartbeat / handshake frame. Process-local; each drop
     * also warning-logs with its context.
     */
    private int $droppedOutboundFrames = 0;

    /**
     * M-HUB-01: total leaf→master outbound frames refused this process.
     */
    public function getDroppedOutboundFrames(): int
    {
        return $this->droppedOutboundFrames;
    }

    /**
     * M-HUB-01: interpret one Workerman send() verdict.
     *
     * Vendor contract (TcpConnection::send): true = flushed to the socket,
     * null = taken into the send buffer (delivered later or the link dies —
     * not this call's loss), false = REFUSED now (closed or buffer full).
     * Only false is counted-and-logged; the verdict is passed through so
     * callers that care can branch on it.
     *
     * @param bool|null $verdict  the raw send() return.
     * @param string    $context  what was being sent (log attribution).
     *
     * @return bool true when Workerman took the frame at all.
     */
    private function trackOutboundSend(?bool $verdict, string $context): bool
    {
        if ($verdict !== false) {
            return true;
        }

        ++$this->droppedOutboundFrames;
        LoggerFactory::get(LogChannels::RELAY)->warning(
            'FederationPeerManager: outbound frame dropped',
            [
                'context' => $context,
                'total_dropped' => $this->droppedOutboundFrames,
            ],
        );

        return false;
    }

    /**
     * S-tunnel-27: trackOutboundSend() plus honest byte accounting.
     *
     * Bytes are attributed only when Workerman TOOK the frame (verdict
     * !== false — true=flushed, null=buffered-for-delivery); a refused frame
     * never crossed the wire and must not inflate the counter. Attribution is
     * by PEER (the local mirror row's only addressable identity — the H-2
     * law), and fail-quiet: accounting may never take a push or the link
     * down (the S312 barrier class — a DB throw here would stopAll(250) the
     * count=1 :8805 worker from inside the heartbeat tick).
     *
     * @param bool|null $verdict raw send() verdict.
     * @param string    $frame   the exact payload handed to send().
     * @param string    $context what was being sent (log attribution).
     *
     * @return bool true when Workerman took the frame at all.
     */
    private function trackAndRecordOutbound(?bool $verdict, string $frame, string $context): bool
    {
        $accepted = $this->trackOutboundSend($verdict, $context);
        if ($accepted && $this->masterPeerId !== '') {
            try {
                $this->sessions->recordBytesOutByPeerId($this->masterPeerId, strlen($frame));
            } catch (Throwable) {
                // Fail-quiet by the barrier law above: a lost tally is
                // cheaper than a dead resident process.
            }
        }

        return $accepted;
    }

    /**
     * S-tunnel-27: inbound byte accounting at the leaf's frame seam.
     *
     * Runs BEFORE the shape gate and the budget limiter on purpose: these
     * bytes crossed the wire on a live link and are received volume whatever
     * policy decides about the frame that carried them. Frames before the
     * first session exists (the `hub_hello_ack` that mints the row) are
     * honestly unattributed — by-peer resolution finds no live row.
     */
    private function recordInboundFrameBytes(string $data): void
    {
        if ($this->masterPeerId === '') {
            return;
        }

        try {
            $this->sessions->recordBytesInByPeerId($this->masterPeerId, strlen($data));
        } catch (Throwable) {
            // Fail-quiet, same law as the outbound seam.
        }
    }

    /**
     * The live, VERIFIED link a leaf push may ride — or null after a loud,
     * counted refusal (review hub__asphp: pushes without a link must fail
     * LOUD and measurably, never as a silent return that looks like success).
     *
     * Returning the narrowed handle keeps the push sites phpstan-honest
     * without re-reading the property behind the check.
     *
     * ## Why channelVerified gates OUTBOUND pushes too
     *
     * The H-4 law is that transport liveness authorises nothing before the
     * signed ceremony completes — the inbound side enforces it per frame.
     * Offering shares over a half-handshake link would send claims the master
     * must (and does) refuse, making the leaf's push theater for exactly the
     * window the ceremony exists to quarantine.
     *
     * @param string $operation push site name (log/counter attribution).
     * @param string $detail    the share id being pushed (log attribution).
     */
    private function pushableLink(string $operation, string $detail): ?AsyncTcpConnection
    {
        if (!$this->leafLinkOwned) {
            $this->refuseUnownedLeafAction($operation);

            return null;
        }

        $connection = $this->masterConnection;
        if ($connection === null) {
            $this->refuseOutboundPush($operation, $detail, 'no leaf link in this process');

            return null;
        }

        if (!$this->channelVerified) {
            $this->refuseOutboundPush($operation, $detail, 'H-4 channel not verified');

            return null;
        }

        return $connection;
    }

    /**
     * One counted-and-logged refusal of an outbound push (see
     * {@see self::pushableLink()} and the origin-id arm in pushLibraryShare()).
     */
    private function refuseOutboundPush(string $operation, string $detail, string $why): void
    {
        ++$this->refusedOutboundPushes;
        LoggerFactory::get(LogChannels::RELAY)->warning(
            'FederationPeerManager: outbound leaf push refused — ' . $why,
            [
                'operation' => $operation,
                'share_id' => $detail,
                'total_refused' => $this->refusedOutboundPushes,
            ],
        );
    }

    /**
     * The ownership refusal shared by the lifecycle doors and the pushes
     * (review hub__asphp). LOUD by construction — an error line naming the
     * cure, because a caller that reaches here is a wiring bug in the making:
     * leaf intents belong across the boundary
     * ({@see FederationPushBridge::dispatchLeaf()}), never in a non-owner.
     * Zero DB reads, zero sockets: nothing here can touch the link.
     */
    private function refuseUnownedLeafAction(string $operation): void
    {
        ++$this->refusedUnownedCalls;
        LoggerFactory::get(LogChannels::RELAY)->error(
            'FederationPeerManager: ' . $operation . ' refused — this process does not own the leaf '
            . 'link (the :8805 federation worker does, via bootstrapFromWorker()). Request it across '
            . 'the boundary instead: FederationPushBridge::dispatchLeaf() with the matching '
            . 'FederationPushProtocol::ACTION_LEAF_* action.',
            ['total_refused_unowned' => $this->refusedUnownedCalls],
        );
    }

    /**
     * Claim leaf-link ownership for THIS process (review hub__asphp).
     *
     * The ONLY production caller is {@see self::bootstrapFromWorker()} itself;
     * unit harnesses use this seam to exercise owner-side behavior honestly
     * instead of poking the property. An HTTP process that calls this has
     * defeated the guard — which is precisely why the controller no longer
     * even holds this class (see the wiring guard in
     * FederationLeafLinkOwnershipTest).
     */
    public function claimLeafLinkOwnership(): void
    {
        $this->leafLinkOwned = true;
    }

    /**
     * Whether THIS process's instance owns the leaf link.
     */
    public function ownsLeafLink(): bool
    {
        return $this->leafLinkOwned;
    }

    /**
     * Current reconnect delay in seconds (exponential backoff).
     *
     * @var int
     */
    private int $reconnectDelaySeconds = 5;

    /**
     * Whether a reconnection is scheduled.
     *
     * @var bool
     */
    private bool $reconnectScheduled = false;

    /**
     * True once the CURRENT disabled-window park has been announced on the
     * RELAY log. Throttles the hold message to one line per off-window —
     * reset when a tick proceeds past the enabled gate or the chain is torn
     * down deliberately — instead of one line every capped re-check.
     *
     * @var bool
     */
    private bool $reconnectHoldAnnounced = false;

    /**
     * Consecutive failures of the local heartbeat mirror write
     * (`touchHeartbeatByPeerId`) on the 15 s heartbeat tick. Drives the
     * first/every-20th RELAY warning throttle in sendHeartbeat() — the write
     * stays fail-soft (a projection, never a transport dependency), but the
     * class law counts and names refusals instead of swallowing them
     * (SH-048). Reset by any successful write.
     *
     * @var int
     */
    private int $heartbeatMirrorFailures = 0;

    /**
     * True between a deliberate disconnectFromMaster() and the next explicit
     * connectToMaster(). scheduleReconnect() refuses to arm while set — the
     * close it performs fires its own onClose, which used to resurrect the
     * link the operator just dropped (M-7).
     *
     * @var bool
     */
    private bool $intentionalDisconnect = false;

    /**
     * Frame decoder for incoming binary frames.
     *
     * One instance for the object's lifetime, but GENERATION-scoped in
     * effect: {@see self::establishConnection()} calls
     * {@see FrameDecoder::reset()} at the head of every dial, so partial
     * bytes from a link that tore mid-frame can never desynchronize the
     * next connection's stream.
     *
     * @var FrameDecoder
     */
    private FrameDecoder $decoder;

    /**
     * Frame encoder for outgoing binary frames.
     *
     * @var FrameEncoder
     */
    private FrameEncoder $encoder;

    /**
     * Active heartbeat timer ID (Workerman).
     *
     * @var int|null
     */
    private ?int $heartbeatTimerId = null;

    /**
     * Stored session ID from `hub_hello_ack` handshake.
     *
     * @var string|null
     */
    private ?string $sessionId = null;

    /**
     * Active reconnect timer ID (Workerman) — deleted on deliberate
     * disconnect instead of being orphaned until it fires (M-7).
     *
     * @var int|null
     */
    private ?int $reconnectTimerId = null;

    /**
     * Active `hub_hello_ack` timeout timer ID (Workerman).
     *
     * @var int|null
     */
    private ?int $ackTimeoutTimerId = null;

    /**
     * Local federation_peers row id of the master peer being dialed
     * (captured at dial time). Sessions, heartbeats and incoming offers are
     * addressed through this id — never re-derived from liveness status,
     * which is exactly what silently dropped leaf-side session bookkeeping
     * before (C-1(1)/H-2).
     *
     * @var string
     */
    private string $masterPeerId = '';

    /**
     * M-HUB-14 (review hub__exploiter M3, leaf role): inbound frame budget
     * for the master link, installed once by {@see
     * \Phlix\Hub\Relay\FederationWorker::onWorkerStart()} — the SAME shared
     * `rate_limiter.federation_frame` instance the master-side listener uses,
     * keyed `federation_frame:<remote peer hub id>` so the leaf's budget is
     * the MASTER's per-link budget viewed from the other side. Null (never
     * wired, or the container could not provide one) = unlimited: the
     * documented fail-open of the whole federation limiter family — a broken
     * limiter may not sever an established leaf link's traffic.
     */
    private ?RateLimiterInterface $receiveFrameLimiter = null;

    /**
     * H-4 leaf-side channel gate: true only after a SIGNED `hub_hello_ack` verified
     * against the master peer's registered key AND this leaf's `hub_hello_auth` proof
     * was sent. Every inbound DATA payload (offers, shares, admin-delegation)
     * is refused while false — transport liveness authorises nothing. Reset at
     * the start of every ceremony and on any link teardown.
     *
     * @var bool
     */
    private bool $channelVerified = false;

    /**
     * The three callable seams in their stored form (hub-tunnel-065).
     *
     * They used to be nullable-`mixed` slots that every read re-tested
     * with `is_callable()` — a type the checker could not see, so a wiring bug
     * (a seam handed something that is not callable at all) was
     * indistinguishable from "no seam configured" and silently kept the
     * default posture. Callability is now proven ONCE, at the constructor
     * boundary, and each seam is normalised into a Closure; the readers below
     * only ever ask whether a seam is wired.
     *
     * @var (\Closure(): bool)|null
     */
    private readonly ?\Closure $enabledResolver;

    /**
     * @var (\Closure(): bool)|null
     */
    private readonly ?\Closure $tlsExtensionProbe;

    /**
     * @var (\Closure(string): bool)|null
     */
    private readonly ?\Closure $localUserProbe;

    /**
     * S-tunnel-046: the address-family resolver seam in stored form.
     *
     * @var (\Closure(string): list<string>)|null
     */
    private readonly ?\Closure $dialAddressResolver;

    /**
     * S-tunnel-011: the leaf-local auto-consent flag in its stored form.
     *
     * @var (\Closure(): bool)|null
     */
    private readonly ?\Closure $adminDelegationConsentResolver;

    /**
     * S-tunnel-011: the pending-request store the consent gate needs.
     */
    private readonly ?FederationAdminDelegationRequestRepository $delegationRequests;

    /**
     * @param FederationHubRepository            $hubRepo       Hub + peer repository.
     * @param FederationSessionManager           $sessions      Federation session manager.
     * @param FederationLibraryShareRepository $libraryShares Library shares repository.
     * @param FederationAdminDelegationRepository $adminDel     Admin delegation repository.
     * @param AuditLogger                       $audit         Audit logger.
     * @param Ed25519KeyManager                 $keyManager    This leaf's Ed25519 keypair (`hub_hello_auth` proof).
     * @param (callable(): bool)|null           $enabledResolver LIVE reader of
     *        `federation.enabled` (HubSettingsResolvers::bool, fail-safe to the
     *        boot flag); null keeps the pre-W5 always-on dial behavior. Typed
     *        `?callable` rather than `mixed`: the engine validates callability
     *        once here and the seam is stored as a `?\Closure` (hub-tunnel-065).
     * @param (callable(): bool)|null           $tlsExtensionProbe testable seam
     *        over `extension_loaded('openssl')` checked at DIAL time (owner
     *        2026-10-06 spec: a TLS master in a process without the extension
     *        must fail loud naming openssl, never as an opaque stream error);
     *        null reads the real extension state. Typed `?callable` rather than
     *        `mixed`: the engine validates callability once here and the seam is
     *        stored as a `?\Closure` (hub-tunnel-065).
     * @param (callable(string): bool)|null     $localUserProbe R17-07 seam over
     *        THIS hub's `users` table (wired to UserRepository::userExists):
     *        an admin-delegation payload's user_id is only persisted when the
     *        probe resolves it. Null FAILS CLOSED — an unwired probe refuses
     *        every delegation with its own audit reason, so a construction
     *        site that forgets the wiring can never silently open the
     *        dangling-row write path (the column has no FK to catch it). Typed
     *        `?callable` rather than `mixed`: the engine validates callability
     *        once here and the seam is stored as a `?\Closure` (hub-tunnel-065).
     * @param (callable(string): list<string>)|null $dialAddressResolver
     *        S-tunnel-046 seam over the resolver the family fallback dials
     *        through: given the configured peer HOST, it returns the address
     *        candidates in try order (first element = the address today's
     *        unpinned dial reaches; IPv6 addresses bare, without brackets).
     *        Null (every pre-cure construction site and every unit test that
     *        does not inject one) keeps the historical single-shot dial:
     *        Workerman dials whatever its own getaddrinfo picks first and
     *        nothing rotates. Production wires
     *        {@see self::systemDialAddresses()} (HubServicesProvider). Typed
     *        `?callable` rather than `mixed`: the engine validates callability
     *        once here and the seam is stored as a `?\Closure`
     *        (hub-tunnel-065).
     * @param (callable(): bool)|null            $adminDelegationConsentResolver
     *        S-tunnel-011 leaf-local consent flag: TRUE lets a master's
     *        `grant` push write the delegation straight through (the pre-lane
     *        posture, now an explicit opt-in); FALSE/null — the shipped
     *        default — makes every inbound grant a PENDING request that no
     *        local privilege row answers until an admin confirms it. Removals
     *        are never gated: see handleAdminDelegation()'s asymmetry note.
     *        Null reads the DENY side rather than the permissive one, so every
     *        pre-lane construction site (and every unit test that injects
     *        nothing) is gated by default — the inverse of the
     *        {@see self::federationEnabled()} seam, whose null arm preserves
     *        that feature's always-on history.
     * @param FederationAdminDelegationRequestRepository|null $delegationRequests
     *        S-tunnel-011 store the pending requests land in. The grant path
     *        FAILS CLOSED without it (refusal + audit reason) rather than
     *        falling back to the ungated write, so a construction site that
     *        forgets the wiring degrades to "never grants", never to "always
     *        grants".
     */
    public function __construct(
        private readonly FederationHubRepository $hubRepo,
        private readonly FederationSessionManager $sessions,
        private readonly FederationLibraryShareRepository $libraryShares,
        private readonly FederationAdminDelegationRepository $adminDel,
        private readonly AuditLogger $audit,
        private readonly Ed25519KeyManager $keyManager,
        // W5: LIVE reader of `federation.enabled` (HubSettingsResolvers::bool,
        // fail-safe to the boot flag). Null (unit tests) keeps the pre-W5
        // always-on behavior. Checked at dial time. Re-check law (BEHAVIOR
        // lane — lifts the one-shot death limitation recorded by the
        // docs-truth pass @5a048a6): a reconnect chain does NOT die during a
        // disabled window. The tick callback tests the gate itself and, while
        // closed, parks at RECONNECT_DELAY_CAP_SECONDS — one wake per cap,
        // zero TCP attempts — so re-enabling re-dials a link dropped
        // off-window within one capped tick, no restart or explicit trigger
        // needed. An explicit connectToMaster() refused while disabled arms
        // the same parked probe (idempotent; never while a socket is live or
        // the operator dropped the link — M-7), and so does a DISABLED BOOT
        // — in the federation worker's child, via bootstrapFromWorker()
        // (master-side boot dialing cannot live or self-heal: no event loop
        // pre-fork, poisoned latch post-fork). Links that survive the
        // off-window still re-admit traffic instantly (per-frame gates); the
        // ≤60s exponential backoff ladder on the ENABLED path is unchanged.
        ?callable $enabledResolver = null,
        // Owner lane 2026-10-06: dial-time probe over extension_loaded('openssl').
        // S258 (scripts/assert-required-extensions.php) asserts the extension in
        // CI and the image ships it; this is the RUNTIME voice for a production
        // host provisioned without it — see tlsExtensionAvailable() and the
        // guard at the top of establishConnection(). Null (every production and
        // pre-existing construction site) reads the real extension state.
        ?callable $tlsExtensionProbe = null,
        // R17-07: local-user resolution seam for admin-delegation payloads —
        // see the constructor @param and handleAdminDelegation()'s law.
        ?callable $localUserProbe = null,
        // S-tunnel-046: address-family resolver for the dial fallback — see
        // the constructor @param. Null keeps the historical first-answer-only
        // dial; production wires systemDialAddresses().
        ?callable $dialAddressResolver = null,
        // S-tunnel-011: leaf-local consent flag + the pending-request store —
        // see the constructor @param and handleAdminDelegation()'s gate.
        ?callable $adminDelegationConsentResolver = null,
        ?FederationAdminDelegationRequestRepository $delegationRequests = null,
    ) {
        $this->decoder           = new FrameDecoder();
        $this->encoder           = new FrameEncoder();
        $this->enabledResolver   = $enabledResolver === null
            ? null
            : \Closure::fromCallable($enabledResolver);
        $this->tlsExtensionProbe = $tlsExtensionProbe === null
            ? null
            : \Closure::fromCallable($tlsExtensionProbe);
        $this->localUserProbe    = $localUserProbe === null
            ? null
            : \Closure::fromCallable($localUserProbe);
        $this->dialAddressResolver = $dialAddressResolver === null
            ? null
            : \Closure::fromCallable($dialAddressResolver);
        // The flag's null arm is the SECURITY default, not a passthrough: an
        // unwired/unknown posture must never be the permissive one.
        $this->adminDelegationConsentResolver = $adminDelegationConsentResolver === null
            ? null
            : \Closure::fromCallable($adminDelegationConsentResolver);
        $this->delegationRequests = $delegationRequests;
    }

    /**
     * Whether THIS leaf lets a master's grant push write a privilege directly.
     *
     * The question is a leaf-local fact and the answer defaults to NO: an
     * unwired resolver keeps the consent gate shut, which is what makes the
     * shipped posture the safe one on every construction site that never heard
     * of this lane (mirrors the fail-closed law R17-07 ratified for
     * `localUserProbe`).
     */
    private function adminDelegationAutoConsent(): bool
    {
        $resolver = $this->adminDelegationConsentResolver;

        return $resolver !== null && $resolver();
    }

    /**
     * Whether the federation subsystem currently dials peers.
     */
    private function federationEnabled(): bool
    {
        $resolver = $this->enabledResolver;

        return $resolver !== null ? $resolver() : true;
    }

    /**
     * Whether THIS process can speak TLS on a dial: php-openssl must be
     * loaded. S258 asserts the extension for CI and the Docker image, but a
     * production host built without it would otherwise meet only an opaque
     * stream-socket error at connect() — this seam turns that into one loud,
     * named line at dial time. Mirrors the {@see self::federationEnabled()}
     * injectable shape so the refused branch stays unit-provable on hosts
     * where the extension (conveniently) IS present.
     */
    private function tlsExtensionAvailable(): bool
    {
        $probe = $this->tlsExtensionProbe;

        return $probe !== null ? $probe() : extension_loaded('openssl');
    }

    /**
     * Initiate the persistent WebSocket connection to the master hub.
     *
     * Only operates when this hub is configured as a leaf hub with an
     * active relay-enabled peer (the master). Idempotent — if already
     * connected this is a no-op. An explicit call re-arms auto-reconnect
     * after a deliberate disconnect.
     *
     * OWNER-ONLY (review hub__asphp): in a process that did not claim the
     * link via {@see self::bootstrapFromWorker()} this refuses LOUD with zero
     * side effects — no settings read, no DB read, no socket. The HTTP admin
     * path reaches it exclusively via the channel commands the `:8805` worker
     * executes on its own claimant instance; the reconnect ladder calls it
     * inside the owner.
     *
     * @return void
     */
    public function connectToMaster(): void
    {
        // Review hub__asphp (Critical): a non-owner dial here was the rogue
        // second link — same hub identity, and the master's hubId-keyed
        // registration EVICTS the legitimate :8805 link, after which the two
        // processes' backoff ladders ping-pong the connection forever. The
        // refusal is unconditional and first: an unowned instance must not
        // even reach the enabled-gate arming below, or every HTTP process
        // would park its own private ladder against a link it cannot own.
        if (!$this->leafLinkOwned) {
            $this->refuseUnownedLeafAction('connectToMaster()');

            return;
        }

        // W5 kill switch: no dials while federation is off. Deliberately
        // BEFORE the enabled path's state mutation (intentionalDisconnect
        // stays as-is) so toggling the setting cannot silently re-arm a link
        // the operator dropped (M-7). BEHAVIOR lane: the refusal no longer
        // lets the chain end silently — when nothing is live and no tick is
        // already armed, arm the parked disabled-hold probe (scheduleReconnect
        // owns the single-in-flight-timer guard). Outside a Workerman timer
        // runtime Timer::add throws — swallowed exactly like the src/Relay
        // sites, so in a plain CLI/unit context the observable behavior stays
        // the silent return it always was.
        if (!$this->federationEnabled()) {
            if ($this->masterConnection === null && !$this->intentionalDisconnect && !$this->reconnectScheduled) {
                try {
                    $this->scheduleReconnect();
                } catch (Throwable) {
                    // No Workerman runtime — nothing to arm; the next boot or
                    // explicit trigger dials as before.
                }
            }

            return;
        }

        $hubConfig = $this->hubRepo->getHubConfig();
        if ($hubConfig === null) {
            return;
        }

        $role = is_string($hubConfig['role'] ?? null) ? $hubConfig['role'] : 'leaf';
        /** @var mixed $isActiveRaw */
        $isActiveRaw = $hubConfig['is_active'] ?? null;
        $isActive = is_int($isActiveRaw) ? $isActiveRaw === 1 : (is_string($isActiveRaw) && $isActiveRaw === '1');

        if (!$isActive || $role !== 'leaf') {
            return;
        }

        // Explicit dial intent re-enables the auto-reconnect loop.
        $this->intentionalDisconnect = false;

        // C-1(1): dial ELIGIBLE peers (pending/connected/disconnected), not
        // 'connected' ones — status 'connected' only ever appears AFTER a
        // successful `hub_hello_ack`, so filtering on it could never bootstrap or
        // recover a link.
        $peers = $this->hubRepo->getDialablePeers();
        if ($peers === []) {
            return;
        }

        if (count($peers) > 1) {
            // M-8 fail-safe posture: the leaf protocol supports exactly one
            // master. Multiple non-suspended peers is an operator ambiguity;
            // the first (by name) is dialed, loudly.
            LoggerFactory::get(LogChannels::RELAY)->warning(
                'FederationPeerManager: multiple dialable peers, dialing first as master',
                ['peer_count' => count($peers), 'selected' => $peers[0]['id'] ?? null],
            );
        }

        /** @var array<string, mixed> $masterPeer */
        $masterPeer = $peers[0];
        /** @var string $masterPeerId */
        $masterPeerId = is_string($masterPeer['id'] ?? null) ? $masterPeer['id'] : '';
        /** @var string $masterUrl */
        $masterUrl = is_string($masterPeer['url'] ?? null) ? $masterPeer['url'] : '';

        if ($masterPeerId === '' || $masterUrl === '') {
            return;
        }

        /** @var string $leafHubId */
        $leafHubId = is_string($hubConfig['id'] ?? null) ? $hubConfig['id'] : '';
        if ($leafHubId === '') {
            LoggerFactory::get(LogChannels::RELAY)->error(
                'FederationPeerManager: refusing to dial — this hub has no configured id',
            );
            return;
        }

        $this->masterPeerId = $masterPeerId;
        $this->establishConnection($this->buildMasterDialPlan($masterUrl, $leafHubId), $hubConfig);
    }

    /**
     * Child-process boot entry: (re-)establish this hub's leaf link from a
     * RUNNING worker's event loop. Called by
     * {@see \Phlix\Hub\Relay\FederationWorker::onWorkerStart()} — the single
     * boot dialer, because that worker is count=1 (the same law the push-
     * dispatcher subscription documents). The call is ALSO the sole claim of
     * leaf-link ownership (review hub__asphp): from this point the lifecycle
     * doors in this class open for THIS process's instance and stay shut,
     * loudly, for every other process's instance of it.
     *
     * Why the boot dial cannot live in the master (STEP-0 repro, 2026-10-05):
     * {@see \Workerman\Worker::runAll()} only creates the event loop INSIDE
     * each child ({@see \Workerman\Worker::$globalEvent} is null in the
     * master), and {@see \Workerman\Worker::getEventLoop()} is typed
     * non-nullable. A master-context dial therefore has two failure shapes,
     * both terminal for self-heal:
     *   1. `ws://` (http-scheme peer): `AsyncTcpConnection::connect()`
     *      TypeErrors on getEventLoop() BEFORE the socket is created; the
     *      established-path catch logs it and arms the backoff chain — in
     *      the MASTER, via Workerman's pcntl task table. Master ticks fire
     *      forever (one per ≤60 s once parked), each dying on the same
     *      TypeError; and every forked child inherits
     *      `reconnectScheduled = true` pointing at a master-owned task-table
     *      entry that {@see \Workerman\Timer::signalHandle()} never ticks
     *      once `Timer::$event` is set (children), so the child can neither
     *      re-arm (dedup guard) nor inherit a live link. POISONED LATCH.
     *   2. `wss://` (https-scheme peer, pre-2026-10-06): the vendored
     *      workerman v5.2.2 has no `Protocols\Wss` class, so even the ASYNC
     *      CONNECTION CONSTRUCTOR threw RuntimeException at
     *      {@see self::establishConnection()} — outside that method's
     *      connect() try/catch — escaping connectToMaster() entirely and
     *      being swallowed silently by the pre-lane master-side boot
     *      try/catch: no chain, no error log, link never attempted. FIXED
     *      forward: https peers now map to the `ws://` + `transport='ssl'`
     *      idiom in {@see self::buildMasterDialPlan()}, so this shape can
     *      no longer occur — the catch below stays for the remaining
     *      pre-socket throws (a malformed peer URL now refuses LOUD at
     *      dial-plan build inside establishConnection — SH-066 removed the
     *      raw-string fallback that used to carry it all the way to the
     *      transport constructor; a dead settings/DB read throws before the
     *      plan is ever built).
     *
     * Neither shape can occur inside this worker: the loop exists before
     * onWorkerStart fires (Worker::run() sets globalEvent + Timer::init
     * first), so a dial here either lives or fails into a backoff chain
     * that ACTUALLY TICKS. That is what makes the boot self-heal law true
     * in both the enabled and disabled case.
     *
     * @return void
     */
    public function bootstrapFromWorker(): void
    {
        // Review hub__asphp (Critical): THE CLAIM. First act, ahead of the
        // latch reset and every branch below — including the
        // intentionalDisconnect early return: an owner that holds a dropped
        // link must keep its doors actionable (a later connect/disconnect
        // REQUEST lands on this instance), while non-owners stay refused.
        // The worker's onWorkerStart runs per child after fork, so the single
        // child re-claims for itself; no other process ever reaches this
        // method, which is exactly what makes the flag the boundary it is.
        $this->leafLinkOwned = true;

        // Latch-reset law: fork copies master process state, and any
        // master-armed chain state a child inherits is untrustworthy by
        // construction — the timer it names belongs to a scheduler that can
        // never fire here (see the repro note above). Clear the two chain
        // fields BEFORE doing anything else so every arming site below (and
        // every later onClose/error re-arm) can take the dedup guard
        // honestly. The inherited timer id is never del()'d: it names a
        // MASTER task-table slot; del()'ing that id value against the
        // child's event-loop driver would cancel an unrelated timer.
        $this->reconnectScheduled = false;
        $this->reconnectTimerId = null;

        // M-7 across fork: a deliberate disconnect lives in THIS process's
        // trigger path (HTTP worker), and boot()'s only master-side call was
        // connectToMaster() — so at fork time this flag is false in every
        // reachable production state. Honored defensively: if a future
        // master-context ever sets it before forking, the child must not
        // resurrect a link the operator dropped.
        if ($this->intentionalDisconnect) {
            return;
        }

        // Defensive (unreachable today, per the repro): a fork-inherited
        // connection object cannot be a live socket — both master dial shapes
        // die before a socket exists — but if a non-null handle ever did
        // arrive via a future code path, drop the OBJECT without close():
        // any fd behind it belongs to the master's context, and closing it
        // here would tear a shared descriptor down under the parent. The
        // dial below then creates this process's own socket.
        $this->masterConnection = null;

        if (!$this->federationEnabled()) {
            // Booted disabled: park the chain HERE — this worker's real loop
            // ticks it, so re-enabling re-dials within one capped tick. The
            // fresh chain arms at the initial delay and parks at the cap on
            // the first gated tick (identical ladder to the gate site).
            try {
                $this->scheduleReconnect();
            } catch (Throwable) {
                // No Workerman timer runtime (CLI/unit context) — an
                // explicit trigger dials as before.
            }

            return;
        }

        try {
            $this->connectToMaster();
        } catch (Throwable $e) {
            // Constructor-class throws still escape establishConnection's
            // connect() catch (the legacy repro used the missing Wss protocol;
            // since the transport=ssl mapping an https peer no longer throws
            // there — malformed peer URLs now refuse earlier still, at the
            // SH-066 admission inside buildMasterDialPlan, and the settings/DB
            // reads before the plan is built always can): a boot dial must
            // never die silently the way the master-side one did — log LOUDLY
            // and hand the chain to the backoff, so the link is retried on
            // this loop (the same posture an unreachable master already gets)
            // instead of a single swallowed attempt.
            LoggerFactory::get(LogChannels::RELAY)->error(
                'FederationPeerManager: boot dial threw before the socket existed — arming backoff',
                ['error' => $e->getMessage()],
            );
            try {
                $this->scheduleReconnect();
            } catch (Throwable) {
                // No timer runtime — nothing to arm; explicit trigger path
                // remains the recovery door.
            }
        }
    }

    /**
     * Parse the configured peer URL into a connection plan (M-8).
     *
     * Honors the configured scheme (the plaintext pair http/ws → plain ws,
     * anything else → TLS) and the configured port; the pre-M-8 code
     * hard-coded 'wss://' + bare host, so a peer URL like
     * `https://master.example:8443` silently dialed the wrong endpoint.
     *
     * TLS is expressed the way the vendored workerman v5.2.2 requires: it
     * has NO `Protocols\Wss` class, so a `wss://` URI throws at the
     * AsyncTcpConnection CONSTRUCTOR — the scheme is not a protocol, it is
     * a stream transport. The documented idiom (and the one phlix-server's
     * RelayConsumer already ships for its hub dial) is a `ws://` URI with
     * `$connection->transport = 'ssl'` set before connect(). The scheme
     * `ws` resolves the real client protocol (`Workerman\Protocols\Ws`),
     * the TLS handshake runs under the hood, and the WS upgrade then flows
     * through the encrypted stream — see {@see self::establishConnection()}.
     *
     * The ssl stream context states the verification posture EXPLICITLY:
     * `verify_peer`, `verify_peer_name` and `SNI_enabled` are true, and
     * `peer_name` names the configured host — because the URI scheme is
     * `ws://`, the certificate must still be checked against the real
     * master hostname, not whatever the raw TCP dial happened to target.
     * Strict verification is law here: there is deliberately NO hub-side
     * escape hatch (no verify_peer=false, no allow_self_signed toggle —
     * unlike phlix-server's documented relay mirror).
     *
     * Trust anchor: by default the context carries NO `cafile`, so the
     * wrapper falls back to the openssl.cafile / openssl.capath php.ini
     * entries and the system store. An operator whose master presents a
     * private-CA certificate sets `PHLIX_FEDERATION_CA_BUNDLE` to a PEM
     * bundle — that SELECTS a trust anchor, it never weakens
     * verification (a missing/unreadable bundle fails the dial LOUD at
     * plan time rather than silently degrading to the system store;
     * runtime `ini_set('openssl.cafile', ...)` is not a usable seam
     * because that entry is not user-modifiable at runtime).
     *
     * The port is only embedded when the peer URL carries one. A portless
     * `https://` master yields `ws://{host}` + transport `ssl`, and
     * `AsyncTcpConnection::connect()` resolves that pairing to :443
     * itself; portless plaintext keeps the :80 default — the same numbers
     * the old wss/ws URLs implied.
     *
     * Admission is TOTAL (SH-066, review hub__secnet #2): the configured
     * string is parsed, never embedded. The pre-fix fallback used the RAW
     * master_url as the host component whenever parse_url yielded no host,
     * which shipped strings like `evil.com/a?b=c#d` wholesale into the dial
     * URI. Now: every host must be a legal hostname or IP literal (bracketed
     * IPv6 included), ports must sit in 1..65535, and a bare host (no scheme
     * — parse_url leaves it in `path`) is admitted ONLY through the explicit
     * grammar lane. Anything else throws at plan build. The three dial escape
     * sites (boot {@see self::bootstrapFromWorker()}, the reconnect tick,
     * the push-channel command) all already catch Throwable and log — the
     * refusal is loud in the OPERATOR log and the link simply never dials a
     * malformed target. Optional containment: `PHLIX_FEDERATION_ALLOWED_HOSTS`
     * (comma-separated EXACT hosts) restricts dial-out egress once set; the
     * unset default stays open because private-IP LAN masters are legitimate
     * federation topology — the residual risk is the admin-trust class the
     * review named, bounded by the H-4/H-5 proof-of-key ceremony (session-
     * and nonce-bound signatures), NOT by any hard-coded reachability rule.
     *
     * The plaintext pair is no longer silent (S-tunnel-08, findings
     * phlix-hub-tunnel-042/-028). `HUB_FEDERATION_REQUIRE_TLS` — the SAME
     * operator mandate the :8805 listener honours (M22) — now also refuses a
     * plaintext leaf→master DIAL before the socket opens: one mandate moves
     * both ends of the link, never one alone. Without the mandate the default
     * stays warn-only (the proxy-terminated master is the documented common
     * shape): a rate-limited advisory rides the relay channel at most once
     * per {@see self::PLAINTEXT_DIAL_ADVISORY_WINDOW_SECONDS}, because the
     * reconnect ladder re-plans every 5..60s. The risk the advisory names is
     * the channel-binding gap {@see FederationHandshake}'s docblock records:
     * the H-4 canonical strings bind no TLS material, so an on-path adversary
     * on a plaintext link completes the ceremony for both ends.
     *
     * @param string $masterUrl Configured peer URL (e.g. https://host:port).
     * @param string $leafHubId This hub's own federation_hubs.id.
     *
     * @return array{uri: string, transport: string, socket_context: array<string, mixed>}
     *   uri: the ws:// dial URL (never wss:// — TLS rides on `transport`);
     *   transport: 'ssl' for TLS masters, '' for plaintext (property left
     *   at workerman's default);
     *   socket_context: ssl stream options for TLS, [] for plaintext.
     *
     * @throws RuntimeException when the configured URL is not admissible.
     */
    private function buildMasterDialPlan(string $masterUrl, string $leafHubId): array
    {
        $scheme = parse_url($masterUrl, PHP_URL_SCHEME);
        $scheme = is_string($scheme) ? strtolower($scheme) : '';

        $host = parse_url($masterUrl, PHP_URL_HOST);
        $masterHost = (is_string($host) && $host !== '')
            ? self::admitFederationHost($host, $masterUrl)
            : self::admitBareHostConfig($masterUrl);

        $port = parse_url($masterUrl, PHP_URL_PORT);
        if ($port === null) {
            $portSuffix = '';
        } else {
            // parse_url yields int|null on success and false on a failed
            // parse of the whole URL — both non-null junk shapes refuse.
            if (!is_int($port) || $port < 1 || $port > 65535) {
                throw self::refuseDial($masterUrl, 'carries a port outside 1..65535');
            }
            $portSuffix = ':' . $port;
        }

        self::admitEgress($masterHost);

        $uri = 'ws://' . $masterHost . $portSuffix
            . '/relay/federation/' . rawurlencode($leafHubId);

        if ($scheme === 'http' || $scheme === 'ws') {
            // S-tunnel-08 (finding phlix-hub-tunnel-042): the plaintext pair
            // used to return SILENTLY — an operator-written http:// (or a
            // peer row migrated down from https://) walked the leaf→master
            // link into cleartext with nothing said, while the inbound :8805
            // bind announces the same posture since M22. Now the posture is
            // decided explicitly. The mandate's throw rides the three dial
            // escape sites' existing Throwable catch — loud in the OPERATOR
            // log, ladder re-armed, cleartext never dialed.
            $posture = self::outboundDialPosture($scheme, self::requireTlsForDial());
            if ($posture === 'refused') {
                throw new RuntimeException(self::plaintextDialRefusal($masterUrl));
            }

            if ($posture === 'advisory') {
                self::advisoryPlaintextDial($masterUrl);
            }

            return ['uri' => $uri, 'transport' => '', 'socket_context' => []];
        }

        // https, a bare host (the legacy secure-by-default fallback), and
        // any scheme outside the plaintext http/ws pair — including an
        // operator-written `wss://` — all mean TLS: the exact mapping table
        // the old code sent to the nonexistent Wss protocol class.
        $ssl = [
            'verify_peer' => true,
            'verify_peer_name' => true,
            'SNI_enabled' => true,
            'peer_name' => $masterHost,
        ];

        $caBundle = getenv('PHLIX_FEDERATION_CA_BUNDLE');
        if (is_string($caBundle) && $caBundle !== '') {
            if (!is_file($caBundle) || !is_readable($caBundle)) {
                // Fail loud, never degrade: a configured bundle that cannot
                // be read must abort the dial, not quietly fall back to the
                // system store (which would either fail confusingly later or,
                // worse, succeed against a different trust root).
                throw new RuntimeException(
                    'FederationPeerManager: PHLIX_FEDERATION_CA_BUNDLE is set to "' . $caBundle
                    . '" but no readable file exists there — refusing to dial rather than'
                    . ' falling back to the system trust store.',
                );
            }
            $ssl['cafile'] = $caBundle;
        }

        return [
            'uri' => $uri,
            'transport' => 'ssl',
            'socket_context' => ['ssl' => $ssl],
        ];
    }

    /**
     * Advisory window for plaintext leaf→master dials (S-tunnel-08).
     *
     * The reconnect ladder re-plans every 5..60s; warning on every dial
     * would drown the relay log, so the advisory is said at most once per
     * window per process — loud enough to notice, not wallpaper.
     */
    public const int PLAINTEXT_DIAL_ADVISORY_WINDOW_SECONDS = 300;

    /**
     * When the last plaintext-dial advisory was emitted (null = never this
     * process). Static by design: the advisory is a per-process posture
     * statement, not per-manager-instance state — the three dial escape
     * sites may build plans through different paths, the window is one clock.
     *
     * @var float|null
     */
    private static ?float $lastPlaintextDialAdvisoryAt = null;

    /**
     * The dial-side TLS tri-state — pure machine function (S-tunnel-08).
     *
     * Mirrors {@see \Phlix\Hub\Relay\FederationWorker::tlsBootPosture()} for
     * the LEAF end of the same link. Exactly the plaintext pair answers for
     * anything but 'secure': it is the same condition buildMasterDialPlan
     * routes to its plaintext branch — the bare-host legacy fallback and
     * every other scheme mean TLS and stay secure regardless of the mandate.
     * 'secure' dials as planned; 'advisory' dials cleartext but says so
     * (rate-limited); 'refused' never dials at all.
     *
     * @param string $scheme     Lowercased configured scheme ('' = bare host).
     * @param bool   $requireTls HUB_FEDERATION_REQUIRE_TLS mandate posture.
     */
    public static function outboundDialPosture(string $scheme, bool $requireTls): string
    {
        if ($scheme !== 'http' && $scheme !== 'ws') {
            return 'secure';
        }

        return $requireTls ? 'refused' : 'advisory';
    }

    /**
     * The config-file half of the dial-side mandate, published by the boot seam
     * (S-tunnel-003 fix wave, review r1 [major]).
     *
     * This class has no config array: the three dial escape sites run in the
     * :8805 child (the S-tunnel-08 design), so the dial read the env and the env
     * ONLY. That made the security-default flip half-finished — an operator who
     * pinned `federation_require_tls => false` in their own `config/server.php`
     * with no env line got the listener warn-only and the dial ARMED, i.e. a
     * `ws://` peer that used to dial now threw. `Application::boot()` publishes
     * the RESOLVED value here in the master, pre-fork, and every child inherits
     * it across the fork.
     *
     * null = this process never booted a config (a unit test, or a dial ahead
     * of boot): {@see self::requireTlsForDial()} answers ARMED, so a missing
     * export fails closed instead of silently disarming the link.
     *
     * @var bool|null
     */
    private static ?bool $dialMandateFromConfig = null;

    /**
     * Resolve the federation mandate out of a parsed `config/server.php` array.
     *
     * THE single federation-file resolution: the :8805 listener seam
     * (HubServicesProvider::boot()) calls this, and {@see
     * self::publishDialMandateFromConfig()} publishes from it, so the two ends
     * of the link cannot resolve the same file differently a second time. Its
     * law is the seam's own — `(bool) ($appConfig['federation_require_tls'] ??
     * true)`: an absent key is the ARMED shipped default, and the (bool) cast
     * semantics are the original expression's (pinned by
     * FederationWorkerTlsPostureTest §8 and FederationDialConfigMandateTest §5).
     *
     * @param array<array-key, mixed> $serverConfig the parsed config as the
     *                                              container hands it over
     *                                              (key type not narrowed —
     *                                              only one literal key is read)
     */
    public static function federationMandateFromConfig(array $serverConfig): bool
    {
        /** @var mixed $mandate */
        $mandate = $serverConfig['federation_require_tls'] ?? true;

        return (bool) $mandate;
    }

    /**
     * Publish the config-resolved mandate to the dial mirror.
     *
     * Called once by {@see \Phlix\Hub\Application::boot()} in the master process
     * before any worker forks (beside the single BootPosture emission it shares
     * the one-voice law with), and inherited by every :8805 child across the
     * fork. An explicit `HUB_FEDERATION_REQUIRE_TLS` still outranks it at read
     * time: the env remains the both-ends knob the runbook's recipe writes.
     *
     * @param array<string, mixed> $serverConfig
     *
     * @return bool what was published — the listener seam resolves the same
     *              expression, so this is the both-ends posture in force
     */
    public static function publishDialMandateFromConfig(array $serverConfig): bool
    {
        $mandate = self::federationMandateFromConfig($serverConfig);
        self::$dialMandateFromConfig = $mandate;

        return $mandate;
    }

    /** What the boot seam published, or null when this process never booted one. */
    public static function dialMandateFromConfig(): ?bool
    {
        return self::$dialMandateFromConfig;
    }

    /**
     * @internal Test seam (S-tunnel-003 fix wave): forget a published config
     *             mandate so a dial pin can observe the never-booted shape on
     *             its own.
     */
    public static function resetDialMandateFromConfig(): void
    {
        self::$dialMandateFromConfig = null;
    }

    /**
     * Read the dial-side mandate (S-tunnel-08), three layers deep:
     *
     *   1. an explicit `HUB_FEDERATION_REQUIRE_TLS` (set, non-empty) — parsed
     *      with the EXACT truth table `config/server.php` uses for
     *      `federation_require_tls`;
     *   2. otherwise the config-file value the boot seam published
     *      ({@see self::publishDialMandateFromConfig()}) — the arm that makes a
     *      file-pinned `false` reach the leaf dial, which is what
     *      docs/operator-hardening.md §2.1 promises of an operator file;
     *   3. otherwise the ARMED shipped default (the S-tunnel-003 flip), which a
     *      process that never resolved a config array fails closed to.
     *
     * The SAME mandate governs both ends: setting it is a statement that
     * federation must ride TLS wherever this hub touches the link, and the flip
     * means the default statement is "TLS, unless the operator pins it false" —
     * by env OR by file. Layer 1 is still read directly via getenv, like every
     * other dial-side knob in this file (PHLIX_FEDERATION_CA_BUNDLE,
     * PHLIX_FEDERATION_ALLOWED_HOSTS): the dial plan runs on three call paths
     * that all lack a config array, which is exactly why layer 2 arrives as a
     * published value rather than as a lookup.
     */
    public static function requireTlsForDial(): bool
    {
        $value = getenv('HUB_FEDERATION_REQUIRE_TLS');
        if ($value !== false && $value !== '') {
            return filter_var($value, FILTER_VALIDATE_BOOLEAN);
        }

        return self::$dialMandateFromConfig ?? true;
    }

    /**
     * The cleartext-dial advisory (S-tunnel-08, finding
     * phlix-hub-tunnel-042's silent-downgrade half). Wording duty mirrors
     * the listener-side {@see \Phlix\Hub\Relay\FederationWorker::plaintextAdvisory()}:
     * name the posture, the risk, the topology where it is intended, and
     * every way out — in one line, embedded raw URL included like the
     * refuseDial idiom, because the operator has to know WHICH peer row.
     */
    public static function plaintextDialAdvisory(string $masterUrl): string
    {
        return 'SECURITY — federation leaf→master dial of "' . $masterUrl . '" is PLAINTEXT ws:// '
            . '(the configured scheme is http/ws — no TLS transport). The H-4 ceremony completes over '
            . 'it, but nothing in its canonical strings binds the TLS channel: an on-path adversary on '
            . 'this link can complete the handshake for both hubs and read/mutate every federation '
            . 'payload afterwards. Intended when the master is proxy-fronted with TLS terminated '
            . 'upstream (the managed-install shape); otherwise point the peer URL at https:// (native '
            . 'TLS dial, strict verification is law). HUB_FEDERATION_REQUIRE_TLS=1 turns this advisory '
            . 'into a fail-closed refusal on BOTH ends of the link — this dial included.';
    }

    /**
     * The fail-closed cleartext-dial refusal (S-tunnel-08, finding
     * phlix-hub-tunnel-042's mandate half — the leaf-dial mirror of
     * {@see \Phlix\Hub\Relay\FederationWorker::plaintextRefusal()}). Thrown
     * from buildMasterDialPlan, so it rides the boot log and every reconnect
     * tick's Throwable catch: the consequence is stated where operators read.
     */
    public static function plaintextDialRefusal(string $masterUrl): string
    {
        return 'Refusing to dial federation master "' . $masterUrl . '" as PLAINTEXT ws:// because '
            . 'HUB_FEDERATION_REQUIRE_TLS is enabled (the shipped default since S-tunnel-003) — the '
            . 'mandate the :8805 listener already honours '
            . 'now covers the leaf side too (one mandate, both ends of the link). Federation outbound '
            . 'is NOT started for this peer; the backoff chain re-arms. Point the peer URL at https:// '
            . '(native TLS, strict verification) or — only if this master is proxy-fronted with TLS '
            . 'terminated upstream, which this dial cannot verify from inside — pin '
            . 'HUB_FEDERATION_REQUIRE_TLS=0 to return to warn-only behaviour (the opt-out says so on '
            . 'the dated TLS-MANDATE-OPT-OUT line).';
    }

    /**
     * Emit the plaintext-dial advisory at most once per window (S-tunnel-08).
     *
     * The window clock is MonotonicClock::now(), not wall time (S-tunnel-004,
     * finding hub-tunnel-004): an NTP step BACKWARD stalled the advisory
     * (the stored anchor would sit ahead of every later read, silencing the
     * warning indefinitely), a step FORWARD burst it — the same defect class
     * already cured for the byte buckets at TokenBucket.php:29-35. Epoch-domain
     * like the old read, so values written into the marker stay comparable.
     */
    private static function advisoryPlaintextDial(string $masterUrl): void
    {
        $now = MonotonicClock::now();
        if (
            self::$lastPlaintextDialAdvisoryAt !== null
            && $now - self::$lastPlaintextDialAdvisoryAt < self::PLAINTEXT_DIAL_ADVISORY_WINDOW_SECONDS
        ) {
            return;
        }

        self::$lastPlaintextDialAdvisoryAt = $now;
        LoggerFactory::get(LogChannels::RELAY)->warning(self::plaintextDialAdvisory($masterUrl));
    }

    /**
     * @internal Test seam (S-tunnel-08): forget the last advisory moment so
     * the once-per-window law is observable per test without waiting 300s
     * between plaintext dials.
     */
    public static function resetPlaintextDialAdvisory(): void
    {
        self::$lastPlaintextDialAdvisoryAt = null;
    }

    /**
     * Parse, don't validate (SH-066): the scheme-less config shape
     * (`master.example.com`, `master.lan:8805` — parse_url leaves these in
     * `path`, yielding no host component) is admitted ONLY as a plain host.
     * Any other structured component (user, pass, query, fragment) or a
     * path that is not a legal host grammar refuses the whole config — the
     * pre-fix fallback would instead have embedded it into the dial URI.
     *
     * @throws RuntimeException when the configured string is not a bare host.
     */
    private static function admitBareHostConfig(string $masterUrl): string
    {
        $path = parse_url($masterUrl, PHP_URL_PATH);

        if (
            !is_string($path) || $path === ''
            || parse_url($masterUrl, PHP_URL_QUERY) !== null
            || parse_url($masterUrl, PHP_URL_FRAGMENT) !== null
            || parse_url($masterUrl, PHP_URL_USER) !== null
            || parse_url($masterUrl, PHP_URL_PASS) !== null
        ) {
            throw self::refuseDial($masterUrl, 'yields no parseable host');
        }

        return self::admitFederationHost($path, $masterUrl);
    }

    /**
     * Host grammar admission (SH-066): bracketed IPv6 literal, bare IPv4/IPv6
     * (as `parse_url` yields for `http://10.0.0.5/`), or a legal hostname.
     * This is URI-grammar integrity — it says NOTHING about reachability:
     * private-IP masters are legitimate LAN federation, and the wire's trust
     * model (H-4/H-5 mutual proof-of-key) is unchanged by this gate.
     *
     * @throws RuntimeException when the candidate is not a valid host token.
     */
    private static function admitFederationHost(string $candidate, string $masterUrl): string
    {
        if (str_starts_with($candidate, '[') && str_ends_with($candidate, ']')) {
            if (filter_var(substr($candidate, 1, -1), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
                throw self::refuseDial($masterUrl, 'carries a bracketed host that is not a valid IPv6 literal');
            }

            return $candidate;
        }

        if (filter_var($candidate, FILTER_VALIDATE_IP) !== false) {
            return $candidate;
        }

        if (filter_var($candidate, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false) {
            return $candidate;
        }

        throw self::refuseDial($masterUrl, 'carries a host that is neither a valid hostname nor an IP literal');
    }

    /**
     * Optional egress containment (SH-066): when PHLIX_FEDERATION_ALLOWED_HOSTS
     * is set to a non-blank value, the dial may only go to one of its
     * comma-separated EXACT hosts (case-insensitive; IPv6 entries may omit
     * the brackets). Unset/blank restricts nothing — the pre-allowlist
     * posture, kept as the default because every private-IP LAN master that
     * federates today would otherwise strand on a surprise env requirement.
     * This is an operator containment hatch, not a security boundary: the
     * admission guarantees of the dial are the grammar gate + the ceremony.
     *
     * @throws RuntimeException when the admitted host is outside the allowlist.
     */
    private static function admitEgress(string $masterHost): void
    {
        $allowlist = getenv('PHLIX_FEDERATION_ALLOWED_HOSTS');
        if (!is_string($allowlist) || trim($allowlist) === '') {
            return;
        }

        // Case-insensitivity rides strcasecmp itself: a pre-lowercased
        // needle/entry pair plus === re-triggers psalm's lowercase-string
        // containment check for no semantic gain.
        $needleBare = trim($masterHost, '[]');

        foreach (explode(',', $allowlist) as $entry) {
            $entry = trim($entry);
            if ($entry === '') {
                continue;
            }

            if (strcasecmp($masterHost, $entry) === 0 || strcasecmp($needleBare, trim($entry, '[]')) === 0) {
                return;
            }
        }

        throw new RuntimeException(
            'FederationPeerManager: refusing to dial host "' . $masterHost
            . '" — it is not on the PHLIX_FEDERATION_ALLOWED_HOSTS egress allowlist.',
        );
    }

    /**
     * The one refusal shape for unparseable peer configs. Embeds the raw
     * configured URL by design: it reaches the operator log at every dial
     * escape site, and a config refusal that names its own input is the only
     * form an operator can act on.
     */
    private static function refuseDial(string $masterUrl, string $why): RuntimeException
    {
        return new RuntimeException(
            'FederationPeerManager: refusing to dial — the configured master URL "'
            . $masterUrl . '" ' . $why . '.',
        );
    }

    /**
     * Actively disconnect from the master hub and cancel timers.
     *
     * Deliberate: the flag is set BEFORE the close so the connection's own
     * onClose callback cannot schedule a reconnect, and any already-armed
     * reconnect timer is deleted rather than left to fire (M-7).
     *
     * OWNER-ONLY (review hub__asphp): from a non-owner this was theater — it
     * flipped flags on a private instance that had never held the worker's
     * socket, so the real link AND its ladder kept running while the HTTP
     * response reported success. The refusal is total: a non-owner may not
     * even set intentionalDisconnect, or it would poison its own harmless
     * instance state against a future legitimate claim.
     *
     * @return void
     */
    public function disconnectFromMaster(): void
    {
        if (!$this->leafLinkOwned) {
            $this->refuseUnownedLeafAction('disconnectFromMaster()');

            return;
        }

        $this->intentionalDisconnect = true;
        $this->cancelHeartbeatTimer();
        $this->cancelAckTimeoutTimer();

        if ($this->reconnectTimerId !== null) {
            try {
                Timer::del($this->reconnectTimerId);
            } catch (Throwable) {
                // Already fired or invalid.
            }
            $this->reconnectTimerId = null;
        }

        if ($this->masterConnection !== null) {
            try {
                $this->masterConnection->close();
            } catch (Throwable) {
                // Ignore close errors
            }
            $this->masterConnection = null;
        }

        $this->sessionId = null;
        $this->masterPeerId = '';
        $this->channelVerified = false;
        $this->reconnectScheduled = false;
        $this->reconnectHoldAnnounced = false;
        $this->reconnectDelaySeconds = 5;

        // S-tunnel-046: a deliberate drop abandons the dial cycle too — the
        // watchdog must not fire on a torn-down leg, and the leg list must
        // not survive into the next explicit connect. The cursor resets as
        // well: an operator re-connect is a fresh statement that the target
        // deserves first-answer priority again.
        $this->cancelDialConnectTimer();
        $this->dialLegs             = [];
        $this->dialLegIndex         = 0;
        $this->dialFamilyOffset     = 0;
        $this->dialHandshakeStarted = false;
    }

    /**
     * Push an outgoing library share offer to the master hub.
     *
     * Review hub__asphp (Critical): the old shape was `void` with a SILENT
     * `masterConnection === null` return — an HTTP caller could not tell a
     * delivered offer from one that never existed, and in production it was
     * ALWAYS the latter, because this instance lived in a different process
     * from the link. Now: owner law, H-4 verified law (a half-handshake link
     * gets loud refusals, not claims the master must drop), every refusal
     * counted + logged, and the send verdict returned for the dispatcher that
     * owes an explicit `delivered` reply.
     *
     * @param string $shareId    Share UUID.
     * @param string $libraryId   Library UUID.
     * @param string $libraryName Library name.
     * @param string $permission Permission level ('read'|'readwrite').
     *
     * @return bool true only when the live verified link took the frame.
     */
    public function pushLibraryShare(
        string $shareId,
        string $libraryId,
        string $libraryName,
        string $permission,
    ): bool {
        $connection = $this->pushableLink('library_share_offer', $shareId);
        if ($connection === null) {
            return false;
        }

        // M-5: every offer carries `peer_id` = THIS hub's own
        // federation_hubs.id (the originating identity). The master rewrites
        // it to its local peer-row FK before persisting; a local row id from
        // this database would be meaningless — and FK-dangerous — over there.
        $hubConfig = $this->hubRepo->getHubConfig();
        /** @var string $originHubId */
        $originHubId = is_array($hubConfig) && is_string($hubConfig['id'] ?? null)
            ? $hubConfig['id']
            : '';
        if ($originHubId === '') {
            $this->refuseOutboundPush('library_share_offer', $shareId, 'this hub has no configured id');

            return false;
        }

        $payload = json_encode([
            'shares' => [
                [
                    'id' => $shareId,
                    'peer_id' => $originHubId,
                    'library_id' => $libraryId,
                    'library_name' => $libraryName,
                    'permission' => $permission,
                    'status' => 'active',
                ],
            ],
        ], JSON_THROW_ON_ERROR);

        $frame = $this->encoder->encodeFederation(RelayFrameType::DATA, 0, $payload);

        return $this->trackAndRecordOutbound($connection->send($frame), $frame, 'library_share_offer');
    }

    /**
     * Push a library share revocation to the master hub if connected.
     *
     * Same loud/measured law as {@see self::pushLibraryShare()} (review
     * hub__asphp).
     *
     * @param string $shareId Share UUID being revoked.
     *
     * @return bool true only when the live verified link took the frame.
     */
    public function pushLibraryShareRevoked(string $shareId): bool
    {
        $connection = $this->pushableLink('library_share_revoked', $shareId);
        if ($connection === null) {
            return false;
        }

        $payload = json_encode([
            'share_id' => $shareId,
        ], JSON_THROW_ON_ERROR);

        $frame = $this->encoder->encodeFederation(RelayFrameType::DATA, 0, $payload);

        return $this->trackAndRecordOutbound($connection->send($frame), $frame, 'library_share_revoked');
    }

    /**
     * Re-push every ACTIVE outgoing share to the master right after the H-4
     * ceremony verified this link (mirrors the master-side
     * {@see FederationFrameHandler::pushLibrarySharesToLeaf()} replay, which
     * the same review cites as the precedent this side lacked).
     *
     * Review hub__asphp: leaf→master share pushes created during a link gap
     * used to evaporate — the silent no-op — and the master never learned of
     * them until the operator re-saved. With the replay, a share created while
     * the link was down (or refused because it was) converges at the next
     * successful hello; the master's handleIncomingOffer is an
     * INSERT..ON DUPLICATE KEY UPDATE on the same (id, peer) row, so replaying
     * what already arrived is idempotent BY DESIGN.
     *
     * Fail-soft by law: this runs INSIDE the ack handler on the resident
     * worker's hot path — a repository or encode throw may never take the
     * freshly verified link down (the heartbeat and the frame gates are the
     * link's actual job). One loud line and a counted skip is the ceiling.
     *
     * @param array<array-key, mixed> $hubConfig this hub's own config row
     */
    private function replayActiveOutgoingShares(array $hubConfig): void
    {
        $connection = $this->masterConnection;
        if ($connection === null || !$this->channelVerified || $this->masterPeerId === '') {
            return;
        }

        try {
            $activeShares = $this->libraryShares->getActiveOutgoingSharesForPeer($this->masterPeerId);
            if ($activeShares === []) {
                return;
            }

            /** @var string $originHubId */
            $originHubId = is_string($hubConfig['id'] ?? null) ? $hubConfig['id'] : '';
            if ($originHubId === '') {
                $this->refuseOutboundPush('library_share_replay', '', 'this hub has no configured id');

                return;
            }

            $shares = [];
            foreach ($activeShares as $share) {
                /** @var array<string, mixed> $share */
                $shareId = self::shareColumn($share, 'id');
                $libraryId = self::shareColumn($share, 'library_id');
                if ($shareId === '' || $libraryId === '') {
                    // Corrupt row: skipping it loudly beats poisoning the
                    // one batched frame the healthy shares ride.
                    $this->refuseOutboundPush(
                        'library_share_replay',
                        $shareId,
                        'stored row is missing id or library_id',
                    );

                    continue;
                }

                $status = self::shareColumn($share, 'status');
                $shares[] = [
                    'id' => $shareId,
                    // Wire identity: the ORIGINATING hub's own id (M-5).
                    'peer_id' => $originHubId,
                    'library_id' => $libraryId,
                    'library_name' => self::shareColumn($share, 'library_name'),
                    'permission' => self::shareColumn($share, 'permission'),
                    'status' => $status !== '' ? $status : 'active',
                ];
            }

            if ($shares === []) {
                return;
            }

            // hub-tunnel-010 producer law: chunk the replay at the sink's
            // entry cap (the same constant the master pusher chunks at), so
            // a legitimate share set larger than one frame still converges
            // and only oversized/hostile frames ever meet the sink drop.
            foreach (array_chunk($shares, FederationFrameHandler::MAX_SHARE_ENTRIES_PER_DATA_FRAME) as $chunk) {
                /** @var list<array<string, mixed>> $chunk */
                $payload = json_encode(['shares' => $chunk], JSON_THROW_ON_ERROR);
                $frame = $this->encoder->encodeFederation(RelayFrameType::DATA, 0, $payload);
                $this->trackAndRecordOutbound($connection->send($frame), $frame, 'library_share_replay');
            }
        } catch (Throwable $e) {
            // Fail-soft law above: the link stays up; the loss is loud.
            $this->refuseOutboundPush('library_share_replay', '', 'replay threw: ' . $e->getMessage());
        }
    }

    /**
     * A share row column as the string the wire needs, '' when the driver
     * handed back anything else (defensive read, mirrors the controller's
     * coercion idiom).
     *
     * @param array<string, mixed> $row
     */
    private static function shareColumn(array $row, string $key): string
    {
        /** @var mixed $value */
        $value = $row[$key] ?? null;

        return is_string($value) ? $value : '';
    }

    /**
     * Check whether we are currently connected to the master hub.
     *
     * @return bool
     */
    public function isConnected(): bool
    {
        return $this->masterConnection !== null;
    }

    /**
     * Live leaf socket OR an armed re-dial — the measured state a leaf
     * connect/disconnect command answers with (review hub__asphp): a connect
     * that only armed the ladder (dial refused while disabled parks it) is
     * honestly "armed", and a disconnect that leaves neither is "down". NOT a
     * hope-flag: every branch of connectToMaster()/disconnectFromMaster()
     * leaves this reading the truth of what THIS owner's instance now does.
     */
    public function linkLiveOrArmed(): bool
    {
        return $this->masterConnection !== null || $this->reconnectScheduled;
    }

    /**
     * Total leaf lifecycle/push calls refused for lacking ownership
     * (diagnostics; review hub__asphp).
     */
    public function getRefusedUnownedCalls(): int
    {
        return $this->refusedUnownedCalls;
    }

    /**
     * S-tunnel-046: number of address-family rotations performed by this
     * process's dial cycles (diagnostics — a chronically rising count names
     * a first getaddrinfo answer that is dead).
     */
    public function getDialFamilyRotations(): int
    {
        return $this->dialFamilyRotations;
    }

    /**
     * Total outbound leaf pushes refused without a live verified link
     * (diagnostics; review hub__asphp).
     */
    public function getRefusedOutboundPushes(): int
    {
        return $this->refusedOutboundPushes;
    }

    /**
     * Get the current session ID (null when not connected).
     *
     * @return string|null
     */
    public function getSessionId(): ?string
    {
        return $this->sessionId;
    }

    /**
     * Install the shared :8805 frame-budget limiter for the leaf leg.
     *
     * Called once from {@see \Phlix\Hub\Relay\FederationWorker::onWorkerStart()}
     * with the SAME container instance the master-side listener hits — this
     * manager has no container of its own (construction law: nine value
     * collaborators, no service locator), so the wiring crosses at the single
     * process that owns both roles. Passing null is legal and means
     * "unlimited" (fail-open family law).
     */
    public function setReceiveFrameLimiter(?RateLimiterInterface $limiter): void
    {
        $this->receiveFrameLimiter = $limiter;
    }

    /**
     * M-HUB-14 (review hub__exploiter M3, leaf role): budget ONE inbound
     * frame from the master link, charged by the guarded seam only for a
     * PROTOCOL-SHAPED frame (R2 cure: the seam's shape gate runs first, so
     * malformed junk is dropped free and never reaches this budget).
     *
     * Returns true when the frame may proceed. When the shared per-peer
     * budget is exhausted: one warning (carrying the frame's byte size for
     * the flood forensics the master side cannot see from its own bucket)
     * and the link is dropped — the plain-close {@see
     * self::failHelloTimeout()} idiom, not a 1013 reject envelope: 1013 is
     * the INBOUND-server refusal shape on :8805; on the outbound leg the
     * honest refusal is drop-and-backoff, and the drop itself arms the
     * capped ladder (R2 revision: the identity-guarded close arm refuses
     * this slot-first teardown, so the explicit {@see
     * self::scheduleReconnect()} below replaced the historical
     * destroy()-side-effect re-arm; the 60 s cap re-dials precisely when
     * the window rolls over). Self-healing by construction; the budget can
     * never strand the link permanently.
     *
     * Vacuity arms pinned deliberately: null limiter (fail-open) or an
     * empty {@see self::$masterPeerId} (no identity to key — belt for
     * hand-built/ceremony-pre states where the guard cannot run meaningfully)
     * both pass frames through unlimited. A limiter whose hit() THROWS is
     * contained the same way — one named error line, the frame proceeds
     * unlimited (R3 survivor sweep, review hub__asphp F-R3-1: DbRateLimiter
     *::hit issues uncaught queries, so the dead-pool shape was the venue's
     * last escape leg into the count=1 worker).
     *
     * @internal Visible for tests (mirrors {@see self::failHelloTimeout()}'s
     *           law); not part of the dial API — production calls come only
     *           from the onMessage closure installed in
     *           {@see self::establishConnection()}.
     */
    public function guardIncomingFrame(string $data): bool
    {
        $limiter = $this->receiveFrameLimiter;
        if ($limiter === null || $this->masterPeerId === '') {
            return true;
        }

        // The catch arm below RETURNS, so past this block $state is
        // definitely the limiter's RateLimitState (flow-proven).
        try {
            $state = $limiter->hit('federation_frame:' . $this->masterPeerId);
        } catch (Throwable $e) {
            // R3 survivor sweep (review hub__asphp F-R3-1): the third
            // limiter leg of the :8805 venue and the last bare one.
            // DbRateLimiter::hit issues uncaught queries — a dead pool is
            // the ordinary production shape — and this guard runs from a
            // deliberately bare onMessage closure: the throw would reach
            // Workerman's funnel and stopAll(250) the count=1 resident
            // worker, taking every other live link with it. Contain it:
            // ONE named line, treat as unlimited, frame proceeds, link
            // untouched — fully symmetric with the master-side frame gate
            // (FederationWorker::onMessage).
            LoggerFactory::get(LogChannels::RELAY)->error(
                'FederationPeerManager: frame limiter threw — failing open (unlimited)',
                [
                    'master_peer_id' => $this->masterPeerId,
                    'error'          => $e->getMessage(),
                ],
            );

            return true;
        }

        if (!$state->limited) {
            return true;
        }

        LoggerFactory::get(LogChannels::RELAY)->warning(
            'FederationPeerManager: inbound master frame budget exceeded — dropping link for backoff',
            [
                'master_peer_id' => $this->masterPeerId,
                'frame_bytes'    => strlen($data),
                'reset_at'       => $state->resetAt,
            ],
        );

        $conn = $this->masterConnection;
        $this->masterConnection = null;
        try {
            $conn?->close();
        } catch (Throwable $e) {
            // Same belt as failHelloTimeout(): a throw while tearing down a
            // dying socket must not escape the frame callback — the ladder
            // is armed by the block right below, whatever the close did.
            LoggerFactory::get(LogChannels::RELAY)->error(
                'FederationPeerManager: frame-budget link teardown failed',
                ['error' => $e->getMessage()],
            );
        }

        if ($conn !== null) {
            // Self-heal law, R2 revision (review hub__asphp): the drop arms
            // its OWN ladder. The historical re-arm rode the unguarded
            // onClose side-effect; the identity-guarded arms now REFUSE a
            // teardown whose slot was already cleared (this one), so the
            // explicit call replaces the side-effect — reconnectScheduled
            // keeps the whole thing single-shot either way. A null slot was
            // never a socket: no ladder, no side effects (pinned).
            $this->scheduleReconnect();
        }

        return false;
    }

    /**
     * Establish a new WebSocket connection to the master hub.
     *
     * The single AsyncTcpConnection construction site for master dials.
     * TLS rides the workerman idiom parsed upstream in
     * {@see self::buildMasterDialPlan()}: a `ws://` URI (so the real
     * `Workerman\Protocols\Ws` client protocol resolves — there is no
     * `Protocols\Wss` in the vendored version and constructing one is the
     * RuntimeException this seam exists to prevent) plus `transport = 'ssl'`
     * and the strict ssl stream context set BEFORE connect(), so the TCP
     * dial, the TLS handshake (SNI + peer_name from the plan) and the WS
     * upgrade all inherit the same identity.
     *
     * Before any construction, a TLS plan in a process without php-openssl
     * is refused LOUD — one named error line plus a backoff re-arm, never a
     * throw and never the opaque stream error it replaces (owner spec
     * 2026-10-06). Plaintext plans never consult the extension.
     *
     * @param array{uri: string, transport: string, socket_context: array<string, mixed>} $dialPlan
     *        Connection plan from {@see self::buildMasterDialPlan()} (or, on a
     *        S-tunnel-046 rotation re-entry, the NEXT LEG of the live cycle).
     * @param array<string, mixed> $hubConfig This hub's configuration row.
     * @param bool $rotationReentry Internal S-tunnel-046 flag: attemptFamilyRotation()
     *        re-enters this method with the next leg and MUST NOT rebuild the
     *        cycle's leg list (that would reset the rotation).
     *
     * @return void
     */
    private function establishConnection(array $dialPlan, array $hubConfig, bool $rotationReentry = false): void
    {
        // Prevent multiple simultaneous connection attempts
        if ($this->masterConnection !== null) {
            return;
        }

        // Law 8 (class header): a new generation starts clean — the stream-side
        // twin of the channelVerified reset in sendHubHello(). The manager is a
        // process-lifetime singleton and the FrameDecoder accumulates partial
        // frames, so a link that tore mid-frame left its residue in the shared
        // buffer: the fresh, authenticated connection then spliced stale bytes
        // into its first frames (garbage DATA delivered, real frames
        // swallowed) until an overflow/invalid-type decode cleared the buffer
        // by accident. Resetting HERE covers every teardown path — including
        // closeLinkAndReschedule(), whose comment records that onClose may not
        // have fired — and precedes the first byte the new socket can deliver.
        $this->decoder->reset();

        if ($dialPlan['transport'] === 'ssl' && !$this->tlsExtensionAvailable()) {
            // Owner 2026-10-06 spec: fail LOUD at dial time, not later as an
            // opaque stream error. Log + early return — deliberately NOT a
            // throw — and re-arm the backoff so the chain stays alive exactly
            // like every other dial failure; the link recovers after the
            // operator enables php-openssl and restarts, no explicit trigger.
            LoggerFactory::get(LogChannels::RELAY)->error(
                'FederationPeerManager: refusing TLS dial — the openssl PHP extension is not '
                . 'loaded, so no TLS master can be reached; enable php-openssl to dial this peer',
            );
            $this->scheduleReconnect();

            return;
        }

        // S-tunnel-046 (finding hub-tunnel-031): expand the mandate-built plan
        // into its pinned-address legs BEFORE any socket exists. With no
        // resolver wired (every pre-cure site) this is exactly one leg
        // carrying the plan verbatim — the historical first-answer-only dial.
        // A rotation re-entry keeps the live cycle's leg list (rebuilding it
        // would reset the rotation). The TLS posture — transport and the
        // whole ssl stream context, `peer_name` included — rides EVERY leg
        // untouched: a family fallback may change which address the TCP dial
        // targets, never whether the link is encrypted (tunnel-003 law: a
        // mandated-TLS dial must not be downgraded by address rotation).
        if (!$rotationReentry) {
            $this->dialLegs     = $this->buildDialLegs($dialPlan);
            $this->dialLegIndex = 0;
        }
        $this->dialHubConfig = $hubConfig;

        /** @var array{uri: string, transport: string, socket_context: array<string, mixed>} $dialPlan */
        $dialPlan = $this->dialLegs[$this->dialLegIndex];

        $this->dialHandshakeStarted = false;

        // S-tunnel-046: build the leg on a LOCAL handle as well as the slot.
        // The slot is published immediately (every identity guard compares
        // against $this->masterConnection, so the live socket must own it the
        // moment its first callback can fire); the LOCAL stays non-null for
        // the post-arm sites below — the watchdog/teardown closures null the
        // property, which would otherwise widen it at connect()/ack-arming.
        $connection = new AsyncTcpConnection($dialPlan['uri'], $dialPlan['socket_context']);
        $this->masterConnection = $connection;

        // M-B (review hub__asphp): pin the BINARY opcode (0x82) on the leaf
        // dial immediately at the SOLE construction site (the same law the
        // dial-construction tripwire enforces). The vendored Ws encoder
        // defaults every send to the TEXT opcode and DATA payloads routinely
        // carry bytes that are not valid UTF-8 — a strict RFC 6455 peer
        // fails such links. The client handshake itself is sent RAW (bypasses
        // the encoder), and the vendor only `??=`-defaults the type after
        // handshake completion, so a pre-set pin governs every later send.
        // Magic vendor @property (see FederationRelayController) — Psalm
        // does not resolve it on this pinned workerman.
        /** @psalm-suppress UndefinedPropertyAssignment */
        $this->masterConnection->websocketType = Ws::BINARY_TYPE_ARRAYBUFFER;

        if ($dialPlan['transport'] !== '') {
            // Must precede connect(): connect() reads the transport to pick
            // the default port (ssl → 443) and checkConnection() runs the
            // TLS handshake off it before any WS bytes flow.
            $this->masterConnection->transport = $dialPlan['transport'];
        }

        $hubConfigFinal = $hubConfig;
        $self = $this;

        // On successful connect — send `hub_hello`, under the S312 barrier:
        // the hello encode/read runs on the resident loop; an escape takes
        // the count=1 worker down, so a failure is contained into the
        // identity-safe link teardown and the capped ladder re-runs the
        // ceremony from scratch.
        $this->masterConnection->onConnect = static function (
            /** @scrutinizer ignore-unused */ AsyncTcpConnection $conn
        ) use (
            $hubConfigFinal,
            $self
        ): void {
            // S-tunnel-046: the leg CONNECTED — the black-hole window for
            // this address is over, and the rotation gate closes (a link
            // that came up and later dies belongs to the backoff ladder,
            // not to the family fallback).
            $self->markDialLegConnected();
            try {
                $self->sendHubHello($hubConfigFinal);
            } catch (Throwable $e) {
                $self->containLeafCallback($e, 'hello send');
            }
        };

        // On message — route through the guarded seam: shape gate first
        // (malformed drops are FREE — R2 cure), then the per-peer budget,
        // then parse/dispatch under the S312 barrier. The seam is the law's
        // seat; the closure must stay a bare call to it.
        $this->masterConnection->onMessage = function (
            /** @scrutinizer ignore-unused */ AsyncTcpConnection $conn,
            string $data
        ): void {
            $this->handleInboundLeafFrame($data);
        };

        // On close — route through the identity-guarded handler (review
        // hub__asphp R2 Major): a stale event from a superseded socket is
        // refused THERE, because scheduleReconnect() closes whatever
        // occupies the slot — honoring a dead connection's event would
        // tear down the live successor link.
        $this->masterConnection->onClose = function (AsyncTcpConnection $conn): void {
            $this->handleLeafClose($conn);
        };

        // On error — the same identity law as the close arm (R2 Major twin)
        $this->masterConnection->onError = function (
            AsyncTcpConnection $conn,
            int $code,
            string $reason
        ): void {
            $this->handleLeafError($conn, $code, $reason);
        };

        // S-tunnel-046: the black-hole watchdog for THIS leg. A refused
        // address reports through onError faster than this fires; the
        // SYN-dropped shape (a dead IPv6 route) never reports at all, and
        // without this timer the cycle would sit on leg 0 forever. One-shot,
        // cancelled by markDialLegConnected(). Outside a Workerman timer
        // runtime Timer::add throws — swallowed exactly like every other
        // optional arming site here, so a plain CLI/unit dial keeps its
        // historical shape (no watchdog, no rotation on a silent hang; an
        // explicit connect failure still rotates when a resolver is wired).
        try {
            $selfRef = $this;
            $this->dialConnectTimerId = Timer::add(
                self::DIAL_CONNECT_TIMEOUT_SECONDS,
                static function () use ($selfRef, $connection): void {
                    $selfRef->clearDialConnectTimerId();
                    try {
                        $selfRef->handleDialConnectTimeout($connection);
                    } catch (Throwable $e) {
                        $selfRef->containLeafCallback($e, 'dial-watchdog tick');
                    }
                },
                [],
                false,
            );
        } catch (Throwable) {
            $this->dialConnectTimerId = null;
        }

        try {
            $connection->connect();
        } catch (Throwable $e) {
            $logger = LoggerFactory::get(LogChannels::RELAY);
            $logger->error('FederationPeerManager: failed to connect', [
                'error' => $e->getMessage(),
            ]);
            $this->cancelDialConnectTimer();
            $this->masterConnection = null;
            // S-tunnel-046: a synchronous connect throw is a CONNECT-stage
            // failure of the current leg — try the next family before the
            // ladder takes it.
            if ($this->attemptFamilyRotation('connect threw: ' . $e->getMessage())) {
                return;
            }

            $this->scheduleReconnect();
            return;
        }

        // M-6: TCP up ≠ handshake done. If no `hub_hello_ack` lands within the
        // timeout the link is a zombie (isConnected() true, session absent,
        // master already moved on) — drop it so onClose re-runs the handshake.
        $connForTimeout = $connection;
        $selfRef = $this;
        $this->ackTimeoutTimerId = Timer::add(
            self::HELLO_ACK_TIMEOUT_SECONDS,
            static function () use ($selfRef, $connForTimeout): void {
                $selfRef->clearAckTimeoutTimerId();
                // S312: the tick rides the resident loop; a throw out of the
                // zombie-trip path would kill the count=1 process.
                try {
                    $selfRef->failHelloTimeout($connForTimeout);
                } catch (Throwable $e) {
                    $selfRef->containLeafCallback($e, 'hello-ack timeout tick');
                }
            },
            [],
            false,
        );
    }

    /**
     * `hub_hello_ack` timeout fired: log and close the half-open connection.
     *
     * @param AsyncTcpConnection $conn Connection that failed to complete the handshake.
     *
     * @internal Visible for tests; not part of the public dial API.
     */
    public function failHelloTimeout(AsyncTcpConnection $conn): void
    {
        if ($this->sessionId !== null || $this->masterConnection !== $conn) {
            return; // Handshake completed (or connection already replaced).
        }

        LoggerFactory::get(LogChannels::RELAY)->warning(
            'FederationPeerManager: HELLO_ACK timeout — dropping half-open connection',
            ['timeout_seconds' => self::HELLO_ACK_TIMEOUT_SECONDS],
        );

        try {
            $conn->close();
        } catch (Throwable) {
            $this->masterConnection = null;
            $this->scheduleReconnect();
        }
    }

    /**
     * Clear the ack-timeout timer id slot once the one-shot fires.
     *
     * @internal
     */
    public function clearAckTimeoutTimerId(): void
    {
        $this->ackTimeoutTimerId = null;
    }

    /**
     * S-tunnel-046: mark the current leg CONNECTED (its onConnect fired).
     *
     * Closes the rotation gate for this cycle — from here any failure is a
     * live-link failure owned by the backoff ladder, never a family problem
     * — and cancels the leg's black-hole watchdog.
     *
     * @internal Public for the dial harness; not part of the dial API.
     */
    public function markDialLegConnected(): void
    {
        $this->dialHandshakeStarted = true;
        $this->cancelDialConnectTimer();
    }

    /**
     * S-tunnel-046: the current leg's black-hole watchdog tripped.
     *
     * A pinned address that neither connected nor refused within
     * {@see self::DIAL_CONNECT_TIMEOUT_SECONDS} (the SYN-dropped shape) is
     * declared dead so the cycle can rotate. Stale events (a superseded
     * leg) and post-connect legs are refused exactly like the vendor-event
     * arms: the ladder, not the fallback, owns those.
     *
     * @internal Public for the dial harness; not part of the dial API.
     */
    public function handleDialConnectTimeout(AsyncTcpConnection $conn): void
    {
        if ($conn !== $this->masterConnection || $this->dialHandshakeStarted) {
            return;
        }

        LoggerFactory::get(LogChannels::RELAY)->warning(
            'FederationPeerManager: dial leg black-holed — no connect within '
            . number_format(self::DIAL_CONNECT_TIMEOUT_SECONDS, 1) . 's',
            ['leg' => $this->dialLegIndex + 1, 'total_legs' => count($this->dialLegs)],
        );

        // Drop the slot BEFORE the close so the old socket's own onClose is
        // stale-refused by the identity guard instead of double-rotating.
        $this->masterConnection = null;

        try {
            $conn->close();
        } catch (Throwable) {
            // The socket is being abandoned either way.
        }

        if (!$this->attemptFamilyRotation('connect timeout (black-holed address)')) {
            $this->scheduleReconnect();
        }
    }

    /**
     * Clear the dial-watchdog timer id slot once the one-shot fires.
     *
     * @internal
     */
    public function clearDialConnectTimerId(): void
    {
        $this->dialConnectTimerId = null;
    }

    /**
     * Delete the current leg's watchdog timer, leaving no orphan.
     */
    private function cancelDialConnectTimer(): void
    {
        if ($this->dialConnectTimerId === null) {
            return;
        }

        try {
            Timer::del($this->dialConnectTimerId);
        } catch (Throwable) {
            // Already fired or no timer runtime.
        }

        $this->dialConnectTimerId = null;
    }

    /**
     * S-tunnel-046: walk the dial cycle to the NEXT ADDRESS FAMILY.
     *
     * The bounded heart of the cure. Rotates only when ALL of:
     *   - the current leg never reached onConnect (a connected-then-died
     *     link is the ladder's job, and re-rotating it would mask a real
     *     protocol failure behind address churn);
     *   - at least one unpinned family remains, capped at
     *     {@see self::DIAL_FAMILY_ROTATION_MAX_LEGS} legs per cycle by
     *     {@see self::buildDialLegs()}.
     *
     * The next leg re-enters {@see self::establishConnection()} with the SAME
     * transport and ssl stream context as the mandate-built plan — only the
     * dial ADDRESS changes, so a fallback can never downgrade a mandated
     * TLS link to plaintext (the tunnel-003 security shape, pinned by
     * FederationDialFamilyFallbackTest).
     *
     * @param string $why failure attribution for the operator log line.
     *
     * @return bool true when another leg was dialed (the ladder must not
     *              arm); false when the cycle is exhausted or the gate is
     *              closed — caller falls through to scheduleReconnect().
     */
    private function attemptFamilyRotation(string $why): bool
    {
        if ($this->dialHandshakeStarted) {
            return false;
        }

        if ($this->dialLegIndex + 1 >= count($this->dialLegs)) {
            // The cycle is exhausted: every family it knew failed at
            // CONNECT. Advance the cross-cycle cursor so the NEXT dial
            // cycle starts one family further along instead of re-burning
            // the whole bounded ladder on the same chronically dead first
            // answer. This cannot pin the cursor onto a broken family
            // forever: it walks modulo the candidate count, and the
            // resolver re-runs each cycle (families heal; DNS changes).
            $this->dialFamilyOffset = $this->dialFamilyOffset + 1;

            return false;
        }

        ++$this->dialLegIndex;
        ++$this->dialFamilyRotations;
        $this->cancelDialConnectTimer();

        LoggerFactory::get(LogChannels::RELAY)->warning(
            'FederationPeerManager: dial leg failed (' . $why . ') — falling back to address family '
            . ($this->dialLegIndex + 1) . ' of ' . count($this->dialLegs),
        );

        // The failed socket is already torn down by the vendor path that
        // raised this failure (or by the caller); drop the handle so the
        // successor owns the slot and every stale event of the dead leg
        // meets the identity guard.
        $this->masterConnection = null;
        $this->establishConnection($this->dialLegs[$this->dialLegIndex], $this->dialHubConfig, true);

        return true;
    }

    /**
     * S-tunnel-046: expand one mandate-built plan into its pinned-leg list.
     *
     * Without a wired resolver, for an IP-literal host, or on a resolver
     * miss/noise, this returns the plan as a SINGLE unpinned leg — the
     * historical first-answer-only dial, byte-for-byte. With candidates,
     * each leg is the plan with its URI host swapped for one pinned
     * literal (bracketed for IPv6, port and path preserved); transport and
     * socket_context ride every leg untouched, and the list is capped at
     * {@see self::DIAL_FAMILY_ROTATION_MAX_LEGS}.
     *
     * @param array{uri: string, transport: string, socket_context: array<string, mixed>} $plan
     *
     * @return list<array{uri: string, transport: string, socket_context: array<string, mixed>}>
     */
    private function buildDialLegs(array $plan): array
    {
        $resolver = $this->dialAddressResolver;
        if ($resolver === null) {
            return [$plan];
        }

        $host = parse_url($plan['uri'], PHP_URL_HOST);
        if (!is_string($host) || $host === '' || filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) !== false) {
            // An IP literal has no families to rotate through.
            return [$plan];
        }

        try {
            /** @var mixed $raw */
            $raw = $resolver($host);
        } catch (Throwable $e) {
            // A dead resolver may not strand the dial itself: fall back to
            // the unpinned single leg — Workerman's own getaddrinfo dials
            // as it always did.
            LoggerFactory::get(LogChannels::RELAY)->warning(
                'FederationPeerManager: dial address resolver threw — dialing unpinned',
                ['error' => $e->getMessage()],
            );

            return [$plan];
        }

        $addresses = [];
        if (is_array($raw)) {
            foreach ($raw as $address) {
                if (
                    !is_string($address) || $address === ''
                    || filter_var($address, FILTER_VALIDATE_IP) === false
                ) {
                    continue;
                }

                $addresses[] = $address;
            }
        }

        if ($addresses === []) {
            return [$plan];
        }

        // Cross-cycle cursor: an exhausted previous cycle starts this one at
        // the NEXT candidate, so a chronically dead first answer cannot pin
        // every future dial on the same black hole.
        $start = $this->dialFamilyOffset % count($addresses);
        if ($start !== 0) {
            $addresses = array_merge(
                array_slice($addresses, $start),
                array_slice($addresses, 0, $start),
            );
        }

        $legs = [];
        foreach ($addresses as $address) {
            if (count($legs) >= self::DIAL_FAMILY_ROTATION_MAX_LEGS) {
                break;
            }

            $legs[] = [
                'uri'            => self::rebuildDialUri($plan['uri'], $host, $address),
                'transport'      => $plan['transport'],
                'socket_context' => $plan['socket_context'],
            ];
        }

        return $legs;
    }

    /**
     * Swap the host component of a dial URI for a pinned literal, keeping
     * the port and the path (IPv6 literals are bracketed, as the URI
     * grammar and the vendor's parse_url-based ctor require).
     */
    private static function rebuildDialUri(string $uri, string $configuredHost, string $address): string
    {
        $pinned = filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false
            ? '[' . $address . ']'
            : $address;

        // The plan URI is always buildMasterDialPlan's own shape
        // `ws://{host}[:port]/relay/federation/{id}` (SH-066 grammar-gated
        // host), so the host component sits right after the scheme and the
        // port suffix + path ride the swap verbatim.
        $needle = 'ws://' . $configuredHost;
        if (!str_starts_with($uri, $needle)) {
            return $uri;
        }

        return 'ws://' . $pinned . substr($uri, strlen($needle));
    }

    /**
     * S-tunnel-046: the production dial resolver.
     *
     * Answers the configured host with its address candidates in TRY ORDER —
     * exactly the getaddrinfo sequence the vendor's own dial walks when it
     * takes only the first answer, so the happy path (the first candidate
     * dials) is unchanged and the fallback reaches the NEXT family. On this
     * box the kernel returns IPv6 (::1) before IPv4 (127.0.0.1) for a
     * dual-stack host, which is the posture the finding describes.
     *
     * Primary path is the real {@see socket_addrinfo_lookup()} (family
     * AF_UNSPEC, SOCK_STREAM): it is the SAME resolver glibc hands
     * `stream_socket_client`, so it reads /etc/hosts AND DNS and preserves
     * the true try-order. ext-sockets is not a hard composer requirement,
     * so when it is absent the resolver degrades to gethostbynamel (A) +
     * dns_get_record(DNS_AAAA) — IPv6-first, same shape, weaker /etc/hosts
     * coverage (dns_get_record does not read the hosts file). Every path
     * fail-quiet by the {@see self::buildDialLegs()} law: an empty/failed
     * read leaves the dial unpinned exactly as it was before this cure.
     *
     * @return list<string>
     */
    public static function systemDialAddresses(string $host): array
    {
        if (function_exists('socket_addrinfo_lookup')) {
            $viaAddrinfo = self::addrinfoDialAddresses($host);
            if ($viaAddrinfo !== []) {
                return $viaAddrinfo;
            }
            // An empty addrinfo answer is a genuine miss (or a host with no
            // resolvable family); fall through to the DNS readers, which may
            // still see an A record addrinfo withheld under AI_ADDRCONFIG.
        }

        return self::dnsDialAddresses($host);
    }

    /**
     * The getaddrinfo reader (S-tunnel-046). Candidates arrive in resolver
     * order; each is read from its `ai_addr` (sin6_addr/sin_addr are already
     * printable dotted/colon text in this build). Throws and malformed
     * records are skipped, never fatal.
     *
     * @return list<string>
     */
    private static function addrinfoDialAddresses(string $host): array
    {
        $addresses = [];

        try {
            // Native return is array<AddressInfo>|false (false only on a
            // suppressed socket failure) — the is_array gate below is the
            // narrowing, no @var override needed.
            $infos = @socket_addrinfo_lookup($host, '0', ['ai_family' => 0, 'ai_socktype' => SOCK_STREAM]);
        } catch (Throwable) {
            return [];
        }

        if (!is_array($infos)) {
            return [];
        }

        foreach ($infos as $info) {
            try {
                // Native return is array (throws on a bad AddressInfo, which
                // the catch above absorbs) — no @var override, no is_array.
                $explained = socket_addrinfo_explain($info);
            } catch (Throwable) {
                continue;
            }

            /** @var mixed $addr */
            $addr = $explained['ai_addr'] ?? null;
            if (!is_array($addr)) {
                continue;
            }

            /** @var mixed $text */
            $text = $addr['sin6_addr'] ?? $addr['sin_addr'] ?? null;
            if (is_string($text) && $text !== '' && filter_var($text, FILTER_VALIDATE_IP) !== false) {
                $addresses[] = $text;
            }
        }

        return array_values(array_unique($addresses));
    }

    /**
     * The ext-sockets-less fallback reader (S-tunnel-046): AAAA before A so
     * the family order matches the addrinfo path. gethostbynamel is the A
     * reader (it refuses AAAA by contract); dns_get_record(DNS_AAAA) is the
     * v6 reader.
     *
     * @return list<string>
     */
    private static function dnsDialAddresses(string $host): array
    {
        $addresses = [];

        $aaaa = @dns_get_record($host, DNS_AAAA);
        if (is_array($aaaa)) {
            foreach ($aaaa as $record) {
                // $record is array<string,mixed> per the stub — offset read
                // straight, the mixed guard is the is_string below.
                /** @var mixed $ipv6 */
                $ipv6 = $record['ipv6'] ?? null;
                if (is_string($ipv6) && filter_var($ipv6, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
                    $addresses[] = $ipv6;
                }
            }
        }

        $a = gethostbynamel($host);
        if (is_array($a)) {
            foreach ($a as $ipv4) {
                // gethostbynamel is list<string>|false by contract, so after
                // the is_array gate every element is already a string.
                if (filter_var($ipv4, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                    $addresses[] = $ipv4;
                }
            }
        }

        return array_values(array_unique($addresses));
    }

    /**
     * Send the `hub_hello` JSON text frame to the master hub.
     *
     * @param array<string, mixed> $hubConfig This hub's configuration.
     *
     * @return void
     */
    private function sendHubHello(array $hubConfig): void
    {
        if ($this->masterConnection === null) {
            return;
        }

        // A new ceremony starts untrusted (H-4): nothing carried over from
        // the previous handshake — especially its verified stamp.
        $this->channelVerified = false;

        /** @var string $hubId */
        $hubId = is_string($hubConfig['id'] ?? null) ? $hubConfig['id'] : '';
        /** @var string $hubName */
        $hubName = is_string($hubConfig['name'] ?? null) ? $hubConfig['name'] : '';
        /** @var string $publicKey */
        $publicKey = is_string($hubConfig['public_key'] ?? null) ? $hubConfig['public_key'] : '';

        $payload = json_encode([
            'type' => 'hub_hello',
            FederationHandshake::PROTOCOL_VERSION_FIELD => FederationHandshake::PROTOCOL_VERSION,
            'hub_id' => $hubId,
            'hub_name' => $hubName,
            'public_key' => $publicKey,
            'role' => 'leaf',
            'capabilities' => ['library_shares', 'relay', 'admin_delegation'],
        ], JSON_THROW_ON_ERROR);

        $this->trackAndRecordOutbound($this->masterConnection->send($payload), $payload, 'hub_hello');
    }

    /**
     * Handle an incoming WebSocket message (text JSON or binary frame).
     *
     * @param string                    $data    Raw frame payload.
     * @param array<string, mixed>|null $decoded Already-parsed text frame handed down by the shape gate
     *                                           (single decode per frame, HUB-58); null re-derives it.
     *
     * @return void
     */
    private function handleMessage(string $data, ?array $decoded = null): void
    {
        if ($decoded !== null) {
            $this->dispatchTextMessage($decoded);

            return;
        }

        // Text-vs-binary candidate by first byte (S-tunnel-07): shaped text
        // always arrives pre-parsed above; this arm only classifies the
        // binary-head survivors, where the sniff is exact.
        if ($this->isTextFrame($data)) {
            $this->handleTextFrame($data);
        } else {
            $this->handleBinaryFrame($data);
        }
    }

    /**
     * The guarded inbound-frame seam of the leaf link (review hub__asphp,
     * R1 Major — fourth arm of the M-A finding; R2 Major — charge order):
     * VALIDATE-THEN-CHARGE, then dispatch under the S312/M-HUB-03 barrier.
     *
     * R1 shaped the barrier; R2 shaped the budget. A frame the protocol can
     * never dispatch is dropped FREE before the limiter is consulted:
     * charging malformed junk handed a hostile peer the victim's own
     * per-peer budget as the lever to sever a healthy verified link
     * (DoS amplification). Shape is settled without touching the stateful
     * FrameDecoder buffer, so the validate-first reorder moves no expensive
     * work ahead of a gate. S-tunnel-07 (phlix-hub-tunnel-013) deliberately
     * KEPT this order: the finding's attacker-side cost was the classification
     * PARSE, and the fix bounds that to one depth-4 parse instead of moving
     * the charge ahead of validation (which would hand back the R2 lever).
     *
     * Everything the fan-out reaches is live DB work on the count=1 :8805
     * loop — `handleHelloAck` reads and writes the peer/session stores, the
     * share path persists offers — and ONE throwing read used to run
     * Worker::stopAll(250) through the process, dropping every other link
     * and every verified stamp with it. A throw here is LINK-scoped damage:
     * contain it into {@see self::containLeafCallback()}.
     *
     * @internal Public for the barrier harness; the socket callback is the
     *           production caller.
     *
     * @param string $data Raw frame payload.
     *
     * @return void
     */
    public function handleInboundLeafFrame(string $data): void
    {
        // S-tunnel-27: accounting first — the bytes arrived whatever the
        // gates below decide (see recordInboundFrameBytes for the law).
        $this->recordInboundFrameBytes($data);

        $decoded = null;
        if (!$this->isProtocolShapedFrame($data, $decoded)) {
            return;
        }

        if (!$this->guardIncomingFrame($data)) {
            return;
        }

        try {
            $this->handleMessage($data, $decoded);
        } catch (Throwable $e) {
            $this->containLeafCallback($e, 'inbound frame handler');
        }
    }

    /**
     * Cheap, non-consuming shape gate of the validate-then-charge law
     * (review hub__asphp R2 Major).
     *
     * Text leg: exactly what {@see self::handleTextFrame()} requires to
     * attempt dispatch — JSON (depth parity) decoding to an array carrying
     * a string `type`. An array with an UNKNOWN type is well-formed:
     * forward-compatibility means dispatchability is not shape, and the
     * budget treats it like every other real frame. Since S-tunnel-07
     * (phlix-hub-tunnel-013) the classifier feeding this leg is a byte
     * sniff, so this depth-4 parse is the ONLY parse an inbound payload
     * ever pays — garbage starting with a delimiter costs one BOUNDED parse
     * and is refused free here.
     *
     * Binary leg: the envelope head law the classifier itself states —
     * big-endian sequence head byte `0x00`, minimum 7-byte header. The
     * decoder is deliberately NOT consulted: its buffer accumulates partial
     * frames, so a probe would CONSUME the bytes it screens. Frames past
     * the head gate keep the historical charge-before-decode posture,
     * honestly bounded: their failure leg (InvalidFrameType) is
     * self-limiting — the first undecodable frame recycles the link.
     * Since S-tunnel-15 (phlix-hub-tunnel-052) the screen can no longer
     * silently drop a law-abiding frame, and since its r2 fix the sender
     * law is genuinely UNIVERSAL on this host: every federation sender —
     * the DATA/HEARTBEAT legs here, in {@see FederationPushDispatcher} and
     * {@see FederationMasterPusher}, plus the binary DISCONNECTED
     * (closeZombieLink) and DATA (pushLibrarySharesToLeaf) legs of
     * {@see FederationFrameHandler} — builds its frames through
     * {@see FrameEncoder::encodeFederation()}, which refuses a sequence
     * above {@see FrameEncoder::FEDERATION_SEQ_MAX} (0xFFFFFF — the 2^24
     * the head byte can carry) loudly at the SENDING site. The census of
     * those sender sites is pinned by FrameEncoderTest's
     * every-federation-sender-routes-through-encodeFederation law test:
     * a new sender must route through encodeFederation() and join the
     * count. The head gate stays strict; the validate-then-charge law is
     * not relaxed, only its sender-side coupling is now enforced.
     *
     * Vacuous inputs (empty string, non-UTF-8 junk, short bodies, wrong
     * head) are all refused here, before any parse or charge.
     *
     * HUB-58: the depth-4 parse of an accepted text frame is surfaced via
     * `$parsed` so the dispatch path never re-decodes it.
     *
     * @param string                    $data   Raw frame payload.
     * @param array<string, mixed>|null $parsed Out: the parsed text frame when it is text-shaped.
     */
    private function isProtocolShapedFrame(string $data, ?array &$parsed = null): bool
    {
        if ($this->isTextFrame($data)) {
            try {
                /** @var mixed $decoded */
                $decoded = Json::decodeInbound($data, 4);
            } catch (Throwable) {
                return false;
            }

            if (is_array($decoded) && is_string($decoded['type'] ?? null)) {
                /** @var array<string, mixed> $decoded */
                $parsed = $decoded;

                return true;
            }

            return false;
        }

        return strlen($data) >= 7 && $data[0] === "\x00";
    }

    /**
     * One contained leaf-link callback failure: a single attributed error
     * line (message AND exception class), then the identity-safe teardown —
     * timers cancelled, verified latch dropped, poisoned socket closed,
     * capped ladder re-armed. The worker SURVIVES; only the link that threw
     * is recycled.
     *
     * @param Throwable $e       The escaped throw being contained.
     * @param string    $surface Human name of the failing callback.
     *
     * @return void
     */
    private function containLeafCallback(Throwable $e, string $surface): void
    {
        LoggerFactory::get(LogChannels::RELAY)->error(
            'FederationPeerManager: ' . $surface . ' threw; containing leaf link; the worker survived',
            ['error' => $e->getMessage(), 'class' => get_class($e)],
        );

        $this->closeLinkAndReschedule();
    }

    /**
     * Identity-guarded close arm of the leaf link (review hub__asphp,
     * R2 Major): act ONLY when the event's connection is still the one this
     * process tracks. scheduleReconnect() closes whatever occupies the
     * slot, so a late close from a superseded socket would tear down the
     * successor link — the same cross-generation law the master-side
     * hello-auth guard states: capture the object, compare by identity, a
     * stale carrier is inert. The same arm also fires when the slot is
     * merely EMPTY — guardIncomingFrame's deliberate slot-first teardown
     * can leave no successor at all (REVIEW-HUB-MIN5 Info, 2026-11-04) —
     * so the refusal line names no successor and claims nothing about a
     * live link. The retained backstop catch is the barrier pin against a
     * future throwing callee.
     *
     * @internal Public for the barrier harness; the socket callback is the
     *           production caller.
     *
     * @param AsyncTcpConnection $conn The connection whose close event fired.
     *
     * @return void
     */
    public function handleLeafClose(AsyncTcpConnection $conn): void
    {
        if ($conn !== $this->masterConnection) {
            LoggerFactory::get(LogChannels::RELAY)->warning(
                'FederationPeerManager: stale close event on a non-current socket — refused',
            );

            return;
        }

        // S-tunnel-046: close-only connect failures (no error event) rotate
        // too; the handshake gate and the identity guard make the error-then-
        // close double-event single-shot (the second event is stale-refused).
        if ($this->attemptFamilyRotation('connect closed without establishing')) {
            return;
        }

        try {
            $this->scheduleReconnect();
        } catch (Throwable $e) {
            LoggerFactory::get(LogChannels::RELAY)->error(
                'FederationPeerManager: close callback threw; the worker survived',
                ['error' => $e->getMessage(), 'class' => get_class($e)],
            );
        }
    }

    /**
     * Identity-guarded error arm (R2 Major twin of {@see
     * self::handleLeafClose()}): a stale error event may neither log as if
     * the live link errored — payload and all — nor schedule the
     * slot-owning teardown. Live events keep the historical posture
     * (attributed warning, then the capped ladder) under the same backstop
     * law.
     *
     * @internal Public for the barrier harness.
     *
     * @param AsyncTcpConnection $conn   The connection whose error event fired.
     * @param int                $code   Vendor error code.
     * @param string             $reason Vendor error reason.
     *
     * @return void
     */
    public function handleLeafError(AsyncTcpConnection $conn, int $code, string $reason): void
    {
        if ($conn !== $this->masterConnection) {
            LoggerFactory::get(LogChannels::RELAY)->warning(
                'FederationPeerManager: stale error event on a non-current socket — refused',
            );

            return;
        }

        $logger = LoggerFactory::get(LogChannels::RELAY);
        $logger->warning('FederationPeerManager: connection error', [
            'code' => $code,
            'reason' => $reason,
        ]);

        // S-tunnel-046: a CONNECT-stage failure of a leg that never reached
        // onConnect rotates to the next address family (bounded) before the
        // ladder is consulted. A link that had connected (or a cycle already
        // on its last leg) keeps the historical ladder path untouched.
        if ($this->attemptFamilyRotation($reason)) {
            return;
        }

        try {
            $this->scheduleReconnect();
        } catch (Throwable $e) {
            $logger->error(
                'FederationPeerManager: error callback threw; the worker survived',
                ['error' => $e->getMessage(), 'class' => get_class($e)],
            );
        }
    }

    /**
     * Handle an incoming text (JSON) frame.
     *
     * @param string $data Raw JSON string.
     *
     * @return void
     */
    private function handleTextFrame(string $data): void
    {
        try {
            /** @var mixed $msg */
            $msg = Json::decodeInbound($data, 4);
        } catch (Throwable) {
            return;
        }

        if (!is_array($msg)) {
            return;
        }

        /** @var array<string, mixed> $msg Re-narrowing identical to the
         *  pre-seam `@var` on the decode: JSON-inbound keys are strings. */
        $this->dispatchTextMessage($msg);
    }

    /**
     * Route an already-parsed text frame by its `type`.
     *
     * @param array<string, mixed> $msg Parsed frame.
     *
     * @return void
     */
    private function dispatchTextMessage(array $msg): void
    {
        /** @var string $type */
        $type = is_string($msg['type'] ?? null) ? $msg['type'] : '';

        match ($type) {
            'hub_hello_ack' => $this->handleHelloAck($msg),
            default => null,
        };
    }

    /**
     * Handle `hub_hello_ack` — verify the master's signature, then establish
     * the session, answer with our own `hub_hello_auth` proof, start heartbeat.
     *
     * M-8: the ack's `master_hub_id` is cross-checked against the master
     * peer's bound identity (`leaf_hub_id`, migration 046). A mismatch means
     * we are talking to a hub that is not the one this peer row represents —
     * the link is refused, never silently adopted. Unbound → bind on first
     * use.
     *
     * H-4: the ack is trusted ONLY after its Ed25519 `signature` verifies
     * over the canonical {session_id, master_hub_id, nonce} string against
     * the master peer row's registered public key. Unsigned, malformed or
     * foreignly-signed acks are refused before any of the ack's claims
     * (identity binding included) touch state — close + audit-fail + backoff.
     *
     * S-tunnel-012 (finding hub-tunnel-012): a validly signed ack that names
     * NO master identity (`master_hub_id` empty or absent) is itself a
     * ceremony failure. Completing on it left `channelVerified` true over a
     * permanently unbound peer row — the split posture where DATA offers
     * were tolerated (M-5 rebase skips the cross-check while unbound) while
     * admin_delegation refused (`admin_delegation_no_bound_peer`). A verified
     * channel now always carries a binding: the refusal is checked AFTER the
     * signature, like every other claim in the frame.
     *
     * @param array<string, mixed> $msg Decoded JSON payload.
     *
     * @return void
     */
    private function handleHelloAck(array $msg): void
    {
        /** @var mixed $sessionIdRaw */
        $sessionIdRaw = $msg['session_id'] ?? null;
        $sessionId = is_string($sessionIdRaw) ? $sessionIdRaw : null;

        /** @var mixed $rawMasterHubId */
        $rawMasterHubId = $msg['master_hub_id'] ?? null;
        $ackHubId = is_string($rawMasterHubId) ? $rawMasterHubId : '';

        /** @var mixed $rawNonce */
        $rawNonce = $msg['nonce'] ?? null;
        $nonce = is_string($rawNonce) ? $rawNonce : '';

        /** @var mixed $rawSignature */
        $rawSignature = $msg['signature'] ?? null;
        $signature = is_string($rawSignature) ? $rawSignature : '';

        $hubConfig = $this->hubRepo->getHubConfig();
        if ($hubConfig === null) {
            // SH-048 (review hub__asphp #2): the ack-timeout reaper is NOT
            // cancelled at this gate — the entry-cancel used to disarm it for
            // every ack, and a config miss (transient DB blip) then parked
            // the link forever: TCP up, no session, no heartbeat, no timer.
            // Left armed, the one-shot fires failHelloTimeout(), the socket
            // closes, and the reconnect ladder re-runs the handshake. The
            // refusal is logged because the eventual close must not look
            // unexplained in the RELAY channel.
            LoggerFactory::get(LogChannels::RELAY)->warning(
                'FederationPeerManager: HELLO_ACK received while hub config is unavailable '
                . '— link left to the ack timeout',
            );

            return;
        }

        /** @var string $hubId */
        $hubId = is_string($hubConfig['id'] ?? null) ? $hubConfig['id'] : '';

        if ($this->masterPeerId === '') {
            // SH-048: same law on the dial-less gate — the reaper stays
            // armed. An ack belonging to no dial must not sit on a live
            // socket either; the timeout closes it and the ladder re-runs a
            // handshake that HAS a dial.
            LoggerFactory::get(LogChannels::RELAY)->warning(
                'FederationPeerManager: HELLO_ACK without a dialed peer — ignored',
            );
            $this->audit->logHubConnect($hubId, 'master', $ackHubId, false);
            return;
        }

        $masterPeer = $this->hubRepo->getPeerById($this->masterPeerId);
        if ($masterPeer === null) {
            LoggerFactory::get(LogChannels::RELAY)->error(
                'FederationPeerManager: HELLO_ACK for unknown peer — closing',
                ['master_peer_id' => $this->masterPeerId],
            );
            $this->closeLinkAndReschedule();
            return;
        }

        /** @var string $boundHubId */
        $boundHubId = is_string($masterPeer['leaf_hub_id'] ?? null) ? $masterPeer['leaf_hub_id'] : '';
        /** @var string $peerName */
        $peerName = is_string($masterPeer['name'] ?? null) ? $masterPeer['name'] : 'master';
        /** @var string $masterPublicKey */
        $masterPublicKey = is_string($masterPeer['public_key'] ?? null) ? $masterPeer['public_key'] : '';

        // Minors campaign M-HUB-11: version gate BEFORE proof parsing — a
        // master speaking a protocol this build does not implement is refused
        // outright (the refusal is about the FRAME, not any claim inside it),
        // with the same loud close + audit + backoff as every other ack
        // refusal. An absent field is a legacy v1 master and proceeds.
        /** @var mixed $rawAckVersion */
        $rawAckVersion = $msg[FederationHandshake::PROTOCOL_VERSION_FIELD] ?? null;
        if (!FederationHandshake::acceptsProtocolVersion($rawAckVersion)) {
            $this->refuseHelloAck($hubId, $peerName, $ackHubId, 'protocol_version_mismatch');

            return;
        }

        // H-4: proof before claims. A signed handshake is the ONLY thing that
        // makes this ack the master's word — until it verifies, not one of
        // its assertions (identity binding included) may mutate state.
        if ($sessionId === null || $sessionId === '' || $nonce === '' || $signature === '') {
            $this->refuseHelloAck($hubId, $peerName, $ackHubId, 'hello_ack_missing_proof_fields');
            return;
        }

        $canonical = FederationHandshake::helloAckCanonical($sessionId, $ackHubId, $nonce);
        if (!FederationHandshake::verify($canonical, $signature, $masterPublicKey)) {
            $this->refuseHelloAck($hubId, $peerName, $ackHubId, 'hello_ack_signature_invalid');
            return;
        }

        // S-tunnel-012 (hub-tunnel-012): a signed ack that names NO master
        // identity cannot complete the ceremony. Completing on it used to
        // leave channelVerified=true over a permanently unbound peer row —
        // the split posture where DATA offers were tolerated (M-5 rebase
        // skips its cross-check while unbound) while admin_delegation
        // refused. Proof-before-claims still holds: this sits AFTER the
        // signature check, so an unsigned or foreignly-signed empty-id ack
        // keeps refusing as a proof failure, never as this claim refusal.
        // Beyond this gate $ackHubId is a non-empty string, so the M-8 arms
        // below no longer re-test it.
        if ($ackHubId === '') {
            $this->refuseHelloAck($hubId, $peerName, $ackHubId, 'hello_ack_missing_master_identity');
            return;
        }

        if ($boundHubId !== '' && $boundHubId !== $ackHubId) {
            $this->refuseHelloAck($hubId, $peerName, $ackHubId, 'hello_ack_identity_mismatch');
            return;
        }

        if ($boundHubId === '') {
            $this->hubRepo->setPeerLeafHubId($this->masterPeerId, $ackHubId);
        }

        $this->sessionId = $sessionId;

        // Register the LOCAL mirror session row under the dialed peer id.
        // (The old code re-read getConnectedPeers() — empty for a 'pending'
        // master row at first ack — so leaf-side session bookkeeping never
        // existed at bootstrap. H-2/C-1(1).)
        $this->sessions->registerSession($this->masterPeerId);

        $this->audit->logHubConnect($hubId, $peerName, $ackHubId, true);

        // Reset backoff on successful handshake
        $this->reconnectDelaySeconds = 5;
        $this->reconnectScheduled = false;

        // H-4 leaf leg: prove possession of THIS hub's registered private key
        // over the same session nonce, then open the channel for payloads.
        $this->sendHelloAuth($hubId, $sessionId, $nonce);
        $this->channelVerified = true;

        // S-tunnel-046: a VERIFIED link is proof the family cursor points at
        // a live answer — reset it so the next genuine failure starts from
        // the resolver's first answer again.
        $this->dialFamilyOffset = 0;

        // SH-048 (review hub__asphp #2): THIS is where the M-6 ack-timeout
        // reaper is released — ceremony success, not handleHelloAck() entry.
        // Every failure path either tears the link down through
        // closeLinkAndReschedule()/refuseHelloAck() (both cancel) or stops at
        // one of the two gates above, which deliberately leave the one-shot
        // armed so the half-verified zombie reaps itself. failHelloTimeout()
        // would no-op a late tick after this point (its sessionId/conn
        // guard), but the slot is freed deterministically here.
        $this->cancelAckTimeoutTimer();

        // Review hub__asphp: the leaf side of the hello-time replay the master
        // has always performed (pushLibrarySharesToLeaf). Shares created while
        // this link was down were pushed into a null socket and gone forever;
        // now the active set converges the moment the ceremony verifies. After
        // the stamp, before the heartbeat: the replay rides the just-opened
        // channel, and a replay failure must never gate the heartbeat itself
        // (fail-soft law inside the method).
        $this->replayActiveOutgoingShares($hubConfig);

        // Start heartbeat timer
        $this->startHeartbeatTimer();
    }

    /**
     * Loud, audited refusal of a `hub_hello_ack` that failed the H-4 proof or the
     * M-8 identity cross-check — drops the link and arms exponential backoff.
     *
     * @param string $hubId    This leaf's hub UUID.
     * @param string $peerName Master peer display name.
     * @param string $ackHubId Master hub id claimed by the ack.
     * @param string $reason   Machine-readable refusal reason.
     */
    private function refuseHelloAck(string $hubId, string $peerName, string $ackHubId, string $reason): void
    {
        LoggerFactory::get(LogChannels::RELAY)->error(
            'FederationPeerManager: HELLO_ACK refused — ' . $reason,
            [
                'peer_id' => $this->masterPeerId,
                'ack_hub_id' => $ackHubId,
            ],
        );
        $this->audit->logHubConnect($hubId, $peerName, $ackHubId, false, $reason);
        $this->closeLinkAndReschedule();
    }

    /**
     * Send `hub_hello_auth` — the leaf's proof-of-key over the canonical
     * {session_id, nonce, leaf_hub_id} string (H-4 ceremony, leaf leg).
     *
     * The master verifies this against OUR public key as registered on its
     * peer row; only then does it flip the channel to VERIFIED and release
     * share pushes. Signing the SAME canonical bytes the master reconstructs
     * is guaranteed by the shared {@see FederationHandshake} helper — the two
     * ends cannot drift their wire formats.
     *
     * @param string $ownHubId  This leaf's hub UUID.
     * @param string $sessionId Session UUID from the verified ack.
     * @param string $nonce     Nonce from the verified ack (echoed in proof).
     */
    private function sendHelloAuth(string $ownHubId, string $sessionId, string $nonce): void
    {
        if ($this->masterConnection === null) {
            return;
        }

        $keyPair = $this->keyManager->getOrCreateKeyPair();
        $signature = FederationHandshake::sign(
            FederationHandshake::helloAuthCanonical($sessionId, $nonce, $ownHubId),
            $keyPair['private'],
        );

        $payload = json_encode([
            'type' => 'hub_hello_auth',
            'leaf_hub_id' => $ownHubId,
            'session_id' => $sessionId,
            'signature' => $signature,
        ], JSON_THROW_ON_ERROR);

        $this->trackAndRecordOutbound($this->masterConnection->send($payload), $payload, 'hub_hello_auth');
    }

    /**
     * Close the current leaf→master link and let the reconnect path retry
     * (used by the ack identity refusal and the `hub_hello_ack` timeout).
     *
     * @return void
     */
    private function closeLinkAndReschedule(): void
    {
        $this->cancelAckTimeoutTimer();
        $this->cancelHeartbeatTimer();
        $this->channelVerified = false;

        if ($this->masterConnection !== null) {
            $conn = $this->masterConnection;
            $this->masterConnection = null;
            try {
                $conn->close();
            } catch (Throwable) {
                // Already gone.
            }
            // onClose may or may not have fired depending on where the close
            // happened in the lifecycle — schedule defensively; the
            // reconnectScheduled flag keeps it single-shot.
            $this->scheduleReconnect();
        }
    }

    /**
     * Handle incoming binary relay frames.
     *
     * hub-tunnel-028: the leaf arm drains EVERY complete frame batched into
     * one WS message via {@see FrameDecoder::decodeAll()}, the twin of the
     * relay-side L-3 drain. The pre-fix single {@see FrameDecoder::decode()}
     * per call left every frame after the first stranded in the decoder
     * buffer until the next message arrived — a reassembly-stall residue
     * that was invisible only while senders kept the undocumented one-frame
     * invariant (FederationMasterPusher emits one frame per message today).
     *
     * @param string $data Raw binary frame data.
     *
     * @return void
     */
    private function handleBinaryFrame(string $data): void
    {
        try {
            $frames = $this->decoder->decodeAll($data);
        } catch (InvalidFrameTypeException $e) {
            // Undecodable frame or a decode-buffer overflow (H-R7) from the
            // master hub. Escaping here would fatal out of the Workerman message
            // callback; close the connection cleanly and let the reconnect timer
            // re-establish a known-good session.
            LoggerFactory::get(LogChannels::RELAY)->warning(
                'FederationPeerManager: undecodable frame from master, closing connection',
                ['error' => $e->getMessage()],
            );
            // Route through the shared teardown so the stale connection slot is
            // cleared and the timers are cancelled; otherwise the next redial
            // would be refused as "already connected".
            $this->closeLinkAndReschedule();
            return;
        }

        foreach ($frames as $frame) {
            try {
                $type = RelayFrameType::fromValue($frame->type->value);
            } catch (Throwable) {
                continue;
            }

            match ($type) {
                RelayFrameType::HEARTBEAT => $this->handleHeartbeat(),
                RelayFrameType::DISCONNECTED => $this->handleDisconnected($frame->payload),
                RelayFrameType::DATA => $this->handleDataFrame($frame->payload),
                default => null,
            };
        }
    }

    /**
     * Handle a heartbeat — respond with our own heartbeat.
     *
     * @return void
     */
    private function handleHeartbeat(): void
    {
        if ($this->masterConnection === null) {
            return;
        }

        $frame = $this->encoder->encodeFederation(RelayFrameType::HEARTBEAT, 0, '');
        $this->trackAndRecordOutbound($this->masterConnection->send($frame), $frame, 'heartbeat');

        // H-2: the LOCAL mirror session row is addressed by peer id — the
        // master's session UUID (kept in $this->sessionId for diagnostics)
        // is a row id in the MASTER's database and matches nothing here.
        if ($this->masterPeerId !== '') {
            try {
                $this->sessions->touchHeartbeatByPeerId($this->masterPeerId);
            } catch (Throwable) {
                // Session not found — ignore
            }
        }
    }

    /**
     * Handle a DISCONNECTED (0x07) frame from master.
     *
     * @param string $payload Frame payload (JSON {reason}).
     *
     * @return void
     */
    private function handleDisconnected(string $payload): void
    {
        $reason = 'master_disconnect';
        try {
            /** @var mixed $decoded */
            $decoded = Json::decodeInbound($payload, 2);
            if (is_array($decoded) && isset($decoded['reason'])) {
                /** @var mixed $rawReason */
                $rawReason = $decoded['reason'];
                if (is_string($rawReason)) {
                    $reason = $rawReason;
                }
            }
        } catch (Throwable) {
            // Use default
        }

        $this->cancelHeartbeatTimer();

        if ($this->masterConnection !== null) {
            try {
                $this->masterConnection->close();
            } catch (Throwable) {
                // Ignore
            }
            $this->masterConnection = null;
        }

        $this->sessionId = null;
        $this->channelVerified = false;
        $this->scheduleReconnect();

        // Audit log
        $hubConfig = $this->hubRepo->getHubConfig();
        if ($hubConfig !== null) {
            /** @var string $hubId */
            $hubId = is_string($hubConfig['id'] ?? null) ? $hubConfig['id'] : '';
            /** @var string $peerName */
            $peerName = is_string($hubConfig['name'] ?? null) ? $hubConfig['name'] : 'master';
            $this->audit->logHubDisconnect($hubId, $peerName, $reason);
        }
    }

    /**
     * Handle incoming DATA frame — contains library share updates or admin delegations.
     *
     * @param string $payload Raw JSON payload.
     *
     * @return void
     */
    private function handleDataFrame(string $payload): void
    {
        // H-4 unverified-channel gate (leaf side): a live socket alone proves
        // nothing — offers, revocations and admin-delegation payloads are all
        // dropped until the signed handshake ceremony completes.
        if (!$this->channelVerified) {
            LoggerFactory::get(LogChannels::RELAY)->warning(
                'FederationPeerManager: DATA frame dropped — channel not yet verified',
                ['peer_id' => $this->masterPeerId],
            );
            $this->audit->logFailedAuth('federation_data_frame_before_verification', [
                'peer_id' => $this->masterPeerId,
            ]);
            return;
        }

        try {
            /** @var mixed $data */
            $data = Json::decodeInbound($payload, 4);
        } catch (Throwable) {
            return;
        }

        if (!is_array($data)) {
            return;
        }

        // Handle library share updates (incoming offers from master).
        if (isset($data['shares']) && is_array($data['shares'])) {
            $shareEntries = array_values($data['shares']);

            // hub-tunnel-010 leg 1 (leaf sink): the SAME entry cap the
            // master sink enforces — over-cap frames are dropped WHOLE (the
            // revocation and delegation legs below never run) and audited
            // under the identical event name. The cap constant lives on
            // FederationFrameHandler so the two directions cannot drift.
            if (count($shareEntries) > FederationFrameHandler::MAX_SHARE_ENTRIES_PER_DATA_FRAME) {
                LoggerFactory::get(LogChannels::RELAY)->warning(
                    'FederationPeerManager: DATA frame dropped — shares[] over cap',
                    [
                        'peer_id' => $this->masterPeerId,
                        'share_count' => count($shareEntries),
                        'cap' => FederationFrameHandler::MAX_SHARE_ENTRIES_PER_DATA_FRAME,
                    ],
                );
                $this->audit->logFailedAuth('federation_data_frame_shares_over_cap', [
                    'peer_id' => $this->masterPeerId,
                    'share_count' => count($shareEntries),
                ]);

                return;
            }

            // hub-tunnel-010 leg 2 (finding hub-tunnel-030): the dialed
            // master peer row is loop-invariant — read it ONCE per frame and
            // hand every entry the same row. Pre-fix this was one peer-row
            // SELECT PER SHARE ENTRY (the master sink reads once).
            $masterPeer = $this->masterPeerId === ''
                ? null
                : $this->hubRepo->getPeerById($this->masterPeerId);

            /** @var list<array<array-key, mixed>> $offers */
            $offers = [];

            /** @var mixed $share */
            foreach ($shareEntries as $share) {
                if (!is_array($share)) {
                    continue;
                }

                $offer = $this->rebaseOfferIdentity($share, $masterPeer);
                if ($offer === null) {
                    continue;
                }

                $offers[] = $offer;
            }

            // hub-tunnel-010 leg 3 (leaf sink): ONE batched upsert per frame,
            // not one INSERT per entry — the :8805 worker is a count=1 hot
            // path.
            if ($offers !== []) {
                $this->libraryShares->handleIncomingOffers($offers);
            }
        }

        // Handle library share revocation notification
        if (isset($data['share_id']) && is_string($data['share_id'])) {
            $this->handleLibraryShareRevoked($data['share_id']);
        }

        // Handle admin delegation push
        if (isset($data['user_id']) && isset($data['action'])) {
            $this->handleAdminDelegation($data);
        }
    }

    /**
     * Rewrite a master-pushed offer's wire `peer_id` to this database's
     * local FK (the master peer row we dialed) — M-5.
     *
     * The wire value is the master's OWN hub id; it is used only to
     * cross-check against the bound identity from `hub_hello_ack`. A mismatch is
     * refused loudly instead of writing an offer against the wrong peer row.
     *
     * hub-tunnel-010 leg 2 (finding hub-tunnel-030): the peer row is NO
     * LONGER read here — it is loop-invariant across a frame's share
     * entries, so {@see self::handleDataFrame()} hoists the ONE lookup per
     * frame and passes the row in. A null row (no dialed peer id, or the
     * row vanished) refuses every entry exactly as the old per-share
     * `getPeerById() === null` arm did.
     *
     * @param array<array-key, mixed> $offer      Offer as received (JSON-decoded,
     *                                            so keys are array-key until the
     *                                            repository re-parses each field).
     * @param array<string, mixed>|null $masterPeer The dialed master peer row,
     *                                            read ONCE per frame by the
     *                                            caller (null = refuse).
     *
     * @return array<array-key, mixed>|null Rebasing offer, or null to drop it.
     */
    private function rebaseOfferIdentity(array $offer, ?array $masterPeer): ?array
    {
        if ($this->masterPeerId === '') {
            return null;
        }

        if ($masterPeer === null) {
            return null;
        }

        /** @var string $boundHubId */
        $boundHubId = is_string($masterPeer['leaf_hub_id'] ?? null) ? $masterPeer['leaf_hub_id'] : '';
        /** @var mixed $wirePeerId */
        $wirePeerId = $offer['peer_id'] ?? null;

        if (is_string($wirePeerId) && $boundHubId !== '' && $wirePeerId !== $boundHubId) {
            LoggerFactory::get(LogChannels::RELAY)->warning(
                'FederationPeerManager: share offer skipped — peer_id mismatch',
                [
                    'peer_id' => $this->masterPeerId,
                    'bound_hub_id' => $boundHubId,
                    'wire_peer_id' => $wirePeerId,
                ],
            );
            return null;
        }

        // Stamp the local FK before returning — never forward the wire value
        // (M-5). The repository parses every field defensively, so the map
        // keeps its array-key shape through this boundary.
        $offer['peer_id'] = $this->masterPeerId;

        return $offer;
    }

    /**
     * Handle an incoming library share revoked notification from master.
     *
     * M-5: the master's outgoing-share row id IS the offer id it pushed to
     * us, so revocation drops the local offer row outright (the pending/
     * accepted/rejected enum has no 'revoked' state to degrade into).
     *
     * @param string $shareId Share UUID that was revoked.
     *
     * @return void
     */
    private function handleLibraryShareRevoked(string $shareId): void
    {
        // Scoped to the master's local peer row — offers from the master are
        // stamped with it at rebase time (:931), and a wire id from any OTHER
        // peer's row space must never delete this hub's offer rows.
        $this->libraryShares->deleteIncomingOffer($shareId, $this->masterPeerId);
    }

    /**
     * Handle an incoming admin delegation push from master (R17-07: validated
     * before any write).
     *
     * Wire-law for this RESERVED envelope (docs/websockets.md `:8805` DATA
     * table): the frame's `peer_id` carries the MASTER's own hub uuid — the
     * identity the signed `hub_hello_ack` ceremony bound onto the master peer row —
     * and it is used ONLY as a cross-check. Every write stamps the LOCAL
     * channel peer row id (`masterPeerId`), never a frame-carried string, so
     * a delegation can neither bind to nor dangle away from a row this
     * database did not authenticate. Validation-before-write, in order:
     *   1. shape — user_id / peer_id / action must be non-empty strings and
     *      action must be 'grant' or 'revoke';
     *   2. channel — the dialed master peer row must exist AND carry its
     *      bound hub identity. Unlike the M-5 offer rebase (which tolerates
     *      an unbound row), a privilege write refuses an unbound channel
     *      outright — a verified ceremony always leaves a binding behind
     *      (handleHelloAck persists it before setting channelVerified), so an
     *      unbound row here is an anomalous state, not a bootstrap race;
     *   3. identity — the frame peer_id must equal that bound hub uuid;
     *   4. user — user_id must resolve in THIS hub's `users` table via the
     *      localUserProbe seam (the column has no FK, so a dangling id would
     *      otherwise persist silently; unwired probe fails closed);
     *   5. CONSENT (S-tunnel-011) — steps 1-4 prove the frame is AUTHENTIC;
     *      they never prove the LEAF agreed. A grant that clears them all is
     *      still only a request unless this hub's own leaf-local auto-consent
     *      flag is on, and the flag is not a field of the frame — a peer cannot
     *      talk its way past it. See {@see
     *      self::acceptAdminDelegationGrant()}.
     * Any refusal logs + audits a snake_case reason and persists nothing.
     *
     * Write-only feature today, honestly: the master-side producer of this
     * envelope is unimplemented (FederationMasterPusher has no delegation
     * push) and FederationAdminDelegationRepository::isUserAdminOnPeer has
     * zero request-path consumers, so nothing reads these rows into an
     * authorization decision yet. The law above is the contract the rows
     * will honour the day both ends light up; if a real producer ever adopts
     * peer-namespaced user ids instead of local ones, step 4 is the clause to
     * revisit — deliberately choosing local resolution per the owner ruling
     * that minted this lane (2026-10-15).
     *
     * @param array<array-key, mixed> $data Payload with user_id, peer_id, action
     *                                      (JSON-decoded, so keys are array-key
     *                                      until each field is narrowed per-guard).
     *
     * @return void
     */
    private function handleAdminDelegation(array $data): void
    {
        /** @var string $userId */
        $userId = is_string($data['user_id'] ?? null) ? $data['user_id'] : '';
        /** @var string $peerId */
        $peerId = is_string($data['peer_id'] ?? null) ? $data['peer_id'] : '';
        /** @var string $action */
        $action = is_string($data['action'] ?? null) ? $data['action'] : '';

        if ($userId === '' || $peerId === '') {
            $this->refuseAdminDelegation('admin_delegation_missing_fields', ['action' => $action]);

            return;
        }

        if ($action !== 'grant' && $action !== 'revoke') {
            $this->refuseAdminDelegation('admin_delegation_unknown_action', [
                'peer_id' => $peerId,
                'user_id' => $userId,
            ]);

            return;
        }

        if ($this->masterPeerId === '') {
            $this->refuseAdminDelegation('admin_delegation_no_bound_peer', [
                'wire_peer_id' => $peerId,
                'user_id' => $userId,
            ]);

            return;
        }

        $masterPeer = $this->hubRepo->getPeerById($this->masterPeerId);
        if ($masterPeer === null) {
            $this->refuseAdminDelegation('admin_delegation_no_bound_peer', [
                'peer_id' => $this->masterPeerId,
                'user_id' => $userId,
            ]);

            return;
        }

        /** @var string $boundHubId */
        $boundHubId = is_string($masterPeer['leaf_hub_id'] ?? null) ? $masterPeer['leaf_hub_id'] : '';
        if ($boundHubId === '') {
            $this->refuseAdminDelegation('admin_delegation_no_bound_peer', [
                'peer_id' => $this->masterPeerId,
                'user_id' => $userId,
            ]);

            return;
        }

        if ($peerId !== $boundHubId) {
            $this->refuseAdminDelegation('admin_delegation_peer_id_mismatch', [
                'peer_id' => $this->masterPeerId,
                'bound_hub_id' => $boundHubId,
                'wire_peer_id' => $peerId,
            ]);

            return;
        }

        $probe = $this->localUserProbe;
        if ($probe === null) {
            $this->refuseAdminDelegation('admin_delegation_user_probe_unwired', [
                'peer_id' => $this->masterPeerId,
                'user_id' => $userId,
            ]);

            return;
        }

        if ($probe($userId) !== true) {
            $this->refuseAdminDelegation('admin_delegation_unknown_user', [
                'peer_id' => $this->masterPeerId,
                'user_id' => $userId,
            ]);

            return;
        }

        // Past this line the payload is bound to THIS authenticated channel:
        // every write and audit stamp the local peer row id — the frame's
        // identity strings never reach the database.
        if ($action === 'grant') {
            $this->acceptAdminDelegationGrant($userId);

            return;
        }

        // S-tunnel-011 asymmetry, stated because it is deliberate: a REMOVAL is
        // never consent-gated. Consent is this hub refusing to let a peer give
        // it a privilege; it is not a licence for a peer to leave one in place
        // after withdrawing it. Gating `revoke` would make the gate itself the
        // attack — a compromised master could freeze a delegation the honest
        // side wanted gone — and the local admin keeps a door either way
        // (`DELETE /api/v1/me/federation/admin-delegations/{id}`). So the
        // withdrawal lands, and the request that was waiting to grant it goes
        // with it: a decided-or-pending 'grant' for a delegation the master no
        // longer wants would otherwise swallow the NEXT push for the same
        // (peer, user) pair, since the upsert refreshes the payload only.
        $this->delegationRequests?->dropRequestsFor($this->masterPeerId, $userId);

        $delegations = $this->adminDel->getActiveDelegationsForUser($userId);
        foreach ($delegations as $d) {
            /** @var string $dId */
            $dId = is_string($d['id'] ?? null) ? $d['id'] : '';
            /** @var string $dPeerId */
            $dPeerId = is_string($d['peer_id'] ?? null) ? $d['peer_id'] : '';
            if ($dId !== '' && $dPeerId === $this->masterPeerId) {
                $this->adminDel->revoke($dId);
                $this->audit->logAdminDelegation($this->masterPeerId, $userId, 'revoke');
                break;
            }
        }
    }

    /**
     * Land an inbound grant request on the leaf's consent posture (S-tunnel-011).
     *
     * Two doors, and which one opens is a LEAF-local fact — never a field of
     * the frame:
     *
     *  - auto-consent ON (the operator's explicit opt-in): the pre-lane
     *    posture, the master's word writes the privilege row directly;
     *  - auto-consent OFF (the shipped default): the payload becomes a PENDING
     *    row in `federation_admin_delegation_requests` and an audit line, and
     *    `federation_admin_delegations` — the table an authorization decision
     *    reads — is not touched. {@see
     *    \Phlix\Hub\Federation\FederationAdminDelegationConsent::confirm()} is
     *    the only door to a privilege row.
     *
     * The store is a hard dependency of the gated path: unwired means the
     * request has nowhere honest to go, and writing the privilege instead
     * would be the exact fail-OPEN this step exists to close. So an unwired
     * store refuses, with its own audit reason, the same fail-closed posture
     * R17-07 ratified for an unwired `localUserProbe`.
     */
    private function acceptAdminDelegationGrant(string $userId): void
    {
        if ($this->adminDelegationAutoConsent()) {
            $this->adminDel->grant(Ids::uuidV4(), $this->masterPeerId, $userId);
            $this->audit->logAdminDelegation($this->masterPeerId, $userId, 'grant');

            return;
        }

        $requests = $this->delegationRequests;
        if ($requests === null) {
            $this->refuseAdminDelegation('admin_delegation_consent_store_unwired', [
                'peer_id' => $this->masterPeerId,
                'user_id' => $userId,
            ]);

            return;
        }

        $requests->recordRequest(Ids::uuidV4(), $this->masterPeerId, $userId, 'grant');
        $this->audit->logAdminDelegationRequested($this->masterPeerId, $userId, 'grant');
    }

    /**
     * Loud, audited refusal of an admin-delegation payload that failed the
     * validation-before-write law — mirrors refuseHelloAck()'s posture at the
     * payload layer: RELAY warning + snake_case audit reason, zero persistence.
     *
     * @param array<string, string> $context Machine-readable refusal detail.
     */
    private function refuseAdminDelegation(string $reason, array $context): void
    {
        LoggerFactory::get(LogChannels::RELAY)->warning(
            'FederationPeerManager: admin delegation refused — ' . $reason,
            $context,
        );
        $this->audit->logFailedAuth($reason, $context);
    }

    /**
     * Start the heartbeat timer — sends the generic HEARTBEAT (0x06) every 15 seconds.
     *
     * @return void
     */
    private function startHeartbeatTimer(): void
    {
        $this->cancelHeartbeatTimer();

        $self = $this;
        $this->heartbeatTimerId = Timer::add(
            15,
            static function () use ($self): void {
                // S312: the tick rides the resident loop; a throwing
                // encode/send/store read is contained into the link
                // teardown (the ladder re-establishes), never into
                // Worker::stopAll(250).
                try {
                    $self->sendHeartbeat();
                } catch (Throwable $e) {
                    $self->containLeafCallback($e, 'heartbeat tick');
                }
            },
        );
    }

    /**
     * Send a generic HEARTBEAT (0x06) binary frame to the master hub.
     *
     * Liveness on the federation link rides the envelope-neutral HEARTBEAT
     * frame, not the retired HUB_HEARTBEAT (0x0B) type — see the
     * "Federation envelope law" paragraph of docs/websockets.md (the
     * retired 0x09-0x0F wire types and HEARTBEAT 0x06 carrying liveness
     * for every surface are stated there, with the 0x06 row in that doc's
     * "Frame type catalog" table) and the @deprecated annotations on
     * RelayFrameType::HUB_HEARTBEAT in phlix-shared.
     *
     * @return void
     */
    private function sendHeartbeat(): void
    {
        if ($this->masterConnection === null) {
            return;
        }

        $frame = $this->encoder->encodeFederation(RelayFrameType::HEARTBEAT, 0, '');
        $this->trackAndRecordOutbound($this->masterConnection->send($frame), $frame, 'heartbeat');

        // H-2: refresh the LOCAL mirror session row by peer id (see
        // handleHeartbeat for why the master's session UUID matches nothing
        // in this database).
        if ($this->masterPeerId !== '') {
            try {
                $this->sessions->touchHeartbeatByPeerId($this->masterPeerId);
                // SH-048 (#3): a healthy write clears the failure ledger —
                // the throttle counts CONSECUTIVE failures.
                $this->heartbeatMirrorFailures = 0;
            } catch (Throwable $e) {
                // Fail-soft is kept: the mirror row is a dashboard/lease
                // projection, never a link-transport dependency — the tick
                // must not die, and the RELAY frame above already landed.
                // Silence is what the review charged: a persistently-failing
                // mirror (quota, deadlock, dropped table) vanished for the
                // life of the resident process behind a bare `// Ignore`.
                // Warn on the first consecutive failure and every 20th tick
                // (~5 minutes at this cadence), the reconnectHoldAnnounced
                // one-line-per-window family.
                $this->heartbeatMirrorFailures++;
                if ($this->heartbeatMirrorFailures === 1 || $this->heartbeatMirrorFailures % 20 === 0) {
                    LoggerFactory::get(LogChannels::RELAY)->warning(
                        'FederationPeerManager: local heartbeat mirror write failed',
                        [
                            'peer_id' => $this->masterPeerId,
                            'consecutive_failures' => $this->heartbeatMirrorFailures,
                            'error' => $e->getMessage(),
                        ],
                    );
                }
            }
        }
    }

    /**
     * Cancel the active heartbeat timer.
     *
     * @return void
     */
    private function cancelHeartbeatTimer(): void
    {
        if ($this->heartbeatTimerId !== null) {
            try {
                Timer::del($this->heartbeatTimerId);
            } catch (Throwable) {
                // Already cancelled or invalid
            }
            $this->heartbeatTimerId = null;
        }
    }

    /**
     * Cancel the armed `hub_hello_ack` timeout (handshake completed or link gone).
     *
     * @return void
     */
    private function cancelAckTimeoutTimer(): void
    {
        if ($this->ackTimeoutTimerId !== null) {
            try {
                Timer::del($this->ackTimeoutTimerId);
            } catch (Throwable) {
                // One-shot already fired or invalid.
            }
            $this->ackTimeoutTimerId = null;
        }
    }

    /**
     * Schedule a reconnection attempt with exponential backoff.
     *
     * Backoff sequence: 5, 10, 20, 40, max RECONNECT_DELAY_CAP_SECONDS.
     *
     * M-7: a DELIBERATE disconnectFromMaster() closes the socket, which fires
     * this path through onClose — while the intentional flag is set, no
     * reconnect may be armed, and any already-armed one-shot is cancelled
     * when it finally fires.
     *
     * Disabled-window park (BEHAVIOR lane): when the tick fires while
     * `federation.enabled` is false, the callback re-arms at the cap instead
     * of letting the gated dial end the chain — one wake per cap, zero TCP
     * attempts, zero FEDERATION-repository reads. Precision (2026-10-05
     * review): each wake does perform ONE live `federation.enabled`
     * settings-store read (the resolver's per-call `hub_settings` SELECT —
     * uncached by design; the only memoized half is the config-file
     * default), so "zero repository reads" was never literally true of the
     * settings store, only of the peer/hub transport path. The ENABLED-path
     * ordering inside the
     * callback (clear flags → ladder increment → intentional check → dial)
     * is byte-preserved; the disabled check sits strictly between the M-7
     * guard and the dial, so every previously-reachable enabled sequence
     * still executes exactly the same statements in the same order.
     *
     * @return void
     */
    private function scheduleReconnect(): void
    {
        if ($this->intentionalDisconnect) {
            return;
        }

        // Prevent duplicate scheduling
        if ($this->reconnectScheduled) {
            return;
        }

        $this->reconnectScheduled = true;
        $this->cancelHeartbeatTimer();
        $this->cancelAckTimeoutTimer();

        // Clean up existing connection
        if ($this->masterConnection !== null) {
            try {
                $this->masterConnection->close();
            } catch (Throwable) {
                // Ignore
            }
            $this->masterConnection = null;
        }

        $this->sessionId = null;
        $this->channelVerified = false;

        $delay = $this->reconnectDelaySeconds;
        $self = $this;

        try {
            $this->reconnectTimerId = Timer::add(
                $delay,
                static function () use ($self, $delay): void {
                    $self->reconnectTimerId = null;
                    $self->reconnectScheduled = false;
                    $self->reconnectDelaySeconds = Backoff::nextStepped($delay, 2, self::RECONNECT_DELAY_CAP_SECONDS);

                    if ($self->intentionalDisconnect) {
                        return; // Operator dropped the link while we were waiting.
                    }

                    if (!$self->federationEnabled()) {
                        // Kill switch is down: park the chain at the cap rather
                        // than letting the gated dial be this chain's last tick.
                        $self->reconnectDelaySeconds = self::RECONNECT_DELAY_CAP_SECONDS;
                        $self->announceDisabledReconnectHold();
                        $self->scheduleReconnect();

                        return;
                    }

                    $self->reconnectHoldAnnounced = false;
                    // The dial may THROW before any socket exists (the
                    // establishConnection constructor line is outside its
                    // own catch, and since SH-066 the refusal usually lands
                    // even earlier — the malformed-peer-URL throw from
                    // buildMasterDialPlan admission; the https mapping since
                    // rides transport=ssl instead) or
                    // inside the guard chain (a settings/DB read failing at
                    // boot). An escape here dies the chain at best and
                    // crash-loops the worker at worst, so a throw re-arms
                    // the ladder instead of ending it. The enabled
                    // statement order inside this callback is unchanged.
                    try {
                        $self->connectToMaster();
                    } catch (Throwable $e) {
                        LoggerFactory::get(LogChannels::RELAY)->error(
                            'FederationPeerManager: reconnect tick threw — chain re-armed',
                            ['error' => $e->getMessage()],
                        );
                        $self->scheduleReconnect();
                    }
                },
                [],
                false,
            );
        } catch (Throwable $e) {
            // No Workerman timer runtime: roll the in-flight latch back before
            // propagating, so a swallowed arm attempt (the gated-dial site in
            // connectToMaster) can never strand the chain with
            // reconnectScheduled stuck true and no timer behind it.
            $this->reconnectScheduled = false;
            $this->reconnectTimerId = null;

            throw $e;
        }
    }

    /**
     * Announce — once per disabled window — that the reconnect chain is
     * parked at the capped backoff until federation is re-enabled.
     *
     * Deliberately a plain RELAY-channel log line, not an audit entry: the
     * enabled path's audit trail is untouched, the inbound
     * `FEDERATION_DISABLED` refusal law lives in FederationFrameHandler, and
     * the per-cap wake cadence must not spam. The reconnectHoldAnnounced
     * throttle resets when a tick proceeds past the gate (real dial attempt)
     * or the chain is torn down deliberately.
     *
     * @return void
     */
    private function announceDisabledReconnectHold(): void
    {
        if ($this->reconnectHoldAnnounced) {
            return;
        }

        $this->reconnectHoldAnnounced = true;

        LoggerFactory::get(LogChannels::RELAY)->info(
            'FederationPeerManager: reconnect chain parked — federation disabled; re-checking every '
            . self::RECONNECT_DELAY_CAP_SECONDS . 's, dials on the next tick after re-enable',
        );
    }

    /**
     * Classify an incoming frame payload as a text (JSON) CANDIDATE.
     *
     * S-tunnel-07 (phlix-hub-tunnel-013): this is a BYTE SNIFF, not a parse.
     * Text frames carry `json_encode` output, which never starts with
     * whitespace, so a text payload's first byte is always `{` or `[`; the
     * binary envelope head is `0x00` (big-endian sequence), which can never
     * collide with a delimiter. The classifier used to run a FULL
     * `Json::decodeInbound()` (default 512-level depth) on every arriving
     * payload purely to answer this yes/no — hostile garbage frames forced
     * an uncosted deep parse (bounded by nothing the budget gates), and
     * legitimate frames were then parsed a SECOND time at depth 4 by the
     * shape gate.
     *
     * The sniff is a CANDIDATE decision only: the single depth-4 parse in
     * {@see self::isProtocolShapedFrame()} stays the authority on whether a
     * candidate is protocol-shaped and chargeable. A payload starting `{`
     * or `[` that fails that parse is unshaped — the same fate the old
     * deep-classifier gave non-JSON junk, at 1/128th the depth bound.
     *
     * @param string $data Raw frame payload.
     *
     * @return bool True for text/JSON candidates, false for everything else.
     */
    private function isTextFrame(string $data): bool
    {
        if ($data === '') {
            return false;
        }

        return $data[0] === '{' || $data[0] === '[';
    }
}
