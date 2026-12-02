<?php

/**
 * Phlix Hub component: Unit.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Http\Controllers;

use Phlix\Hub\Http\Controllers\AuditLogController;
use Phlix\Hub\Http\Request;
use Phlix\Hub\Hub\AuditLogRepository;
use PHPUnit\Framework\TestCase;

/**
 * S-hub-identity-22 — the audit-log display surface against pseudonymized
 * failed-login rows.
 *
 * The viewer renders every stored `context` object opaquely; it never reads
 * a raw `identifier` key. This pin proves the display path is degrade-safe
 * for the new `{identifier_fp, identifier_is_email}` shape: a row written by
 * the pseudonymized audit path round-trips through the JSON envelope with no
 * field the UI depends on going missing, and a legacy null-context row keeps
 * rendering beside it.
 */
final class AuditLogControllerTest extends TestCase
{
    public function testFailedLoginAuditPseudonymRowDisplaysDegradeSafe(): void
    {
        $pseudonymRow = [
            'id' => 'a-1',
            'event' => 'auth_failure',
            'user_id' => null,
            'actor' => null,
            'session_id' => null,
            'device_id' => 'device-1',
            'resource' => null,
            'action' => null,
            'success' => false,
            'reason' => 'unknown_user',
            'ip_address' => '10.0.0.7',
            'user_agent' => null,
            'context' => [
                'identifier_fp' => 'deadbeefdeadbeef',
                'identifier_is_email' => false,
                'device_id' => 'device-1',
            ],
            'created_at' => '2026-12-02 00:00:00',
        ];

        // Legacy row from before fingerprints existed — must still display.
        $legacyRow = [
            'id' => 'a-0',
            'event' => 'auth_failure',
            'user_id' => null,
            'actor' => null,
            'session_id' => null,
            'device_id' => 'device-0',
            'resource' => null,
            'action' => null,
            'success' => false,
            'reason' => 'unknown_user',
            'ip_address' => '10.0.0.6',
            'user_agent' => null,
            'context' => null,
            'created_at' => '2026-12-01 00:00:00',
        ];

        $repo = $this->createMock(AuditLogRepository::class);
        $repo->expects(self::once())
            ->method('find')
            ->willReturn(['entries' => [$pseudonymRow, $legacyRow], 'total' => 2]);

        $request = new Request();
        $request->method = 'GET';
        $request->path = '/api/v1/me/audit-logs';

        $response = (new AuditLogController($repo))->index($request);

        self::assertSame(200, $response->statusCode);
        // The envelope carries no raw-identifier contract to break; nothing on
        // the wire names an `identifier` field at all.
        self::assertStringNotContainsString('"identifier"', $response->body);

        /** @var array<string,mixed> $decoded */
        $decoded = json_decode($response->body, true);
        self::assertIsArray($decoded);
        // Opaque pass-through: both the pseudonymized and the legacy row come
        // back intact — the viewer needs no key the new shape drops.
        self::assertSame([$pseudonymRow, $legacyRow], $decoded['logs']);
        self::assertSame(2, $decoded['total']);
    }
}
