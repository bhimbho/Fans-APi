<?php

namespace App\Sources\OnlyFans;

use App\Contracts\RequestSigner;
use App\Data\SignedHeaders;
use Closure;

/**
 * Signs OnlyFans API requests with the published "dynamic rules":
 *
 *   hash     = sha1(static_param \n time_ms \n path \n user_id)  (hex)
 *   checksum = |sum(ord(hash[i]) for i in checksum_indexes) + checksum_constant|
 *   sign     = prefix:hash:hex(checksum):suffix
 *
 * Verified against the live API on 2026-12-19 (evidence/live-fetch.md).
 */
final readonly class DynamicRulesSigner implements RequestSigner
{
    /** @var Closure(): int */
    private Closure $nowMs;

    /** @param  (Closure(): int)|null  $nowMs  Current time in milliseconds; injectable for tests. */
    public function __construct(
        private SigningRules $rules,
        ?Closure $nowMs = null,
    ) {
        $this->nowMs = $nowMs ?? fn (): int => (int) floor(microtime(true) * 1000);
    }

    public function sign(string $path, string $userId = '0'): SignedHeaders
    {
        $time = (string) ($this->nowMs)();
        $hash = sha1(implode("\n", [$this->rules->staticParam, $time, $path, $userId]));

        $checksum = $this->rules->checksumConstant;
        foreach ($this->rules->checksumIndexes as $index) {
            $checksum += ord($hash[$index]);
        }

        return new SignedHeaders(
            appToken: $this->rules->appToken,
            sign: sprintf('%s:%s:%x:%s', $this->rules->prefix, $hash, abs($checksum), $this->rules->suffix),
            time: $time,
            userId: $userId,
        );
    }
}
