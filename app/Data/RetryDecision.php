<?php

namespace App\Data;

/** What to do with a job after a failed upstream call. */
final readonly class RetryDecision
{
    public const string RELEASE = 'release';

    public const string FAIL = 'fail';

    public const string PAUSE_ACCOUNT = 'pause_account';

    private function __construct(
        public string $action,
        public string $reason,
        public int $delaySeconds = 0,
        public int $accountCooldownSeconds = 0,
        public int $accountPauseSeconds = 0,
    ) {}

    public static function release(int $delaySeconds, string $reason, int $accountCooldownSeconds = 0): self
    {
        return new self(self::RELEASE, $reason, $delaySeconds, $accountCooldownSeconds);
    }

    public static function fail(string $reason): self
    {
        return new self(self::FAIL, $reason);
    }

    public static function pauseAccount(int $pauseSeconds, int $delaySeconds, string $reason): self
    {
        return new self(self::PAUSE_ACCOUNT, $reason, $delaySeconds, accountPauseSeconds: $pauseSeconds);
    }

    /** The same account protection (cooldown, pause), but the job is failed instead of released. */
    public function butFail(string $reason): self
    {
        return new self(self::FAIL, $reason, 0, $this->accountCooldownSeconds, $this->accountPauseSeconds);
    }

    /** @return array<string, int|string> */
    public function toLogContext(): array
    {
        return [
            'action' => $this->action,
            'reason' => $this->reason,
            'delay_seconds' => $this->delaySeconds,
            'account_cooldown_seconds' => $this->accountCooldownSeconds,
            'account_pause_seconds' => $this->accountPauseSeconds,
        ];
    }
}
