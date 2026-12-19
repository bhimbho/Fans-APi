<?php

namespace Tests\Unit\OnlyFans;

use App\Contracts\RequestSigner;
use App\Data\SignedHeaders;
use App\Sources\OnlyFans\DynamicRulesSigner;
use App\Sources\OnlyFans\SigningRules;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The expected signatures were produced by the Python spike signer
 * (evidence/live-fetch.md), which got HTTP 200 from the live API. The rules
 * below are made up, so no real signing rules are committed.
 */
class DynamicRulesSignerTest extends TestCase
{
    private const int TIME_MS = 1766130000000;

    private const array INDEXES = [3, 10, 17, 24, 31, 38, 5, 12, 19, 26, 33, 0, 7, 14, 21, 28, 35, 2, 9, 16, 23, 30, 37, 4, 11, 18, 25, 32, 39, 6, 13, 20];

    /** @return array<string, array{array<string, mixed>, string, string, string}> */
    public static function vectors(): array
    {
        $formatStyle = ['static_param' => 'testStaticParam123', 'format' => '11111:{}:{:x}:abcdef01', 'checksum_indexes' => self::INDEXES, 'checksum_constant' => -100, 'app_token' => 'test-app-token'];
        $prefixStyle = ['static_param' => 'otherStatic456', 'prefix' => '22222', 'suffix' => 'deadbeef', 'checksum_indexes' => self::INDEXES, 'checksum_constant' => 728, 'app-token' => 'test-app-token-2'];
        $negative = ['static_param' => 'testStaticParam123', 'format' => '33333:{}:{:x}:00000000', 'checksum_indexes' => self::INDEXES, 'checksum_constant' => -50000, 'app_token' => 't'];

        return [
            'format style, guest' => [$formatStyle, '/api2/v2/users/madison420ivy', '0', '11111:aadb1240a3abb66648bf57b5e5bbbcaa85883eab:910:abcdef01'],
            'format style, user' => [$formatStyle, '/api2/v2/init', '12345', '11111:c1a49866588887be9cfbaab575f206459568c782:7f7:abcdef01'],
            'prefix/suffix style, guest' => [$prefixStyle, '/api2/v2/users/madison420ivy', '0', '22222:cb4aa831afa69a1792bc5197e469b30469d7112f:b66:deadbeef'],
            'prefix/suffix style, user' => [$prefixStyle, '/api2/v2/init', '12345', '22222:ac5e25ed83663cb774bc1f27db3077303331bb69:b93:deadbeef'],
            'negative checksum uses its absolute value' => [$negative, '/api2/v2/users/madison420ivy', '0', '33333:aadb1240a3abb66648bf57b5e5bbbcaa85883eab:b9dc:00000000'],
        ];
    }

    /** @param  array<string, mixed>  $rules */
    #[Test]
    #[DataProvider('vectors')]
    public function it_matches_the_signatures_verified_against_the_live_api(array $rules, string $path, string $userId, string $expected): void
    {
        $signer = new DynamicRulesSigner(SigningRules::fromArray($rules), fn () => self::TIME_MS);

        $this->assertSame($expected, $signer->sign($path, $userId)->sign);
    }

    #[Test]
    public function it_returns_every_header_the_api_needs(): void
    {
        $rules = self::vectors()['format style, guest'][0];
        $signer = new DynamicRulesSigner(SigningRules::fromArray($rules), fn () => self::TIME_MS);

        $headers = $signer->sign('/api2/v2/users/madison420ivy');

        $this->assertInstanceOf(SignedHeaders::class, $headers);
        $this->assertSame([
            'app-token' => 'test-app-token',
            'sign' => '11111:aadb1240a3abb66648bf57b5e5bbbcaa85883eab:910:abcdef01',
            'time' => '1766130000000',
            'user-id' => '0',
        ], $headers->toArray());
    }

    #[Test]
    public function the_signature_changes_with_the_time(): void
    {
        $rules = SigningRules::fromArray(self::vectors()['format style, guest'][0]);

        $first = (new DynamicRulesSigner($rules, fn () => self::TIME_MS))->sign('/api2/v2/users/madison420ivy');
        $later = (new DynamicRulesSigner($rules, fn () => self::TIME_MS + 1))->sign('/api2/v2/users/madison420ivy');

        $this->assertNotSame($first->sign, $later->sign);
        $this->assertSame('1766130000001', $later->time);
    }

    #[Test]
    public function by_default_it_signs_with_the_current_time_in_milliseconds(): void
    {
        $signer = new DynamicRulesSigner(SigningRules::fromArray(self::vectors()['format style, guest'][0]));

        $before = (int) floor(microtime(true) * 1000);
        $time = (int) $signer->sign('/api2/v2/init')->time;
        $after = (int) floor(microtime(true) * 1000);

        $this->assertGreaterThanOrEqual($before, $time);
        $this->assertLessThanOrEqual($after, $time);
    }

    #[Test]
    public function it_implements_the_request_signer_contract(): void
    {
        $signer = new DynamicRulesSigner(SigningRules::fromArray(self::vectors()['format style, guest'][0]));

        $this->assertInstanceOf(RequestSigner::class, $signer);
    }
}
