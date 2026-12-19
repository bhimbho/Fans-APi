<?php

namespace App\Data;

/**
 * The per-request signing headers for the OnlyFans API. Never log these:
 * the app token is a credential.
 */
final readonly class SignedHeaders
{
    public function __construct(
        public string $appToken,
        public string $sign,
        public string $time,
        public string $userId,
    ) {}

    /** @return array<string, string> */
    public function toArray(): array
    {
        return [
            'app-token' => $this->appToken,
            'sign' => $this->sign,
            'time' => $this->time,
            'user-id' => $this->userId,
        ];
    }
}
