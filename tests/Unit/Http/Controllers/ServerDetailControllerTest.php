<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Http\Controllers;

use OpenSSLCertificate;
use OpenSSLAsymmetricKey;
use OpenSSLCertificateSigningRequest;
use Phlix\Hub\Hub\HeartbeatHandler;
use Phlix\Hub\Hub\RelaySessionManager;
use Phlix\Hub\Hub\ServerInfoHandler;
use Phlix\Hub\Hub\TlsCertificateManager;
use Phlix\Hub\Http\Controllers\ServerDetailController;
use Phlix\Hub\Http\Request;
use Phlix\Hub\Tests\Support\DecodedJsonAssertions;
use Phlix\Shared\Hub\ServerInfoDto;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Wire-law tests for GET /api/v1/me/servers/{id} (M-HUB-19).
 *
 * One encoding law for every timestamp on this diagnostics payload:
 * unix seconds as JSON ints (matching the surface's own `last_seen_at`
 * and `last_frame_at` legs), never raw MySQL DATETIME strings whose
 * implied timezone is the DB session's, and never a mapper fallback
 * value posing as a real time.
 *
 * @package Phlix\Hub\Tests\Unit\Http\Controllers
 */
final class ServerDetailControllerTest extends TestCase
{
    use DecodedJsonAssertions;

    private const SERVER_ID = '11111111-1111-4111-8111-111111111111';
    private const USER_ID = '22222222-2222-4222-8222-222222222222';

    /** Test-owned tmp dir for the real-manager legs; null when unused. */
    private ?string $tmpDir = null;

    /**
     * @param array<string, mixed>|null  $sessionRow  Raw getActiveSession() row.
     * @param list<array<string, mixed>> $historyRows Raw getHeartbeatHistory() rows.
     */
    private function makeController(?array $sessionRow, array $historyRows): ServerDetailController
    {
        $serverInfo = $this->createMock(ServerInfoHandler::class);
        $serverInfo->method('getServerInfo')->willReturn(new ServerInfoDto(
            serverId: self::SERVER_ID,
            userId: self::USER_ID,
            serverName: 'living-room',
            version: '0.11.0',
            lastSeenAt: 1_762_081_234,
            status: 'online',
            hostnameCandidates: [],
            relayActive: true,
            libraryCount: 1,
            subdomain: null,
        ));

        $relay = $this->createMock(RelaySessionManager::class);
        $relay->method('getActiveSession')->willReturn($sessionRow);

        $heartbeat = $this->createMock(HeartbeatHandler::class);
        $heartbeat->method('getHeartbeatHistory')->willReturn($historyRows);

        return new ServerDetailController(
            $serverInfo,
            $relay,
            $heartbeat,
            $this->createMock(TlsCertificateManager::class),
        );
    }

    private function request(): Request
    {
        $request = new Request();
        $request->userId = self::USER_ID;
        return $request;
    }

    public function testDetailPayloadShipsEveryTimestampAsUnixSecondsInt(): void
    {
        // Rows are shaped exactly as the fixed sources emit them: MySQL
        // returns UNIX_TIMESTAMP() aliases as numeric strings.
        $sessionRow = [
            'id' => 'sess-1',
            'server_id' => self::SERVER_ID,
            'worker_node' => 'worker-a',
            'opened_at' => '1762080000',
            'closed_at' => null,
            'bytes_in' => '10',
            'bytes_out' => '20',
            'close_reason' => null,
            'last_frame_at' => 1762081000,
        ];
        $historyRows = [[
            'id' => 'hb-1',
            'version' => '0.11.0',
            'uptime_seconds' => 3600,
            'active_sessions' => 2,
            'active_transcodes' => 0,
            'received_at' => 1762081234,
        ]];

        $response = $this->makeController($sessionRow, $historyRows)
            ->getServerDetail($this->request(), ['id' => self::SERVER_ID]);

        self::assertSame(200, $response->statusCode);
        $payload = self::arrayNode(json_decode($response->body, true));

        $server = self::arrayNode($payload['server']);
        self::assertSame(1_762_081_234, $server['last_seen_at']);
        // Red on parent: the numeric string passed through verbatim.
        $relay = self::arrayNode($payload['relay_session']);
        self::assertSame(1_762_080_000, $relay['opened_at']);
        $history = self::arrayNode($payload['heartbeat_history']);
        self::assertSame(1_762_081_234, self::arrayNode($history[0])['received_at']);
    }

    public function testDetailPayloadNeverShipsDatetimeStringNorFakeZero(): void
    {
        // Legacy-shaped sources (the parent's actual behavior): opened_at a
        // raw DATETIME string, received_at already narrowed to null upstream.
        // The wire must render an honest null — never the string, and the
        // body must match no DATETIME pattern at all.
        $sessionRow = [
            'id' => 'sess-1',
            'server_id' => self::SERVER_ID,
            'worker_node' => 'worker-a',
            'opened_at' => '2026-10-28 14:03:22',
            'closed_at' => null,
            'bytes_in' => 10,
            'bytes_out' => 20,
            'close_reason' => null,
            'last_frame_at' => null,
        ];
        $historyRows = [[
            'id' => 'hb-1',
            'version' => '0.11.0',
            'uptime_seconds' => 3600,
            'active_sessions' => 2,
            'active_transcodes' => 0,
            'received_at' => null,
        ]];

        $response = $this->makeController($sessionRow, $historyRows)
            ->getServerDetail($this->request(), ['id' => self::SERVER_ID]);

        self::assertStringNotContainsString('2026-10-28 14:03:22', $response->body);
        self::assertDoesNotMatchRegularExpression(
            '/\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}/',
            $response->body,
            'No MySQL DATETIME string may reach this payload.',
        );

        $payload = self::arrayNode(json_decode($response->body, true));
        self::assertNull(self::arrayNode($payload['relay_session'])['opened_at']);
        self::assertNull(self::arrayNode(self::arrayNode($payload['heartbeat_history'])[0])['received_at']);
    }

    public function testDetailPayloadWithoutSessionOrHistoryIsClean(): void
    {
        $response = $this->makeController(null, [])
            ->getServerDetail($this->request(), ['id' => self::SERVER_ID]);

        self::assertSame(200, $response->statusCode);
        $payload = self::arrayNode(json_decode($response->body, true));
        self::assertNull($payload['relay_session']);
        self::assertSame([], self::arrayNode($payload['heartbeat_history']));
        self::assertIsInt(self::arrayNode($payload['server'])['last_seen_at']);
    }

    public function testForeignAndUnknownServersAnswerOneByteIdentical404(): void
    {
        // S-hub-edge-22 (finding phlix-hub-edge-025): the detail surface
        // must not leak WHICH server ids exist under other accounts.
        // Unknown id and foreign-owned id answer with the identical
        // `server.not_found` 404 frame — the law ServerProxyController's
        // owner check (M-HUB-27) has always carried.
        $foreign = new ServerInfoDto(
            serverId: self::SERVER_ID,
            userId: 'someone-else',
            serverName: 'living-room',
            version: '0.11.0',
            lastSeenAt: 1_762_081_234,
            status: 'online',
            hostnameCandidates: [],
            relayActive: true,
        );

        $serverInfo = $this->createMock(ServerInfoHandler::class);
        $serverInfo->method('getServerInfo')->willReturnCallback(
            static fn (string $id): ?ServerInfoDto => $id === self::SERVER_ID ? $foreign : null,
        );

        $ctrl = new ServerDetailController(
            $serverInfo,
            $this->createMock(RelaySessionManager::class),
            $this->createMock(HeartbeatHandler::class),
            $this->createMock(TlsCertificateManager::class),
        );

        $unknown = $ctrl->getServerDetail($this->request(), ['id' => 'no-such-server']);
        $isForeign = $ctrl->getServerDetail($this->request(), ['id' => self::SERVER_ID]);

        self::assertSame(404, $unknown->statusCode);
        self::assertStringContainsString('server.not_found', $unknown->body);
        self::assertSame($unknown->statusCode, $isForeign->statusCode);
        self::assertSame($unknown->body, $isForeign->body);
        self::assertStringNotContainsString('server.not_owned', $isForeign->body);
    }

    public function testRequestPathServesSecondExpiryCallFromTheMemo(): void
    {
        // S-tunnel-015 acceptance: expiry data unchanged on the wire and a
        // memo hit on the second call. A real TlsCertificateManager over a
        // real self-signed certificate — no proc_open anywhere on this path.
        $this->tmpDir = sys_get_temp_dir() . '/phlix-tls-detail-' . uniqid();
        mkdir($this->tmpDir . '/memo-hit.phlix.media', 0755, true);
        $certPath = $this->tmpDir . '/memo-hit.phlix.media/fullchain.pem';
        file_put_contents($this->tmpDir . '/memo-hit.phlix.media/privkey.pem', "stub\n");

        $cert = $this->generateCert(90);
        file_put_contents($certPath, $cert['pem']);

        $tls = new TlsCertificateManager($this->tmpDir);
        $serverInfo = $this->createMock(ServerInfoHandler::class);
        $serverInfo->method('getServerInfo')->willReturn(new ServerInfoDto(
            serverId: self::SERVER_ID,
            userId: self::USER_ID,
            serverName: 'living-room',
            version: '0.11.0',
            lastSeenAt: 1_762_081_234,
            status: 'online',
            hostnameCandidates: [],
            relayActive: true,
            libraryCount: 1,
            subdomain: 'memo-hit',
        ));
        $ctrl = new ServerDetailController(
            $serverInfo,
            $this->createMock(RelaySessionManager::class),
            $this->createMock(HeartbeatHandler::class),
            $tls,
        );

        $first = self::arrayNode(json_decode(
            $ctrl->getServerDetail($this->request(), ['id' => self::SERVER_ID])->body,
            true,
        ));
        $tlsStatus = self::arrayNode($first['tls_status']);
        self::assertTrue($tlsStatus['provisioned']);
        self::assertFalse($tlsStatus['needs_renewal']);
        self::assertSame((int) ceil(($cert['expiry'] - time()) / 86400), $tlsStatus['expiry_days_remaining']);

        // One memo entry for the cert the request path just read.
        /** @var array<string, array{mtime: int, expiry: int|null}> $memo */
        $memo = (new \ReflectionProperty(TlsCertificateManager::class, 'expiryMemo'))->getValue($tls);
        self::assertSame([$certPath], array_keys($memo));

        // A different-expiry certificate installed under a PRESERVED mtime:
        // the second request must serve the memo — unchanged expiry data on
        // the wire is the proof no re-parse happened. (A real operator
        // install bumps the mtime; the manager-test pins that leg.)
        $mtime = filemtime($certPath);
        self::assertIsInt($mtime);
        file_put_contents($certPath, $this->generateCert(400)['pem']);
        touch($certPath, $mtime);

        $second = self::arrayNode(json_decode(
            $ctrl->getServerDetail($this->request(), ['id' => self::SERVER_ID])->body,
            true,
        ));
        self::assertSame($tlsStatus, self::arrayNode($second['tls_status']), 'Second call must hit the memo.');
        /** @var array<string, array{mtime: int, expiry: int|null}> $memoAfter */
        $memoAfter = (new \ReflectionProperty(TlsCertificateManager::class, 'expiryMemo'))->getValue($tls);
        self::assertSame([$certPath], array_keys($memoAfter), 'The memo must not have re-parsed or grown.');
    }

    #[\Override]
    protected function tearDown(): void
    {
        if ($this->tmpDir !== null) {
            $this->recursiveDelete($this->tmpDir);
            $this->tmpDir = null;
        }
        parent::tearDown();
    }

    /**
     * Generate a throwaway self-signed certificate in-process (no CLI).
     *
     * @return array{pem: string, expiry: int} PEM text + parsed notAfter unix time.
     */
    private function generateCert(int $daysValid): array
    {
        $key = openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);
        if (!$key instanceof OpenSSLAsymmetricKey) {
            throw new RuntimeException('cert fixture: pkey failed: ' . openssl_error_string());
        }

        $csr = openssl_csr_new(['commonName' => 'memo-hit.phlix.media'], $key, ['digest_alg' => 'sha256']);
        if (!$csr instanceof OpenSSLCertificateSigningRequest) {
            throw new RuntimeException('cert fixture: csr failed: ' . openssl_error_string());
        }

        $cert = openssl_csr_sign($csr, null, $key, $daysValid, ['digest_alg' => 'sha256']);
        if (!$cert instanceof OpenSSLCertificate) {
            throw new RuntimeException('cert fixture: sign failed: ' . openssl_error_string());
        }

        $pem = '';
        if (openssl_x509_export($cert, $pem) !== true) {
            throw new RuntimeException('cert fixture: export failed: ' . openssl_error_string());
        }

        $parsed = openssl_x509_parse($pem);
        if (!is_array($parsed) || !is_int($parsed['validTo_time_t'] ?? null)) {
            throw new RuntimeException('cert fixture: generated cert does not parse');
        }

        return ['pem' => $pem, 'expiry' => $parsed['validTo_time_t']];
    }

    private function recursiveDelete(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_dir($path)) {
                $this->recursiveDelete($path);
            } else {
                unlink($path);
            }
        }
        rmdir($dir);
    }
}
