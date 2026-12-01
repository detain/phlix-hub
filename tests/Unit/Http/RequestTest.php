<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Http;

use Phlix\Hub\Http\Request;
use PHPUnit\Framework\TestCase;
use Workerman\Connection\TcpConnection;
use Workerman\Protocols\Http\Request as WorkermanRequest;

/**
 * Unit tests for {@see Request} — focusing on the Workerman-path remote-IP
 * population (Step 0 of the hub trusted-proxy fix) and the trusted-proxy-aware
 * {@see Request::getTrustedClientIp()} used to key the login/jwks rate limiters.
 *
 * @package Phlix\Hub\Tests\Unit\Http
 */
final class RequestTest extends TestCase
{
    /**
     * Build a real Workerman HTTP request from a raw buffer, optionally with
     * extra headers.
     *
     * @param array<string, string> $headers
     */
    private function workermanRequest(string $path = '/api/v1/auth/login', array $headers = []): WorkermanRequest
    {
        $lines = ["GET {$path} HTTP/1.1", 'Host: hub.example.com'];
        foreach ($headers as $name => $value) {
            $lines[] = "{$name}: {$value}";
        }
        $raw = implode("\r\n", $lines) . "\r\n\r\n";

        return new WorkermanRequest($raw);
    }

    /**
     * Step 0: passing the TcpConnection populates remoteIp/remotePort from the
     * direct TCP peer — without it every IP-keyed limiter collapses into one
     * `0.0.0.0` bucket.
     */
    public function testFromWorkermanWithConnectionPopulatesRemoteIpAndPort(): void
    {
        $conn = $this->createMock(TcpConnection::class);
        $conn->method('getRemoteIp')->willReturn('127.0.0.1');
        $conn->method('getRemotePort')->willReturn(54321);

        $request = Request::fromWorkerman($this->workermanRequest(), $conn);

        self::assertSame('127.0.0.1', $request->remoteIp);
        self::assertSame(54321, $request->remotePort);
    }

    /**
     * Step 0: with NO connection (tests / detached parsing) remoteIp keeps its
     * `'0.0.0.0'` default and remotePort stays 0.
     */
    public function testFromWorkermanWithoutConnectionKeepsDefaults(): void
    {
        $request = Request::fromWorkerman($this->workermanRequest());

        self::assertSame('0.0.0.0', $request->remoteIp);
        self::assertSame(0, $request->remotePort);
    }

    /**
     * getTrustedClientIp(): a loopback peer + forged leftmost XFF (real client
     * appended rightmost by HAProxy) resolves to the REAL client — NOT `0.0.0.0`
     * and NOT the forged leftmost value.
     */
    public function testGetTrustedClientIpDerivesRealClientBehindLoopbackProxy(): void
    {
        $conn = $this->createMock(TcpConnection::class);
        $conn->method('getRemoteIp')->willReturn('127.0.0.1');
        $conn->method('getRemotePort')->willReturn(1);

        $request = Request::fromWorkerman(
            $this->workermanRequest('/api/v1/auth/login', [
                'X-Forwarded-For' => '198.51.100.66, 203.0.113.50',
            ]),
            $conn,
        );

        $ip = $request->getTrustedClientIp();
        self::assertSame('203.0.113.50', $ip);
        self::assertNotSame('0.0.0.0', $ip);
        self::assertNotSame('198.51.100.66', $ip);
    }

    /**
     * getTrustedClientIp(): a direct (untrusted) peer ignores the forwarding
     * headers entirely — the peer address wins.
     */
    public function testGetTrustedClientIpIgnoresXffFromUntrustedPeer(): void
    {
        $conn = $this->createMock(TcpConnection::class);
        $conn->method('getRemoteIp')->willReturn('198.51.100.10');
        $conn->method('getRemotePort')->willReturn(1);

        $request = Request::fromWorkerman(
            $this->workermanRequest('/api/v1/auth/login', [
                'X-Forwarded-For' => '1.2.3.4',
            ]),
            $conn,
        );

        self::assertSame('198.51.100.10', $request->getTrustedClientIp());
    }

    // ---- DECODE-ADOPT: inbound body decode rides the shared seam ----

    public function testFromWorkermanThrowsOnOverDeepJsonBodyAtTheSeamCeiling(): void
    {
        // DECODE-ADOPT FLIP: this used to land as a silently emptied body;
        // the shared inbound seam rethrows the depth class so the HTTP
        // dispatch barrier answers a logged 500 instead.
        $body = str_repeat('[', 600) . str_repeat(']', 600);
        $buffer = "POST /api/v1/media HTTP/1.1\r\nHost: hub.example.com\r\n"
            . "Content-Type: application/json\r\nContent-Length: " . strlen($body) . "\r\n\r\n" . $body;

        $this->expectException(\JsonException::class);

        Request::fromWorkerman(new WorkermanRequest($buffer));
    }

    public function testFromWorkermanMalformedJsonBodyKeepsTheEmptyBodyContract(): void
    {
        $body = '{not json';
        $buffer = "POST /api/v1/media HTTP/1.1\r\nHost: hub.example.com\r\n"
            . "Content-Type: application/json\r\nContent-Length: " . strlen($body) . "\r\n\r\n" . $body;

        $request = Request::fromWorkerman(new WorkermanRequest($buffer));

        self::assertSame($body, $request->rawBody);
        self::assertSame([], $request->body);
    }

    public function testFromWorkermanValidJsonBodyStillPopulatesTheBody(): void
    {
        $body = '{"rating":8}';
        $buffer = "POST /api/v1/media HTTP/1.1\r\nHost: hub.example.com\r\n"
            . "Content-Type: application/json\r\nContent-Length: " . strlen($body) . "\r\n\r\n" . $body;

        $request = Request::fromWorkerman(new WorkermanRequest($buffer));

        self::assertSame(['rating' => 8], $request->body);
    }

    /**
     * S-hub-edge-10: getHeader() uppercases the QUERY NAME and indexes the bag
     * directly — every spelling of the same header resolves identically to the
     * old strcasecmp linear scan's answers, absent headers included.
     */
    public function testGetHeaderIsCaseInsensitiveAcrossQueryNameSpelling(): void
    {
        $request = Request::fromWorkerman($this->workermanRequest('/ping', [
            'content-type' => 'application/json',
            'X-Forwarded-For' => '203.0.113.7',
        ]));

        foreach (['Content-Type', 'content-type', 'CONTENT-TYPE', 'CoNtEnT-tYpE'] as $spelling) {
            self::assertSame('application/json', $request->getHeader($spelling), $spelling);
        }
        foreach (['X-Forwarded-For', 'x-forwarded-for', 'X-FORWARDED-FOR'] as $spelling) {
            self::assertSame('203.0.113.7', $request->getHeader($spelling), $spelling);
        }
        foreach (['X-Nope', 'x-nope', 'X-NOPE'] as $spelling) {
            self::assertNull($request->getHeader($spelling), $spelling);
        }
    }

    /**
     * The bag is keyed by the ingress transform only: a hand-planted
     * non-uppercased entry is never consulted by getHeader().
     */
    public function testPlantedNonUppercasedBagEntryIsNotConsulted(): void
    {
        $request = new Request();
        $request->headers['x-planted'] = 'yes';

        self::assertNull($request->getHeader('X-Planted'));
        self::assertNull($request->getHeader('x-planted'));

        $request->headers['X-PLANTED'] = 'ok';
        self::assertSame('ok', $request->getHeader('x-planted'));
    }

    /**
     * The globals ingress normalizes keys the same way Workerman's does, even
     * for a lowercase HTTP_* remainder (PHP populates $_SERVER case-blind but
     * writes it mixed — S-hub-edge-10 makes the boundary explicit).
     */
    public function testGlobalsIngressNormalizesLowercaseRemainderKey(): void
    {
        $server = $_SERVER;
        try {
            $_SERVER = [
                'REQUEST_METHOD' => 'GET',
                'REQUEST_URI' => '/x',
                'HTTP_x_weird' => 'v',
            ];

            $request = Request::fromGlobals();

            self::assertArrayHasKey('X-WEIRD', $request->headers);
            self::assertSame('v', $request->getHeader('X-Weird'));
            self::assertSame('v', $request->getHeader('x-weird'));
        } finally {
            $_SERVER = $server;
        }
    }
}
