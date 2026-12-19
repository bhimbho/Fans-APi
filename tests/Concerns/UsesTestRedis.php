<?php

namespace Tests\Concerns;

use Illuminate\Support\Facades\Redis;

/** Gives each test an empty Redis database 15, never the dev database. */
trait UsesTestRedis
{
    protected function setUpUsesTestRedis(): void
    {
        $this->assertSame('15', (string) config('database.redis.default.database'));
        Redis::connection()->flushdb();
    }
}
