<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Agent;

use App\Entity\Agent;
use App\Entity\InboundEmailHandler;
use App\Repository\InboundEmailHandlerRepository;
use App\Repository\WidgetRepository;
use App\Service\Agent\AgentEventNames;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AgentEventNamesTest extends TestCase
{
    private const int OWNER = 4;

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function events(): iterable
    {
        yield 'a mailbox of the owner' => [['kind' => 'mail', 'mailbox' => '4:7'], 'Support'];
        yield 'a mailbox that is gone or belongs to somebody else' => [['kind' => 'mail', 'mailbox' => '9:8'], '9:8'];
        yield 'a mailbox without a number' => [['kind' => 'mail', 'mailbox' => '4:inbox'], '4:inbox'];
        yield 'a widget of the owner' => [['kind' => 'widget', 'widget' => '4:wdg_shop'], 'Shop'];
        yield 'a widget that is gone' => [['kind' => 'widget', 'widget' => '4:wdg_old'], '4:wdg_old'];
        yield 'nothing chosen yet' => [['kind' => 'mail'], ''];
    }

    /** @param array<string, mixed> $event */
    #[DataProvider('events')]
    public function testAnEventIsCalledWhatThePersonCallsIt(array $event, string $name): void
    {
        $mailboxes = $this->createStub(InboundEmailHandlerRepository::class);
        $mailboxes->method('findByIdAndUser')->willReturnCallback(static function (int $id, int $userId): ?InboundEmailHandler {
            return [7, self::OWNER] === [$id, $userId] ? (new InboundEmailHandler())->setName('Support') : null;
        });
        $widgets = $this->createStub(WidgetRepository::class);
        $widgets->method('findNamesByWidgetIds')->willReturnCallback(static fn (int $ownerId, array $ids): array => self::OWNER === $ownerId && in_array('wdg_shop', $ids, true) ? ['wdg_shop' => 'Shop'] : []);
        $agent = $this->createStub(Agent::class);
        $agent->method('getOwnerId')->willReturn(self::OWNER);

        self::assertSame($name, (new AgentEventNames($mailboxes, $widgets))->of($agent, $event));
    }
}
