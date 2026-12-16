<?php

/**
 * Phlix hub component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Support;

use Swoole\Coroutine\Http\Client;

/**
 * In-memory stand-in for the Swoole coroutine HTTP client used to test
 * {@see \Phlix\Hub\Common\Http\CoroutineArrTransport} without touching a
 * socket (server-twin precedent: WorkermanArrTransportTest's fake).
 *
 * Two inheritance facts pinned by this host's real ext-swoole surface: the
 * parent's `statusCode`/`errCode`/`body` are UNTYPED properties (a typed
 * re-declaration is a fatal "Type of ... must not be defined"), and the
 * overrides widen params to mixed where PHPStan's swoole stub types them
 * (contravariance-safe both ways); return types always match the parent.
 * All call surface is recorded for assertions.
 *
 * @package Phlix\Hub\Tests\Support
 */
class FakeSwooleHttpClient extends Client
{
    /** @var array{host: string, port: int, ssl: bool}|null */
    public ?array $recCtorArgs = null;

    /** @var array<string, mixed>|null */
    public ?array $recSettings = null;

    public string $recMethod = '';

    /** @var array<string, string>|null */
    public ?array $recHeaders = null;

    public ?string $recData = null;

    public ?string $recPath = null;

    public bool $recClosed = false;

    public bool $failExecute = false;

    // UNTYPED on purpose — see class header; tests script these to fake responses.
    /** @var int */
    public $statusCode = 200;

    /** @var int */
    public $errCode = 0;

    /** @var string */
    public $body = '[]';

    public function __construct(string $host, int $port = 80, bool $ssl = false)
    {
        // Intentionally does NOT call parent — no socket in unit context.
        $this->recCtorArgs = ['host' => $host, 'port' => $port, 'ssl' => $ssl];
    }

    /**
     * @param array<string, mixed> $settings
     */
    #[\Override]
    public function set(array $settings): bool
    {
        $this->recSettings = $settings;

        return true;
    }

    #[\Override]
    public function setMethod($method): bool
    {
        $this->recMethod = is_string($method) ? $method : '';

        return true;
    }

    /**
     * @param array<string, string> $headers
     */
    #[\Override]
    public function setHeaders(array $headers): bool
    {
        $this->recHeaders = $headers;

        return true;
    }

    /**
     * The real ext signature is untyped (mixed $data, ?int $length = null);
     * the analysers' swoole stubs disagree on the param type (psalm: the stub's
     * array<array-key,mixed>|string; phpstan: mixed). Keep both in their own truth
     * lanes — native untyped matches the real extension, @phpstan-param says mixed
     * for PHPStan, @param pins the psalm stub's exact shape for contravariance.
     *
     * @phpstan-param mixed $data
     * @param array<array-key, mixed>|string $data
     */
    #[\Override]
    public function setData($data, ?int $length = null): bool
    {
        $this->recData = is_string($data) ? $data : null;

        return true;
    }

    #[\Override]
    public function execute($path = '/'): bool
    {
        $this->recPath = is_string($path) ? $path : null;

        return !$this->failExecute;
    }

    #[\Override]
    public function close(): bool
    {
        $this->recClosed = true;

        return true;
    }
}
