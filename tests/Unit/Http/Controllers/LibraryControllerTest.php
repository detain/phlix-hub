<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Http\Controllers;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Phlix\Hub\Hub\LibrarySharingHandler;
use Phlix\Hub\Http\Controllers\LibraryController;
use Phlix\Hub\Http\Request;

/**
 * S-hub-edge-17 — pins every decision arm of {@see LibraryController::listForServer()}.
 *
 * Before this file the `GET /api/v1/me/libraries` surface had only route
 * registration/composition coverage (RouteManifest, ApplicationRoute* tests);
 * the controller body itself — the 401/400/403/200 ladder and the row-mapping
 * loop — was never exercised. Each arm here runs against a fake
 * {@see LibrarySharingHandler} so the pins hold regardless of database state,
 * and the two handler call sites pin their EXACT argument order because the
 * siblings take the identity pair in opposite orders
 * (`isServerOwnedByUser(serverId, userId)` vs
 * `getDistinctLibrariesForServer(ownerId, serverId)`) — a future "tidy" swap
 * of either would silently flip ownership checks.
 *
 * Arm-shape note (the one place the plan's arm list and the shipped behavior
 * diverge): the finding enumerated a "404 (unknown server)" arm, but the
 * controller has no distinct unknown-server refusal — ownership is the single
 * joined existence+owner probe, so a server id that does not exist and a
 * server id owned by someone else produce the byte-identical 403
 * `not_server_owner` frame (pinned both ways below; deliberately no
 * enumeration oracle). That is current shipped behavior and this step keeps
 * the controller untouched; making unknown-vs-not-owned distinguishable would
 * be a wire-visible change and is a follow-up finding row, not a drive-by.
 *
 * @package Phlix\Hub\Tests\Unit\Http\Controllers
 */
final class LibraryControllerTest extends TestCase
{
    private LibrarySharingHandler&MockObject $handler;
    private LibraryController $controller;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->handler = $this->createMock(LibrarySharingHandler::class);
        $this->controller = new LibraryController($this->handler);
    }

    /**
     * Build the GET request this endpoint expects.
     *
     * @param array<string, mixed> $query
     */
    private function request(?string $userId, array $query): Request
    {
        $request = new Request();
        $request->method = 'GET';
        $request->path = '/api/v1/me/libraries';
        $request->userId = $userId;
        $request->query = $query;

        return $request;
    }

    public function testListForServerReturnsTheUnauthorizedFrameWithoutIdentity(): void
    {
        $this->handler->expects(self::never())->method('isServerOwnedByUser');
        $this->handler->expects(self::never())->method('getDistinctLibrariesForServer');

        $response = $this->controller->listForServer($this->request(null, ['server_id' => 'srv-1']));

        self::assertSame(401, $response->statusCode);
        self::assertSame('{"error":"Unauthorized","code":"auth.required"}', $response->body);
    }

    /**
     * The seam law: a null identity and an empty-string identity are the SAME
     * absence (ControllerRequests::authenticatedUserId). The 401 arm must
     * fire for both, never leak into the ownership probe.
     */
    public function testListForServerTreatsEmptyStringIdentityAsUnauthenticated(): void
    {
        $this->handler->expects(self::never())->method('isServerOwnedByUser');

        $response = $this->controller->listForServer($this->request('', ['server_id' => 'srv-1']));

        self::assertSame(401, $response->statusCode);
        self::assertSame('{"error":"Unauthorized","code":"auth.required"}', $response->body);
    }

    public function testListForServerReturnsBadRequestWhenServerIdIsAbsent(): void
    {
        $this->handler->expects(self::never())->method('isServerOwnedByUser');

        $response = $this->controller->listForServer($this->request('user-1', []));

        self::assertSame(400, $response->statusCode);
        self::assertSame('{"error":"Bad Request","code":"missing_server_id"}', $response->body);
    }

    public function testListForServerReturnsBadRequestWhenServerIdIsEmptyString(): void
    {
        $this->handler->expects(self::never())->method('isServerOwnedByUser');

        $response = $this->controller->listForServer($this->request('user-1', ['server_id' => '']));

        self::assertSame(400, $response->statusCode);
        self::assertSame('{"error":"Bad Request","code":"missing_server_id"}', $response->body);
    }

    /**
     * The is_string() guard: a query array may carry anything (?server_id[]=a),
     * and the 400 arm (not a TypeError, not a probe against an array id) owns it.
     */
    public function testListForServerReturnsBadRequestWhenServerIdIsNotAString(): void
    {
        $this->handler->expects(self::never())->method('isServerOwnedByUser');

        $response = $this->controller->listForServer($this->request('user-1', ['server_id' => ['a']]));

        self::assertSame(400, $response->statusCode);
        self::assertSame('{"error":"Bad Request","code":"missing_server_id"}', $response->body);
    }

    public function testListForServerReturnsForbiddenWhenUserDoesNotOwnTheServer(): void
    {
        $this->handler->expects(self::once())
            ->method('isServerOwnedByUser')
            ->with('srv-1', 'user-1')
            ->willReturn(false);
        $this->handler->expects(self::never())->method('getDistinctLibrariesForServer');

        $response = $this->controller->listForServer($this->request('user-1', ['server_id' => 'srv-1']));

        self::assertSame(403, $response->statusCode);
        self::assertSame('{"error":"Forbidden","code":"not_server_owner"}', $response->body);
    }

    /**
     * The plan's "404 (unknown server)" arm as it actually ships: an unknown
     * server id fails the same joined existence+owner probe as a foreign one,
     * so both refusals are the byte-identical 403 frame. Pinning the collapse
     * keeps a future "improvement" (404 for unknown) from sliding in without
     * its own wire-contract step — and documents that the endpoint leaks no
     * server-existence oracle.
     */
    public function testUnknownServerCollapsesIntoTheForbiddenArmNotADistinctNotFound(): void
    {
        $this->handler->expects(self::once())
            ->method('isServerOwnedByUser')
            ->with('srv-never-minted', 'user-1')
            ->willReturn(false);
        $this->handler->expects(self::never())->method('getDistinctLibrariesForServer');

        $response = $this->controller->listForServer($this->request('user-1', ['server_id' => 'srv-never-minted']));

        self::assertSame(403, $response->statusCode);
        self::assertSame('{"error":"Forbidden","code":"not_server_owner"}', $response->body);
    }

    public function testListForServerReturnsTheOwnerLibraryPairsInOrder(): void
    {
        $this->handler->expects(self::once())
            ->method('isServerOwnedByUser')
            ->with('srv-9', 'user-9')
            ->willReturn(true);
        $this->handler->expects(self::once())
            ->method('getDistinctLibrariesForServer')
            // NOTE the opposite argument order vs isServerOwnedByUser above:
            // (ownerId, serverId). This pin is the load-bearing half of that law.
            ->with('user-9', 'srv-9')
            ->willReturn([
                ['library_id' => 'lib-1', 'library_name' => 'Movies'],
                ['library_id' => 'lib-2', 'library_name' => 'TV Shows'],
            ]);

        $response = $this->controller->listForServer($this->request('user-9', ['server_id' => 'srv-9']));

        self::assertSame(200, $response->statusCode);
        self::assertSame(
            '{"libraries":[{"id":"lib-1","name":"Movies"},{"id":"lib-2","name":"TV Shows"}]}',
            $response->body,
        );
    }

    /**
     * The row-filter arm: RowMap::str is strict (only real strings pass), so a
     * blank id — or a driver-emulated int id — drops the row instead of
     * rendering a keyless entry in the invite-form dropdown.
     */
    public function testListForServerDropsRowsWithoutAStringLibraryId(): void
    {
        $this->handler->expects(self::once())->method('isServerOwnedByUser')->willReturn(true);
        $this->handler->expects(self::once())->method('getDistinctLibrariesForServer')->willReturn([
            ['library_id' => '', 'library_name' => 'Ghost'],
            ['library_id' => 7, 'library_name' => 'Emulated Int'],
            ['library_id' => 'lib-keep', 'library_name' => 'Real'],
        ]);

        $response = $this->controller->listForServer($this->request('user-1', ['server_id' => 'srv-1']));

        self::assertSame(200, $response->statusCode);
        self::assertSame('{"libraries":[{"id":"lib-keep","name":"Real"}]}', $response->body);
    }

    /**
     * A name-less row still rides (id kept, name collapses to ''): the
     * dropdown renders the id, and no arm of the controller invents a 500.
     */
    public function testListForServerFallsBackToEmptyNameForRowsWithoutLibraryName(): void
    {
        $this->handler->expects(self::once())->method('isServerOwnedByUser')->willReturn(true);
        $this->handler->expects(self::once())->method('getDistinctLibrariesForServer')
            ->willReturn([['library_id' => 'lib-1']]);

        $response = $this->controller->listForServer($this->request('user-1', ['server_id' => 'srv-1']));

        self::assertSame(200, $response->statusCode);
        self::assertSame('{"libraries":[{"id":"lib-1","name":""}]}', $response->body);
    }

    public function testListForServerReturnsEmptyLibrariesListWhenServerHasNone(): void
    {
        $this->handler->expects(self::once())->method('isServerOwnedByUser')->willReturn(true);
        $this->handler->expects(self::once())->method('getDistinctLibrariesForServer')->willReturn([]);

        $response = $this->controller->listForServer($this->request('user-1', ['server_id' => 'srv-1']));

        self::assertSame(200, $response->statusCode);
        self::assertSame('{"libraries":[]}', $response->body);
    }
}
