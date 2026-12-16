<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Support;

use Phlix\Shared\Arr\Transport\ArrTransportInterface;

/**
 * StubArrTransport variant whose *arr advertises an EMPTY quality-profile
 * list (S-hub-edge-37). Everything else — adds, listings — answers exactly
 * as the plain stub does, and every call is recorded.
 *
 * @package Phlix\Hub\Tests\Support
 */
final class EmptyProfileArrTransport implements ArrTransportInterface
{
    /** @var list<array{method: string, url: string, body: string|null}> */
    public array $calls = [];

    public function __construct(private StubArrTransport $inner)
    {
    }

    /**
     * @param string        $method  HTTP verb.
     * @param string        $url     Absolute URL.
     * @param array<string> $headers Raw headers (ignored).
     * @param string|null   $body    Request body.
     *
     * @return array{status: int, body: string}
     */
    #[\Override]
    public function request(string $method, string $url, array $headers, ?string $body): array
    {
        $this->calls[] = ['method' => $method, 'url' => $url, 'body' => $body];

        if (str_contains($url, '/qualityprofile')) {
            return ['status' => 200, 'body' => '[]'];
        }

        return $this->inner->request($method, $url, $headers, $body);
    }
}
