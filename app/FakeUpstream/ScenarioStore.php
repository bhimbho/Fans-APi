<?php

namespace App\FakeUpstream;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Redis\Connections\Connection;

/**
 * Keeps scenarios and per-username request counters in Redis, so every
 * fake-upstream server process and the workload commands share one state.
 */
final readonly class ScenarioStore
{
    public function __construct(private RedisFactory $redis) {}

    /** @param  array{steps: list<array<string, mixed>>}  $definition */
    public function put(string $username, array $definition): Scenario
    {
        $scenario = Scenario::fromArray($definition, CarbonImmutable::now());

        $this->connection()->transaction(function ($redis) use ($username, $scenario) {
            $redis->set($this->scenarioKey($username), json_encode($scenario->toArray(), JSON_THROW_ON_ERROR));
            $redis->del($this->hitsKey($username));
        });

        return $scenario;
    }

    public function get(string $username): ?Scenario
    {
        $stored = $this->connection()->get($this->scenarioKey($username));

        return is_string($stored)
            ? Scenario::fromArray(json_decode($stored, true, flags: JSON_THROW_ON_ERROR))
            : null;
    }

    /** Records one request and returns its number, starting at 1. Atomic across processes. */
    public function hit(string $username): int
    {
        return (int) $this->connection()->incr($this->hitsKey($username));
    }

    public function hits(string $username): int
    {
        return (int) $this->connection()->get($this->hitsKey($username));
    }

    public function forget(string $username): void
    {
        $this->connection()->del($this->scenarioKey($username), $this->hitsKey($username));
    }

    private function connection(): Connection
    {
        return $this->redis->connection();
    }

    private function scenarioKey(string $username): string
    {
        return "fake-upstream:scenario:{$username}";
    }

    private function hitsKey(string $username): string
    {
        return "fake-upstream:hits:{$username}";
    }
}
