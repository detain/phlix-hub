<?php

/**
 * Phlix hub component: Config tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Config;

use PHPUnit\Framework\TestCase;

/**
 * Enforces the README's "complete env vocabulary" claim (finding
 * phlix-hub-once-015): every environment variable name read literally in
 * config/*.php must also appear as a full bounded literal somewhere in
 * README.md. The claim already read "complete"; this test makes lying about
 * it loud instead of silent (the knob HUB_RELAY_WS_HANDSHAKE_TIMEOUT_SECONDS
 * shipped in config/ and no operator page ever mentioned it).
 *
 * Scan scope, stated honestly: the four literal read forms used under
 * config/ — getenv('KEY'), the $env-family closure helpers (their call sites
 * read $envBool/$envInt/$envFloat/$envStr('KEY')), the EnvConfig::typed('KEY')
 * statics, and $_ENV['KEY'] plus $_SERVER['KEY']. Keys composed at runtime or
 * read through a variable (the APP_ENV/HUB_ENV fallback loop in
 * config/database.php, for one) are invisible to any literal scan and stay
 * manual-review territory.
 *
 * The README side checks for the bare bounded literal (not a table row), so
 * mentions inside prose, code fences, and cross-references all count; what
 * does NOT count is the abbreviated row style the rate-limit table used to
 * favor (`..._WINDOW` truncated to `WINDOW`) — an operator grepping the docs
 * for the real name must find it.
 */
final class EnvVocabularyParityTest extends TestCase
{
    /**
     * PCRE fragments capturing a single-quoted env-name literal at the head
     * of each supported read form. Keys composed from variables are, by
     * construction, not matched here (see class docblock).
     */
    private const READ_PATTERNS = [
        '/getenv\(\s*\'([A-Z0-9_]+)\'\s*\)/',
        '/\$env[A-Za-z]*\(\s*\'([A-Z0-9_]+)\'\s*\)/',
        '/EnvConfig::[a-zA-Z]+\(\s*\'([A-Z0-9_]+)\'\s*\)/',
        '/\$_(?:ENV|SERVER)\[\s*\'([A-Z0-9_]+)\'\s*\]/',
    ];

    public function testEveryLiterallyReadEnvKeyIsDocumentedInTheReadme(): void
    {
        $keys = $this->envKeysReadInConfig();
        $this->assertNotEmpty($keys, 'the literal-read scan found no env keys at all — did config/ move?');

        $readme = (string) file_get_contents(self::repoRoot() . '/README.md');

        $undocumented = [];
        foreach ($keys as $key) {
            if (preg_match('/[^A-Z0-9_]' . preg_quote($key, '/') . '[^A-Z0-9_]/', $readme) === 1) {
                continue;
            }
            $undocumented[] = $key;
        }

        $this->assertSame(
            [],
            $undocumented,
            "config/ reads env names the README never spells out: " . implode(', ', $undocumented)
            . ' — document them in the Configuration reference (finding phlix-hub-once-015).'
        );
    }

    /**
     * @return list<string> every env name read in a literal call form under config/
     */
    private static function envKeysReadInConfig(): array
    {
        $files = glob(self::repoRoot() . '/config/*.php');
        self::assertIsArray($files, 'glob(config/*.php) must enumerate the config directory');
        $keys = [];
        foreach ($files as $file) {
            $source = (string) file_get_contents($file);
            foreach (self::READ_PATTERNS as $pattern) {
                if (preg_match_all($pattern, $source, $matches) > 0) {
                    $keys = array_merge($keys, $matches[1]);
                }
            }
        }

        $keys = array_values(array_unique($keys));
        sort($keys);

        return $keys;
    }

    private static function repoRoot(): string
    {
        return dirname(__DIR__, 3);
    }
}
