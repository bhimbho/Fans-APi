<?php

namespace App\Data;

final readonly class RepairResult
{
    public function __construct(
        public bool $applied,
        public int $damaged,
        public int $restored,
        public int $resetForRefetch,
    ) {}
}
