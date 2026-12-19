<?php

namespace App\Workload;

use App\Data\WorkloadSettings;
use App\FakeUpstream\ScenarioStore;
use App\Models\Account;
use App\Models\Profile;
use App\Models\WorkloadRun;
use Illuminate\Support\Facades\DB;

/**
 * Resets and seeds one repeatable workload, so legacy and fixed runs start
 * from the same state:
 *
 *  - workload-busy:    N profiles; upstream answers 429 (no Retry-After) for
 *                      the first rateLimitSeconds, then valid new-format data
 *  - workload-healthy: M profiles; always valid new-format data
 *
 * Profiles are created busy-first, so the busy account's burst sits ahead of
 * the healthy account in the queue: the head-of-line case from the incident.
 */
final readonly class PrepareWorkload
{
    public const string BUSY = 'workload-busy';

    public const string HEALTHY = 'workload-healthy';

    public function __construct(private ScenarioStore $scenarios) {}

    public function __invoke(WorkloadSettings $settings): WorkloadRun
    {
        $this->reset();

        DB::transaction(function () use ($settings) {
            $busy = Account::query()->create(['name' => self::BUSY, 'max_concurrency' => $settings->busyConcurrency]);
            $healthy = Account::query()->create(['name' => self::HEALTHY, 'max_concurrency' => $settings->healthyConcurrency]);

            $this->seed($busy, $settings->busyProfiles);
            $this->seed($healthy, $settings->healthyProfiles);
        });

        foreach ($this->numbers($settings->busyProfiles) as $n) {
            $username = self::BUSY."-{$n}";
            $valid = ['json' => $this->validResponse($username)] + ($settings->busyDelayMs > 0 ? ['delay_ms' => $settings->busyDelayMs] : []);
            $this->scenarios->put($username, ['steps' => $settings->rateLimitSeconds > 0
                ? [['status' => 429, 'for_seconds' => $settings->rateLimitSeconds], $valid]
                : [$valid],
            ]);
        }

        foreach ($this->numbers($settings->healthyProfiles) as $n) {
            $username = self::HEALTHY."-{$n}";
            $this->scenarios->put($username, ['steps' => [['json' => $this->validResponse($username)]]]);
        }

        return WorkloadRun::query()->create([
            'mode' => $settings->mode,
            'settings' => $settings->toArray(),
            'started_at' => now(),
        ]);
    }

    /** Deletes the previous workload's accounts; profiles and attempts cascade. Other data is kept. */
    private function reset(): void
    {
        $previous = Profile::query()->where('username', 'like', 'workload-%')->pluck('username');
        foreach ($previous as $username) {
            $this->scenarios->forget($username);
        }

        Account::query()->whereIn('name', [self::BUSY, self::HEALTHY])->delete();
    }

    private function seed(Account $account, int $count): void
    {
        if ($count === 0) {
            return;
        }

        $now = now();

        Profile::query()->insert(array_map(fn (int $n) => [
            'account_id' => $account->id,
            'username' => "{$account->name}-{$n}",
            'name' => "Workload {$account->name} {$n}",
            'likes' => WorkloadSettings::LAST_VALID_LIKES,
            'revision' => WorkloadSettings::LAST_VALID_REVISION,
            'last_success_at' => $now->copy()->subDays(3),
            'created_at' => $now,
            'updated_at' => $now,
        ], $this->numbers($count)));
    }

    /**
     * 1..n, or nothing for n = 0 (range(1, 0) would give [1, 0]).
     *
     * @return list<int>
     */
    private function numbers(int $count): array
    {
        return $count > 0 ? range(1, $count) : [];
    }

    /** @return array<string, mixed> */
    private function validResponse(string $username): array
    {
        return [
            'username' => $username,
            'name' => "Workload {$username}",
            'profile' => ['likes' => WorkloadSettings::EXPECTED_LIKES],
            'revision' => WorkloadSettings::EXPECTED_REVISION,
        ];
    }
}
