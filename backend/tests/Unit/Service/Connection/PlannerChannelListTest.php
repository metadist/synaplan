<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Connection;

use App\Entity\Connection;
use App\Repository\ConnectionRepository;
use App\Service\Connection\PlannerChannelCatalog;
use App\Service\Connection\PlannerChannelList;
use App\Service\PlatformLink\PickupService;
use PHPUnit\Framework\TestCase;

final class PlannerChannelListTest extends TestCase
{
    public function testEveryConnectionIsListedWithWhatItTakes(): void
    {
        $list = $this->list([
            $this->connection(1, 'webdav', 'Office files', 'nextcloud'),
            $this->connection(2, 'caldav', 'personal', 'calendar'),
        ]);

        self::assertSame([
            '- "nextcloud": folder — Office files. Use params.channel="nextcloud" with save_to_folder / folder_fetch.',
            '- "calendar": calendar — personal. Use params.channel="calendar" with calendar_event.',
        ], explode("\n", $list->render(1)));
    }

    public function testALinkedCloudIsListedForReadingOnly(): void
    {
        self::assertSame(
            '- "nextcloud": folder — cloud.example.org, read only. Use params.channel="nextcloud" with folder_fetch.',
            $this->list([], ['nextcloud'])->render(1),
        );
    }

    public function testALinkedCloudGetsTheNameTheRunnerResolves(): void
    {
        $catalog = $this->catalog([
            $this->connection(1, 'webdav', 'Office files', 'nextcloud'),
            $this->connection(2, 'caldav', 'personal', 'calendar'),
        ]);
        $pickups = $this->createMock(PickupService::class);
        // FolderFetchRunner passes every key in use, not only the folders.
        $pickups->expects(self::once())->method('readableLinks')->with(1, ['nextcloud', 'calendar'])->willReturn([self::link('nextcloud-2')]);

        self::assertStringContainsString('params.channel="nextcloud-2" with folder_fetch.', (new PlannerChannelList($catalog, $pickups))->render(1));
        self::assertCount(2, $catalog->forUser(1), 'Delivery takes its channels from here: a linked cloud must stay out.');
    }

    public function testWithoutAnyConnectionTheListSaysNone(): void
    {
        self::assertSame('(none)', $this->list([])->render(1));
        self::assertSame('(none)', $this->list([], ['nextcloud'])->render(null));
        self::assertSame('(none)', $this->list([], ['nextcloud'])->render(0));
    }

    /**
     * @param list<Connection> $connections
     * @param list<string>     $linked      channel names of linked clouds
     */
    private function list(array $connections, array $linked = []): PlannerChannelList
    {
        $pickups = $this->createStub(PickupService::class);
        $pickups->method('readableLinks')->willReturn(array_map(self::link(...), $linked));

        return new PlannerChannelList($this->catalog($connections), $pickups);
    }

    /**
     * @param list<Connection> $connections
     */
    private function catalog(array $connections): PlannerChannelCatalog
    {
        $repository = $this->createStub(ConnectionRepository::class);
        $repository->method('findByOwner')->willReturn($connections);

        return new PlannerChannelCatalog($repository);
    }

    /**
     * @return array{identity_id: int, channel: string, host: string, client: string, folders: list<string>}
     */
    private static function link(string $channel): array
    {
        return ['identity_id' => 9, 'channel' => $channel, 'host' => 'cloud.example.org', 'client' => 'nextcloud', 'mode' => 'allowed', 'folders' => ['Invoices']];
    }

    private function connection(int $id, string $type, string $name, string $channel): Connection
    {
        $connection = new Connection(1, $type, $name);
        $connection->setConfig(['channel' => $channel]);
        new \ReflectionProperty(Connection::class, 'id')->setValue($connection, $id);

        return $connection;
    }
}
