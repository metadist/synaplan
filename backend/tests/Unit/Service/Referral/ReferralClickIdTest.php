<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Referral;

use App\Service\Referral\ReferralClickId;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class ReferralClickIdTest extends TestCase
{
    public function testOnlyAShortUrlSafeIdIsKept(): void
    {
        self::assertSame('Rk4jQnU2tV9xLb1A', ReferralClickId::normalize(' Rk4jQnU2tV9xLb1A '));
        self::assertSame('a_b-c1', ReferralClickId::normalize('a_b-c1'));
        self::assertNull(ReferralClickId::normalize('short'));
        self::assertNull(ReferralClickId::normalize(str_repeat('a', 65)));
        self::assertNull(ReferralClickId::normalize('abc def ghi'));
        self::assertNull(ReferralClickId::normalize('<script>x</script>'));
        self::assertNull(ReferralClickId::normalize(['Rk4jQnU2tV9xLb1A']));
        self::assertNull(ReferralClickId::normalize(null));
    }

    public function testTheFieldOfThisVisitWinsOverTheCookie(): void
    {
        $request = Request::create('/api/v1/auth/register', 'POST', [], ['dub_id' => 'FromTheCookie1'], [], ['CONTENT_TYPE' => 'application/json'], json_encode(['email' => 'ada@example.com', 'referralClickId' => 'FromTheBody01']));

        self::assertSame('FromTheBody01', ReferralClickId::fromRequest($request));
    }

    public function testTheQueryAndThenTheCookieAreRead(): void
    {
        self::assertSame('FromTheQuery1', ReferralClickId::fromRequest(Request::create('/x', 'GET', ['referralClickId' => 'FromTheQuery1'], ['dub_id' => 'FromTheCookie1'])));
        self::assertSame('FromTheCookie1', ReferralClickId::fromRequest(Request::create('/x', 'GET', [], ['dub_id' => 'FromTheCookie1'])));
    }

    public function testAMalformedFieldFallsBackToTheCookieAndABrokenBodyIsIgnored(): void
    {
        $malformed = Request::create('/x', 'POST', [], ['dub_id' => 'FromTheCookie1'], [], ['CONTENT_TYPE' => 'application/json'], json_encode(['referralClickId' => 'no spaces allowed']));
        $broken = Request::create('/x', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{not json');

        self::assertSame('FromTheCookie1', ReferralClickId::fromRequest($malformed));
        self::assertNull(ReferralClickId::fromRequest($broken));
    }

    public function testAFieldSentAsAListIsIgnoredWithoutFailingTheRequest(): void
    {
        $query = Request::create('/x?referralClickId[]=Rk4jQnU2tV9xLb1A', 'GET', [], ['dub_id' => 'FromTheCookie1']);
        $form = Request::create('/x', 'POST', ['referralClickId' => ['Rk4jQnU2tV9xLb1A']]);
        $cookie = Request::create('/x', 'GET', [], ['dub_id' => ['Rk4jQnU2tV9xLb1A']]);

        self::assertSame('FromTheCookie1', ReferralClickId::fromRequest($query));
        self::assertNull(ReferralClickId::fromRequest($form));
        self::assertNull(ReferralClickId::fromRequest($cookie));
    }
}
