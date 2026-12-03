<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Support\Http;

use Phlix\Hub\Http\Request;
use Phlix\Hub\Http\Response;

/**
 * Named handler class for the class-string dispatch tests
 * ({@see \Phlix\Hub\Tests\Unit\Http\RouterTest}).
 *
 * S-hub-edge-09 (finding hub-edge-031): every construction bumps the static
 * counter and every dispatch records the spl_object_id of the instance that
 * answered, so the tests can pin that a `[Class::class, 'method']` handler is
 * resolved exactly once per router and the SAME instance serves every route
 * and every request that names it.
 */
final class RouterClassHandlerProbe
{
    /** @var int Number of times this class was constructed. */
    public static int $constructions = 0;

    /** @var list<int> spl_object_id of the answering instance, per dispatch. */
    public static array $seenIds = [];

    public function __construct()
    {
        self::$constructions++;
    }

    /**
     * @param Request              $request Incoming request.
     * @param array<string, string> $params  Path params.
     */
    public function handle(Request $request, array $params): Response
    {
        self::$seenIds[] = spl_object_id($this);

        // The label pins WHICH class answered: a class-string instance cache
        // keyed by anything other than the class string (S-hub-edge-09 r1
        // MAJOR-1) would answer a twin-class route with the wrong shared
        // instance, and only the label exposes that.
        return (new Response())->status(200)->json(['ok' => true, 'label' => self::class]);
    }

    /** Reset the recording state (tests assert exact counts). */
    public static function reset(): void
    {
        self::$constructions = 0;
        self::$seenIds = [];
    }
}
