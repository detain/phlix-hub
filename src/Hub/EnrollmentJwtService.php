<?php

/**
 * Phlix hub component: Hub.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Hub;

use Phlix\Hub\Common\Logger\LogChannels;
use Phlix\Hub\Common\Logger\LoggerFactory;
use Phlix\Shared\Security\Base64Url;
use Phlix\Shared\Support\Json;

/**
 * Issues and validates Ed25519-signed enrollment JWTs for servers.
 *
 * Enrollment JWTs are distinct from user-session JWTs:
 *   - Algorithm: EdDSA (Ed25519) instead of HS256
 *   - Audience: "server" (not "hub")
 *   - Issuer: "phlix-hub"
 *   - Subject: server UUID assigned by the hub at claim time
 *   - TTL: 7 days (604800 seconds)
 *
 * The base64url codec arms are the shared kernel's ({@see Base64Url}) as of
 * wave S2 — same bijections, strict decode arm preserved — while the EdDSA
 * mint/verify pipeline and its machine-readable rejection reasons below are
 * hub-local law (HS256 has no share here).
 *
 * @package Phlix\Hub\Hub
  *
 * @api Test seam: substituted by createMock()/hand-written subclasses in tests/.
 */
class EnrollmentJwtService
{
    private const string ALGORITHM = 'EdDSA';
    private const string ISSUER = 'phlix-hub';
    private const string AUDIENCE = 'server';

    /** Fallback TTL (7 days) when no setting and no explicit override apply. */
    public const int DEFAULT_TTL = 604800;

    /**
     * Warn-once latch for the settings-outage notice in
     * {@see self::effectiveTtl()} (finding hub-once-033).
     */
    private bool $ttlFallbackAnnounced = false;

    /**
     * @param Ed25519KeyManager           $keyManager Key manager for signing.
     * @param string                      $hubBaseUrl Hub's public base URL
     *                                                (e.g. "https://hub.example.com").
     * @param HubSettingsRepository|null  $settings   Optional hub-settings store. When
     *                                                supplied, {@see createEnrollmentJwt()}
     *                                                resolves the EFFECTIVE
     *                                                `server.enrollment_ttl` on every
     *                                                mint, so an admin override applies
     *                                                to the next claim/renewal without a
     *                                                restart. Null in unit tests and the
     *                                                CLI, where {@see DEFAULT_TTL} applies.
     */
    public function __construct(
        private readonly Ed25519KeyManager $keyManager,
        private readonly string $hubBaseUrl,
        private readonly ?HubSettingsRepository $settings = null,
    ) {
    }

    /**
     * Effective enrollment-JWT TTL in seconds.
     *
     * Resolution order: the `server.enrollment_ttl` hub-settings override →
     * `config/server.php`'s `enrollment_ttl` → {@see DEFAULT_TTL}. Fail-safe:
     * a non-positive value degrades to the default rather than minting a
     * token that is already expired. Fail-short (finding hub-tunnel-038): an
     * unreachable store degrades to {@see self::outageTtl()} —
     * min(configured, default) — so a transient DB blip can shorten the
     * minted horizon but never lengthen it toward the max default.
     *
     * @return int Effective TTL in seconds; always > 0.
     */
    public function effectiveTtl(): int
    {
        if ($this->settings === null) {
            return self::DEFAULT_TTL;
        }

        try {
            /** @var mixed $value */
            $value = $this->settings->getEffective('server.enrollment_ttl');
        } catch (\Throwable $e) {
            // Store outage degrades FAIL-SHORT (finding hub-tunnel-038) —
            // announce it once per instance rather than silently (finding
            // hub-once-033), then mint at min(configured, DEFAULT_TTL).
            if (!$this->ttlFallbackAnnounced) {
                $this->ttlFallbackAnnounced = true;
                LoggerFactory::get(LogChannels::AUTH)->notice(
                    'enrollment-TTL settings read failed; fail-short TTL in effect',
                    ['key' => 'server.enrollment_ttl', 'error' => $e->getMessage()],
                );
            }

            return self::outageTtl($this->settings);
        }

        if (!is_numeric($value)) {
            return self::DEFAULT_TTL;
        }

        $ttl = (int) $value;

        return $ttl > 0 ? $ttl : self::DEFAULT_TTL;
    }

    /**
     * Fail-short TTL for a settings-store outage (finding hub-tunnel-038).
     *
     * The DB-backed override is unreadable during an outage, but the
     * boot-configured horizon in `config/server.php` (`enrollment_ttl`,
     * i.e. `HUB_ENROLLMENT_TTL`) is a plain file read and survives the blip.
     * Minting at {@see DEFAULT_TTL} regardless — the retired behaviour —
     * meant a transient DB failure could LENGTHEN every enrollment horizon
     * toward the 7-day maximum, silently overriding an operator's shorter
     * configured value at exactly the moment the hub is least healthy.
     * Degradation is therefore one-directional: the outage TTL is
     * min(configured, {@see DEFAULT_TTL}), so an outage can only ever shorten
     * a token's life, never extend it. When the configured value is itself
     * unreadable or not a positive number, the default applies (a token that
     * is already expired is the worse failure — the same fail-safe the
     * non-positive-override arm above keeps).
     *
     * @param HubSettingsRepository $settings Store whose override arm threw;
     *                                        only its file-backed
     *                                        {@see HubSettingsRepository::getDefault()}
     *                                        is consulted here.
     *
     * @return int Outage TTL in seconds; always > 0 and never above
     *             {@see DEFAULT_TTL}.
     */
    private static function outageTtl(HubSettingsRepository $settings): int
    {
        try {
            /** @var mixed $configured */
            $configured = $settings->getDefault('server.enrollment_ttl');
        } catch (\Throwable) {
            return self::DEFAULT_TTL;
        }

        if (!is_numeric($configured)) {
            return self::DEFAULT_TTL;
        }

        $ttl = (int) $configured;

        return $ttl > 0 ? min($ttl, self::DEFAULT_TTL) : self::DEFAULT_TTL;
    }

    /**
     * Mint an enrollment JWT for a newly claimed server.
     *
     * @param string   $serverId Hub-assigned server UUID.
     * @param int|null $ttl      Explicit TTL in seconds. `null` (the normal
     *                           case) resolves the effective
     *                           `server.enrollment_ttl` hub setting via
     *                           {@see effectiveTtl()}.
     *
     * @return string Encoded JWT signed with Ed25519.
     */
    public function createEnrollmentJwt(string $serverId, ?int $ttl = null): string
    {
        $ttl ??= $this->effectiveTtl();
        $now = time();
        $kid = $this->keyManager->getKid();
        $header = [
            'alg' => self::ALGORITHM,
            'typ' => 'JWT',
            'kid' => $kid,
        ];
        $payload = [
            'iss' => self::ISSUER,
            'sub' => $serverId,
            'aud' => self::AUDIENCE,
            'exp' => $now + $ttl,
            'iat' => $now,
            'kid' => $kid,
            'hub_base_url' => $this->hubBaseUrl,
            'server_id' => $serverId,
        ];

        $headerEncoded = Base64Url::encode(json_encode($header, JSON_THROW_ON_ERROR));
        $payloadEncoded = Base64Url::encode(json_encode($payload, JSON_THROW_ON_ERROR));

        $keyPair = $this->keyManager->getOrCreateKeyPair();
        /** @var non-empty-string $privateKey */
        $privateKey = $keyPair['private'];
        $signature = sodium_crypto_sign_detached(
            "{$headerEncoded}.{$payloadEncoded}",
            $privateKey,
        );
        $signatureEncoded = Base64Url::encode($signature);

        return "{$headerEncoded}.{$payloadEncoded}.{$signatureEncoded}";
    }

    /**
     * Validate an enrollment JWT and return the decoded payload.
     *
     * The `kid` is matched against the hub's currently-active signing keys: the
     * current key OR a still-valid (non-expired) previous key retained during a
     * rotation overlap window. The signature is then verified against the
     * public key for the matched kid, so a 7-day enrollment JWT minted just
     * before a rotation keeps validating until its overlap window lapses.
     *
     * DEFERRED (phlix-hub-tunnel-046, medium-term): revocation of a *single*
     * still-signable token would need a `jti` claim plus a per-server
     * token-epoch column validated by the consumers. Liveness is covered for
     * now without any wire change: deregistration severs live tunnels over the
     * hub-internal broker event (S-tunnel-19) and every HELLO re-validates the
     * `servers` row via RelaySessionManager::registerServer(). A jti
     * denylist/token-epoch scheme remains a future row if per-token revocation
     * without row deletion is ever required.
     *
     * @param string $token        The JWT to validate.
     * @param string $expectedKid  Expected key ID (from the token header matched against known keys).
     *
     * @return array<array-key, mixed>|null Decoded payload when valid; null when invalid/expired.
     *                                      (JSON-decoded, so keys are array-key;
     *                                      every consumer narrows per-field.)
     */
    public function validateEnrollmentJwt(string $token, string $expectedKid): ?array
    {
        return $this->inspectEnrollmentJwt($token, $expectedKid)['payload'];
    }

    /**
     * Classify WHY an enrollment JWT fails validation, without the payload.
     *
     * Wire-facing callers use this to answer with the truthful reason instead
     * of labelling every rejection "expired": a forged signature, a malformed
     * token, and an unknown kid are operationally distinct from a token that
     * simply aged out.
     *
     * @return string One of 'valid', 'unknown_kid', 'malformed', 'bad_signature', 'expired'.
     */
    public function classifyEnrollmentJwt(string $token, string $expectedKid): string
    {
        return $this->inspectEnrollmentJwt($token, $expectedKid)['reason'];
    }

    /**
     * Verify + decode an enrollment JWT, reporting both the payload (only on
     * success) and a machine-readable failure reason.
     *
     * @return array{payload: array<array-key, mixed>|null, reason: string}
     */
    private function inspectEnrollmentJwt(string $token, string $expectedKid): array
    {
        // Resolve the kid to one of the hub's currently-active public keys
        // (current or non-expired previous). An unknown/expired kid is rejected.
        $publicKey = $this->keyManager->getPublicKeyForKid($expectedKid);
        if ($publicKey === null || $publicKey === '') {
            return ['payload' => null, 'reason' => 'unknown_kid'];
        }

        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            return ['payload' => null, 'reason' => 'malformed'];
        }

        [$headerEncoded, $payloadEncoded, $signatureEncoded] = $parts;

        // Pin alg/typ from the header BEFORE verifying the signature so a
        // forged token can't downgrade to `alg:none` or swap in a different
        // algorithm (alg-confusion). We only ever sign enrollment JWTs with
        // EdDSA, so reject anything else outright.
        //
        // The header is unauthenticated bytes, so it is parsed at a small
        // explicit depth — {@see JwtHeader::kid()}'s cap-2 precedent, widened
        // to 4 (the estate's small-cap idiom) which still admits only three
        // bracket levels, far below the seam's 512 default. Every header this
        // hub mints is a flat {alg,typ,kid} object, so deeper nesting is a
        // structural impossibility for legitimate tokens: the seam's
        // depth-exhaustion rethrow lands on 'malformed' BEFORE the signature
        // check, instead of letting a hostile document drive recursive-descent
        // parsing on the unauthenticated path — or, with alg/typ/kid crafted
        // to pass, push the request all the way into sodium verification.
        try {
            /** @var mixed $header */
            $header = Json::decodeInbound(Base64Url::decode($headerEncoded, true), 4);
        } catch (\JsonException) {
            return ['payload' => null, 'reason' => 'malformed'];
        }
        if (!is_array($header)) {
            return ['payload' => null, 'reason' => 'malformed'];
        }
        if (($header['alg'] ?? null) !== self::ALGORITHM) {
            return ['payload' => null, 'reason' => 'malformed'];
        }
        if (isset($header['typ']) && $header['typ'] !== 'JWT') {
            return ['payload' => null, 'reason' => 'malformed'];
        }
        // The header kid must match the kid we resolved the key under, so an
        // attacker can't present a token signed under key A while passing kid B.
        if (($header['kid'] ?? null) !== $expectedKid) {
            return ['payload' => null, 'reason' => 'malformed'];
        }

        $signature = Base64Url::decode($signatureEncoded, true);

        if ($signature === '') {
            return ['payload' => null, 'reason' => 'bad_signature'];
        }

        $message = "{$headerEncoded}.{$payloadEncoded}";
        if (!sodium_crypto_sign_verify_detached($signature, $message, $publicKey)) {
            return ['payload' => null, 'reason' => 'bad_signature'];
        }

        try {
            /** @var mixed $payload */
            $payload = Json::decodeInbound(Base64Url::decode($payloadEncoded, true));
        } catch (\JsonException) {
            return ['payload' => null, 'reason' => 'malformed'];
        }
        if (!is_array($payload)) {
            return ['payload' => null, 'reason' => 'malformed'];
        }

        if (($payload['iss'] ?? '') !== self::ISSUER) {
            return ['payload' => null, 'reason' => 'malformed'];
        }
        if (($payload['aud'] ?? '') !== self::AUDIENCE) {
            return ['payload' => null, 'reason' => 'malformed'];
        }
        if (($payload['exp'] ?? 0) < time()) {
            return ['payload' => null, 'reason' => 'expired'];
        }

        return ['payload' => $payload, 'reason' => 'valid'];
    }

    /**
     * Get the JWKS URL for this hub.
     */
    public function getHubJwksUrl(): string
    {
        return rtrim($this->hubBaseUrl, '/') . '/.well-known/jwks.json';
    }

    /**
     * Get the hub's base URL.
     */
    public function getHubBaseUrl(): string
    {
        return rtrim($this->hubBaseUrl, '/');
    }
}
