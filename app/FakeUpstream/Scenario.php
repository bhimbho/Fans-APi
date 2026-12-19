<?php

namespace App\FakeUpstream;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * An ordered script of upstream responses for one username.
 *
 * Request numbers ($hit) count every request to the username since the
 * scenario was set, starting at 1. Counted steps (times) use that number;
 * timed steps (for_seconds) use the time since the scenario was set.
 */
final readonly class Scenario
{
    /** @param  list<ResponseSpec>  $steps */
    public function __construct(
        public array $steps,
        public CarbonImmutable $startedAt,
    ) {
        if ($steps === []) {
            throw new InvalidArgumentException('A scenario needs at least one step.');
        }
    }

    /** @param  array{steps?: list<array<string, mixed>>, started_at?: string}  $data */
    public static function fromArray(array $data, ?CarbonImmutable $startedAt = null): self
    {
        return new self(
            steps: array_map(ResponseSpec::fromArray(...), array_values($data['steps'] ?? [])),
            startedAt: isset($data['started_at'])
                ? CarbonImmutable::parse($data['started_at'])
                : ($startedAt ?? CarbonImmutable::now()),
        );
    }

    /** @return array{steps: list<array<string, mixed>>, started_at: string} */
    public function toArray(): array
    {
        return [
            'steps' => array_map(fn (ResponseSpec $step) => $step->toArray(), $this->steps),
            'started_at' => $this->startedAt->format('Y-m-d\TH:i:s.uP'),
        ];
    }

    public function select(int $hit, CarbonImmutable $now): ResponseSpec
    {
        $consumed = 0;

        foreach ($this->steps as $step) {
            if ($step->times !== null) {
                if ($hit <= $consumed + $step->times) {
                    return $step;
                }
                $consumed += $step->times;

                continue;
            }

            if ($step->forSeconds !== null) {
                if ($now->lessThan($this->startedAt->addSeconds($step->forSeconds))) {
                    return $step;
                }

                continue;
            }

            return $step;
        }

        // Every limited step is used up: keep repeating the last one.
        return $this->steps[array_key_last($this->steps)];
    }
}
