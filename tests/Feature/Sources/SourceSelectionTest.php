<?php

namespace Tests\Feature\Sources;

use App\Contracts\ProfileSource;
use App\Contracts\RequestSigner;
use App\Data\SignedHeaders;
use App\Sources\FakeUpstreamSource;
use App\Sources\OnlyFans\OnlyFansSource;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SourceSelectionTest extends TestCase
{
    #[Test]
    public function the_fake_upstream_is_the_default_source(): void
    {
        $this->assertInstanceOf(FakeUpstreamSource::class, $this->app->make(ProfileSource::class));
    }

    #[Test]
    public function the_real_api_can_be_selected(): void
    {
        config(['refresh.source' => 'onlyfans']);
        $this->app->instance(RequestSigner::class, new class implements RequestSigner
        {
            public function sign(string $path, string $userId = '0'): SignedHeaders
            {
                return new SignedHeaders('t', 's', '1', $userId);
            }
        });

        $this->assertInstanceOf(OnlyFansSource::class, $this->app->make(ProfileSource::class));
    }

    #[Test]
    public function an_unknown_source_is_refused(): void
    {
        config(['refresh.source' => 'nope']);

        $this->expectException(InvalidArgumentException::class);
        $this->app->make(ProfileSource::class);
    }
}
