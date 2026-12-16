<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Mcp;

use InvalidArgumentException;
use Phlix\Hub\Mcp\McpScopes;
use Phlix\Hub\Mcp\McpToolContext;
use Phlix\Hub\Mcp\McpToolInterface;
use Phlix\Hub\Mcp\McpToolRegistry;
use Phlix\Hub\Mcp\Tools\GetMediaTool;
use Phlix\Hub\Mcp\Tools\GetPlaybackInfoTool;
use Phlix\Hub\Mcp\Tools\ListLibrariesTool;
use Phlix\Hub\Mcp\Tools\ListServersTool;
use Phlix\Hub\Mcp\Tools\SearchMediaTool;
use Phlix\Hub\Tests\Support\DecodedJsonAssertions;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_column;
use function count;

/**
 * Unit tests for {@see McpToolRegistry} and the shipped tool descriptors.
 *
 * ## What this suite actually drives
 *
 * The five shipped tools, directly — this is not incidental traffic. The
 * registry's constructor calls `name()` and `requiredScope()` on each,
 * {@see testDescribeListsEveryToolWithASchemaAndAScope()} calls
 * `describe()` (which calls `description()` and `inputSchema()` on each), and
 * {@see testEveryShippedToolDeclaresAUsableSchema()} asserts, per tool,
 * that the schema is an object, that it refuses unknown properties, that the
 * description is non-empty and that the required scope is one {@see McpScopes}
 * knows. Those are assertions ABOUT each tool class.
 *
 * What this suite does NOT exercise is `call()`; that is
 * {@see McpCrossUserIsolationTest}.
 *
 * This file carries no coverage metadata (S311) — in this repository that
 * metadata discards every executed line outside the units it names, and the
 * tag must not be written out in prose here either, because PHPUnit parses it
 * out of a sentence as an invalid entry and discards the attribution anyway.
 *
 * @package Phlix\Hub\Tests\Unit\Mcp
 */
final class McpToolRegistryTest extends TestCase
{
    use DecodedJsonAssertions;

    /**
     * A duplicate name must be a wiring-time failure. `Router::addRoute()`
     * taught this repository what silent replacement costs: the later
     * registration wins and nothing notices. A registry keyed by name has the
     * same hazard, so it throws instead.
     */
    public function testADuplicateToolNameThrowsRatherThanReplacing(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/Duplicate MCP tool name/');

        new McpToolRegistry([new ListServersTool(), new ListServersTool()]);
    }

    /**
     * A tool that requires a scope nobody can hold would be silently dead —
     * present in `tools/list`, refused on every call. Fail at wiring instead.
     */
    public function testAToolRequiringAnUnknownScopeThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/unknown scope/');

        new McpToolRegistry([new class implements McpToolInterface {
            #[\Override]
            public function name(): string
            {
                return 'bogus';
            }

            #[\Override]
            public function description(): string
            {
                return 'A tool with a scope no token can hold.';
            }

            /** @return array<string, mixed> */
            #[\Override]
            public function inputSchema(): array
            {
                return ['type' => 'object'];
            }

            #[\Override]
            public function requiredScope(): string
            {
                return 'mcp:does-not-exist';
            }

            /**
             * @param array<string, mixed> $arguments
             *
             * @return array{status: int, payload: array<string, mixed>}
             */
            #[\Override]
            public function call(array $arguments, McpToolContext $context): array
            {
                return ['status' => 200, 'payload' => []];
            }
        }]);
    }

    public function testDescribeListsEveryToolWithASchemaAndAScope(): void
    {
        $registry = self::productionRegistry();
        $described = $registry->describe();

        self::assertCount(count($registry->names()), $described);
        self::assertSame($registry->names(), array_column($described, 'name'));

        foreach ($described as $tool) {
            self::assertNotSame('', $tool['description']);
            self::assertIsArray($tool['inputSchema']);
            self::assertTrue(McpScopes::isKnown(self::stringNode($tool['x-phlix-scope'])));
        }
    }

    /**
     * `tools/list` is NOT scope-filtered, deliberately: an MCP client caches it,
     * and a filtered list makes "you lack the scope" indistinguishable from "the
     * tool was removed".
     */
    public function testDescribeIsNotFilteredByScope(): void
    {
        $registry = self::productionRegistry();

        self::assertCount(5, $registry->describe());
        self::assertTrue($registry->has('get_playback_info'));
    }

    public function testCallingAnUnregisteredToolIsANamed404(): void
    {
        $outcome = self::productionRegistry()->call('rm_rf', [], self::context());

        self::assertSame(404, $outcome['status']);
        self::assertSame('mcp.unknown_tool', $outcome['payload']['code'] ?? null);
    }

    /**
     * Every shipped tool must declare a schema that names its required
     * arguments, or the model is guessing.
     *
     */
    #[DataProvider('shippedToolProvider')]
    public function testEveryShippedToolDeclaresAUsableSchema(McpToolInterface $tool): void
    {
        $schema = $tool->inputSchema();

        self::assertSame('object', $schema['type'] ?? null, $tool->name() . ' schema is not an object.');
        self::assertFalse(
            $schema['additionalProperties'] ?? true,
            $tool->name() . ' accepts unknown properties; the model should be told exactly what it may send.',
        );
        self::assertNotSame('', $tool->description());
        self::assertTrue(McpScopes::isKnown($tool->requiredScope()));
    }

    /**
     * @return list<array{0: McpToolInterface}>
     */
    public static function shippedToolProvider(): array
    {
        return [
            [new ListServersTool()],
            [new ListLibrariesTool()],
            [new SearchMediaTool()],
            [new GetMediaTool()],
            [new GetPlaybackInfoTool()],
        ];
    }

    private static function productionRegistry(): McpToolRegistry
    {
        return new McpToolRegistry([
            new ListServersTool(),
            new ListLibrariesTool(),
            new SearchMediaTool(),
            new GetMediaTool(),
            new GetPlaybackInfoTool(),
        ]);
    }

    /**
     * A context that would explode if it were ever used — every assertion in
     * this suite is about the registry refusing BEFORE the context is touched.
     */
    private static function context(): McpToolContext
    {
        return (new ReflectionClass(McpToolContext::class))->newInstanceWithoutConstructor();
    }
}
