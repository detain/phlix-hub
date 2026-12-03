<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Support\Http;

use Phlix\Hub\Http\Request;
use Phlix\Hub\Http\Response;

/**
 * Second named handler class for the class-string dispatch law tests
 * ({@see \Phlix\Hub\Tests\Unit\Http\RouterTest}).
 *
 * S-hub-edge-09 round 1 (MAJOR-1): a deliberate twin of
 * {@see RouterClassHandlerProbe} — SAME public method name `handle`, different
 * class, its own recording statics. Two routes registering `[Probe, 'handle']`
 * and `[ProbeTwin, 'handle']` pin that the instance cache is keyed by the
 * CLASS STRING: a cache keyed by the method name would resolve both routes to
 * whichever class was constructed first, silently dispatching one route to the
 * other class's instance.
 */
final class RouterClassHandlerProbeTwin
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

        return (new Response())->status(200)->json(['ok' => true, 'label' => self::class]);
    }

    /** Reset the recording state (tests assert exact counts). */
    public static function reset(): void
    {
        self::$constructions = 0;
        self::$seenIds = [];
    }
}
