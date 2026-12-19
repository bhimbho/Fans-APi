<?php

namespace App\FakeUpstream;

use InvalidArgumentException;

/**
 * One scripted upstream response. A step can be limited to a number of
 * requests (times) or a time window (for_seconds); with neither it applies
 * to every request that reaches it.
 */
final readonly class ResponseSpec
{
    private const array KEYS = ['status', 'fixture', 'body', 'json', 'delay_ms', 'headers', 'times', 'for_seconds'];

    /**
     * @param  array<string, string>  $headers
     * @param  array<array-key, mixed>|null  $json
     */
    public function __construct(
        public int $status = 200,
        public ?string $fixture = null,
        public ?string $body = null,
        public ?array $json = null,
        public int $delayMs = 0,
        public array $headers = [],
        public ?int $times = null,
        public ?int $forSeconds = null,
    ) {
        if ($status < 100 || $status > 599) {
            throw new InvalidArgumentException("Invalid HTTP status {$status}.");
        }

        $bodySources = array_filter([$fixture, $body, $json], fn ($source) => $source !== null);
        if (count($bodySources) > 1) {
            throw new InvalidArgumentException('A step can set only one of fixture, body or json.');
        }

        // Fixture names map to files, so keep them to a safe character set.
        if ($fixture !== null && preg_match('/^[a-z0-9_]+$/', $fixture) !== 1) {
            throw new InvalidArgumentException("Invalid fixture name [{$fixture}].");
        }

        if ($delayMs < 0) {
            throw new InvalidArgumentException('delay_ms cannot be negative.');
        }

        if ($times !== null && $forSeconds !== null) {
            throw new InvalidArgumentException('A step can be limited by times or for_seconds, not both.');
        }

        if (($times !== null && $times < 1) || ($forSeconds !== null && $forSeconds < 1)) {
            throw new InvalidArgumentException('times and for_seconds must be at least 1.');
        }
    }

    /** @param  array<string, mixed>  $data */
    public static function fromArray(array $data): self
    {
        $unknown = array_diff(array_keys($data), self::KEYS);
        if ($unknown !== []) {
            throw new InvalidArgumentException('Unknown step keys: '.implode(', ', $unknown).'.');
        }

        return new self(
            status: (int) ($data['status'] ?? 200),
            fixture: $data['fixture'] ?? null,
            body: $data['body'] ?? null,
            json: $data['json'] ?? null,
            delayMs: (int) ($data['delay_ms'] ?? 0),
            headers: $data['headers'] ?? [],
            times: isset($data['times']) ? (int) $data['times'] : null,
            forSeconds: isset($data['for_seconds']) ? (int) $data['for_seconds'] : null,
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return array_filter([
            'status' => $this->status,
            'fixture' => $this->fixture,
            'body' => $this->body,
            'json' => $this->json,
            'delay_ms' => $this->delayMs,
            'headers' => $this->headers,
            'times' => $this->times,
            'for_seconds' => $this->forSeconds,
        ], fn ($value) => $value !== null);
    }
}
