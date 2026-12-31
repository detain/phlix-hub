<?php

/**
 * Phlix hub component: Federation.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Federation;

use InvalidArgumentException;
use Phlix\Hub\Common\Logger\AuditLogger;
use Phlix\Hub\Common\Logger\LogChannels;
use Phlix\Hub\Common\Logger\LoggerFactory;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Common\Support\Ids;
use Phlix\Hub\Hub\Ed25519KeyManager;
use Phlix\Hub\Relay\FrameEncoder;
use Phlix\Shared\Relay\RelayFrameType;
use Phlix\Shared\Support\Json;
use Throwable;
use Workerman\Connection\ConnectionInterface;

use function json_encode;

/**
 * Handles incoming federation frames on the master hub.
 *
 * Parses JSON text frames for the handshake (`hub_hello` and
 * `hub_hello_auth`) and binary frames for HEARTBEAT (0x06), DISCONNECTED (0x07),
 * and DATA (0x05) envelopes (library-share offers pushed by a leaf).
 *
 * Identity model (C-1(3)): every WS route carries a hub-identity UUID in
 * the path; {@see FederationHubRepository::getPeerById()} resolves it
 * against BOTH the local peer row id and the peer-bound `leaf_hub_id`, so
 * the connection's transport identity always maps to exactly one local
 * peer row. Frame handlers address sessions/shares by that resolved LOCAL
 * row id — never by the raw path value.
 *
 * H-4 mutual proof-of-key: knowing a peer's public_key/identifiers is NOT
 * authentication — anyone can replay them. The handshake is now a signed
 * ceremony: `hub_hello_ack` carries a fresh session nonce plus an Ed25519
 * signature over the canonical ACK string made with THIS hub's keypair, and
 * the leaf must answer with `hub_hello_auth` signing {session_id, nonce,
 * leaf_hub_id} with the private key belonging to its REGISTERED public_key.
 * Only after that proof verifies does the channel flip to VERIFIED in the
 * connection manager; until then every DATA payload (offers, shares,
 * admin-delegation) is dropped and audited. Canonical byte strings live in
 * {@see FederationHandshake} so both roles sign/verify the exact same form —
 * and the leaf's proof must arrive on the very socket still registered for
 * that peer: a late `hub_hello_auth` replayed over a superseded connection is
 * refused ('handshake_stale_connection'), never stamped onto the replacement.
 *
 * @package Phlix\Hub\Federation
 */
final class FederationFrameHandler
{
    private FrameEncoder $encoder;

    /**
     * Drop counters for the previously-silent frame-loss paths (finding
     * hub-once-069): logged first-drop + every-20th so a hostile or broken
     * peer cannot spam the relay channel, yet the outage stays visible.
     */
    private int $unknownFrameDrops = 0;

    /** @see self::$unknownFrameDrops */
    private int $malformedDataDrops = 0;

    /**
     * Drop counter for binary frames carried by a SUPERSEDED connection
     * (finding hub-tunnel-029): the binary twin of the text lane's
     * `handshake_stale_connection` refusal, throttled on the same first +
     * every-20th law as the sibling drop counters.
     *
     * @see self::noteStaleCarrierDrop()
     */
    private int $staleCarrierDrops = 0;

    /**
     * Aggregate counter for the FEDERATION_DISABLED kill-switch text-frame
     * refusals (finding hub-tunnel-014): replaces the per-frame audit DB write
     * with a file log + counter, so an unauthenticated peer driving a churned
     * socket cannot amplify this arm into DB writes (the M-HUB-11 law this
     * class already states for the pre-proof HELLO_AUTH refusals).
     *
     * @see self::noteKillSwitchRefusal()
     */
    private int $killSwitchRefusals = 0;

    /**
     * Statuses from which a `hub_hello` is accepted. 'pending' is the first
     * hello; 'connected' re-attaches after a crash that never fired onClose
     * (registerSession retires the stale live row); 'disconnected' is the
     * normal reconnect after a clean drop or a reap. 'suspended' is the
     * operator kill-switch and stays rejected (C-1(2) — the old gate only
     * accepted 'pending', so no peer could EVER reconnect).
     */
    private const HELLO_ACCEPTED_STATUSES = ['pending', 'connected', 'disconnected'];

    /**
     * hub-tunnel-010: hard bound on the number of `shares[]` entries ONE
     * DATA frame may carry — a frame is charged a single token-bucket unit
     * and must not buy unbounded per-entry work on either side of the link.
     * Enforced IDENTICALLY at both sinks (master side
     * {@see self::handleDataFrame()}, leaf side
     * {@see FederationPeerManager::handleDataFrame()}): an over-cap frame
     * is dropped whole — revocation and delegation legs included — and
     * audited under the same event name, `federation_data_frame_shares_over_cap`.
     * The leaf reads THIS constant rather than carrying its own copy, so
     * the symmetry is structural, not a convention two files maintain.
     *
     * Origin of the bound: DATA payloads ride the relay binary lane, whose
     * per-frame payload ceiling is {@see \Phlix\Hub\Relay\FrameDecoder::MAX_BUFFER_SIZE}
     * (131072 bytes). The worst-case LEGITIMATE entry — three CHAR(36)
     * UUIDs, a 255-byte `library_name` (the sink's own
     * MAX_LIBRARY_NAME_BYTES valve), `readwrite`, status — serialises to
     * roughly 460 JSON bytes, so at most ~285 entries can physically fit
     * one frame at all. 256 is the largest power of two under that
     * physical ceiling: a frame AT the cap still fits the wire buffer even
     * at worst-case entry size, while the cap itself sits far above any
     * real per-peer library count (media hubs have dozens of libraries,
     * not hundreds) and inside the estate's batch-size family
     * (100/500/1000). Producers chunk their pushes at this cap
     * ({@see self::pushLibrarySharesToLeaf()} and
     * {@see FederationPeerManager::replayActiveOutgoingShares()}), so the
     * sink drop fires only against oversized or hostile frames — never
     * against a legitimate share set.
     */
    public const int MAX_SHARE_ENTRIES_PER_DATA_FRAME = 256;

    /**
     * The `$enabledResolver` seam in its stored form (hub-tunnel-065).
     *
     * It used to be a nullable-`mixed` slot that every read re-tested
     * with `is_callable()` — a type the checker could not see, so a wiring bug
     * (a resolver that is not callable at all) was indistinguishable from "no
     * resolver configured" and silently kept the always-on admission posture.
     * Callability is now proven ONCE, at the constructor boundary, and
     * normalised into a Closure; the reader below only ever asks whether the
     * seam is wired.
     *
     * @var (\Closure(): bool)|null
     */
    private readonly ?\Closure $enabledResolver;

    /**
     * @param FederationHubRepository          $hubRepo        Hub repository for peer lookups.
     * @param FederationSessionManager         $sessions       Session manager for federation sessions.
     * @param FederationLibraryShareRepository $libraryShares  Library shares repository.
     * @param FederationConnectionManager      $connMgr        Connection manager for active WS connections.
     * @param AuditLogger                      $audit          Audit logger for federation events.
     * @param Ed25519KeyManager                $keyManager     This hub's Ed25519 keypair (master ACK signing).
     * @param (callable(): bool)|null          $enabledResolver LIVE reader of
     *        `federation.enabled` (HubSettingsResolvers::bool, fail-safe to the
     *        boot flag). Null (unit tests) keeps the pre-setting always-on
     *        behavior. When false: text frames close with 'federation_disabled'
     *        and binary frames (HEARTBEAT/DATA/DISCONNECTED) are dropped — the
     *        :8805 listener itself stays bound because its socket is created in
     *        the pre-fork master; unbinding it needs a process restart. Typed
     *        `?callable` rather than `mixed`: the engine validates callability
     *        once here and the seam is stored as a `?\Closure` (hub-tunnel-065).
     */
    public function __construct(
        private readonly FederationHubRepository $hubRepo,
        private readonly FederationSessionManager $sessions,
        private readonly FederationLibraryShareRepository $libraryShares,
        private readonly FederationConnectionManager $connMgr,
        private readonly AuditLogger $audit,
        private readonly Ed25519KeyManager $keyManager,
        ?callable $enabledResolver = null,
    ) {
        $this->encoder         = new FrameEncoder();
        $this->enabledResolver = $enabledResolver === null
            ? null
            : \Closure::fromCallable($enabledResolver);
    }

    /**
     * Whether the federation subsystem currently accepts peer traffic.
     */
    private function federationEnabled(): bool
    {
        $resolver = $this->enabledResolver;

        return $resolver !== null ? $resolver() : true;
    }

    /**
     * Total FEDERATION_DISABLED text-frame refusals counted by this process
     * (finding hub-tunnel-014). The aggregate behind {@see
     * self::noteKillSwitchRefusal()}'s throttled file log: an operator sees the
     * outage in the relay channel and the count in metrics without one audit
     * row per unauthenticated frame.
     */
    public function getKillSwitchRefusals(): int
    {
        return $this->killSwitchRefusals;
    }

    /**
     * Count one kill-switch text-frame refusal and attribute it in the file
     * log. Throttled to first + every 20th like the sibling hot-path counters
     * (the M-HUB-11 amplification law and FederationConnectionManager's
     * noteEvictionRefusal): an attacker driving this arm at the connect-limit
     * must not amplify into a log flood, and — the point of hub-tunnel-014 —
     * must not amplify into a DB write. NO audit row: the peer here is
     * pre-auth, so the file log is the honest venue; audit rows belong to
     * identities and this socket has none.
     */
    private function noteKillSwitchRefusal(string $hubId): void
    {
        ++$this->killSwitchRefusals;

        if ($this->killSwitchRefusals === 1 || $this->killSwitchRefusals % 20 === 0) {
            $this->log()->warning('FederationFrameHandler: text frame refused, federation disabled', [
                'hub_id' => $hubId,
                'total_refused' => $this->killSwitchRefusals,
                'audit' => 'suppressed-pre-auth',
            ]);
        }
    }

    /**
     * Handle an incoming text frame (`hub_hello` / `hub_hello_ack` / `hub_hello_auth`).
     *
     * Returns null to keep the connection open, or a string error message
     * to send back and close the connection.
     *
     * The ARRIVING connection object is threaded through: the H-4 `hub_hello_auth`
     * proof is bound to its carrier socket (identity-of-proof-carrier), so
     * the handler must know WHICH connection delivered the bytes instead of
     * re-resolving by hubId and stamping whatever is registered now.
     *
     * @param string              $hubId       Peer hub UUID (from route param).
     * @param string              $jsonPayload Raw JSON text frame payload.
     * @param ConnectionInterface $connection  The Workerman WS connection the frame arrived on.
     * @param array<array-key, mixed>|null $decodedEnvelope Pre-parsed envelope handed over by the
     *        ingress seam (hub-tunnel-027, the leaf out-param idiom): the master-side twin of
     *        {@see \Phlix\Hub\Federation\FederationPeerManager::handleMessage()}. When non-null the
     *        bytes are ALREADY depth-4-parsed and are never decoded a second time; null (direct
     *        callers, the documented 3-arg contract) keeps the historical self-parsing posture.
     *
     * @return string|null Error message if the connection should be rejected, null otherwise.
     */
    public function handleTextFrame(
        string $hubId,
        string $jsonPayload,
        ConnectionInterface $connection,
        ?array $decodedEnvelope = null,
    ): ?string {
        // W5: whole-subsystem kill switch, checked before any state read.
        // hub-tunnel-014: this arm is fully unauthenticated, so it must NOT
        // write an audit DB row per frame — file log + aggregate counter only;
        // DB audit rows are reserved for authenticated transitions.
        if (!$this->federationEnabled()) {
            $this->noteKillSwitchRefusal($hubId);

            return 'federation_disabled';
        }

        if ($decodedEnvelope !== null) {
            // hub-tunnel-027: the seam already parsed at this same depth-4
            // ceiling and proved the envelope is an array — dispatch it
            // without touching json_decode again.
            $decoded = $decodedEnvelope;
        } else {
            try {
                /** @var mixed $decoded */
                $decoded = Json::decodeInbound($jsonPayload, 4);
            } catch (Throwable) {
                return 'Invalid JSON payload';
            }

            if ($decoded === null) {
                // Malformed bytes: the seam's documented null arm. The wire close
                // reason stays byte-identical to the historical throw arm.
                return 'Invalid JSON payload';
            }

            if (!is_array($decoded)) {
                return 'Invalid frame payload';
            }
        }

        /** @var mixed $type */
        $type = $decoded['type'] ?? null;
        if (!is_string($type)) {
            return 'Missing frame type';
        }

        return match ($type) {
            'hub_hello' => $this->handleHubHello($hubId, $decoded),
            'hub_hello_auth' => $this->handleHelloAuth($hubId, $decoded, $connection),
            // 'hub_hello_ack' is deliberately NOT dispatched here: the master
            // never receives ACKs from itself (leaf-side handling lives in
            // FederationPeerManager::handleHelloAck()), so an inbound ACK on
            // this role is ignored exactly like an unknown frame.
            default => null, // Unknown text frames are ignored
        };
    }

    /**
     * Handle an incoming binary frame.
     *
     * hub-tunnel-029: the ARRIVING connection object rides along, exactly as
     * the text lane does — every arm below acts on the connection RESOLVED by
     * hub id, so without the carrier the handler could not tell a frame
     * delivered by the live socket from one delivered by a superseded one.
     *
     * @param string              $hubId      Peer hub UUID (from route param).
     * @param string              $payload    Decoded binary payload.
     * @param int                 $frameType  RelayFrameType value.
     * @param ConnectionInterface $connection The Workerman WS connection the frame arrived on.
     *
     * @return void
     */
    public function handleBinaryFrame(
        string $hubId,
        string $payload,
        int $frameType,
        ConnectionInterface $connection,
    ): void {
        // W5: disabled subsystem drops every inbound binary frame
        // (HEARTBEAT / DISCONNECTED / DATA) without touching session state.
        if (!$this->federationEnabled()) {
            return;
        }

        try {
            $type = RelayFrameType::fromValue($frameType);
        } catch (Throwable $e) {
            // Unknown frame type — ignore the frame, but say so (finding
            // hub-once-069): the drop used to be fully silent.
            $this->unknownFrameDrops++;
            if ($this->unknownFrameDrops === 1 || $this->unknownFrameDrops % 20 === 0) {
                $this->log()->info('Federation inbound binary frame dropped: unknown frame type', [
                    'route_hub_id' => $hubId,
                    'frame_type' => $frameType,
                    'payload_bytes' => strlen($payload),
                    'drop_count' => $this->unknownFrameDrops,
                    'error' => $e->getMessage(),
                ]);
            }

            return;
        }

        // Identity-of-carrier law (hub-tunnel-029), binary twin of the text
        // lane's `handshake_stale_connection` guard in handleHelloAuth():
        // capture the object, compare by identity, a stale carrier is inert.
        // The arms below resolve their target by hub id, so a frame delivered
        // over a SUPERSEDED socket used to act on the SUCCESSOR — a stale
        // DISCONNECTED tore down the live link's session and unmap'd its
        // socket, and stale DATA rode a verification stamp its carrier never
        // earned. Refusal posture mirrors the pre-proof text arm: throttled
        // file log, no audit row — a socket this process no longer registers
        // carries no authenticated identity (M-HUB-11 amplification law).
        if ($this->connMgr->getConnection($hubId) !== $connection) {
            $this->noteStaleCarrierDrop($hubId, $frameType);

            return;
        }

        match ($type) {
            RelayFrameType::HEARTBEAT => $this->handleHeartbeat($hubId),
            RelayFrameType::DISCONNECTED => $this->handleDisconnected($hubId, $payload),
            // M-5: leaf → master library-share pushes arrive as DATA frames.
            // Previously a silent no-op that made one whole sync direction
            // non-functional.
            RelayFrameType::DATA => $this->handleDataFrame($hubId, $payload),
            default => null,
        };
    }

    /**
     * Count one stale-carrier binary-frame drop and attribute it in the file
     * log (finding hub-tunnel-029). Throttled to first + every 20th like the
     * sibling hot-path counters: a peer driving bytes over a dead socket must
     * not amplify this arm into a log flood, and the venue stays the file log
     * alone because the carrier has no identity to audit.
     */
    private function noteStaleCarrierDrop(string $hubId, int $frameType): void
    {
        ++$this->staleCarrierDrops;

        if ($this->staleCarrierDrops === 1 || $this->staleCarrierDrops % 20 === 0) {
            $this->log()->warning('Federation inbound binary frame dropped: superseded carrier connection', [
                'route_hub_id' => $hubId,
                'frame_type' => $frameType,
                'drop_count' => $this->staleCarrierDrops,
                'audit' => 'suppressed-stale-carrier',
            ]);
        }
    }

    /**
     * Handle `hub_hello` from a connecting (or reconnecting) leaf hub.
     *
     * Validates the peer key lookup, cross-checks the reported hub identity
     * against the bound one, and answers with a SIGNED `hub_hello_ack`
     * carrying a fresh single-use nonce (H-4). The HELLO itself is
     * STATELESS (S-tunnel-05): it persists nothing — no leaf_hub_id binding,
     * no session row, no peer-status write. The self-declared `hub_id` is a
     * claim, not a proof; identity binding and all DB presence move to
     * {@see handleHelloAuth()}, gated on the leaf's Ed25519 proof. Share
     * pushes and the connect-audit likewise ride the verified leg only.
     *
     * @param string                  $leafHubId Peer hub UUID (from route).
     * @param array<array-key, mixed> $decoded   Decoded JSON payload (JSON-decoded,
     *                                           so keys are array-key until each
     *                                           field is narrowed per-guard).
     *
     * @return string|null Error message to reject, or null to accept.
     */
    private function handleHubHello(string $leafHubId, array $decoded): ?string
    {
        // Minors campaign M-HUB-11: version gate FIRST — before the key
        // lookup, before identity reconciliation, before any state read. A
        // peer claiming a protocol this build does not speak is refused with
        // a logger warning only: pre-auth frames must not write audit rows
        // (a churned socket could amplify DB writes), and the refusal string
        // travels back through the controller's close path as a machine
        // reason. An absent field is legacy (version 1) and proceeds.
        /** @var mixed $rawVersion */
        $rawVersion = $decoded[FederationHandshake::PROTOCOL_VERSION_FIELD] ?? null;
        if (!FederationHandshake::acceptsProtocolVersion($rawVersion)) {
            $this->log()->warning('Federation HELLO rejected: unsupported protocol version', [
                'route_hub_id' => $leafHubId,
                'claimed_version' => json_encode($rawVersion, JSON_THROW_ON_ERROR),
            ]);

            return 'protocol_version_mismatch';
        }

        /** @var mixed $rawPublicKey */
        $rawPublicKey = $decoded['public_key'] ?? null;
        /** @var mixed $rawHubId */
        $rawHubId = $decoded['hub_id'] ?? null;

        if (!is_string($rawPublicKey) || $rawPublicKey === '') {
            return 'Invalid peer key';
        }

        // Look up peer by public key
        $peer = $this->hubRepo->getPeerByPublicKey($rawPublicKey);
        if ($peer === null) {
            return 'Invalid peer key';
        }

        // L-6: the leaf's own hub id is mandatory in `hub_hello` — it is the
        // anchor of the identity cross-check (C-1(3)) and the value that WILL
        // be bound once the leaf's signed proof arrives in `hub_hello_auth`
        // (S-tunnel-05: HELLO claims, AUTH proves). Checked AFTER the key
        // lookup so an unknown key still fails as 'Invalid peer key'.
        if (!is_string($rawHubId) || $rawHubId === '') {
            return 'Missing hub_id';
        }

        /** @var string $peerId */
        $peerId = $peer['id'];
        /** @var string $peerStatus */
        $peerStatus = is_string($peer['status'] ?? null) ? $peer['status'] : 'pending';

        if ($peerStatus === 'suspended') {
            return 'Peer suspended';
        }

        if (!in_array($peerStatus, self::HELLO_ACCEPTED_STATUSES, true)) {
            return 'Peer not registered';
        }

        // Identity cross-check (L-6 / C-1(3), tightened by S-tunnel-05): once
        // bound, the hub_id a peer reports must never change — a mismatch means
        // key/identity confusion and the link is refused loudly. An UNBOUND
        // peer is no longer bound here: `hub_hello` is an unsigned claim, so
        // binding waits for the signature-verified leaf_hub_id in
        // handleHelloAuth() (the master half of H-4's proof-before-claims,
        // mirroring the leaf-side handleHelloAck() law). A HELLO from an
        // unbound peer therefore writes nothing at all.
        /** @var string $boundHubId */
        $boundHubId = is_string($peer['leaf_hub_id'] ?? null) ? $peer['leaf_hub_id'] : '';
        if ($boundHubId !== '' && $boundHubId !== $rawHubId) {
            $this->log()->error('Federation HELLO rejected: hub_id does not match bound identity', [
                'peer_id' => $peerId,
                'bound_hub_id' => $boundHubId,
                'reported_hub_id' => $rawHubId,
            ]);
            return 'Peer hub_id mismatch';
        }

        // L-6: resolve the connection BEFORE answering, so a missing
        // registration can never leave state behind with no ACK sent.
        $conn = $this->connMgr->getConnection($leafHubId);
        if ($conn === null) {
            return 'Connection not registered';
        }

        // Get master hub ID
        $hubConfig = $this->hubRepo->getHubConfig();
        /** @var string $masterHubId */
        $masterHubId = is_array($hubConfig)
            ? (is_string($hubConfig['id'] ?? null) ? $hubConfig['id'] : '')
            : '';

        // H-4: mint a fresh single-use nonce for this ceremony. The leaf
        // signs it back in `hub_hello_auth`; consumeHandshake() retires it, so a
        // replayed proof can never re-verify. The ceremony id is a pure
        // in-memory handle (S-tunnel-05): no federation_sessions row is
        // minted until the proof verifies in handleHelloAuth(). beginHandshake
        // itself prunes any handshake this peer had pending, so a re-HELLO
        // over a flapped socket can never stack ceremonies.
        $ceremonyId = Ids::uuidV4();
        $nonce = FederationHandshake::newNonce();
        $this->sessions->beginHandshake($ceremonyId, $peerId, $nonce);

        // Send SIGNED `hub_hello_ack` (master's proof of key possession).
        $this->sendHelloAck(
            $conn,
            $ceremonyId,
            $masterHubId,
            $nonce,
            ['library_shares', 'relay', 'admin_delegation'],
            $peerId,
        );

        // Session row, peer-status write, shares and the connect-audit all
        // wait for the leaf's `hub_hello_auth` proof — until the channel
        // flips VERIFIED the link is inert (handleDataFrame drops) and the
        // peer's DB presence is untouched.
        return null;
    }

    /**
     * Handle `hub_hello_auth` from a leaf — the leaf half of the H-4 ceremony.
     *
     * The leaf proves possession of the private key belonging to its
     * REGISTERED public key by signing the canonical
     * {session_id, nonce, leaf_hub_id} string. S-tunnel-05 fixes the order
     * of operations to proof-before-claims: the signature is verified BEFORE
     * any identity reconciliation, and only proven bytes may bind
     * federation_peers.leaf_hub_id (an unbound peer adopts the signed
     * `leaf_hub_id`; an already-bound peer must match it — the refusal fires
     * on mismatch ONLY when a binding exists). The session row and
     * peer-status write also move here, gated on verification, so every
     * pre-proof refusal is silent on the database (file log only — the
     * M-HUB-11 amplification law, see handleHubHello()). Success flips the
     * connection to VERIFIED, persists the peer's DB presence, pushes
     * pending shares, and audits the connect; a POST-proof failure (a real
     * security event) keeps the audited refusal path.
     *
     * @param string                  $hubId      Peer hub UUID (from route).
     * @param array<array-key, mixed> $decoded    Decoded JSON payload (JSON-decoded,
     *                                            so keys are array-key until each
     *                                            field is narrowed per-guard).
     * @param ConnectionInterface     $connection The socket the AUTH bytes arrived on.
     *
     * @return string|null Error message to reject, or null to accept.
     */
    private function handleHelloAuth(string $hubId, array $decoded, ConnectionInterface $connection): ?string
    {
        /** @var mixed $rawSessionId */
        $rawSessionId = $decoded['session_id'] ?? null;
        /** @var mixed $rawSignature */
        $rawSignature = $decoded['signature'] ?? null;
        /** @var mixed $rawLeafHubId */
        $rawLeafHubId = $decoded['leaf_hub_id'] ?? null;

        if (
            !is_string($rawSessionId) || $rawSessionId === ''
            || !is_string($rawSignature) || $rawSignature === ''
            || !is_string($rawLeafHubId) || $rawLeafHubId === ''
        ) {
            return 'Invalid hello_auth payload';
        }

        $peer = $this->hubRepo->getPeerById($hubId);
        if ($peer === null) {
            return 'Unknown peer';
        }

        /** @var string $peerId */
        $peerId = $peer['id'];
        /** @var string $peerName */
        $peerName = is_string($peer['name'] ?? null) ? $peer['name'] : 'unknown';
        /** @var string $peerUrl */
        $peerUrl = is_string($peer['url'] ?? null) ? $peer['url'] : '';
        /** @var string $peerPublicKey */
        $peerPublicKey = is_string($peer['public_key'] ?? null) ? $peer['public_key'] : '';
        /** @var string $boundHubId */
        $boundHubId = is_string($peer['leaf_hub_id'] ?? null) ? $peer['leaf_hub_id'] : '';

        $conn = $this->connMgr->getConnection($hubId);
        if ($conn === null) {
            return 'Connection not registered';
        }

        // Identity-of-proof-carrier (H-4 defense-in-depth): the AUTH bytes
        // must arrive on the very socket that is STILL registered for this
        // hub. Resolving the stamp target by hubId alone would let a late
        // proof delivered over a SUPERSEDED socket verify its replacement.
        // Like the relay flow-control arms (phlix-server RelayConsumer), the
        // law is capture-the-object and compare by identity — a stale
        // carrier is inert. Checked BEFORE the nonce burn so a stale frame
        // cannot burn the live ceremony's proof, and markVerified's own
        // superseded-guard stays as the last line. Workerman's single-threaded
        // loop makes this check→stamp window atomic within the process.
        if ($conn !== $connection) {
            $this->refuseHelloAuthPreProof($peerId, 'handshake_stale_connection');
            return 'HELLO_AUTH refused: proof arrived on a superseded connection';
        }

        // Single-use nonce burn: unknown/expired session or an already
        // consumed nonce both land here (replay of a valid proof included).
        $pending = $this->sessions->consumeHandshake($rawSessionId);
        if ($pending === null || $pending['peer_id'] !== $peerId) {
            $this->refuseHelloAuthPreProof($peerId, 'handshake_unknown_or_replayed');
            return 'HELLO_AUTH refused: no pending handshake for this session';
        }

        // S-tunnel-05 (proof-before-claims, master half of the leaf-side
        // handleHelloAck() law): verify the signature FIRST. The canonical
        // string binds {session_id, nonce, leaf_hub_id}, so a passing verify
        // means the peer's REGISTERED key vouched for exactly this claimed
        // identity — reconciliation and binding only ever run over proven
        // bytes. A forged or mis-signed proof is refused pre-proof: loud in
        // the file log, silent on the audit database.
        //
        // hub-tunnel-024: the canonical builders now refuse a CR/LF-bearing
        // component (the join character must stay a law of the builder, not
        // an assumption about callers), and `session_id`/`leaf_hub_id` here
        // are wire-supplied. The throw is caught at the seam and lands on the
        // SAME pre-proof refusal path as a bad signature — a hostile frame
        // must never reach the S312 barrier just to cost a socket teardown.
        try {
            $canonical = FederationHandshake::helloAuthCanonical($rawSessionId, $pending['nonce'], $rawLeafHubId);
        } catch (InvalidArgumentException) {
            $this->refuseHelloAuthPreProof($peerId, 'handshake_malformed_component');

            return 'HELLO_AUTH refused: canonical component carries CR/LF';
        }

        if (!FederationHandshake::verify($canonical, $rawSignature, $peerPublicKey)) {
            $this->refuseHelloAuthPreProof($peerId, 'handshake_proof_failed');
            return 'HELLO_AUTH verification failed';
        }

        // Identity reconciliation over PROVEN bytes: an already-bound peer
        // must speak its bound id — a mismatch after a valid signature is a
        // real security event and keeps the full audited refusal. An unbound
        // peer is bound FROM the signed payload below.
        if ($boundHubId !== '' && $boundHubId !== $rawLeafHubId) {
            $this->refuseHelloAuthPostProof($peerId, $peerName, $peerUrl, 'handshake_identity_mismatch');
            return 'HELLO_AUTH refused: leaf_hub_id does not match the bound identity';
        }

        if ($boundHubId === '') {
            // The binding S-tunnel-05 retired from `hub_hello` lands here:
            // the leaf's hub id is persisted only once its private key has
            // vouched for the value.
            $this->hubRepo->setPeerLeafHubId($peerId, $rawLeafHubId);
        }

        if (!$this->connMgr->markVerified($hubId, $conn)) {
            // Socket was replaced mid-ceremony; this proof vouches for a dead
            // connection and must not mark the successor verified.
            $this->refuseHelloAuthPostProof($peerId, $peerName, $peerUrl, 'handshake_connection_superseded');
            return 'HELLO_AUTH refused: connection superseded during handshake';
        }

        // S-tunnel-05: the peer's database presence BEGINS here. Session row
        // and peer-status write run only after the proof verified — until
        // this point the ceremony has touched no table (M-HUB-11 law).
        $this->sessions->registerSession($peerId);
        $this->hubRepo->updatePeerStatus($peerId, 'connected');

        $this->log()->info('Federation channel verified', [
            'peer_id' => $peerId,
            'route_hub_id' => $hubId,
        ]);

        // Channel is live AND authenticated — release the deferred work.
        $hubConfig = $this->hubRepo->getHubConfig();
        /** @var string $masterHubId */
        $masterHubId = is_array($hubConfig)
            ? (is_string($hubConfig['id'] ?? null) ? $hubConfig['id'] : '')
            : '';
        $this->pushLibrarySharesToLeaf($conn, $masterHubId, $peerId);

        $this->audit->logHubConnect($peerId, $peerName, $peerUrl, true);

        return null;
    }

    /**
     * Refusal for a `hub_hello_auth` failure that happens BEFORE the proof
     * verified (stale carrier, unknown/replayed ceremony, bad signature).
     *
     * S-tunnel-05, under the M-HUB-11 law stated in handleHubHello():
     * pre-auth frames must not write audit rows — an unauthenticated peer
     * driving a churned socket could amplify these into DB writes. The event
     * is loud in the file log (the operator's record) and silent everywhere
     * the peer controls persistence.
     *
     * @param string $peerId Local federation_peers.id.
     * @param string $reason Machine-readable refusal reason.
     */
    private function refuseHelloAuthPreProof(string $peerId, string $reason): void
    {
        $this->log()->error('Federation HELLO_AUTH refused', [
            'peer_id' => $peerId,
            'reason' => $reason,
            'audit' => 'suppressed-pre-proof',
        ]);
    }

    /**
     * Refusal for a `hub_hello_auth` failure that happens AFTER the proof
     * verified (identity mismatch over a valid signature, connection
     * superseded mid-ceremony). The peer has authenticated with its
     * registered key, so this is a real security event: it keeps the full
     * audited refusal path.
     *
     * @param string $peerId Local federation_peers.id.
     * @param string $peerName Peer display name.
     * @param string $peerUrl  Peer URL.
     * @param string $reason   Machine-readable refusal reason.
     */
    private function refuseHelloAuthPostProof(string $peerId, string $peerName, string $peerUrl, string $reason): void
    {
        $this->log()->error('Federation HELLO_AUTH refused', [
            'peer_id' => $peerId,
            'reason' => $reason,
        ]);
        $this->audit->logHubConnect($peerId, $peerName, $peerUrl, false, $reason);
        $this->audit->logFailedAuth('federation_handshake_' . $reason, ['peer_id' => $peerId]);
    }

    /**
     * Handle a HEARTBEAT (0x06) frame.
     *
     * H-2: the heartbeat must refresh the session row ADDRESSED BY PEER —
     * the old code passed the hub UUID to touchHeartbeat() which matches on
     * the session UUID, updated 0 rows, and let the reaper kill live links.
     *
     * Convergence: when no live session exists any more (the maintenance
     * worker reaped it while the socket stayed open), the master sends
     * DISCONNECTED and drops the WS so the leaf reconnects and re-hellos
     * instead of lingering as a zombie. (The reaper itself runs in a
     * different process and cannot close sockets; this is the in-process
     * detection point.) The same arm also retires a STALE pending handshake
     * — a leaf heartbeating mid-ceremony past
     * {@see FederationSessionManager::PENDING_HANDSHAKE_TIMEOUT_SECONDS}
     * gets DISCONNECTED{hello_auth_timeout} and re-hellos clean
     * (minors campaign M-HUB-11). S-tunnel-05 adds the mirror arm: while a
     * ceremony is FRESH-pending the master has intentionally persisted no
     * session row yet (post-verify writes), so a heartbeat landing in that
     * window is a no-op — it must not be misread as a reaped session and
     * closed with the dishonest `session_expired` reason.
     *
     * @param string $hubId Peer hub UUID (from route param).
     *
     * @return void
     */
    private function handleHeartbeat(string $hubId): void
    {
        $conn = $this->connMgr->getConnection($hubId);
        if ($conn === null) {
            return;
        }

        $peer = $this->hubRepo->getPeerById($hubId);
        if ($peer === null) {
            return;
        }

        /** @var string $peerId */
        $peerId = $peer['id'];

        // Minors campaign M-HUB-11: a half-open ceremony must not linger. The
        // leaf that received our signed ACK but never sent `hub_hello_auth`
        // keeps heartbeating — the SOCKET is alive but the CHANNEL never was
        // verified, and touchHeartbeat would happily keep refreshing a session
        // that nothing may flow on (unverified links drop DATA). Retire the
        // ceremony and close the link; the leaf re-hellos on its next tick.
        if ($this->sessions->isPendingHandshakeStale($peerId)) {
            $this->log()->warning('Federation heartbeat on stale pending handshake — closing half-open ceremony', [
                'peer_id' => $peerId,
                'route_hub_id' => $hubId,
            ]);
            $this->sessions->abandonHandshakesForPeer($peerId);
            $this->closeZombieLink($conn, 'hello_auth_timeout', $peerId);

            return;
        }

        // S-tunnel-05: mid-ceremony (fresh, unexpired handshake pending) the
        // HELLO leg writes no session row any more, so there is nothing to
        // touch — and touching nothing is NOT proof of a dead session. Let
        // the ceremony run its course; the stale arm above bounds it at
        // PENDING_HANDSHAKE_TIMEOUT_SECONDS.
        if ($this->sessions->hasFreshPendingHandshake($peerId)) {
            return;
        }

        if ($this->sessions->touchHeartbeatByPeerId($peerId)) {
            return;
        }

        $this->log()->warning('Federation heartbeat on reaped session — closing zombie link', [
            'peer_id' => $peerId,
            'route_hub_id' => $hubId,
        ]);

        $this->closeZombieLink($conn, 'session_expired', $peerId);
    }

    /**
     * Shared heartbeat-teardown path (minors campaign M-HUB-11): send a
     * DISCONNECTED frame carrying the machine reason, unmap the connection
     * identity-scoped, and close the socket. Both dead-link arms (reaped
     * session, stale half-open ceremony) converge here so the wire and the
     * unmap order can never drift between them.
     *
     * S-tunnel-009 r1 (verdict minor 2): the DISCONNECTED frame is master
     * egress too — it is charged at the send site (strlen of the exact buffer
     * handed to send()) like the ACK and the hello-time share replay, closing
     * the third FrameHandler send path the r1 docblock named as a gap.
     *
     * @param ConnectionInterface $conn    The zombie WS connection.
     * @param string              $reason  Machine-readable disconnect reason.
     * @param string              $peerId  Local peer row the frame rides (egress key).
     *
     * @return void
     */
    private function closeZombieLink(ConnectionInterface $conn, string $reason, string $peerId): void
    {
        $frame = $this->encoder->encodeFederation(
            RelayFrameType::DISCONNECTED,
            0,
            json_encode(['reason' => $reason], JSON_THROW_ON_ERROR),
        );

        $this->connMgr->removeConnectionByConn($conn);
        try {
            $conn->send($frame);

            // hub-tunnel-022 (S-tunnel-009 r1): charged only when the write
            // was attempted — a throw means the socket was already gone and
            // the frame crossed no wire, so there is nothing to bill.
            $this->chargeMasterEgress($peerId, strlen($frame));
        } catch (Throwable) {
            // Socket already gone — the close below is the authoritative step.
        }

        try {
            $conn->close();
        } catch (Throwable) {
            // Already closed.
        }
    }

    /**
     * Handle a DISCONNECTED (0x07) frame (leaf says goodbye).
     *
     * @param string $hubId   Peer hub UUID.
     * @param string $payload Frame payload (JSON {reason}).
     *
     * @return void
     */
    private function handleDisconnected(string $hubId, string $payload): void
    {
        $conn = $this->connMgr->getConnection($hubId);
        if ($conn === null) {
            return;
        }

        $reason = 'unknown';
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
            // Use default reason
        }

        // Identity-scoped unmap so a racing close cannot evict a newer conn.
        $this->connMgr->removeConnectionByConn($conn);

        // hub-tunnel-013: the DB block sits inside the try so a failing
        // session/audit write can never strand an open, unmapped socket —
        // the unmap above already happened and the close below is the
        // authoritative teardown step. The reason reaching the audit row is
        // clamped at the boundary (AuditLogger::logHubDisconnect), so the
        // historical 1406 trigger is gone; this catch is the belt for every
        // other way a DB write can fail.
        try {
            // Find and close the session for the RESOLVED local peer row.
            $peer = $this->hubRepo->getPeerById($hubId);
            if ($peer !== null) {
                /** @var string $peerId */
                $peerId = $peer['id'];
                $session = $this->sessions->getActiveSession($peerId);
                if ($session !== null) {
                    /** @var string $sessionId */
                    $sessionId = is_string($session['id']) ? $session['id'] : '';
                    if ($sessionId !== '') {
                        $this->sessions->closeSession($sessionId);
                    }
                }
                /** @var string $peerName */
                $peerName = is_string($peer['name'] ?? null) ? $peer['name'] : 'unknown';
                $this->audit->logHubDisconnect($peerId, $peerName, $reason);
            }
        } catch (Throwable $e) {
            // The DB is precisely the sink that just refused us — attribute
            // the failure on the file channel and close anyway.
            $this->log()->error('Federation DISCONNECTED teardown: audit write failed, closing anyway', [
                'route_hub_id' => $hubId,
                'error' => $e->getMessage(),
            ]);
        }

        try {
            $conn->close();
        } catch (Throwable) {
            // Already closed.
        }
    }

    /**
     * React to a federation WS connection closing (called by the controller's
     * onClose so DB state converges with socket state — M-6).
     *
     * The removal is identity-checked: a late close from a SUPERSEDED
     * connection must neither unmap the new registration nor mark the peer
     * disconnected while the new link is live.
     *
     * @param string              $hubId Peer hub UUID the connection was dialed under.
     * @param ConnectionInterface $conn  The Workerman WS connection that closed.
     *
     * @return void
     */
    public function handleConnectionClosed(string $hubId, ConnectionInterface $conn): void
    {
        if (!$this->connMgr->removeConnectionByConn($conn)) {
            return; // Stale close for a replaced connection — leave state alone.
        }

        $peer = $this->hubRepo->getPeerById($hubId);
        if ($peer === null) {
            return;
        }

        /** @var string $peerId */
        $peerId = $peer['id'];

        $session = $this->sessions->getActiveSession($peerId);
        if ($session !== null) {
            /** @var string $sessionId */
            $sessionId = is_string($session['id'] ?? null) ? $session['id'] : '';
            if ($sessionId !== '') {
                $this->sessions->closeSession($sessionId); // Peer → 'disconnected'.
            }
        } elseif (is_string($peer['status'] ?? null) && $peer['status'] === 'connected') {
            $this->hubRepo->updatePeerStatus($peerId, 'disconnected');
        }

        /** @var string $peerName */
        $peerName = is_string($peer['name'] ?? null) ? $peer['name'] : 'unknown';
        $this->audit->logHubDisconnect($peerId, $peerName, 'connection_closed');
    }

    /**
     * Send a SIGNED `hub_hello_ack` to a newly connected leaf hub (H-4 master leg).
     *
     * The signature is an Ed25519 detached signature (base64) over the
     * canonical ACK string {@see FederationHandshake::helloAckCanonical()},
     * made with this hub's keypair. The leaf verifies it against the master
     * peer row's registered public key before trusting anything the ACK
     * asserts — an unsigned or foreignly-signed ACK is refused with backoff.
     *
     * @param ConnectionInterface $conn          Leaf WS connection.
     * @param string              $sessionId     Federation session UUID.
     * @param string              $masterHubId   This hub's UUID ('' when unconfigured).
     * @param string              $nonce         Fresh single-use handshake nonce.
     * @param array<string>       $capabilities  Supported federation features.
     * @param string              $peerId        Local peer row the ACK rides (egress key).
     *
     * @return void
     */
    private function sendHelloAck(
        ConnectionInterface $conn,
        string $sessionId,
        string $masterHubId,
        string $nonce,
        array $capabilities,
        string $peerId,
    ): void {
        $keyPair = $this->keyManager->getOrCreateKeyPair();
        $signature = FederationHandshake::sign(
            FederationHandshake::helloAckCanonical($sessionId, $masterHubId, $nonce),
            $keyPair['private'],
        );

        $payload = json_encode([
            'type' => 'hub_hello_ack',
            FederationHandshake::PROTOCOL_VERSION_FIELD => FederationHandshake::PROTOCOL_VERSION,
            'session_id' => $sessionId,
            'master_hub_id' => $masterHubId,
            'role' => 'master',
            'capabilities' => $capabilities,
            'nonce' => $nonce,
            'signature' => $signature,
        ], JSON_THROW_ON_ERROR);

        $conn->send($payload);

        // hub-tunnel-022 (S-tunnel-009): the master's own egress is charged at
        // the send site, strlen of the exact buffer handed to send() — the
        // same law the leaf's trackAndRecordOutbound() follows (the WS-layer
        // framing overhead Workerman adds below is outside both).
        $this->chargeMasterEgress($peerId, strlen($payload));
    }

    /**
     * Charge master egress against the peer's session accumulator.
     *
     * hub-tunnel-022 (S-tunnel-009): the finding is that the master's send
     * sites recorded nothing, so federation byte accounting under-reported
     * master egress while the leaf mirror row counted its own sends. Every
     * send in THIS class now charges — the signed `hub_hello_ack`, the
     * hello-time share replay, and (r1 minor 2) the heartbeat-teardown
     * DISCONNECTED frame. Bytes land in the in-memory per-peer accumulator
     * ({@see FederationSessionManager::recordBytesOutByPeerId()}) — no
     * per-frame DB round-trip, the S-tunnel-009 law.
     *
     * Fail-quiet by the S-tunnel-27 byte-accounting barrier law: a lost tally
     * must never cost the resident :8805 worker a frame it already wrote.
     */
    private function chargeMasterEgress(string $peerId, int $bytes): void
    {
        if ($peerId === '') {
            return;
        }

        try {
            $this->sessions->recordBytesOutByPeerId($peerId, $bytes);
        } catch (Throwable) {
            // Accounting is best-effort; the frame already crossed the wire.
        }
    }

    /**
     * Push the active library shares TARGETED AT one peer to its leaf WS.
     *
     * M-5: each offer carries `peer_id` = THIS hub's own federation_hubs.id
     * (the offering identity). The leaf rewrites it to its LOCAL peer row id
     * of the master before persisting — a wire id from one hub's row space is
     * meaningless as a foreign key in the other's.
     *
     * Misdelivery guard: the query filters on the LOCAL peer row this
     * connection resolved to at `hub_hello`. An unfiltered push used to broadcast
     * every leaf's shares to every connecting peer, rewriting each offer's
     * identity to the wrong target — shares meant for A landing in B's
     * offer inbox.
     *
     * @param ConnectionInterface $conn          Leaf WS connection.
     * @param string              $originHubId   This (master) hub's own UUID.
     * @param string              $targetPeerId  Local federation_peers.id of the connecting leaf.
     *
     * @return void
     */
    private function pushLibrarySharesToLeaf(ConnectionInterface $conn, string $originHubId, string $targetPeerId): void
    {
        $activeShares = $this->libraryShares->getActiveOutgoingSharesForPeer($targetPeerId);
        if ($activeShares === []) {
            return;
        }

        if ($originHubId === '') {
            $this->log()->warning('Federation share push skipped: master hub has no configured id');
            return;
        }

        // hub-tunnel-010 producer law: chunk the push at the sink's entry
        // cap so a legitimate share set larger than one frame still
        // converges — the sink drop fires only against oversized or
        // hostile frames, never against this hub's own honest replay.
        foreach (array_chunk($activeShares, self::MAX_SHARE_ENTRIES_PER_DATA_FRAME) as $chunk) {
            /** @var list<array<string, mixed>> $chunk */
            $sharePayload = json_encode([
                'shares' => array_map(
                    /** @param array<string, mixed> $share @return array<string, mixed> */
                    static fn (array $share): array => [
                        'id' => $share['id'],
                        // Wire identity: the ORIGINATING hub's own id (see docblock).
                        'peer_id' => $originHubId,
                        'library_id' => $share['library_id'],
                        'library_name' => $share['library_name'],
                        'permission' => $share['permission'],
                        'status' => $share['status'],
                    ],
                    $chunk,
                ),
            ], JSON_THROW_ON_ERROR);

            // Encode as a binary relay frame through the guarded federation
            // encoder (S-tunnel-15 r2: same bytes as plain encode for seq 0,
            // plus the federation head-byte seq law at the sending site).
            $frame = $this->encoder->encodeFederation(RelayFrameType::DATA, 0, $sharePayload);
            $conn->send($frame);

            // hub-tunnel-022 (S-tunnel-009): master egress charged at the push
            // send site too — strlen of the exact buffer handed to send()
            // (the encoded relay frame, which is what the leaf's own
            // trackAndRecordOutbound measures on its mirror), per chunk.
            $this->chargeMasterEgress($targetPeerId, strlen($frame));
        }
    }

    /**
     * Handle a DATA frame from a leaf — library-share offers and revocations.
     *
     * M-5 (was a no-op that made leaf → master share sync non-functional).
     * The sender's LOCAL peer row is resolved from the transport identity
     * (the route id this connection registered under) and used as the offer
     * FK — the wire `peer_id` is treated only as a cross-check against the
     * bound `leaf_hub_id`, never trusted as a row reference.
     *
     * H-4 unverified-channel gate: offers/shares/admin payloads are dropped
     * (and audited) until this socket completed the mutual proof ceremony —
     * transport liveness alone authorises nothing.
     *
     * @param string $hubId   Peer hub UUID (route).
     * @param string $payload Raw JSON payload.
     *
     * @return void
     */
    private function handleDataFrame(string $hubId, string $payload): void
    {
        if (!$this->connMgr->isVerified($hubId)) {
            $this->log()->warning('Federation DATA frame dropped: channel not yet verified', [
                'route_hub_id' => $hubId,
            ]);
            $this->audit->logFailedAuth('federation_data_frame_before_verification', [
                'route_hub_id' => $hubId,
            ]);
            return;
        }

        try {
            /** @var mixed $data */
            $data = Json::decodeInbound($payload, 4);
        } catch (Throwable $e) {
            // Malformed DATA payload — dropped, but now audible (finding
            // hub-once-069), rate-limited like the unknown-type path.
            $this->malformedDataDrops++;
            if ($this->malformedDataDrops === 1 || $this->malformedDataDrops % 20 === 0) {
                $this->log()->info('Federation DATA frame payload dropped: malformed JSON', [
                    'route_hub_id' => $hubId,
                    'payload_bytes' => strlen($payload),
                    'drop_count' => $this->malformedDataDrops,
                    'error' => $e->getMessage(),
                ]);
            }

            return;
        }

        if (!is_array($data)) {
            $this->malformedDataDrops++;
            if ($this->malformedDataDrops === 1 || $this->malformedDataDrops % 20 === 0) {
                $this->log()->info('Federation DATA frame payload dropped: non-object JSON', [
                    'route_hub_id' => $hubId,
                    'payload_bytes' => strlen($payload),
                    'drop_count' => $this->malformedDataDrops,
                ]);
            }

            return;
        }

        $peer = $this->hubRepo->getPeerById($hubId);
        if ($peer === null) {
            return;
        }

        /** @var string $peerId */
        $peerId = $peer['id'];
        /** @var string $boundHubId */
        $boundHubId = is_string($peer['leaf_hub_id'] ?? null) ? $peer['leaf_hub_id'] : '';

        if (isset($data['shares']) && is_array($data['shares'])) {
            // hub-tunnel-010 leg 1 (master sink): one DATA frame is charged
            // ONE token-bucket unit, so it may not buy unbounded per-entry
            // work. An over-cap frame is dropped WHOLE — the revocation and
            // delegation legs below never run for it — and audited under the
            // same event name the leaf sink emits. Symmetric law, shared
            // constant (see MAX_SHARE_ENTRIES_PER_DATA_FRAME).
            $shareEntries = array_values($data['shares']);
            if (count($shareEntries) > self::MAX_SHARE_ENTRIES_PER_DATA_FRAME) {
                $this->log()->warning('Federation DATA frame dropped: shares[] over cap', [
                    'peer_id' => $peerId,
                    'route_hub_id' => $hubId,
                    'share_count' => count($shareEntries),
                    'cap' => self::MAX_SHARE_ENTRIES_PER_DATA_FRAME,
                ]);
                $this->audit->logFailedAuth('federation_data_frame_shares_over_cap', [
                    'peer_id' => $peerId,
                    'share_count' => count($shareEntries),
                ]);

                return;
            }

            /** @var list<array<array-key, mixed>> $offers */
            $offers = [];

            /** @var mixed $share */
            foreach ($shareEntries as $share) {
                if (!is_array($share)) {
                    continue;
                }

                /** @var mixed $wirePeerId */
                $wirePeerId = $share['peer_id'] ?? null;

                // hub-tunnel-025: the discriminator valve. A DECLARED
                // peer_id that is not a string used to fall through the
                // is_string() guard untouched — the provenance cross-check
                // was silently skipped for precisely the frames that most
                // deserved it. Present-but-not-string is now refused;
                // ABSENT stays tolerated (the local FK below is stamped
                // from the transport identity either way).
                if (array_key_exists('peer_id', $share) && !is_string($wirePeerId)) {
                    $this->log()->warning('Federation share offer skipped: peer_id discriminator is not a string', [
                        'peer_id' => $peerId,
                        'bound_hub_id' => $boundHubId,
                    ]);
                    continue;
                }

                if (is_string($wirePeerId) && $boundHubId !== '' && $wirePeerId !== $boundHubId) {
                    $this->log()->warning('Federation share offer skipped: peer_id mismatch', [
                        'peer_id' => $peerId,
                        'bound_hub_id' => $boundHubId,
                        'wire_peer_id' => $wirePeerId,
                    ]);
                    continue;
                }

                /** @var array<string, mixed> $offer */
                $offer = $share;
                $offer['peer_id'] = $peerId; // Local FK, resolved from transport.
                $offers[] = $offer;
            }

            // hub-tunnel-010 leg 3 (master sink): ONE batched upsert per
            // frame, not one INSERT per entry — the :8805 worker is a
            // count=1 hot path. The repository parses each offer with the
            // same valve; a frame whose every entry is malformed costs zero
            // queries.
            if ($offers !== []) {
                $this->libraryShares->handleIncomingOffers($offers);
            }
        }

        // Leaf revoked one of its outgoing shares → drop the local offer row.
        // Scoped by the transport-resolved local peer FK: a wire share id is
        // only unique per offering peer, never globally (item: hardening).
        if (isset($data['share_id']) && is_string($data['share_id'])) {
            $this->libraryShares->deleteIncomingOffer($data['share_id'], $peerId);
        }
    }

    /**
     * Relay-channel logger (the federation WS rides the relay transport).
     */
    private function log(): StructuredLogger
    {
        return LoggerFactory::get(LogChannels::RELAY);
    }
}
