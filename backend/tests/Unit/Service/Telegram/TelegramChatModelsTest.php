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

    private const LEVELS = [self::EDU => 'EDU', self::CORE => 'CORE', self::PRO => 'PRO'];

    /** The catalog: id → output price, in the order the catalog lists them. */
    private const PRICES = [1 => 25.0, 2 => 0.5, 3 => 5.0, 4 => 0.4];

    /** @return iterable<string, array{int, list<int>}> */
    public static function seats(): iterable
    {
        yield 'EDU: the basic rows' => [self::EDU, [2, 4]];
        yield 'CORE: basic and regular' => [self::CORE, [2, 3, 4]];
        yield 'a plan without a limit: every row' => [self::PRO, [1, 2, 3, 4]];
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
        self::assertSame([1, 2, 3, 4], array_keys($this->chatModels($stored, $billing)->forAccount(self::EDU)));
    }

    public function testAnInactiveRowAndARowWithoutAnIdGetNoButtonAndEightButtonsAreTheMost(): void
    {
        $rows = [self::row(null, 0.5), self::row(50, 0.5, active: 0)];
        for ($id = 1; $id <= 12; ++$id) {
            $rows[] = self::row($id, 0.5);
        }

        $models = $this->chatModels(rows: $rows)->forAccount(self::EDU);

        self::assertSame([1, 2, 3, 4, 5, 6, 7, 8], array_keys($models));
    }

    public function testTheEightButtonsAreTheFirstEightTheSeatReaches(): void
    {
        // Six frontier rows first: an EDU account still gets eight buttons, from the rows after them.
        $rows = [];
        for ($id = 1; $id <= 16; ++$id) {
            $rows[] = self::row($id, $id <= 6 ? 25.0 : 0.5);
        }

        self::assertSame([7, 8, 9, 10, 11, 12, 13, 14], array_keys($this->chatModels(rows: $rows)->forAccount(self::EDU)));
    }

    /**
     * @param array<string, string> $stored
     * @param list<Model>|null      $rows   the chat rows of the catalog; null for the four of {@see PRICES}
     */
    private function chatModels(array $stored = [], bool $billing = true, ?array $rows = null): TelegramChatModels
    {
        $rows ??= array_map(static fn (int $id): Model => self::row($id, self::PRICES[$id]), array_keys(self::PRICES));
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

    private static function row(?int $id, float $priceOut, int $active = 1): Model
    {
        $row = self::modelRow('model-'.($id ?? 'new'), $priceOut)->setActive($active);
        if (null !== $id) {
            (new \ReflectionProperty(Model::class, 'id'))->setValue($row, $id);
        }

        return $row;
    }
}
