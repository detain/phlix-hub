<?php

/**
 * S-tunnel-046 (finding hub-tunnel-031): IPv4 address-family fallback for the
 * async version-marker fetcher — the shared shape with the federation leaf dial.
 *
 * The vendored `workerman/http-client` pool dials ONLY the first getaddrinfo
 * answer (same root cause the class docblock already documents for the Fastly
 * POP). When that answer is a black-holed IPv6 route while the A record
 * answers, every fetch dies on every retry — and the pre-existing
 * api.github.com HOST fallback cannot cure it, because it is a different
 * HOST, not a different FAMILY of the same host. This fetcher now rotates to
 * the NEXT FAMILY (bounded), pinning the original hostname for TLS identity
 * (peer_name on the rotation client + the request's Host header) so a family
 * fallback can never downgrade or mis-verify a mandated-TLS fetch (the
 * tunnel-003 posture law, restated here).
 *
 * The seam pins run every leg on the RecordingVersionHttpClient double — no
 * socket is opened, so the pinned-address/Host-header facts are asserted at
 * the seam, and the "connects" leg is proven by driving the rotated leg's
 * success callback (the double's contract for a connected fetch), exactly as
 * the existing Fastly-fallback pins in this suite do. TLS IDENTITY is NOT
 * observable on the double — r1's major was exactly a cure no double could
 * see. The fetch()-driven pin below therefore opens real loopback sockets:
 * no injected client, real event loop, and a TLS server whose certificate
 * matches the configured host but NOT the fallback address, so the rotated
 * leg's verify identity is measured by the handshake itself.
 *
 * @copyright 2026 Phlix
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Hub\Updates;

use OpenSSLCertificateSigningRequest;
use Phlix\Hub\Hub\Updates\AsyncVersionMarkerFetcher;
use Phlix\Hub\Tests\Support\Updates\RecordingVersionHttpClient;
use Phlix\Hub\Tests\Support\WorkermanTimerRuntimeControl;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;
use Workerman\Events\Select;
use Workerman\Http\Client;
use Workerman\Timer;
use Workerman\Worker;

/**
 * @package Phlix\Hub\Tests\Unit\Hub\Updates
 */
final class AsyncVersionMarkerFamilyFallbackTest extends TestCase
{
    use WorkermanTimerRuntimeControl;

    private const RAW_URL = 'https://raw.githubusercontent.com/detain/phlix-hub/master/VERSION';

    /**
     * RFC 2606 reserved TLD — this host NEVER resolves, so the unpinned
     * leg 0 dial black-holes at the CONNECT stage on every box and the
     * rotation leg is always the one under test.
     */
    private const MARKER_HOST = 's-tunnel-046.invalid';

    /** Body the loopback TLS server serves to the rotated leg. */
    private const ROTATED_BODY = "1.2.3\n";

    /**
     * The repo's generic one-connection TLS server child (the script the
     * Alexa timeout suite spawns) — reused rather than duplicated.
     */
    private const TLS_CHILD = __DIR__ . '/../../../Support/Alexa/tls_probe_server.php';

    /** @return (callable(string): list<string>) */
    private function resolver(string ...$addresses): callable
    {
        return static fn (): array => array_values($addresses);
    }

    /** A minimal PSR-7-ish response carrying `$body`. */
    private function response(string $body): object
    {
        return new class ($body) {
            public function __construct(private readonly string $body)
            {
            }

            public function getBody(): string
            {
                return $this->body;
            }
        };
    }

    /**
     * ACCEPTANCE (the brief's minimum marker leg): a transport error on the
     * first (unpinned) family re-issues the SAME marker against the NEXT
     * family pinned as a literal, with the original hostname preserved in the
     * Host header; a success there is a clean completion.
     */
    public function testAFamilyErrorRotatesToThePinnedARecordAndConnects(): void
    {
        $client  = new RecordingVersionHttpClient();
        $fetcher = new AsyncVersionMarkerFetcher(5, $client, $this->resolver('::1', '127.0.0.1'));

        $seen = [];
        $fetcher->fetch(self::RAW_URL, static function (?string $body, ?string $error) use (&$seen): void {
            $seen[] = [$body, $error];
        });

        // Leg 0 is the historical unpinned dial of the raw host.
        self::assertSame(1, $client->requestCount());
        self::assertSame(self::RAW_URL, $client->urlOf(0), 'leg 0 dials the configured host unpinned');

        // The first family black-holes.
        ($client->errorOf(0))(new RuntimeException('connect ::1 timed out'));

        self::assertSame([], $seen, 'a rotated family leg is in flight; nothing completes yet');
        self::assertSame(2, $client->requestCount(), 'exactly one family rotation leg');

        // The rotated leg pins the A record as a literal, same scheme/port/path.
        self::assertSame(
            'https://127.0.0.1/detain/phlix-hub/master/VERSION',
            $client->urlOf(1),
            'the fallback dials the next family as a literal, path preserved',
        );

        // TLS identity + virtual-host identity survive the address swap.
        $headers = $client->optionsOf(1)['headers'] ?? null;
        self::assertIsArray($headers, 'the rotated leg carries a Host header');
        self::assertSame(
            'raw.githubusercontent.com',
            $headers['Host'] ?? null,
            'the Host header keeps the ORIGINAL hostname, not the fallback address',
        );

        // The pinned A family connects.
        ($client->successOf(1))($this->response("1.2.3\n"));
        self::assertSame([["1.2.3\n", null]], $seen, 'a successful family rotation is a clean status');
    }

    /**
     * BOUNDED rotation: a host with more candidates than the cap dials at most
     * MAX_FAMILY_LEGS family legs (leg 0 unpinned + the cap-1 pinned), then
     * falls through to the pre-existing api.github.com HOST fallback. This is
     * the mutation target for "rotation cannot loop forever".
     */
    public function testRotationIsBoundedThenFallsBackToTheHostLeg(): void
    {
        $client  = new RecordingVersionHttpClient();
        // 6 candidates: leg 0 + up to (MAX_FAMILY_LEGS-1)=3 pinned = 4 family legs.
        $fetcher = new AsyncVersionMarkerFetcher(
            5,
            $client,
            $this->resolver('::1', '2001:db8::1', '127.0.0.1', '127.0.0.2', '127.0.0.3', '127.0.0.4'),
        );

        $seen = [];
        $fetcher->fetch(self::RAW_URL, static function (?string $body, ?string $error) use (&$seen): void {
            $seen[] = [$body, $error];
        });

        // Fail every family leg as it comes up.
        $familyLegs = 0;
        for ($i = 0; $i < AsyncVersionMarkerFetcher::MAX_FAMILY_LEGS; $i++) {
            if ($i >= $client->requestCount()) {
                break;
            }

            ($client->errorOf($i))(new RuntimeException("family leg $i dead"));
            $familyLegs++;
        }

        self::assertSame(
            AsyncVersionMarkerFetcher::MAX_FAMILY_LEGS,
            $familyLegs,
            'rotation stops at the documented bound, no matter how many candidates resolve',
        );

        // Exhaustion hands off to the HOST fallback (api.github.com) — the leg
        // that already existed; it is NOT another family.
        self::assertSame(
            AsyncVersionMarkerFetcher::MAX_FAMILY_LEGS + 1,
            $client->requestCount(),
            'the host fallback runs once, after the bounded family rotation',
        );
        self::assertSame(
            'https://api.github.com/repos/detain/phlix-hub/contents/VERSION?ref=master',
            $client->urlOf(AsyncVersionMarkerFetcher::MAX_FAMILY_LEGS),
        );

        // The combined error names the FIRST family's failure (the symptom the
        // operator would have seen), not the last rotation.
        ($client->errorOf(AsyncVersionMarkerFetcher::MAX_FAMILY_LEGS))(new RuntimeException('host fallback also dead'));
        self::assertCount(1, $seen);
        self::assertStringContainsString('family leg 0 dead', (string) $seen[0][1]);
        self::assertStringContainsString('host fallback also dead', (string) $seen[0][1]);
    }

    /**
     * NO-FALLBACK-NEEDED: a healthy first family completes on leg 0 and issues
     * exactly ONE request — no needless rotation. Mutation target for "rotate
     * even when the first answer was fine".
     */
    public function testAHealthyFirstFamilyIssuesNoRotation(): void
    {
        $client  = new RecordingVersionHttpClient();
        $fetcher = new AsyncVersionMarkerFetcher(5, $client, $this->resolver('::1', '127.0.0.1'));

        $seen = [];
        $fetcher->fetch(self::RAW_URL, static function (?string $body, ?string $error) use (&$seen): void {
            $seen[] = [$body, $error];
        });

        ($client->successOf(0))($this->response('1.2.3'));

        self::assertSame(1, $client->requestCount(), 'a healthy first family costs one request');
        self::assertSame([['1.2.3', null]], $seen);
    }

    /**
     * TLS-identity pin (tunnel-003 shape): the rotation client the fetcher
     * builds for a hostname carries the STRICT context PLUS ssl.peer_name
     * pinned to the ORIGINAL host — so a leg dialed by literal address still
     * verifies the certificate against the configured identity, never the
     * fallback IP. Asserted on a real Client (no request issued, no socket),
     * mirroring how the existing suite inspects the lazy client's pool — the
     * BUILD half of the cure; the call-site half (fetch() must actually
     * reach this client on a real dial — r1's major) is pinned end-to-end
     * by {@see testTheFetchPathRotatesOverThePeerNamePinnedClient}.
     */
    public function testTheRotationClientPinsPeerNameToTheOriginalHost(): void
    {
        $fetcher = new AsyncVersionMarkerFetcher(5, null, $this->resolver('::1', '127.0.0.1'));

        $rotationClient = new ReflectionMethod($fetcher, 'rotationClient');
        $rotationClient->setAccessible(true);

        /** @var Client $client */
        $client = $rotationClient->invoke($fetcher, 'raw.githubusercontent.com');
        self::assertInstanceOf(Client::class, $client);

        $pool = (new ReflectionClass(Client::class))->getProperty('_connectionPool')->getValue($client);
        self::assertIsObject($pool);
        $options = (new ReflectionClass($pool))->getProperty('options')->getValue($pool);
        self::assertIsArray($options);

        // $options is mixed off the reflection read; narrow each hop through
        // is_array so the shape assertions below run on arrays, not mixed.
        $context = is_array($options['context'] ?? null) ? $options['context'] : [];
        $ssl     = is_array($context['ssl'] ?? null) ? $context['ssl'] : null;
        self::assertIsArray($ssl, 'the rotation client carries an ssl context');
        self::assertTrue($ssl['verify_peer'], 'family rotation never relaxes verify_peer');
        self::assertTrue($ssl['verify_peer_name']);
        self::assertFalse($ssl['allow_self_signed']);
        self::assertSame(
            'raw.githubusercontent.com',
            $ssl['peer_name'] ?? null,
            'peer_name pins the certificate check to the ORIGINAL host, not the fallback address',
        );
    }

    /**
     * Backward-compatibility: with NO resolver wired (every pre-cure
     * construction site), a raw-github transport error takes the historical
     * path — a single api.github.com HOST fallback, zero pinned family legs.
     */
    public function testNoResolverKeepsTheHistoricalHostFallbackShape(): void
    {
        $client  = new RecordingVersionHttpClient();
        $fetcher = new AsyncVersionMarkerFetcher(5, $client);

        $seen = [];
        $fetcher->fetch(self::RAW_URL, static function (?string $body, ?string $error) use (&$seen): void {
            $seen[] = [$body, $error];
        });

        ($client->errorOf(0))(new RuntimeException('read timeout'));

        self::assertSame(2, $client->requestCount(), 'no resolver means no family legs — just the host fallback');
        self::assertSame(
            'https://api.github.com/repos/detain/phlix-hub/contents/VERSION?ref=master',
            $client->urlOf(1),
        );

        ($client->successOf(1))($this->response('9.9.9'));
        self::assertSame([['9.9.9', null]], $seen);
    }

    /**
     * A non-github (operator mirror) URL with a wired resolver still rotates
     * families, but when they are exhausted it completes naming the FIRST
     * leg's error — the operator's symptom, not the last rotation's (r1
     * info cure); with no rotation the first error IS the only one, so the
     * historical shape is unchanged. There is no host fallback for a
     * non-github shape (that scoping is unchanged).
     */
    public function testANonGithubUrlRotatesFamiliesButHasNoHostFallback(): void
    {
        $client  = new RecordingVersionHttpClient();
        $fetcher = new AsyncVersionMarkerFetcher(5, $client, $this->resolver('::1', '127.0.0.1'));

        $seen = [];
        $fetcher->fetch('https://mirror.invalid/VERSION', static function (
            ?string $body,
            ?string $error,
        ) use (&$seen): void {
            $seen[] = [$body, $error];
        });

        ($client->errorOf(0))(new RuntimeException('v6 dead'));
        // leg 1 is the pinned A family; fail it too.
        ($client->errorOf(1))(new RuntimeException('v4 dead'));

        self::assertSame(2, $client->requestCount(), 'families rotate, but no host fallback for a mirror URL');
        self::assertSame(
            'https://127.0.0.1/VERSION',
            $client->urlOf(1),
            'the mirror URL rotates to the pinned A family too',
        );
        self::assertSame(
            [[null, 'v6 dead']],
            $seen,
            'the FIRST family error completes (no host fallback to combine)',
        );
    }

    /**
     * MAJOR CURE PIN (r1): the PRODUCTION fetch() path — no injected client,
     * real Workerman event loop, real loopback sockets, ephemeral port. The
     * URL host is a reserved .invalid name (leg 0 never resolves, so the
     * rotation leg is always exercised), and the pinned A answer is a REAL
     * TLS server whose certificate is for the CONFIGURED HOST ONLY (DNS
     * SAN, deliberately no IP SAN). A rotated leg that verifies TLS against
     * the configured host completes with the body; a leg that verifies the
     * dialed IP — the r1 dead-cure shape (the shared client, which carries
     * no peer_name) or a pinned client with the pin stripped — fails the
     * handshake and completes with the first leg's error. The handshake end
     * state is the pin's teeth: it measures the identity the connected
     * socket ACTUALLY verified, past the vendor pool's array_merge in
     * ConnectionPool::create(). The reflection tail then names the client
     * that served the leg.
     */
    public function testTheFetchPathRotatesOverThePeerNamePinnedClient(): void
    {
        $dir = sys_get_temp_dir() . '/phlix-hub-marker-046-' . bin2hex(random_bytes(6));
        self::assertNotFalse(mkdir($dir, 0700, true));

        $combined  = self::hostOnlyCertPem();
        $serverPem = $dir . '/server.pem';
        $trustPem  = $dir . '/ca.pem';
        $bodyFile  = $dir . '/body';
        file_put_contents($serverPem, $combined);
        self::assertSame(1, preg_match('#-----BEGIN CERTIFICATE-----.*?-----END CERTIFICATE-----#s', $combined, $m));
        $certOnly = is_string($m[0] ?? null) ? $m[0] : '';
        self::assertNotSame('', $certOnly, 'the fixture PEM must carry the certificate block');
        file_put_contents($trustPem, $certOnly);
        file_put_contents($bodyFile, self::ROTATED_BODY);

        $child = self::spawnTlsServerChild($serverPem, $bodyFile, $dir . '/port');

        $prevGlobalEvent  = Worker::$globalEvent;
        $prevOutputStream = Worker::$outputStream;
        $prevCaEnv        = getenv('SSL_CERT_FILE');
        $noise            = fopen($dir . '/workerman.log', 'a');
        self::assertIsResource($noise);

        try {
            // Workerman noise (handshake echoes on the mutation-red paths)
            // must not reach the test output.
            Worker::$outputStream = $noise;

            // Trust the fixture cert the way the production dial trusts its
            // real CA: through the process trust store, NOT through a context
            // key. The fetcher's ssl context stays the exact strict set
            // production ships, so the ONLY thing that can make this
            // handshake pass is peer_name pinning the name check to the
            // configured host.
            putenv('SSL_CERT_FILE=' . $trustPem);

            $loop = new Select();
            Worker::$globalEvent = $loop;
            Timer::init($loop);

            // Production construction: null client — the fetcher must build
            // its own per-host pinned client for the rotated leg.
            $fetcher = new AsyncVersionMarkerFetcher(5, null, $this->resolver('::1', '127.0.0.1'));

            $seen = null;
            $fetcher->fetch(
                'https://' . self::MARKER_HOST . ':' . $child['port'] . '/VERSION',
                static function (?string $body, ?string $error) use (&$seen, $loop): void {
                    $seen = [$body, $error];
                    $loop->stop();
                },
            );
            Timer::add(15.0, static function () use ($loop): void {
                $loop->stop();
            }, [], false);
            $loop->run();

            self::assertSame(
                [self::ROTATED_BODY, null],
                $seen,
                'the fetch()-driven rotation leg must complete a TLS handshake that verifies the CONFIGURED '
                . 'host; a leg verifying the dialed IP (no peer_name — the r1 dead-cure shape) fails here',
            );

            // Name the client that served the leg: fetch() built exactly one
            // rotation client, keyed by the configured host, carrying the pin
            // in the context the pool hands its connections — and it is NOT
            // the shared leg-0 client, which carries none (the identity
            // conflation that made this cure dead code in r1).
            /** @var mixed $rotationClients */
            $rotationClients = (new ReflectionClass($fetcher))->getProperty('rotationClients')->getValue($fetcher);
            self::assertIsArray($rotationClients);
            self::assertSame([self::MARKER_HOST], array_keys($rotationClients));
            /** @var mixed $pinnedClient */
            $pinnedClient = $rotationClients[self::MARKER_HOST] ?? null;
            self::assertInstanceOf(Client::class, $pinnedClient);

            $pinned = self::poolSslOptions($pinnedClient);
            self::assertSame(
                self::MARKER_HOST,
                $pinned['peer_name'] ?? null,
                'the rotated leg verified the configured host, not the dialed IP',
            );
            self::assertTrue($pinned['verify_peer'], 'family rotation never relaxes verify_peer');
            self::assertTrue($pinned['verify_peer_name']);
            self::assertFalse($pinned['allow_self_signed']);

            /** @var mixed $sharedClient */
            $sharedClient = (new ReflectionClass($fetcher))->getProperty('client')->getValue($fetcher);
            self::assertInstanceOf(Client::class, $sharedClient);
            self::assertNotSame(
                $sharedClient,
                $pinnedClient,
                'the pinned client is not the shared leg-0 client (r1: that short-circuit made the cure dead)',
            );
            self::assertArrayNotHasKey(
                'peer_name',
                self::poolSslOptions($sharedClient),
                'the shared leg-0 client carries no pin — it must never serve a rotated leg',
            );
        } finally {
            Worker::$globalEvent   = $prevGlobalEvent;
            Worker::$outputStream  = $prevOutputStream;
            if ($prevCaEnv === false) {
                putenv('SSL_CERT_FILE');
            } else {
                putenv('SSL_CERT_FILE=' . $prevCaEnv);
            }
            if (is_resource($noise)) {
                fclose($noise);
            }
            proc_terminate($child['proc'], SIGKILL);
            proc_close($child['proc']);
            foreach (glob($dir . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($dir);
        }
    }

    /**
     * A throwaway self-signed certificate + key for {@see MARKER_HOST}:
     * DNS SAN only, deliberately NO IP SAN — the pin rests on the
     * certificate matching the configured host and NOT the fallback
     * address, so a leg that verifies the dialed IP must fail the name
     * check. Generated in-process exactly like the Alexa TLS probe (no
     * openssl CLI dependency).
     */
    private static function hostOnlyCertPem(): string
    {
        $configPath = tempnam(sys_get_temp_dir(), 'phlix-marker-046-cnf-');
        if (!is_string($configPath)) {
            throw new RuntimeException('could not create the fixture openssl config');
        }
        file_put_contents(
            $configPath,
            "[req]\ndistinguished_name = req_dn\nprompt = no\n\n"
            . '[req_dn]' . "\nCN = " . self::MARKER_HOST . "\n\n[server_ext]\n"
            . "basicConstraints = critical,CA:TRUE\n"
            . "keyUsage = critical,digitalSignature,keyCertSign\n"
            . "extendedKeyUsage = serverAuth\n"
            . 'subjectAltName = DNS:' . self::MARKER_HOST . "\n",
        );

        try {
            $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
            if ($key === false) {
                throw new RuntimeException('could not generate the marker fixture key');
            }

            $csr = openssl_csr_new(['commonName' => self::MARKER_HOST], $key, [
                'digest_alg' => 'sha256',
                'config' => $configPath,
            ]);
            if (!$csr instanceof OpenSSLCertificateSigningRequest) {
                throw new RuntimeException('could not build the marker fixture CSR');
            }

            $cert = openssl_csr_sign($csr, null, $key, 1, [
                'digest_alg' => 'sha256',
                'config' => $configPath,
                'x509_extensions' => 'server_ext',
            ], random_int(1, PHP_INT_MAX));
            if ($cert === false) {
                throw new RuntimeException('could not self-sign the marker fixture certificate');
            }

            $certPem = '';
            openssl_x509_export($cert, $certPem);
            $keyPem = '';
            openssl_pkey_export($key, $keyPem, null, ['config' => $configPath]);

            return $certPem . $keyPem;
        } finally {
            @unlink($configPath);
        }
    }

    /**
     * Boot the repo's generic one-connection TLS probe child in `serve`
     * mode on an ephemeral loopback port and wait for it to report that
     * port — the same port-file protocol as the Alexa TlsProbeServer.
     *
     * @return array{proc: resource, port: int}
     */
    private static function spawnTlsServerChild(string $certFile, string $bodyFile, string $portFile): array
    {
        $logFile = $portFile . '.log';
        $proc = proc_open(
            [PHP_BINARY, self::TLS_CHILD, $certFile, 'serve', '0', $portFile, $bodyFile],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $logFile, 'a'], 2 => ['file', $logFile, 'a']],
            $pipes,
        );
        if (!is_resource($proc)) {
            throw new RuntimeException('could not start the marker TLS fixture child');
        }

        $deadline = microtime(true) + 10.0;
        while (microtime(true) < $deadline) {
            $raw = @file_get_contents($portFile);
            if (is_string($raw) && (int) trim($raw) > 0) {
                return ['proc' => $proc, 'port' => (int) trim($raw)];
            }
            if (proc_get_status($proc)['running'] === false) {
                break;
            }
            usleep(20_000);
        }

        throw new RuntimeException('the marker TLS fixture child never reported its port; log: '
            . substr((string) @file_get_contents($logFile), -512));
    }

    /**
     * The ssl context the vendored pool hands its connections for a Client —
     * after the array_merge in ConnectionPool::create(), this is exactly
     * what the connected socket verifies with.
     *
     * @return array<string, mixed>
     */
    private static function poolSslOptions(Client $client): array
    {
        /** @var mixed $pool */
        $pool = (new ReflectionClass(Client::class))->getProperty('_connectionPool')->getValue($client);
        self::assertIsObject($pool);
        /** @var mixed $options */
        $options = (new ReflectionClass($pool))->getProperty('options')->getValue($pool);
        self::assertIsArray($options);
        $context = is_array($options['context'] ?? null) ? $options['context'] : [];

        return is_array($context['ssl'] ?? null) ? $context['ssl'] : [];
    }
}
