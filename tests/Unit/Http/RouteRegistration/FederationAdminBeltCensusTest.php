<?php

/**
 * Phlix hub component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Http\RouteRegistration;

use Phlix\Hub\Http\Router;

/**
 * phlix-hub__edge::S-edge-032 (finding phlix-hub-edge-042) — a PATH-KEYED
 * admin-belt census over the FederationController and HubSettingsController
 * surfaces, run against the real composed route table.
 *
 * WHY THIS EXISTS ALONGSIDE THE MANIFEST SUITES — {@see RegistrarAuthGateTest}
 * and ApplicationRouteCompositionTest::testAdminRoutesCarryAuthThenAdminMiddleware()
 * both key on {@see RouteManifest}: the gate a route must clear is a
 * hand-written label that the SAME change which weakens the binding can
 * rewrite. A future `/api/v1/me/federation/...` route registered with only
 * `AuthMiddleware` and labelled `auth-json` in the manifest would sail through
 * every existing assertion — the manifest would faithfully describe the hole.
 * This census keys on the PATH instead: every route the production
 * composition registers under a belted prefix must carry
 * [AuthMiddleware, AdminMiddleware], in that order, whatever any manifest
 * claims, and the prefix sets themselves are pinned so the surface can neither
 * grow nor shrink silently.
 *
 * The finding's subject is the estate's belt law: the most privileged mutation
 * surface (federation admin-delegation minting included) relies on the route
 * table alone — neither FederationController nor HubSettingsController carries
 * an inline requireAdmin() belt like AdminUpdatesController's. The acceptance
 * makes the inline belt the OPTIONAL half; this census is the mandatory
 * executable half, and it dispatches too, so a group-binding drop reddens both
 * the boot-shape assertion and the request itself.
 *
 * SEAT-PATH DRIFT NOTE: the seat names `/api/v1/federation*`; the live mount
 * is `/api/v1/me/federation` (MOUNT LAW S-hub-edge-23,
 * docs/admin-mount-carve-out.md). Both spellings are belted here, so the
 * atomic relocation that doc contemplates stays census-pinned on whichever
 * side the surface lives.
 *
 * @package Phlix\Hub\Tests\Unit\Http\RouteRegistration
 */
final class FederationAdminBeltCensusTest extends RouteRegistrationTestCase
{
    /**
     * Prefixes whose ENTIRE registered surface is admin-only.
     *
     * Keyed by surface so a failure names which family drifted:
     *  - federation: FederationController's admin REST surface (MOUNT LAW
     *    S-hub-edge-23 keeps it under /me; the bare `/api/v1/federation`
     *    spelling guards the documented relocation);
     *  - settings:   HubSettingsController's two mounts — the
     *    `/api/v1/me/hub-settings` surface and its `/api/v1/admin/settings`
     *    twin.
     *
     * The legacy page pointers (`/federation`, `/federation/shares`,
     * `/hub-settings`) are deliberately NOT belted — they are bare 302s into
     * the SPA, pinned as such by ApplicationRouteCompositionTest, and the
     * `/api/v1` anchors below cannot match them.
     *
     * @var array<string, string> route-path prefix => surface label
     */
    private const BELTED_PREFIXES = [
        '/api/v1/me/federation'   => 'federation',
        '/api/v1/federation'      => 'federation',
        '/api/v1/me/hub-settings' => 'settings',
        '/api/v1/admin/settings'  => 'settings',
    ];

    /**
     * The federation surface, hand-transcribed from the group
     * `Application::registerFederationRoutes()` binds to
     * [$authMiddleware, $adminMiddleware] — the census's own golden. A new
     * route on this surface must be added here CONSCIOUSLY; the property
     * tests below then refuse it any weaker belt than [Auth, Admin].
     *
     * Sorted exactly as ksort() orders the census keys ("METHOD path").
     *
     * @var list<string>
     */
    private const EXPECTED_FEDERATION_KEYS = [
        'DELETE /api/v1/me/federation/admin-delegations/{id}',
        'DELETE /api/v1/me/federation/library-shares/outgoing/{id}',
        'DELETE /api/v1/me/federation/peers/{id}',
        'GET /api/v1/me/federation/admin-delegations',
        'GET /api/v1/me/federation/hub-config',
        'GET /api/v1/me/federation/library-shares/incoming',
        'GET /api/v1/me/federation/library-shares/outgoing',
        'GET /api/v1/me/federation/peers',
        'POST /api/v1/me/federation/admin-delegations',
        'POST /api/v1/me/federation/library-shares/incoming/{id}/accept',
        'POST /api/v1/me/federation/library-shares/incoming/{id}/reject',
        'POST /api/v1/me/federation/library-shares/outgoing',
        'POST /api/v1/me/federation/peers',
        'PUT /api/v1/me/federation/hub-config',
        'PUT /api/v1/me/federation/peers/{id}/admin-delegation',
        'PUT /api/v1/me/federation/peers/{id}/leaf-hub-id',
        'PUT /api/v1/me/federation/peers/{id}/relay',
    ];

    /**
     * HubSettingsController's mounts, GET + PUT each, same transcription law
     * as {@see self::EXPECTED_FEDERATION_KEYS}.
     *
     * @var list<string>
     */
    private const EXPECTED_SETTINGS_KEYS = [
        'GET /api/v1/admin/settings',
        'GET /api/v1/me/hub-settings',
        'PUT /api/v1/admin/settings',
        'PUT /api/v1/me/hub-settings',
    ];

    /**
     * The census must never run empty: a mass rename of the mount (or a
     * registrar that stopped binding its group) would otherwise pass every
     * per-route assertion vacuously.
     */
    public function testCensusMatchesBothSurfaces(): void
    {
        $census = $this->beltedCensus($this->runRegistrar('registerRoutes'));

        self::assertNotEmpty(
            $this->keysForSurface($census, 'federation'),
            'no route under a federation prefix carries the belt — the surface renamed or vanished',
        );
        self::assertNotEmpty(
            $this->keysForSurface($census, 'settings'),
            'no route under a hub-settings/admin-settings prefix carries the belt',
        );
    }

    /**
     * The federation surface of the LIVE composed table is exactly the pinned
     * census — no route added without a conscious belt review, none deleted
     * without this list noticing.
     */
    public function testFederationSurfaceIsExactlyThePinnedCensus(): void
    {
        $census = $this->beltedCensus($this->runRegistrar('registerRoutes'));
        $found  = $this->keysForSurface($census, 'federation');

        $expected = self::EXPECTED_FEDERATION_KEYS;
        sort($expected);

        self::assertSame(
            $expected,
            $found,
            "the /api/v1(+me)/federation surface changed shape.\n"
            . 'Added (must be belt-reviewed AND labelled here): ['
            . implode(', ', array_diff($found, $expected))
            . "]\nRemoved (update the census and RouteManifest together): ["
            . implode(', ', array_diff($expected, $found))
            . ']',
        );
    }

    /**
     * Same pin for HubSettingsController's two mounts.
     */
    public function testAdminSettingsSurfaceIsExactlyThePinnedCensus(): void
    {
        $census = $this->beltedCensus($this->runRegistrar('registerRoutes'));
        $found  = $this->keysForSurface($census, 'settings');

        $expected = self::EXPECTED_SETTINGS_KEYS;
        sort($expected);

        self::assertSame(
            $expected,
            $found,
            "the /api/v1/admin/settings + /api/v1/me/hub-settings surface changed shape.\n"
            . 'Added (must be belt-reviewed AND labelled here): ['
            . implode(', ', array_diff($found, $expected))
            . "]\nRemoved (update the census and RouteManifest together): ["
            . implode(', ', array_diff($expected, $found))
            . ']',
        );
    }

    /**
     * THE property the finding names: every belted-surface route in the real
     * composed table carries [AuthMiddleware, AdminMiddleware], in that order
     * — asserted STRUCTURALLY, so a group-binding drop reddens here even
     * though the controllers themselves are constructor-less stubs the chain
     * must never reach.
     */
    public function testEveryBeltedRouteCarriesAuthThenAdminMiddleware(): void
    {
        $census = $this->beltedCensus($this->runRegistrar('registerRoutes'));
        self::assertNotEmpty($census, 'the census ran empty — see testCensusMatchesBothSurfaces');

        foreach ($census as $key => $entry) {
            self::assertSame(
                [$this->authMiddleware, $this->adminMiddleware],
                $entry['chain'],
                $key . ' must be gated [AuthMiddleware, AdminMiddleware], in that order '
                . '(finding phlix-hub-edge-042: this surface has no inline belt, so the '
                . 'route table IS the gate and may not drift)',
            );
        }
    }

    /**
     * The executable half, anonymously: every belted route refuses a caller
     * with no credentials with the 401 `auth.required` frame — not a 404
     * (route gone), not a 200 (belt dropped, handler reached).
     */
    public function testEveryBeltedRouteRefusesAnAnonymousCaller(): void
    {
        $router = $this->runRegistrar('registerRoutes');

        foreach (array_keys($this->beltedCensus($router)) as $key) {
            [$method, $path] = explode(' ', $key, 2);

            $response = $this->dispatchExpectingRegistered(
                $router,
                $this->request($method, $this->concreteUrl($path)),
                sprintf('Application::registerRoutes() must register %s', $key),
            );

            self::assertSame(401, $response->statusCode, $key . ' must 401 an anonymous caller');
            self::assertStringContainsString(
                'auth.required',
                $response->body,
                $key . ' must refuse with the auth.required frame, not some other 401',
            );
        }
    }

    /**
     * The executable half, authenticated-but-not-admin: the admin check is
     * what distinguishes this surface, and a chain that kept AuthMiddleware
     * while dropping AdminMiddleware answers 200-and-beyond to exactly this
     * caller. It must be refused 403 `auth.not_admin`.
     */
    public function testEveryBeltedRouteRefusesAnAuthenticatedNonAdmin(): void
    {
        $router = $this->runRegistrar('registerRoutes');

        foreach (array_keys($this->beltedCensus($router)) as $key) {
            [$method, $path] = explode(' ', $key, 2);

            $response = $this->dispatchExpectingRegistered(
                $router,
                $this->request($method, $this->concreteUrl($path), 'plain-user-' . md5($key)),
                sprintf('Application::registerRoutes() must register %s', $key),
            );

            self::assertSame(
                403,
                $response->statusCode,
                $key . ' must be admin-gated — an authenticated non-admin got '
                . $response->statusCode . ' instead of 403',
            );
            self::assertStringContainsString(
                'auth.not_admin',
                $response->body,
                $key . ' must refuse with the auth.not_admin frame, not some other 403',
            );
        }
    }

    /**
     * Enumerate the LIVE table and keep every route whose registered path sits
     * under a belted prefix, with the middleware chain the router holds for it.
     *
     * @return array<string, array{chain: array<int, callable>, surface: string}>
     *       "METHOD path" => the route's belt + which surface claimed it, ksorted
     */
    private function beltedCensus(Router $router): array
    {
        $census = [];
        foreach ($router->getRoutes() as $method => $routes) {
            foreach ($routes as $route) {
                foreach (self::BELTED_PREFIXES as $prefix => $surface) {
                    if (str_starts_with($route['path'], $prefix)) {
                        $census[$method . ' ' . $route['path']] = [
                            'chain'   => $route['middleware'],
                            'surface' => $surface,
                        ];
                        break;
                    }
                }
            }
        }
        ksort($census);

        return $census;
    }

    /**
     * Census keys belonging to one surface, in the census's own sorted order.
     *
     * @param array<string, array{chain: array<int, callable>, surface: string}> $census
     *
     * @return list<string>
     */
    private function keysForSurface(array $census, string $surface): array
    {
        $keys = [];
        foreach ($census as $key => $entry) {
            if ($entry['surface'] === $surface) {
                $keys[] = $key;
            }
        }

        return $keys;
    }

    /**
     * A concrete URL for a route template: every `{...}` placeholder segment
     * becomes one literal token. The belted surface only uses plain `{id}`
     * captures (`[^/]+`), which the token satisfies.
     */
    private function concreteUrl(string $path): string
    {
        $url = preg_replace('/\{[^{}]+\}/', 'census-1', $path);
        self::assertIsString($url);

        return $url;
    }
}
