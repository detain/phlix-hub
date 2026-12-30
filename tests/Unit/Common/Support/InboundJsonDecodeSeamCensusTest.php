<?php

/**
 * Phlix hub component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Common\Support;

use Phlix\Hub\Alexa\AlexaEnvelope;
use Phlix\Hub\Alexa\AlexaMediaGateway;
use Phlix\Hub\Http\Controllers\McpController;
use Phlix\Hub\Http\Middleware\AlexaSignatureMiddleware;
use Phlix\Hub\Mcp\McpToolContext;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * S-identity-017 (finding hub-identity-020) grep extinction pin: the bare
 * `json_decode()` sites inventoried on this card now ride the shared
 * depth-capped {@see \Phlix\Shared\Support\Json::decodeInbound()} seam, and
 * zero bare calls may remain in ANY of the five files — the same pin idiom
 * {@see \Phlix\Hub\Tests\Unit\Hub\ClaimRequestHandlerTest} runs for the group
 * paths. A bare default-depth call answers an over-nested hostile document
 * with the same silent `null` as an honest typo; the seam tells the two
 * classes apart (null vs rethrown `JsonException`), which is what lets the
 * wire gates refuse depth LOUDLY.
 *
 * The positive half matters as much as the negative half: a file with its
 * decode deleted outright would also show zero bare calls, so each file must
 * additionally carry at least one `Json::decodeInbound` read.
 *
 * @package Phlix\Hub\Tests\Unit\Common\Support
 */
final class InboundJsonDecodeSeamCensusTest extends TestCase
{
    /**
     * The five files named by the card, as classes so the paths resolve by
     * reflection and cannot silently drift away from a renamed file.
     *
     * @var list<class-string>
     */
    private const TARGETS = [
        McpController::class,
        AlexaEnvelope::class,
        AlexaMediaGateway::class,
        McpToolContext::class,
        AlexaSignatureMiddleware::class,
    ];

    public function testBareJsonDecodeIsExtinctFromTheIdentity017Files(): void
    {
        foreach (self::TARGETS as $class) {
            $file = (new ReflectionClass($class))->getFileName();
            self::assertIsString($file, $class . ': source path must resolve');
            $source = file_get_contents($file);
            self::assertIsString($source, $class . ': source must be readable');

            self::assertSame(
                0,
                substr_count($source, 'json_decode('),
                $class . ' still carries a bare json_decode() call; inbound reads ride'
                    . ' Json::decodeInbound (S-identity-017).',
            );
            self::assertStringContainsString(
                'Json::decodeInbound',
                $source,
                $class . ' lost its seam read entirely — the zero-bare-call pin above'
                    . ' must not be satisfiable by deleting the decode.',
            );
        }
    }
}
