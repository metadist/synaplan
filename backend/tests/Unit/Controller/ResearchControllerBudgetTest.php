<?php

declare(strict_types=1);

namespace App\Tests\Unit\Controller;

use App\Controller\ResearchController;
use App\Entity\User;
use App\Service\RateLimitService;
use App\Service\Research\Run\ResearchCapabilities;
use App\Service\Research\Run\ResearchChatGate;
use App\Service\Research\Run\ResearchConfig;
use App\Service\Research\Run\ResearchEventLog;
use App\Service\Research\Run\ResearchQueueWait;
use App\Service\Research\Run\ResearchRunService;
use App\Service\Research\Run\ResearchStateStore;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class ResearchControllerBudgetTest extends TestCase
{
    private function controller(ResearchRunService $runs): ResearchController
    {
        $config = $this->createStub(ResearchConfig::class);
        $config->method('isEnabled')->willReturn(true);
        $limits = $this->createStub(RateLimitService::class);
        $limits->method('checkCostBudget')->willReturn(['allowed' => false]);

        return new ResearchController(
            $runs,
            $this->createStub(ResearchCapabilities::class),
            $this->createStub(ResearchEventLog::class),
            $this->createStub(ResearchStateStore::class),
            $config,
            $this->createStub(ResearchQueueWait::class),
            $limits,
            $this->createStub(ResearchChatGate::class),
        );
    }

    public function testAUsedUpBudgetStartsNoRunAndNoFollowUp(): void
    {
        $runs = $this->createMock(ResearchRunService::class);
        $runs->expects(self::never())->method('start');
        $runs->expects(self::never())->method('followUp');
        $controller = $this->controller($runs);
        $body = json_encode(['question' => 'q', 'depth' => 'quick'], JSON_THROW_ON_ERROR);

        $start = $controller->start(Request::create('/v1/research', 'POST', content: $body), new User());
        $followUp = $controller->followups('rr_0123456789abcdef', Request::create('/v1/research/rr_0123456789abcdef/followups', 'POST', content: '{"type":"question","text":"q"}'), new User());

        foreach ([$start, $followUp] as $response) {
            self::assertSame(429, $response->getStatusCode());
            self::assertSame('insufficient_quota', json_decode((string) $response->getContent(), true)['error']['code'] ?? null);
        }
    }
}
