<?php

declare(strict_types=1);

namespace App\Tests\Integration\Billing;

use App\Repository\ConfigRepository;
use App\Service\Billing\BillingSetting;
use App\Service\Iap\IapPricingService;
use App\Tests\Support\SeatRuleStack;
use App\Tests\Trait\AuthenticatedTestTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * The chat picker names the models a higher plan would open: the model
 * list of `GET /api/v1/config/models` carries them in `lockedChat`, apart
 * from the models the account can pick, each with the lowest plan on sale
 * that includes it.
 *
 * Driven through the real kernel and the real settings table, with the
 * rows of {@see SeatRuleStack}: `edu` for EDU, `core` for CORE, `pro` for
 * PRO only. Only those rows are read from the answer; the test database
 * may hold other rows of the test provider.
 *
 * A locked row names a plan the plans page of the caller sells to the
 * account: the web sells the Stripe plans, the app the store's plans, and
 * the app sells nothing to an account Stripe bills. A row whose plan the
 * caller cannot buy names the plan on sale and is not `purchasable`.
 */
final class SeatModelPickerLockTest extends WebTestCase
{
    use AuthenticatedTestTrait;
    use SeatRuleStack;

    private const APP = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 Synaplan Mobile V6.3';

    protected function setUp(): void
    {
        $this->switchTheSeatRuleOn();
    }

    protected function tearDown(): void
    {
        $this->putEverythingBack();
        parent::tearDown();
    }

    public function testAnEduAccountSeesTheCoreAndTheProModelLockedWithTheirPlan(): void
    {
        $answer = $this->modelList($this->account('EDU'));

        self::assertSame(['core' => 'CORE', 'pro' => 'PRO'], $this->lockedRows($answer));
        self::assertSame(['edu'], $this->pickable($answer), 'a locked model is not one the account can pick');
    }

    public function testACoreAccountSeesOnlyTheProModelLocked(): void
    {
        $answer = $this->modelList($this->account('CORE'));

        self::assertSame(['pro' => 'PRO'], $this->lockedRows($answer));
        self::assertSame(['core', 'edu'], $this->pickable($answer));
    }

    public function testAProAccountSeesNothingLocked(): void
    {
        $answer = $this->modelList($this->account('PRO'));

        self::assertSame([], $this->lockedRows($answer));
        self::assertSame(['core', 'edu', 'pro'], $this->pickable($answer));
    }

    public function testAModelTheGroupAllowListLeavesOutIsNotShownLocked(): void
    {
        $edu = $this->account('EDU');
        static::getContainer()->get(ConfigRepository::class)->setValue(
            $edu['id'],
            'MODELS',
            'ALLOWED',
            (string) json_encode(['test:'.$this->rowNames['edu'].':chat', 'test:'.$this->rowNames['core'].':chat']),
        );

        self::assertSame(['core' => 'CORE'], $this->lockedRows($this->modelList($edu)), 'moving up would not open the pro model');
    }

    public function testWithTheRuleOffNothingIsLocked(): void
    {
        $this->store(BillingSetting::SEAT_MODEL_RULES, 'false');
        $answer = $this->modelList($this->account('EDU'));

        self::assertSame([], $this->lockedRows($answer));
        self::assertSame(['core', 'edu', 'pro'], $this->pickable($answer));
    }

    public function testEachLockedRowCarriesWhatThePickerShows(): void
    {
        $answer = $this->modelList($this->account('EDU'));

        $pro = null;
        foreach ($answer['lockedChat'] as $row) {
            if ($row['id'] === $this->rowIds['pro']) {
                $pro = $row;
            }
        }
        self::assertSame([
            'id' => $this->rowIds['pro'],
            'name' => 'Seat rule pro',
            'service' => 'test',
            'providerId' => $this->rowNames['pro'],
            'released' => null,
            'availableOn' => 'PRO',
            'purchasable' => true,
        ], $pro);
    }

    public function testInTheAppALockedModelNamesThePlanTheStoreSells(): void
    {
        $this->storeSellsLegacyProTeamAndBusiness();

        $answer = $this->modelList($this->account('EDU'), self::APP);

        self::assertSame([
            'core' => ['Legacy Pro', true],
            'pro' => ['Legacy Pro', true],
        ], $this->lockedEntries($answer), 'the store product "Pro" grants Legacy Pro, which reaches every model');
    }

    public function testInTheAppAnAccountStripeBillsSeesThePlanOnSaleWithoutALink(): void
    {
        $this->storeSellsLegacyProTeamAndBusiness();
        $edu = $this->account('EDU');
        $edu['user']->setSubscriptionData([
            'source' => 'stripe',
            'stripe_subscription_id' => 'sub_test_picker_lock',
            'status' => 'active',
            'plan' => 'EDU',
        ]);
        $this->em()->flush();

        self::assertSame([
            'core' => ['CORE', false],
            'pro' => ['PRO', false],
        ], $this->lockedEntries($this->modelList($edu, self::APP)), 'the app sells nothing to an account Stripe bills');
    }

    public function testOnTheWebAnAccountStripeBillsCanBuyTheHigherPlan(): void
    {
        $edu = $this->account('EDU');
        $edu['user']->setSubscriptionData([
            'source' => 'stripe',
            'stripe_subscription_id' => 'sub_test_picker_lock_web',
            'status' => 'active',
            'plan' => 'EDU',
        ]);
        $this->em()->flush();

        self::assertSame([
            'core' => ['CORE', true],
            'pro' => ['PRO', true],
        ], $this->lockedEntries($this->modelList($edu)));
    }

    /** Store products for Legacy Pro, Team and Business, set before the first request asks for them. */
    private function storeSellsLegacyProTeamAndBusiness(): void
    {
        $this->client->getContainer()->set(IapPricingService::class, new IapPricingService('store_test_pro', 'store_test_team', 'store_test_business'));
    }

    /**
     * @param array{user: \App\Entity\User} $account
     * @param string|null                   $userAgent null for the default User-Agent of the test client, a web caller
     *
     * @return array<string, mixed>
     */
    private function modelList(array $account, ?string $userAgent = null): array
    {
        $this->authenticateClient($this->client, $account['user']);
        $this->client->request('GET', '/api/v1/config/models', server: null === $userAgent ? [] : ['HTTP_USER_AGENT' => $userAgent]);
        self::assertSame(Response::HTTP_OK, $this->httpStatus(), (string) $this->client->getResponse()->getContent());
        $body = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($body);
        self::assertIsArray($body['lockedChat'] ?? null, 'the answer always carries lockedChat');

        return $body;
    }

    /**
     * @param array<string, mixed> $answer
     *
     * @return array<string, string> the name of each of this test's rows shown locked → its plan
     */
    private function lockedRows(array $answer): array
    {
        $names = array_flip($this->rowIds);
        $locked = [];
        foreach ($answer['lockedChat'] as $row) {
            if (isset($names[$row['id']])) {
                $locked[$names[$row['id']]] = $row['availableOn'];
            }
        }
        ksort($locked);

        return $locked;
    }

    /**
     * @param array<string, mixed> $answer
     *
     * @return array<string, array{string, bool}> the name of each of this test's rows shown locked → its plan, and whether the caller can buy it
     */
    private function lockedEntries(array $answer): array
    {
        $names = array_flip($this->rowIds);
        $locked = [];
        foreach ($answer['lockedChat'] as $row) {
            if (isset($names[$row['id']])) {
                $locked[$names[$row['id']]] = [$row['availableOn'], $row['purchasable']];
            }
        }
        ksort($locked);

        return $locked;
    }

    /**
     * @param array<string, mixed> $answer
     *
     * @return list<string> the names of this test's chat rows the account can pick, sorted
     */
    private function pickable(array $answer): array
    {
        $names = array_flip($this->rowIds);
        $pickable = [];
        foreach ($answer['models']['CHAT'] ?? [] as $row) {
            if (isset($names[$row['id']]) && 'embedding' !== $names[$row['id']]) {
                $pickable[] = $names[$row['id']];
            }
        }
        sort($pickable);

        return $pickable;
    }
}
