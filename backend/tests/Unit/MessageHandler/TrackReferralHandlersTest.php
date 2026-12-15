<?php

declare(strict_types=1);

namespace App\Tests\Unit\MessageHandler;

use App\Entity\User;
use App\Message\TrackReferralLead;
use App\Message\TrackReferralSale;
use App\MessageHandler\TrackReferralLeadHandler;
use App\MessageHandler\TrackReferralSaleHandler;
use App\Repository\UserRepository;
use App\Service\Referral\DubClient;
use App\Service\Referral\DubRequestFailed;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class TrackReferralHandlersTest extends TestCase
{
    private const KEY = 'dub_test_not_a_real_key';

    public function testALeadIsSentWithTheAccountsAddress(): void
    {
        $body = null;
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$body): MockResponse {
            $body = json_decode($options['body'], true);

            return new MockResponse('{}', ['http_code' => 200]);
        });

        $this->leadHandler($http)(new TrackReferralLead(7, 'Rk4jQnU2tV9xLb1A'));

        self::assertSame('ada@example.com', $body['customerEmail'] ?? null);
    }

    public function testARetryableFailureGoesBackToTheTransport(): void
    {
        $http = new MockHttpClient(new MockResponse('{}', ['http_code' => 503]));

        $this->expectException(DubRequestFailed::class);
        $this->leadHandler($http)(new TrackReferralLead(7, 'Rk4jQnU2tV9xLb1A'));
    }

    public function testAFinalFailureIsLoggedAndDropped(): void
    {
        $this->leadHandler(new MockHttpClient(new MockResponse('{}', ['http_code' => 404])))(new TrackReferralLead(7, 'Rk4jQnU2tV9xLb1A'));
        (new TrackReferralSaleHandler(new DubClient(new MockHttpClient(new MockResponse('{}', ['http_code' => 422])), self::KEY), new NullLogger()))(new TrackReferralSale(7, 'in_1', 2521, 'eur'));

        $this->addToAssertionCount(1);
    }

    public function testASaleWhoseLeadIsNotRecordedYetIsRetried(): void
    {
        $handler = new TrackReferralSaleHandler(new DubClient(new MockHttpClient(new MockResponse('{}', ['http_code' => 404])), self::KEY), new NullLogger());

        $this->expectException(DubRequestFailed::class);
        $handler(new TrackReferralSale(7, 'in_1', 2521, 'eur'));
    }

    public function testAKeyRemovedAfterQueueingSendsNothing(): void
    {
        $http = new MockHttpClient(static function (): MockResponse {
            self::fail('No request without DUB_API_KEY');
        });

        $this->leadHandler($http, '')(new TrackReferralLead(7, 'Rk4jQnU2tV9xLb1A'));
        (new TrackReferralSaleHandler(new DubClient($http, ''), new NullLogger()))(new TrackReferralSale(7, 'in_1', 2521, 'eur'));

        $this->addToAssertionCount(1);
    }

    private function leadHandler(MockHttpClient $http, string $key = self::KEY): TrackReferralLeadHandler
    {
        $user = new User();
        $user->setMail('ada@example.com');
        $users = $this->createMock(UserRepository::class);
        $users->method('find')->willReturnCallback(static fn (mixed $id): ?User => 7 === $id ? $user : null);

        return new TrackReferralLeadHandler($users, new DubClient($http, $key), new NullLogger());
    }
}
