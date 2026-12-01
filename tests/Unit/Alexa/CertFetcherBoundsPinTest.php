<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Alexa;

use Phlix\Hub\Alexa\CurlCertChainFetcher;
use PHPUnit\Framework\TestCase;

/**
 * S-hub-identity-18 — pin the numeric bounds of the Alexa cert-chain fetch.
 *
 * ## What this test is for
 *
 * The fetcher runs blocking cURL inside a resident worker, so every bound in
 * {@see CurlCertChainFetcher} is load-bearing: the worst-case event-loop stall
 * is the SUM of the connect and transfer bounds, and the worst-case memory
 * dent is the chain cap. The class docblock names this whole shape an
 * accepted, documented residual whose async-http-client migration is an
 * owner-gated follow-up — a residual is only honorable while it stays BOUNDED
 * exactly as documented.
 *
 * {@see CurlCertChainFetcherTimeoutTest} proves the bounds FIRE (behavioral
 * proofs against real TLS peers) but it always overrides them with its own
 * 1 s / 3 s test values, so the PRODUCTION DEFAULTS were pinned by nothing:
 * widening DEFAULT_CONNECT_TIMEOUT_SECONDS, DEFAULT_TIMEOUT_SECONDS, or
 * MAX_CHAIN_BYTES left the whole suite green while silently growing the
 * documented worst case. That is the drift this class closes.
 *
 * ## Why the expectations are literals, not the constants
 *
 * Asserting `self::assertSame(2, DEFAULT_CONNECT_TIMEOUT_SECONDS)` reddens on
 * any widening (or narrowing) of the constant itself. Reading the constant
 * back against itself would be a tautology — the numbers below ARE the
 * contract; change them here and in the docblock deliberately, never by
 * accident.
 *
 * ## Why it also asserts the option vector
 *
 * {@see testTheDefaultFetcherEmitsThePinnedBoundsToCurl()} guards the OTHER
 * half of the same property: that the constructor actually forwards these
 * constants into the live CURLOPT_CONNECTTIMEOUT / CURLOPT_TIMEOUT /
 * CURLOPT_MAXFILESIZE options. A constant pinned at 2 s that no longer reaches
 * the handle would let the suite stay green on decoration.
 *
 * @package Phlix\Hub\Tests\Unit\Alexa
 */
final class CertFetcherBoundsPinTest extends TestCase
{
    /**
     * Contract value, not a restatement of the code: the connection phase
     * (DNS + TCP + TLS handshake) may spend at most this many seconds freezing
     * the resident worker. See the class docblock of CurlCertChainFetcher.
     */
    private const PINNED_CONNECT_TIMEOUT_SECONDS = 2;

    /** Contract value: whole-transfer bound, handshake included. */
    private const PINNED_TRANSFER_TIMEOUT_SECONDS = 5;

    /** Contract value: largest chain body accepted (64 KiB). */
    private const PINNED_MAX_CHAIN_BYTES = 64 * 1024;

    public function testTheConnectTimeoutBoundIsTwoSeconds(): void
    {
        self::assertSame(
            self::PINNED_CONNECT_TIMEOUT_SECONDS,
            CurlCertChainFetcher::DEFAULT_CONNECT_TIMEOUT_SECONDS,
            'widening the connect bound grows the documented worst-case event-loop'
            . ' stall of the blocking cert fetch; this residual is accepted only while'
            . ' the bound stays as written in the CurlCertChainFetcher docblock.',
        );
    }

    public function testTheTransferTimeoutBoundIsFiveSeconds(): void
    {
        self::assertSame(
            self::PINNED_TRANSFER_TIMEOUT_SECONDS,
            CurlCertChainFetcher::DEFAULT_TIMEOUT_SECONDS,
            'widening the whole-transfer bound grows the worst-case stall AND the'
            . ' worst-case bytes a peer can push before the cap trips; the async-'
            . ' http-client migration (owner-gated) is the cure, not a looser bound.',
        );
    }

    public function testTheChainSizeCapIsSixtyFourKibibytes(): void
    {
        self::assertSame(
            self::PINNED_MAX_CHAIN_BYTES,
            CurlCertChainFetcher::MAX_CHAIN_BYTES,
            'real Amazon chains measured 3.8-6.9 KiB, so 64 KiB is two decimal'
            . ' orders of headroom already; raising the cap raises the memory dent'
            . ' a hostile peer can force in a resident worker.',
        );
    }

    public function testTheDefaultFetcherEmitsThePinnedBoundsToCurl(): void
    {
        // The constants are only the promise; the option vector is the
        // delivery. Reflection reads the private readonly options exactly as
        // the production curlOptions() would hand them to the handle, with no
        // constructor overrides in play.
        $fetcher = new CurlCertChainFetcher();

        $method = new \ReflectionMethod(CurlCertChainFetcher::class, 'curlOptions');
        $method->setAccessible(true);
        /** @var array<int, mixed> $options */
        $options = $method->invoke($fetcher, 'https://example.invalid/chain.pem');

        self::assertSame(
            self::PINNED_CONNECT_TIMEOUT_SECONDS,
            $options[CURLOPT_CONNECTTIMEOUT],
            'CURLOPT_CONNECTTIMEOUT must carry the pinned default, not a literal or a widened value',
        );
        self::assertSame(
            self::PINNED_TRANSFER_TIMEOUT_SECONDS,
            $options[CURLOPT_TIMEOUT],
            'CURLOPT_TIMEOUT must carry the pinned default (it is the bound that ends a stalled-after-handshake peer)',
        );
        self::assertSame(
            self::PINNED_MAX_CHAIN_BYTES,
            $options[CURLOPT_MAXFILESIZE],
            'CURLOPT_MAXFILESIZE must carry the pinned cap (the strlen guard pairs with it)',
        );
    }
}
