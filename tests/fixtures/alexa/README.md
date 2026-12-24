# Alexa certificate fixtures — provenance and refresh duty

## amazon-echo-api-cert-12.pem

A real, recorded Amazon chain — not synthetic material. Nobody in this repo
made it or chose its contents.

| field | value |
| --- | --- |
| source URL | `https://s3.amazonaws.com/echo.api/echo-api-cert-12.pem` |
| first downloaded | 2026-08-07 (HTTP 200, 6,909 bytes) |
| sha256 (pinned) | `b0a2cb52212356a129ee0a6190b2980d2e7f5855aa9b75fb3175c1858a4d7ed7` |
| chain shape | 4 certificates: leaf `CN=echo-api.amazon.com` → `Amazon RSA 2048 M01` → `Amazon Root CA 1` → `Starfield Services Root CA - G2` |
| SAN | exactly one entry: `DNS:echo-api.amazon.com` |
| leaf validity | notBefore 2023-03-16, notAfter 2023-12-23 — expired ~3 years before its 2026-08-07 download; a property of Amazon's rotation schedule, not of anything this repo did |

Consumed by `tests/Unit/Http/Middleware/AlexaSignatureMiddlewareTest.php`
(`REAL_CHAIN_FIXTURE`) and `AlexaRejectionCodeMapLawTest.php`. The suite's
meta-assert (`testTheRecordedAmazonChainIsWhatThisSuiteClaimsItIs`) pins the
hash, the four-block shape, the SAN spelling and the fact that the leaf is
STILL expired — the fixture is only evidence for the expiry arm while that
last property holds, so the meta-assert is the drift tripwire, not an accident.

## What this fixture is evidence of — and what it can never be

It is evidence of the real chain **shape** (four PEM blocks, the splitting and
SAN parsing paths), the real SAN **spelling**, and the **expiry rejection**
arm (a genuinely expired leaf must be rejected `ALEXA_CERT_EXPIRED` before
the signature is ever consulted).

It is NOT, and cannot be, evidence that a valid live Amazon chain is
**accepted**. Two independent facts put that arm out of reach:

1. **No in-date leaf is published at the pinned path.** As of the 2026-12-24
   re-verify below, `echo-api-cert-12.pem` is the newest numbered cert Amazon
   still serves there and its leaf expired 2023-12-23; `echo-api-cert-13..17`
   return 403 (NoSuchKey), and the unnumbered `echo-api-cert.pem` is a
   2015-era relic. There is no current real chain to accept.
2. **Acceptance needs Amazon's private key.** Even with an in-date chain
   downloaded fresh, no request can be signed so the signature guard passes —
   that asymmetry is the entire point of the scheme, and a hand-rolled
   substitute would prove nothing.

So this fixture serves the structure + expiry arms only; positive acceptance
of the algorithm is covered by the generated PKI in
`tests/Support/Alexa/AlexaCertificateFixture.php`. This paragraph is the
explicit out-of-reach record (finding hub-identity-036). If either fact ever
changes — an in-date leaf appears at the pinned path AND a genuine signed
request becomes available (e.g. an approval-logged capture) — extend the
suite with an accepted-chain leg pinned at the real expiry dates and update
this file.

## Refresh duty (fixture-PIN idiom)

**RE-VERIFY-BY 2027-06-24** — re-download the source URL, confirm it is
byte-identical to the recorded fixture (drift reddens the hash meta-assert
first: re-record deliberately, updating this table, the suite docblock and
the meta-assert hash together), probe `echo-api-cert-13.pem` and up for a
rotation, and re-check fact 1 above. Amazon's own cadence for this series was
2021 → 2022 → 2023 → 2023 (cert-9 → cert-12), so a year is the outer window
and half a year the duty interval.

- Re-verified **2026-12-24**: HTTP 200, 6,909 bytes, sha256 identical to the
  recorded fixture; `cert-13` … `cert-17` → 403 NoSuchKey; newest published
  leaf still expired 2023-12-23. Positive real-chain acceptance remains out
  of reach for both reasons above.
