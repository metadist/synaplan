<?php

declare(strict_types=1);

namespace App\Tests\Integration\Billing;

use App\Repository\ConfigRepository;
use App\Service\Billing\BillingSetting;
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
 */
final class SeatModelPickerLockTest extends WebTestCase
{
    use AuthenticatedTestTrait;
    use SeatRuleStack;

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
            'availableOn' => 'PRO',
        ], $pro);
    }

    /**
     * @param array{user: \App\Entity\User} $account
     *
     * @return array<string, mixed>
     */
    private function modelList(array $account): array
    {
        $this->authenticateClient($this->client, $account['user']);
        $this->client->request('GET', '/api/v1/config/models');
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
