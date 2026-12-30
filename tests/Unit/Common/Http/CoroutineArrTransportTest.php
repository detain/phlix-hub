<?php

/**
 * Phlix hub component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Common\Http;

use Closure;
use Phlix\Hub\Common\Http\CoroutineArrTransport;
use Phlix\Hub\Tests\Support\FakeSwooleHttpClient;
use Phlix\Hub\Tests\Support\StubArrTransport;
use Phlix\Shared\Arr\RadarrClient;
use Phlix\Shared\Arr\Transport\ArrTransportInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;
use Swoole\Coroutine;
use Swoole\Coroutine\Socket;

/**
 * S-hub-edge-02 pins for the hub-local coroutine-safe *arr transport:
 * scheme/loopback/TLS posture, settings assembly, end-to-end request
 * composition through the test seam, fail-closed transport arms, and — the
 * cure's whole point — a real coroutine round-trip on the live client with
 * the blocking default transport nowhere in the picture.
 *
 * @package Phlix\Hub\Tests\Unit\Common\Http
 */
final class CoroutineArrTransportTest extends TestCase
{
    public function testItImplementsTheSharedTransportContract(): void
    {
        self::assertInstanceOf(ArrTransportInterface::class, new CoroutineArrTransport());
    }

    public function testEmptyUrlIsRefused(): void
    {
        $transport = new CoroutineArrTransport();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('CoroutineArrTransport: empty request URL');

        $transport->request('GET', '', [], null);
    }

    public function testEmptyMethodIsRefused(): void
    {
        $transport = new CoroutineArrTransport();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('CoroutineArrTransport: empty request method');

        $transport->request('', 'http://localhost/api', [], null);
    }

    public function testMalformedUrlIsRefused(): void
    {
        $transport = new CoroutineArrTransport();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/malformed request URL/');

        $transport->request('GET', 'not a url at all', [], null);
    }

    public function testMissingSchemeIsRefused(): void
    {
        $transport = new CoroutineArrTransport();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/missing URL scheme/');

        $transport->request('GET', 'localhost:7878/api/v3/movie', [], null);
    }

    public function testSchemeRelativeUrlIsRefused(): void
    {
        $transport = new CoroutineArrTransport();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/missing URL scheme/');

        $transport->request('GET', '//example.com/api', [], null);
    }

    /**
     * S-edge-007 (finding phlix-hub-edge-060): the missing-scheme throw must
     * name the target as its origin only — a scheme-relative URL can carry
     * `user:pass` userinfo and an identifying path, and the full echo used
     * to persist both into every log the message reaches.
     */
    public function testMissingSchemeThrowMasksUrlToOriginOnly(): void
    {
        $transport = new CoroutineArrTransport();

        try {
            $transport->request(
                'GET',
                '//svc:SECURED-SECRET@arr.example.com:8989/api/v1/private?apiKey=LEAKQUERY',
                [],
                null,
            );
            self::fail('expected the missing-scheme refusal');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('missing URL scheme', $e->getMessage());
            // Positive shape: host:port survives, so the operator can still
            // tell WHICH backend was misconfigured.
            self::assertStringContainsString('arr.example.com:8989', $e->getMessage());
            // Absence law: no userinfo leg, no path, no query value.
            self::assertStringNotContainsString('SECURED-SECRET', $e->getMessage());
            self::assertStringNotContainsString('svc:', $e->getMessage());
            self::assertStringNotContainsString('/api/v1/private', $e->getMessage());
            self::assertStringNotContainsString('LEAKQUERY', $e->getMessage());
        }
    }

    /**
     * S-edge-007 twin: the malformed-URL throw — when the URL cannot even
     * yield a host — must suppress the value entirely rather than echo it.
     */
    public function testMalformedUrlThrowSuppressesUnparseableUrl(): void
    {
        $transport = new CoroutineArrTransport();

        try {
            $transport->request(
                'GET',
                'https://svc:SECURED-SECRET@arr.example.com:notaport/api/v1/private?apiKey=LEAKQUERY',
                [],
                null,
            );
            self::fail('expected the malformed-URL refusal');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('malformed request URL', $e->getMessage());
            self::assertStringNotContainsString('SECURED-SECRET', $e->getMessage());
            self::assertStringNotContainsString('arr.example.com', $e->getMessage());
            self::assertStringNotContainsString('/api/v1/private', $e->getMessage());
            self::assertStringNotContainsString('LEAKQUERY', $e->getMessage());
        }
    }

    public function testForeignSchemeIsRefused(): void
    {
        $transport = new CoroutineArrTransport();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/unsupported URL scheme "ftp"/');

        $transport->request('GET', 'ftp://example.com/api', [], null);
    }

    public function testPlaintextHttpToForeignHostRefusedBeforeAnyClientIsBuilt(): void
    {
        $built = [];
        $transport = new CoroutineArrTransport(clientFactory: $this->recordingFactory($built));

        try {
            $transport->request('GET', 'http://arr.example.com/api/v3/movie', ['X-Api-Key: k'], null);
            self::fail('plaintext http to a foreign host must be refused');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('refusing plaintext http to non-loopback host', $e->getMessage());
        }

        self::assertArrayNotHasKey('client', $built, 'the refusal must land BEFORE a client is constructed');
    }

    public function testAllowInsecureOptsIntoPlaintextForeignHttp(): void
    {
        $built = [];
        $transport = new CoroutineArrTransport(allowInsecure: true, clientFactory: $this->recordingFactory($built));

        $transport->request('GET', 'http://arr.example.com/api/v3/movie', ['X-Api-Key: k'], null);

        self::assertSame('arr.example.com', $built['host']);
        self::assertSame(80, $built['port']);
        self::assertFalse($built['ssl']);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: int, 3: bool}>
     */
    public static function loopbackProvider(): array
    {
        return [
            'localhost name' => ['http://localhost:7878/api/v3/movie', 'localhost', 7878, false],
            '127 literal'    => ['http://127.0.0.5:8989/api', '127.0.0.5', 8989, false],
            'bracketed v6'   => ['http://[::1]:7878/api', '::1', 7878, false],
            'default port'   => ['http://localhost/api', 'localhost', 80, false],
        ];
    }

    #[DataProvider('loopbackProvider')]
    public function testLoopbackPlaintextIsAlwaysAllowed(string $url, string $host, int $port, bool $ssl): void
    {
        $built = [];
        $transport = new CoroutineArrTransport(clientFactory: $this->recordingFactory($built));
        $transport->request('GET', $url, ['X-Api-Key: k'], null);

        self::assertArrayHasKey('client', $built, $url . ' is loopback — the key-leak refusal must not fire');
        self::assertSame($host, $built['host']);
        self::assertSame($port, $built['port']);
        self::assertSame($ssl, $built['ssl']);
    }

    public function testLookalikeLoopbackHostnameIsNotExempt(): void
    {
        $built = [];
        $transport = new CoroutineArrTransport(clientFactory: $this->recordingFactory($built));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/refusing plaintext http to non-loopback host/');

        $transport->request('GET', 'http://127.example.com/api', ['X-Api-Key: k'], null);
    }

    public function testTlsSettingsVerifyPeerPinHostNameAndUseRealCaFile(): void
    {
        $ca = tempnam(sys_get_temp_dir(), 'hubca');
        self::assertIsString($ca);
        file_put_contents($ca, 'fake-ca');

        try {
            $settings = $this->clientSettings(
                new CoroutineArrTransport(timeout: 12, caBundle: $ca),
                'arr.example.com',
                true,
            );

            self::assertSame(12, $settings['timeout']);
            self::assertTrue($settings['ssl_verify_peer']);
            self::assertFalse($settings['ssl_allow_self_signed']);
            self::assertSame('arr.example.com', $settings['ssl_host_name']);
            self::assertSame($ca, $settings['ssl_cafile']);
        } finally {
            @unlink($ca);
        }
    }

    public function testTlsSettingsOmitCafileWhenBundleIsNotAFile(): void
    {
        $settings = $this->clientSettings(
            new CoroutineArrTransport(caBundle: '/nonexistent/hub-ca-bundle'),
            'arr.example.com',
            true,
        );

        self::assertTrue($settings['ssl_verify_peer']);
        self::assertArrayNotHasKey('ssl_cafile', $settings, 'a missing bundle must not be forced on the client');
    }

    public function testDefaultBundleArmFollowsFileExistence(): void
    {
        $settings = $this->clientSettings(new CoroutineArrTransport(), 'arr.example.com', true);

        if (is_file(CoroutineArrTransport::DEFAULT_CA_BUNDLE)) {
            self::assertSame(CoroutineArrTransport::DEFAULT_CA_BUNDLE, $settings['ssl_cafile']);
        } else {
            self::assertArrayNotHasKey('ssl_cafile', $settings);
        }

        self::assertTrue($settings['ssl_verify_peer']);
        self::assertFalse($settings['ssl_allow_self_signed']);
        self::assertSame('arr.example.com', $settings['ssl_host_name']);
    }

    public function testPlainHttpSettingsCarryNoTlsKnobs(): void
    {
        $settings = $this->clientSettings(new CoroutineArrTransport(timeout: 9), 'localhost', false);

        self::assertSame(['timeout' => 9], $settings);
    }

    public function testRequestComposesClientCallsEndToEnd(): void
    {
        $built = [];
        $transport = new CoroutineArrTransport(timeout: 7, clientFactory: $this->recordingFactory($built));

        $result = $transport->request(
            'POST',
            'https://arr.example.com:8443/api/v3/movie?q=1',
            ['X-Api-Key: secret-key', 'Content-Type: application/json', 'NoColonGarbage'],
            '{"title":"x"}',
        );

        self::assertSame(['status' => 200, 'body' => '[]'], $result);

        $client = $built['client'];
        self::assertInstanceOf(FakeSwooleHttpClient::class, $client);
        self::assertSame(['host' => 'arr.example.com', 'port' => 8443, 'ssl' => true], $client->recCtorArgs);
        self::assertSame(
            $this->clientSettings(new CoroutineArrTransport(timeout: 7), 'arr.example.com', true),
            $client->recSettings,
        );
        self::assertSame('POST', $client->recMethod);
        self::assertSame(
            ['X-Api-Key' => 'secret-key', 'Content-Type' => 'application/json'],
            $client->recHeaders,
            'raw Name: value headers land as a map; colon-less junk is dropped',
        );
        self::assertSame('{"title":"x"}', $client->recData);
        self::assertSame('/api/v3/movie?q=1', $client->recPath, 'path + query ride execute()');
        self::assertTrue($client->recClosed, 'the client must be closed even on the success path');
    }

    public function testExecuteFailureThrowsTransportError(): void
    {
        $built = [];
        $transport = new CoroutineArrTransport(clientFactory: $this->recordingFactory($built, failExecute: true));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/HTTP request to localhost failed \(errCode 0\)/');

        $transport->request('GET', 'http://localhost:8989/api', ['X-Api-Key: k'], null);
    }

    public function testNonPositiveStatusThrows(): void
    {
        $built = [];
        $transport = new CoroutineArrTransport(clientFactory: $this->recordingFactory($built, statusCode: 0));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/HTTP request to localhost failed/');

        $transport->request('GET', 'http://localhost:8989/api', ['X-Api-Key: k'], null);
    }

    public function testClientErrCodeThrowsWithItsCode(): void
    {
        $built = [];
        $transport = new CoroutineArrTransport(clientFactory: $this->recordingFactory($built, errCode: 6));

        try {
            $transport->request('GET', 'http://localhost:8989/api', ['X-Api-Key: k'], null);
            self::fail('a nonzero errCode must surface as a transport failure');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('errCode 6', $e->getMessage());
            self::assertSame(6, $e->getCode());
        }
    }

    public function testTheClientIsClosedEvenWhenTheStatusIsInvalid(): void
    {
        $built = [];
        $transport = new CoroutineArrTransport(clientFactory: $this->recordingFactory($built, statusCode: -1));

        try {
            $transport->request('GET', 'http://localhost:8989/api', ['X-Api-Key: k'], null);
            self::fail('expected transport failure');
        } catch (RuntimeException) {
            $client = $built['client'];
            self::assertInstanceOf(FakeSwooleHttpClient::class, $client);
            self::assertTrue($client->recClosed, 'failure paths must not leak live clients');
        }
    }

    public function testInjectedTransportMeansZeroBlockingCurlForSharedClients(): void
    {
        // The stall root-cause pin: a shared RadarrClient carrying an injected
        // transport never touches ext-curl — every request lands on the seam.
        $stub = new StubArrTransport();
        $client = new RadarrClient('http://0.0.0.0:1', 'test-key', null, 30, $stub);

        self::assertSame([], $client->getMovies());
        self::assertCount(1, $stub->calls);
        self::assertSame('GET', $stub->calls[0]['method']);
        self::assertSame('http://0.0.0.0:1/api/v3/movie', $stub->calls[0]['url']);
    }

    public function testRealCoroutineRoundTripWithoutTheTestSeam(): void
    {
        // Live proof the class is coroutine-native BY CONSTRUCTION: the real
        // Swoole\Coroutine\Http\Client (no seam), a loopback socket server,
        // headers and query intact — no hook flags involved.
        if (!class_exists(Socket::class) || !function_exists('Swoole\\Coroutine\\run')) {
            self::markTestSkipped('ext-swoole coroutine surface unavailable');
        }

        $probe = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($probe === false) {
            self::markTestSkipped('could not probe a free loopback port');
        }

        $name = stream_socket_get_name($probe, false);
        fclose($probe);
        if (!is_string($name) || strrpos($name, ':') === false) {
            self::markTestSkipped('could not read the probed loopback port');
        }

        $port = (int) substr($name, (int) strrpos($name, ':') + 1);
        if ($port <= 0) {
            self::markTestSkipped('could not derive a usable loopback port');
        }

        $captured = '';
        $bindOk   = true;

        Coroutine\run(static function () use ($port, &$captured, &$bindOk): void {
            $server = new Socket(AF_INET, SOCK_STREAM, 0);
            if (!$server->bind('127.0.0.1', $port)) {
                $bindOk = false;
                $server->close();

                return;
            }

            $server->listen(1);

            Coroutine::create(static function () use ($server, &$captured): void {
                $conn = $server->accept(2.0);
                if ($conn instanceof Socket) {
                    $request = $conn->recv(8192);
                    $captured = is_string($request) ? $request : '';
                    $conn->send(
                        "HTTP/1.1 200 OK\r\ncontent-type: application/json\r\n"
                        . "content-length: 5\r\nconnection: close\r\n\r\nhello"
                    );
                    $conn->close();
                }

                $server->close();
            });

            $transport = new CoroutineArrTransport(timeout: 10);
            $result    = $transport->request('GET', 'http://127.0.0.1:' . $port . '/ping?k=1', ['X-Api-Key: rt'], null);

            self::assertSame(['status' => 200, 'body' => 'hello'], $result);
        });

        if (!$bindOk) {
            self::markTestSkipped('loopback port lost the bind race');
        }

        self::assertStringContainsString('GET /ping?k=1 HTTP/1.1', $captured);
        self::assertStringContainsString('x-api-key: rt', strtolower($captured));
    }

    /**
     * Seam that records the construction triple and hands back one scripted
     * fake, stashed under $built['client'] for assertions.
     *
     * @param array<string, mixed> $built
     *
     * @return Closure(string,int,bool): FakeSwooleHttpClient
     */
    private function recordingFactory(
        array &$built,
        bool $failExecute = false,
        int $statusCode = 200,
        int $errCode = 0,
    ): Closure {
        return static function (
            string $host,
            int $port,
            bool $ssl,
        ) use (
            &$built,
            $failExecute,
            $statusCode,
            $errCode,
        ): FakeSwooleHttpClient {
            $built['host'] = $host;
            $built['port'] = $port;
            $built['ssl']  = $ssl;

            $client = new FakeSwooleHttpClient($host, $port, $ssl);
            $client->failExecute = $failExecute;
            $client->statusCode  = $statusCode;
            $client->errCode     = $errCode;

            $built['client'] = $client;

            return $client;
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function clientSettings(CoroutineArrTransport $transport, string $host, bool $ssl): array
    {
        $method = new ReflectionMethod(CoroutineArrTransport::class, 'clientSettings');

        /** @var array<string, mixed> $settings */
        $settings = $method->invoke($transport, $host, $ssl);

        return $settings;
    }
}
