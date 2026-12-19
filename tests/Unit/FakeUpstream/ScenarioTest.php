<?php

namespace Tests\Unit\FakeUpstream;

use App\FakeUpstream\ResponseSpec;
use App\FakeUpstream\Scenario;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class ScenarioTest extends TestCase
{
    private CarbonImmutable $start;

    protected function setUp(): void
    {
        parent::setUp();
        $this->start = CarbonImmutable::parse('2026-12-19 10:00:00');
    }

    #[Test]
    public function a_single_unlimited_step_answers_every_request(): void
    {
        $scenario = Scenario::fromArray(['steps' => [['fixture' => 'old_format']]], $this->start);

        foreach ([1, 2, 50] as $hit) {
            $this->assertSame('old_format', $scenario->select($hit, $this->start)->fixture);
        }
    }

    #[Test]
    public function counted_steps_are_consumed_in_order_then_the_next_step_takes_over(): void
    {
        $scenario = Scenario::fromArray(['steps' => [
            ['status' => 429, 'times' => 3],
            ['status' => 500, 'times' => 1],
            ['fixture' => 'new_format'],
        ]], $this->start);

        $statuses = array_map(fn (int $hit) => $scenario->select($hit, $this->start)->status, range(1, 6));

        $this->assertSame([429, 429, 429, 500, 200, 200], $statuses);
    }

    #[Test]
    public function a_timed_step_applies_until_its_window_ends(): void
    {
        $scenario = Scenario::fromArray(['steps' => [
            ['status' => 429, 'for_seconds' => 10],
            ['fixture' => 'new_format'],
        ]], $this->start);

        $this->assertSame(429, $scenario->select(1, $this->start->addSeconds(9))->status);
        $this->assertSame(200, $scenario->select(2, $this->start->addSeconds(10))->status);
    }

    #[Test]
    public function when_every_step_is_exhausted_the_last_step_repeats(): void
    {
        $scenario = Scenario::fromArray(['steps' => [
            ['status' => 429, 'times' => 1],
            ['status' => 500, 'times' => 1],
        ]], $this->start);

        $this->assertSame(500, $scenario->select(7, $this->start)->status);
    }

    #[Test]
    public function a_step_defaults_to_http_200_with_no_delay_and_no_body(): void
    {
        $spec = ResponseSpec::fromArray([]);

        $this->assertSame(200, $spec->status);
        $this->assertSame(0, $spec->delayMs);
        $this->assertNull($spec->fixture);
        $this->assertNull($spec->body);
        $this->assertSame([], $spec->headers);
    }

    #[Test]
    public function a_scenario_needs_at_least_one_step(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Scenario::fromArray(['steps' => []], $this->start);
    }

    #[Test]
    public function a_step_cannot_set_both_a_fixture_and_a_body(): void
    {
        $this->expectException(InvalidArgumentException::class);

        ResponseSpec::fromArray(['fixture' => 'old_format', 'body' => '{}']);
    }

    #[Test]
    public function fixture_names_cannot_escape_the_fixture_directory(): void
    {
        $this->expectException(InvalidArgumentException::class);

        ResponseSpec::fromArray(['fixture' => '../../.env']);
    }

    #[Test]
    public function it_round_trips_through_an_array_for_storage(): void
    {
        $scenario = Scenario::fromArray(['steps' => [
            ['status' => 429, 'times' => 2, 'headers' => ['X-Test' => '1']],
            ['fixture' => 'new_format', 'delay_ms' => 250],
        ]], $this->start);

        $restored = Scenario::fromArray($scenario->toArray());

        $this->assertEquals($scenario, $restored);
    }
}
