<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Hub;

use Phlix\Hub\Hub\ClaimRequestHandler;
use Phlix\Hub\Hub\EnrollmentJwtService;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;

/**
 * Extinction pin for finding hub-tunnel-071 (S-tunnel-022): the enrollment-JWT
 * minter has ONE construction path — the DI provider.
 *
 * Before this row, ClaimRequestHandler built its own instance per mint
 * (`makeEnrollmentJwtService()`), bypassing whatever key material, base URL
 * and settings seam the container wires. The handler now takes the service by
 * constructor, and the provider's factory closure is the only `new` in the
 * production tree. This test owns both halves of that law:
 *
 *   1. grep extinction — exactly one `new EnrollmentJwtService(` site across
 *      src/, scripts/ and bin/, and it is the provider. A future handler-
 *      local instance (or a second factory) reddens this pin; the fix is to
 *      inject, never to re-new.
 *   2. the DI wiring itself — ClaimRequestHandler's second constructor
 *      parameter is typed EnrollmentJwtService (the singleton slot), not the
 *      raw key manager, so the funnel is structural, not conventional.
 */
final class EnrollmentJwtServiceConstructionTest extends TestCase
{
    /** The sanctioned single construction site, relative to the repo root. */
    private const PROVIDER = 'src/Common/Container/Providers/HubServicesProvider.php';

    public function testProductionTreeHasExactlyOneConstructionSiteTheProvider(): void
    {
        $hubRoot = dirname(__DIR__, 3);
        $needle = 'new EnrollmentJwtService(';
        $sites = [];

        foreach (['src', 'scripts', 'bin'] as $dir) {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($hubRoot . '/' . $dir),
            );
            /** @var \SplFileInfo $file */
            foreach ($iterator as $file) {
                if (!$file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }
                $contents = (string) file_get_contents($file->getPathname());
                $count = substr_count($contents, $needle);
                if ($count > 0) {
                    $sites[ltrim(str_replace($hubRoot . '/', '', $file->getPathname()), '/')] = $count;
                }
            }
        }

        self::assertSame(
            [self::PROVIDER => 1],
            $sites,
            'EnrollmentJwtService must be constructed ONLY by the DI provider (hub-tunnel-071): '
            . 'consumers receive the singleton by constructor injection, never by a local new.',
        );
    }

    public function testClaimRequestHandlerTakesTheMinterByConstructor(): void
    {
        $constructor = (new ReflectionClass(ClaimRequestHandler::class))->getConstructor();
        self::assertInstanceOf(ReflectionMethod::class, $constructor);

        $params = $constructor->getParameters();
        self::assertCount(6, $params, 'the documented 6-parameter constructor shape');

        $second = $params[1] ?? null;
        self::assertInstanceOf(ReflectionParameter::class, $second);
        $type = $second->getType();
        self::assertInstanceOf(ReflectionNamedType::class, $type);
        self::assertSame(
            EnrollmentJwtService::class,
            $type->getName(),
            'Parameter 2 is the injected minter — the pre-S-tunnel-022 shape took the raw '
            . 'Ed25519KeyManager here and built the service per call, bypassing the provider.',
        );
    }
}
