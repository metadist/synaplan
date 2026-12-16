<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Telegram;

use App\Entity\Model;
use App\Repository\ConfigRepository;
use App\Repository\GroupConfigRepository;
use App\Repository\ModelRepository;
use App\Service\Billing\BillingSetting;
use App\Service\Config\LayeredConfigResolver;
use App\Service\Iam\AuditLogWriter;
use App\Service\Iam\Policy\GroupPolicyService;
use App\Service\Telegram\TelegramChatModels;
use App\Tests\Support\SeatModelDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The buttons "answer again with another model" under a Telegram answer
 * name the chat models the account of the bot may use. A model the seat of
 * that account does not reach gets no button, as it gets no entry in the
 * model picker of the app.
 */
final class TelegramChatModelsTest extends TestCase
{
    use SeatModelDoubles;

    private const EDU = 7;
    private const CORE = 8;
    private const PRO = 9;
    private const TEAM = 10;

    private const LEVELS = [self::EDU => 'EDU', self::CORE => 'CORE', self::PRO => 'PRO', self::TEAM => 'TEAM'];

    /**
     * The catalog, in the order it lists the rows: id → the plan the
     * setting stores for the lab's row, or null for a row of a service that
     * is not a frontier service.
     */
    private const PLANS = [1 => 'PRO', 2 => 'EDU', 3 => 'CORE', 4 => 'EDU', 5 => null, 6 => 'NONE'];

    /** @return iterable<string, array{int, list<int>}> */
    public static function seats(): iterable
    {
        yield 'EDU: the EDU rows and the row of an open service' => [self::EDU, [2, 4, 5]];
        yield 'CORE: the EDU and CORE rows and the row of an open service' => [self::CORE, [2, 3, 4, 5]];
        yield 'PRO: every row offered to a plan' => [self::PRO, [1, 2, 3, 4, 5]];
        yield 'a plan without a limit: every row' => [self::TEAM, [1, 2, 3, 4, 5, 6]];
    }

    /**
     * @param list<int> $offered
     */
    #[DataProvider('seats')]
    public function testTheButtonsNameTheModelsTheSeatOfTheAccountReaches(int $userId, array $offered): void
    {
        $models = $this->chatModels()->forAccount($userId);

        self::assertSame($offered, array_keys($models));
        self::assertSame('Seat rule model-'.$offered[0], $models[$offered[0]]);
    }

    /** @return iterable<string, array{array<string, string>, bool}> */
    public static function whereTheRuleDoesNotAct(): iterable
    {
        yield 'the switch is off' => [[BillingSetting::SEAT_MODEL_RULES->value => 'false'], true];
        yield 'no Stripe billing' => [[], false];
    }

    /**
     * @param array<string, string> $stored
     */
    #[DataProvider('whereTheRuleDoesNotAct')]
    public function testWhileTheRuleDoesNotActEveryActiveChatModelHasItsButtonAsBefore(array $stored, bool $billing): void
    {
        self::assertSame([1, 2, 3, 4, 5, 6], array_keys($this->chatModels($stored, $billing)->forAccount(self::EDU)));
    }

    public function testAnInactiveRowAndARowWithoutAnIdGetNoButtonAndEightButtonsAreTheMost(): void
    {
        $listedFirst = [self::row(null, null), self::row(50, null, active: 0)];

        $models = $this->chatModels(plans: array_fill_keys(range(1, 12), null), listedFirst: $listedFirst)->forAccount(self::EDU);

        self::assertSame([1, 2, 3, 4, 5, 6, 7, 8], array_keys($models));
    }

    public function testTheEightButtonsAreTheFirstEightTheSeatReaches(): void
    {
        // Six rows for PRO first: an EDU account still gets eight buttons, from the rows after them.
        $plans = [];
        for ($id = 1; $id <= 16; ++$id) {
            $plans[$id] = $id <= 6 ? 'PRO' : 'EDU';
        }

        self::assertSame([7, 8, 9, 10, 11, 12, 13, 14], array_keys($this->chatModels(plans: $plans)->forAccount(self::EDU)));
    }

    /**
     * The catalog holds a row per entry of the plans, in their order, and
     * the plan setting names the plan of each row of the lab.
     *
     * @param array<string, string>   $stored
     * @param array<int, string|null> $plans       id → plan of the lab's row, null for a row of a service that is not a frontier service
     * @param list<Model>             $listedFirst rows the catalog lists before those of the plans
     */
    private function chatModels(array $stored = [], bool $billing = true, array $plans = self::PLANS, array $listedFirst = []): TelegramChatModels
    {
        $rows = $listedFirst;
        $planSetting = [];
        foreach ($plans as $id => $plan) {
            $rows[] = self::row($id, $plan);
            if (null !== $plan) {
                $planSetting[self::LAB.':model-'.$id] = $plan;
            }
        }
        $stored += [BillingSetting::PLAN_MODELS->value => (string) json_encode($planSetting)];
        $byId = [];
        foreach ($rows as $row) {
            $byId[(int) $row->getId()] = $row;
        }
        $catalog = $this->createStub(ModelRepository::class);
        $catalog->method('findByTag')->willReturn($rows);
        $catalog->method('find')->willReturnCallback(static fn (mixed $id): ?Model => $byId[(int) $id] ?? null);
        // Only the seat rule decides here: every row the seat reaches is offered.
        $layers = $this->createStub(LayeredConfigResolver::class);
        $layers->method('allowedCatalogKeys')->willReturn([]);

        return new TelegramChatModels($catalog, new GroupPolicyService(
            $layers,
            $this->createStub(GroupConfigRepository::class),
            $this->createStub(ConfigRepository::class),
            $catalog,
            $this->createStub(AuditLogWriter::class),
            $this->seatModelPolicy(stored: $stored, billing: $billing, levels: self::LEVELS),
        ));
    }

    /**
     * A chat row of the lab, or of a service that is not a frontier service
     * when it has no plan.
     */
    private static function row(?int $id, ?string $plan, int $active = 1): Model
    {
        $providerId = 'model-'.($id ?? 'new');
        $row = (null === $plan ? self::modelRow($providerId, 'chat', self::OPEN_SERVICE) : self::modelRow($providerId))->setActive($active);
        if (null !== $id) {
            (new \ReflectionProperty(Model::class, 'id'))->setValue($row, $id);
        }

        return $row;
    }
}
