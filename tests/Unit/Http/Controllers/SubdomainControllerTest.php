<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Http\Controllers;

use PHPUnit\Framework\TestCase;
use Phlix\Hub\Hub\DnsAliasManager;
use Phlix\Hub\Hub\Dns\StaticZoneManager;
use Phlix\Hub\Hub\EnrollmentJwtService;
use Phlix\Hub\Hub\TlsCertificateManager;
use Phlix\Hub\Http\Controllers\SubdomainController;
use Phlix\Hub\Http\Request;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Workerman\MySQL\Connection;

/**
 * ⚠ S205 — `createRequest()` below assigns `$request->headers['AUTHORIZATION']`
 * on a bare `new Request()`, which SKIPS the case normalisation every real
 * request goes through, so these tests can never detect a header read that
 * misses in production. They stayed green while both bearer gates rejected
 * unconditionally on the live hub. The header plumbing is pinned at the
 * boundary instead, by
 * {@see \Phlix\Hub\Tests\Unit\Http\Controllers\WorkermanHeaderBoundaryTest};
 * do not add coverage of a header READ here.
 */
class SubdomainControllerTest extends TestCase
{
    public function testAllocateReturns401WithoutAuthHeader(): void
    {
        $db = $this->createMock(Connection::class);
        $zoneManager = new StaticZoneManager('/tmp/zones');
        $certManager = $this->createMock(TlsCertificateManager::class);
        $logger = new StructuredLogger('test', []);
        $dnsManager = new DnsAliasManager($db, $zoneManager, $logger);

        $jwtService = $this->createMock(EnrollmentJwtService::class);

        $controller = new SubdomainController($dnsManager, $certManager, $jwtService);

        $request = $this->createRequest('POST', [], null);
        $response = $controller->allocate($request, ['id' => 'server-123']);

        $this->assertSame(401, $response->statusCode);
    }

    public function testAllocateReturns400WithoutServerId(): void
    {
        $db = $this->createMock(Connection::class);
        $zoneManager = new StaticZoneManager('/tmp/zones');
        $certManager = $this->createMock(TlsCertificateManager::class);
        $logger = new StructuredLogger('test', []);
        $dnsManager = new DnsAliasManager($db, $zoneManager, $logger);

        $jwtService = $this->createMock(EnrollmentJwtService::class);

        $controller = new SubdomainController($dnsManager, $certManager, $jwtService);

        $request = $this->createRequest('POST', [], "Bearer valid-token");
        $response = $controller->allocate($request, []);

        $this->assertSame(400, $response->statusCode);
    }

    public function testRevokeReturns401WithoutAuthHeader(): void
    {
        $db = $this->createMock(Connection::class);
        $zoneManager = new StaticZoneManager('/tmp/zones');
        $certManager = $this->createMock(TlsCertificateManager::class);
        $logger = new StructuredLogger('test', []);
        $dnsManager = new DnsAliasManager($db, $zoneManager, $logger);

        $jwtService = $this->createMock(EnrollmentJwtService::class);

        $controller = new SubdomainController($dnsManager, $certManager, $jwtService);

        $request = $this->createRequest('DELETE', [], null);
        $response = $controller->revoke($request, ['id' => 'server-123']);

        $this->assertSame(401, $response->statusCode);
    }

    public function testRevokeReturns400WithoutServerId(): void
    {
        $db = $this->createMock(Connection::class);
        $zoneManager = new StaticZoneManager('/tmp/zones');
        $certManager = $this->createMock(TlsCertificateManager::class);
        $logger = new StructuredLogger('test', []);
        $dnsManager = new DnsAliasManager($db, $zoneManager, $logger);

        $jwtService = $this->createMock(EnrollmentJwtService::class);

        $controller = new SubdomainController($dnsManager, $certManager, $jwtService);

        $request = $this->createRequest('DELETE', [], "Bearer valid-token");
        $response = $controller->revoke($request, []);

        $this->assertSame(400, $response->statusCode);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function createRequest(string $method, array $body, ?string $authHeader): Request
    {
        $request = new Request();
        $request->method = $method;
        $request->path = '/api/v1/servers/test/subdomain';
        $request->body = $body;
        if ($authHeader !== null) {
            $request->headers['AUTHORIZATION'] = $authHeader;
        }
        return $request;
    }
}
