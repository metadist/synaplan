<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Commerce;

use App\Module\Commerce\ReferralAttributionModule;
use App\Service\Referral\DubClient;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class ReferralAttributionModuleTest extends TestCase
{
    public function testOnlyAKeyConfiguresTheModule(): void
    {
        self::assertFalse($this->module('')->isConfigured());
        self::assertFalse($this->module('   ')->isConfigured());
        self::assertTrue($this->module('dub_test_not_a_real_key')->isConfigured());
        self::assertSame(['DUB_API_KEY'], $this->module('')->configuredBy()->envKeys);
    }

    public function testStatusNamesTheMissingKeyAndNeverCallsDub(): void
    {
        $absent = $this->module('')->status();
        $present = $this->module('dub_test_not_a_real_key')->status();

        self::assertFalse($absent->configured);
        self::assertSame('DUB_API_KEY is not set', $absent->message);
        self::assertTrue($present->configured);
        self::assertTrue($present->healthy);
        self::assertStringNotContainsString('dub_test_not_a_real_key', $present->message);
    }

    private function module(string $key): ReferralAttributionModule
    {
        $http = new MockHttpClient(static function (): MockResponse {
            self::fail('The module descriptor never calls Dub');
        });

        return new ReferralAttributionModule(new DubClient($http, $key));
    }
}
