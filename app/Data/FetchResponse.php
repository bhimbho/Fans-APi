<?php

namespace App\Data;

/** A raw upstream response: the only thing a ProfileSource returns. */
final readonly class FetchResponse
{
    /** Only these headers are kept, so cookies or tokens never travel further. */
    public const array KEPT_HEADERS = ['content-type', 'retry-after'];

    /**
     * @param  array<string, string>  $headers  Lower-case names, allow-listed.
     * @param  int|null  $observedRevision  For sources whose payload has no revision
     *                                      (the real OnlyFans API): the fetch time in ms.
     */
    public function __construct(
        public int $status,
        public string $body,
        public int $durationMs,
        public array $headers = [],
        public ?int $observedRevision = null,
    ) {}

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }
}
