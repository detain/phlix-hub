<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Support\Alexa;

/**
 * Lazily-yielding PSR-7-ish stream double for the async cert-chain fetcher.
 *
 * Hands out `$total` bytes in `read()` steps and records how many bytes were
 * actually pulled (`$delivered`) and whether the reader destroyed it
 * (`$closed`). This is the "fake streamed response with unknown length" of the
 * S-identity-018 acceptance: the fetcher must abort and `close()` the stream the
 * instant the running total crosses the cap, never drain the whole oversized
 * tail into the resident worker's memory — so `$delivered` is the observable
 * proof of the mid-stream abort.
 *
 * Named (not an anonymous class) per the estate's S306 rule: a NAMED type keeps
 * the recording properties visible to both PHPStan (level 9) and Psalm without
 * an `object{...}` intersection return type Psalm cannot parse.
 */
final class StreamingBodyDouble
{
    /** Total bytes the reader pulled out of this stream before it stopped. */
    public int $delivered = 0;

    /** True once the fetcher destroyed the stream (past the cap). */
    public bool $closed = false;

    private int $pos = 0;

    private readonly string $buf;

    public function __construct(int $total)
    {
        $this->buf = str_repeat('A', $total);
    }

    public function eof(): bool
    {
        return $this->pos >= strlen($this->buf);
    }

    public function read(int $length): string
    {
        $chunk          = substr($this->buf, $this->pos, $length);
        $this->pos     += strlen($chunk);
        $this->delivered += strlen($chunk);

        return $chunk;
    }

    public function close(): void
    {
        $this->closed = true;
    }
}
