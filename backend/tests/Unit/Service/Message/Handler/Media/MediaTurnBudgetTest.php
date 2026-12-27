<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Message\Handler\Media;

use App\Entity\Message;
use App\Entity\User;
use App\Service\Billing\PremiumFeatureGate;
use App\Service\Media\MediaJob;
use App\Service\Media\MediaJobService;
use App\Service\Message\Handler\Media\MediaModel;
use App\Service\Message\Handler\Media\MediaReferences;
use App\Service\Message\Handler\Media\MediaTurnBudget;
use App\Service\Message\Handler\Media\MediaTurnRequest;
use App\Service\RateLimitService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class MediaTurnBudgetTest extends TestCase
{
    /** @var list<string> */
    private array $checks = [];

    /** @var list<string> the kinds of the account's jobs that have not ended */
    private array $beingMade = [];

    public function testATurnWithoutAnAccountIsNotChecked(): void
    {
        self::assertNull($this->budget()->refusal($this->request('image'), null));
        self::assertSame([], $this->checks);
    }

    public function testASpentMediaLimitRefusesBeforeTheBudgetIsRead(): void
    {
        $refusal = $this->budget(limit: ['allowed' => false, 'used' => 3, 'limit' => 3], enforced: true)->refusal($this->request('video'), $this->createStub(User::class));
        self::assertNotNull($refusal);

        self::assertSame('Rate limit exceeded for VIDEOS. Used: 3/3', $refusal->text);
        self::assertSame(['error' => 'rate_limit_exceeded', 'action' => 'VIDEOS', 'used' => 3, 'limit' => 3], $refusal->metadata);
        self::assertSame(['limit VIDEOS'], $this->checks);
    }

    public function testASpentBudgetRefusesOnlyWhereBillingEnforcesIt(): void
    {
        $spent = ['allowed' => false, 'budget' => '20.00', 'used_cost' => '20.40', 'remaining' => '0.00'];

        self::assertNull($this->budget(budget: $spent)->refusal($this->request('audio'), $this->createStub(User::class)));
        self::assertSame(['limit AUDIOS'], $this->checks);

        $refusal = $this->budget(budget: $spent, enforced: true)->refusal($this->request('audio', 'de'), $this->createStub(User::class));

        self::assertNotNull($refusal);
        self::assertSame(['error' => 'cost_budget_exceeded', 'code' => 'COST_BUDGET_EXCEEDED', 'limit_type' => 'monthly', 'budget' => '20.00', 'used' => '20.40', 'remaining' => '0.00', 'topup_available' => true], $refusal->metadata);
        self::assertSame('Dein Nutzungsguthaben ist aufgebraucht. Lade Guthaben nach, um weiterzumachen.', $refusal->text);
    }

    /**
     * A seat has no top-up: it reloads its budget. The refusal names no
     * amount and no way to pay, so it is true for every plan.
     */
    public function testTheRefusalOfASpentBudgetNamesNoTopUp(): void
    {
        $spent = ['allowed' => false, 'budget' => '3.00', 'used_cost' => '3.02', 'remaining' => '0.00'];

        $refusal = $this->budget(budget: $spent, enforced: true)->refusal($this->request('image', 'en'), $this->createStub(User::class));

        self::assertNotNull($refusal);
        self::assertSame('Your usage budget is used up. Add to your budget to keep generating.', $refusal->text);
        self::assertStringNotContainsString('100', $refusal->text);
    }

    /**
     * A file a job in the background makes counts against the plan when the
     * job ends. Until then the job is held against what the plan has left,
     * or turns sent one after the other would start more files than the plan
     * pays for (#4139).
     */
    public function testJobsStillBeingMadeAreHeldAgainstWhatThePlanHasLeft(): void
    {
        $plan = ['allowed' => true, 'limit' => 3, 'used' => 1, 'remaining' => 2];
        $this->beingMade = [MediaJob::TYPE_AUDIO, MediaJob::TYPE_IMAGE];

        self::assertNull($this->budget(limit: $plan)->refusal($this->request('audio'), $this->createStub(User::class)), 'One audio is being made and the plan pays for two more.');

        $this->beingMade[] = MediaJob::TYPE_AUDIO;
        $refusal = $this->budget(limit: $plan)->refusal($this->request('audio'), $this->createStub(User::class));

        self::assertNotNull($refusal, 'A third audio would be more than the plan pays for.');
        self::assertSame('Rate limit exceeded for AUDIOS. Used: 3/3', $refusal->text);
        self::assertSame(['error' => 'rate_limit_exceeded', 'action' => 'AUDIOS', 'used' => 3, 'limit' => 3], $refusal->metadata);
        self::assertNull($this->budget(limit: $plan)->refusal($this->request('video'), $this->createStub(User::class)), 'No film is being made.');
    }

    public function testTheTighterOfTheHourlyAndMonthlyLimitHoldsTheJobs(): void
    {
        $plan = ['allowed' => true, 'limit' => 100, 'used' => 10, 'remaining' => 90, 'hourly' => ['allowed' => true, 'limit' => 5, 'used' => 3, 'remaining' => 2]];
        $this->beingMade = [MediaJob::TYPE_IMAGE, MediaJob::TYPE_IMAGE];

        $refusal = $this->budget(limit: $plan)->refusal($this->request('image'), $this->createStub(User::class));

        self::assertNotNull($refusal);
        self::assertSame('Rate limit exceeded for IMAGES. Used: 5/5', $refusal->text, 'The refusal names the hour, the limit that is used up, not the month.');
        self::assertSame(['error' => 'rate_limit_exceeded', 'action' => 'IMAGES', 'used' => 5, 'limit' => 5], $refusal->metadata);
    }

    public function testAnAccountWithoutAPlanLimitIsNotAskedForItsJobs(): void
    {
        $this->beingMade = array_fill(0, 15, MediaJob::TYPE_IMAGE);

        self::assertNull($this->budget(limit: ['allowed' => true, 'limit' => \PHP_INT_MAX, 'used' => 0, 'remaining' => \PHP_INT_MAX])->refusal($this->request('image'), $this->createStub(User::class)));
        self::assertSame(['limit IMAGES'], $this->checks);
    }

    /**
     * @param array<string, mixed> $limit
     * @param array<string, mixed> $budget
     */
    private function budget(array $limit = ['allowed' => true], array $budget = ['allowed' => true], bool $enforced = false): MediaTurnBudget
    {
        $this->checks = [];
        $limits = $this->createStub(RateLimitService::class);
        $limits->method('checkLimit')->willReturnCallback(function (User $user, string $action) use ($limit): array {
            $this->checks[] = 'limit '.$action;

            return $limit;
        });
        $limits->method('checkCostBudget')->willReturnCallback(function () use ($budget): array {
            $this->checks[] = 'budget';

            return $budget;
        });
        $gate = $this->createStub(PremiumFeatureGate::class);
        $gate->method('isCostBudgetEnforced')->willReturn($enforced);

        $jobs = $this->createStub(MediaJobService::class);
        $jobs->method('findActiveForUser')->willReturnCallback(function (): array {
            $this->checks[] = 'jobs';

            return array_map(static fn (string $kind): MediaJob => (new MediaJob())->setType($kind), $this->beingMade);
        });

        return new MediaTurnBudget($this->createStub(EntityManagerInterface::class), $limits, $gate, new NullLogger(), $jobs);
    }

    private function request(string $mediaType, string $language = 'en'): MediaTurnRequest
    {
        return new MediaTurnRequest($this->createStub(Message::class), [], ['language' => $language], [], 'A fox', $mediaType, new MediaReferences([], [], null), new MediaModel(41, 'openai', 'gpt-image-1', []), 7);
    }
}
