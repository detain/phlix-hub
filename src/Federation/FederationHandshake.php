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
use Phlix\Shared\Security\Base64Url;
use SodiumException;

use function base64_decode;
use function base64_encode;
use function hex2bin;
use function preg_match;
use function random_bytes;
use function sodium_crypto_sign_detached;
use function sodium_crypto_sign_verify_detached;
use function str_repeat;
use function strpbrk;
use function strtr;
use function strlen;
use function strtolower;

/**
 * Canonical byte strings + Ed25519 proofs for the federation handshake (H-4).
 *
 * Peer identity used to be knowledge-of-identifier: `hub_hello` carried a
 * self-declared `public_key` string, and any hub that knew that (public)
 * value completed the handshake. This class is the SINGLE definition of the
 * material each side signs, so master and leaf can never drift:
 *
 *   - `hub_hello_ack` proof:  master signs {session_id, master_hub_id, nonce}
 *                             with its own Ed25519 hub key.
 *   - `hub_hello_auth` proof: leaf signs {session_id, nonce, leaf_hub_id} with
 *                             the private half of its REGISTERED public_key,
 *                             and echoes the master's fresh per-session nonce
 *                             back — binding the proof to exactly one
 *                             handshake session.
 *
 * Both proofs are sodium "detached" Ed25519 signatures, base64-encoded on
 * the wire. Verification keys are read from the peer rows' `public_key`
 * column, which has always been an operator-supplied string — see
 * {@see normalizePublicKey()} for the accepted encodings.
 *
 * Channel binding — deliberately NOT bound, deferred by design (finding
 * phlix-hub-tunnel-028, S-tunnel-08). The canonical strings above bind
 * session ids and nonces, never TLS channel material (no RFC 5929
 * channel-binding fingerprint): an active on-path adversary on a PLAINTEXT
 * :8805 link can relay the ceremony untouched and complete it for both
 * ends. That gap is what the M22 posture family (dial- and listen-side
 * advisories and the HUB_FEDERATION_REQUIRE_TLS mandate, fail-closed on
 * both ends) exists to make an operator decision instead of a silent
 * property of the link. Binding the channel INTO these canonicals is the
 * stronger cure and stays on the books: it is a hub↔hub wire change — the
 * material each side signs differs, so old and new builds cannot complete a
 * handshake across the line — and must ride a PROTOCOL_VERSION bump under
 * the M-HUB-11 negotiation law above (a version disagreement is refused,
 * never half-spoken). Until it is funded with that compatibility path, the
 * wire stays exactly as defined here.
 *
 * @package Phlix\Hub\Federation
 */
final class FederationHandshake
{
    /**
     * Federation wire protocol version this build speaks, carried on the
     * handshake frames as `protocol_version`.
     *
     * Negotiation law (M-HUB-11): the field is OPTIONAL on the wire for
     * backward compatibility. A peer that omits it is treated as speaking
     * version 1 (every hub released before this constant exists does exactly
     * that). A peer that SENDS a value other than this constant is refused
     * on both legs with reason `protocol_version_mismatch` — silence is
     * legacy, disagreement is not. Bumping this constant without adding a
     * compatibility path deliberately breaks links with older builds: that
     * is the point of negotiating rather than hoping.
     */
    public const PROTOCOL_VERSION = 1;

    /** Wire key carrying {@see PROTOCOL_VERSION} on `hub_hello` and `hub_hello_ack`. */
    public const PROTOCOL_VERSION_FIELD = 'protocol_version';

    /** Domain-separation prefix for the `hub_hello_ack` proof (never on the wire). */
    private const HELLO_ACK_DOMAIN = 'phlix-federation/hello-ack/v1';

    /** Domain-separation prefix for the `hub_hello_auth` proof (never on the wire). */
    private const HELLO_AUTH_DOMAIN = 'phlix-federation/hello-auth/v1';

    /** Ed25519 verification key length in bytes (sodium SIGNED_PUBLICKEYBYTES). */
    private const PUBLIC_KEY_BYTES = 32;

    /** Detached Ed25519 signature length in bytes (sodium SIGNED_BYTES). */
    private const SIGNATURE_BYTES = 64;

    /**
     * Decide whether a handshake frame's claimed protocol version is acceptable.
     *
     * Implements the single negotiation law shared by the master and leaf
     * legs: an ABSENT field (null) is a legacy peer speaking version 1 and is
     * accepted; a PRESENT field must equal {@see PROTOCOL_VERSION} exactly —
     * anything else (wrong number, string, float, object) is a disagreement
     * and is refused. Hand-built test payloads omitting the field stay green
     * by this rule; forged or future-versioned payloads trip it.
     *
     * @param mixed $rawValue Raw `protocol_version` value from the decoded frame (null when absent).
     *
     * @return bool True when the frame's version may proceed through the handshake.
     */
    public static function acceptsProtocolVersion(mixed $rawValue): bool
    {
        if ($rawValue === null) {
            return true; // Legacy peer — the field simply did not exist before versioning.
        }

        return $rawValue === self::PROTOCOL_VERSION;
    }

    /**
     * Generate a fresh handshake nonce (32 random bytes, base64url, no padding).
     *
     * The nonce is minted by the master at `hub_hello` time, lives in the session's
     * pending-handshake state, and is consumed (single-use) when the leaf's
     * `hub_hello_auth` proof is checked — replays of a completed proof fail.
     *
     * @return string Nonce token.
     */
    public static function newNonce(): string
    {
        return self::base64UrlEncode(random_bytes(self::PUBLIC_KEY_BYTES));
    }

    /**
     * Canonical bytes a master signs for `hub_hello_ack`: {session_id, master_hub_id, nonce}.
     *
     * @param string $sessionId  Federation session UUID minted for this handshake.
     * @param string $masterHubId Master hub's own federation_hubs.id ('' when unconfigured).
     * @param string $nonce      Fresh per-session nonce carried in the same ACK.
     *
     * @return string Exact byte string fed to the Ed25519 signer.
     *
     * @throws InvalidArgumentException when any component carries CR/LF
     *         (hub-tunnel-024 — see {@see containsCrLf()}).
     */
    public static function helloAckCanonical(string $sessionId, string $masterHubId, string $nonce): string
    {
        self::assertShapeCleanComponents([
            'session_id' => $sessionId,
            'master_hub_id' => $masterHubId,
            'nonce' => $nonce,
        ]);

        return self::HELLO_ACK_DOMAIN . "\n" . $sessionId . "\n" . $masterHubId . "\n" . $nonce;
    }

    /**
     * Canonical bytes a leaf signs for `hub_hello_auth`: {session_id, nonce, leaf_hub_id}.
     *
     * @param string $sessionId  Session UUID from the verified `hub_hello_ack`.
     * @param string $nonce      Nonce echoed from that same `hub_hello_ack`.
     * @param string $leafHubId  This leaf's own federation_hubs.id.
     *
     * @return string Exact byte string fed to the Ed25519 signer.
     *
     * @throws InvalidArgumentException when any component carries CR/LF
     *         (hub-tunnel-024 — see {@see containsCrLf()}).
     */
    public static function helloAuthCanonical(string $sessionId, string $nonce, string $leafHubId): string
    {
        self::assertShapeCleanComponents([
            'session_id' => $sessionId,
            'nonce' => $nonce,
            'leaf_hub_id' => $leafHubId,
        ]);

        return self::HELLO_AUTH_DOMAIN . "\n" . $sessionId . "\n" . $nonce . "\n" . $leafHubId;
    }

    /**
     * Whether a string carries CR or LF (hub-tunnel-024, shape valve).
     *
     * The canonical byte strings join their fields with "\n", so a component
     * that itself contains a newline (or a lone CR) could shift the field
     * boundaries of the signed material — the signature pins both sides, so
     * exploitability is minimal, but the boundary must be a LAW of the
     * builder rather than an assumption about callers. Every id/nonce that
     * legitimately appears in a canonical is UUID/base64url shaped and
     * never carries control bytes; anything that does is refused.
     *
     * @param string $value Canonical component (wire-supplied or minted).
     *
     * @return bool True when the component carries CR or LF and must never
     *              reach a canonical join.
     */
    public static function containsCrLf(string $value): bool
    {
        return strpbrk($value, "\r\n") !== false;
    }

    /**
     * Refuse every CR/LF-bearing component of a canonical before joining.
     *
     * @param array<string, string> $components Canonical field name => raw value.
     *
     * @throws InvalidArgumentException naming the first offending field.
     */
    private static function assertShapeCleanComponents(array $components): void
    {
        foreach ($components as $field => $value) {
            if (self::containsCrLf($value)) {
                throw new InvalidArgumentException(
                    'FederationHandshake: canonical component ' . $field . ' carries CR/LF and is refused.',
                );
            }
        }
    }

    /**
     * Sign canonical bytes with a raw 64-byte sodium secret key; base64 for the wire.
     *
     * @param string $canonical Bytes from {@see helloAckCanonical()}/{@see helloAuthCanonical()}.
     * @param string $secretKey Raw Ed25519 secret key (sodium SIGNED_SECRETKEYBYTES).
     *
     * @return string Standard-base64 detached signature.
     */
    public static function sign(string $canonical, string $secretKey): string
    {
        if ($secretKey === '') {
            throw new InvalidArgumentException('FederationHandshake::sign() requires a non-empty Ed25519 secret key.');
        }

        return base64_encode(sodium_crypto_sign_detached($canonical, $secretKey));
    }

    /**
     * Verify a base64 detached signature against an encoded verification key.
     *
     * Fail-closed: undecodable signature, un-normalizable key, or a wrong
     * signature all return false — they never throw into the frame loop.
     *
     * @param string $canonical         Signed canonical bytes.
     * @param string $signatureBase64   Wire signature (base64, standard or base64url).
     * @param string $encodedPublicKey  Peer-row verification key (see {@see normalizePublicKey()}).
     *
     * @return bool True only when the signature is valid for that key.
     */
    public static function verify(string $canonical, string $signatureBase64, string $encodedPublicKey): bool
    {
        $publicKey = self::normalizePublicKey($encodedPublicKey);
        if ($publicKey === null) {
            return false;
        }

        $signature = self::decodeBase64Tolerant($signatureBase64);
        if ($signature === null || strlen($signature) !== self::SIGNATURE_BYTES) {
            return false;
        }

        try {
            return sodium_crypto_sign_verify_detached($signature, $canonical, $publicKey);
        } catch (SodiumException) {
            return false;
        }
    }

    /**
     * Decode a peer-row Ed25519 verification key to its raw 32 bytes.
     *
     * `federation_peers.public_key` is an operator-supplied string with no
     * mandated encoding, so every reasonable encoding is accepted:
     * raw 32-byte binary, lowercase/uppercase hex, standard base64, and
     * base64url (with or without '=' padding). Anything that does not
     * decode to exactly 32 bytes is rejected (null).
     *
     * @param string $encoded Stored public key in any accepted encoding.
     *
     * @return non-empty-string|null Raw 32-byte verification key, or null when invalid.
     */
    public static function normalizePublicKey(string $encoded): ?string
    {
        if ($encoded === '') {
            return null;
        }

        // Raw binary key (the only legal interpretation of a 32-byte string:
        // base64 of 32 bytes is 43/44 chars, hex of 32 bytes is 64).
        if (strlen($encoded) === self::PUBLIC_KEY_BYTES) {
            return $encoded;
        }

        // Hex encoding wins over base64 for the ambiguous 64-char length
        // (both can be 64 chars; hex is the more explicit claim).
        if (preg_match('/^[0-9a-fA-F]{64}$/', $encoded) === 1) {
            $raw = hex2bin(strtolower($encoded));
            if ($raw === false || $raw === '') {
                return null;
            }
            return $raw;
        }

        $decoded = self::decodeBase64Tolerant($encoded);
        if ($decoded !== null && strlen($decoded) === self::PUBLIC_KEY_BYTES) {
            return $decoded;
        }

        return null;
    }

    /**
     * Base64-url encode without padding.
     *
     * Thin delegate to the shared {@see Base64Url::encode()} (wave S2) — the
     * same RFC 4648 §5 bijection every historical hub/server copy computed;
     * kept as a named seam because {@see self::newNonce()} and the federation
     * wire readers speak through it.
     *
     * @param string $bytes Raw bytes.
     *
     * @return string base64url token.
     */
    public static function base64UrlEncode(string $bytes): string
    {
        return Base64Url::encode($bytes);
    }

    /**
     * Tolerant base64 decode (standard or base64url, padding optional).
     *
     * @param string $encoded Candidate base64/base64url text.
     *
     * @return non-empty-string|null Raw bytes, or null when the input is not valid base64.
     */
    private static function decodeBase64Tolerant(string $encoded): ?string
    {
        if ($encoded === '') {
            return null;
        }

        $normalized = strtr($encoded, '-_', '+/');
        $remainder = strlen($normalized) % 4;
        if ($remainder === 1) {
            return null;
        }
        if ($remainder > 0) {
            $normalized .= str_repeat('=', 4 - $remainder);
        }

        $decoded = base64_decode($normalized, true);
        if ($decoded === false || $decoded === '') {
            return null;
        }

        return $decoded;
    }
}
