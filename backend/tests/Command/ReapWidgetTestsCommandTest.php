<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Command\ReapWidgetTestsCommand;
use App\Entity\Chat;
use App\Entity\WidgetSession;
use App\Service\Scheduler\ScheduledJobs;
use App\Tests\Trait\CreatesTestEntities;
use App\Tests\Trait\CreatesWidgetTests;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * A widget test nobody closed is deleted "after a day at the latest". A test
 * in use and the sessions of visitors stay.
 */
final class ReapWidgetTestsCommandTest extends KernelTestCase
{
    use CreatesTestEntities;
    use CreatesWidgetTests;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
    }

    protected function tearDown(): void
    {
        $this->removeCreatedEntities();
        parent::tearDown();
    }

    public function testDeletesOnlyTestsThatWereLeftOpen(): void
    {
        $owner = $this->createUser('widget-reaper');
        $widget = $this->widgetOf($owner);
        $idle = time() - ReapWidgetTestsCommand::IDLE_HOURS * 3600 - 60;
        $chats = [];
        $sessions = [];
        foreach (['test_left' => $idle, 'test_running' => time() - 3600, 'sess_visitor' => $idle] as $id => $lastMessage) {
            $chat = $this->chatOf($owner);
            $chats[$id] = (int) $chat->getId();
            $sessions[$id] = (int) $this->sessionOn($widget, $id, $chat, $lastMessage)->getId();
        }
        [, $bytes] = $this->uploadIn($this->em->find(WidgetSession::class, $sessions['test_left']));

        $tester = $this->tester();
        $tester->execute(['--dry-run' => true]);
        self::assertTrue($this->isStored(Chat::class, $chats['test_left']), 'A dry run deletes nothing.');

        $tester->execute([]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertSame(
            ['test_left' => false, 'test_running' => true, 'sess_visitor' => true],
            array_map(fn (int $id): bool => $this->isStored(Chat::class, $id), $chats),
        );
        self::assertSame(
            ['test_left' => false, 'test_running' => true, 'sess_visitor' => true],
            array_map(fn (int $id): bool => $this->isStored(WidgetSession::class, $id), $sessions),
        );
        self::assertFileDoesNotExist($bytes);
    }

    public function testTheHourlyRunKeepsThePromiseOfADay(): void
    {
        self::assertSame(ScheduledJobs::LANE_HOURLY, ScheduledJobs::laneOf('app:widget:reap-tests'));
        self::assertLessThanOrEqual(22, ReapWidgetTestsCommand::IDLE_HOURS);
    }

    private function tester(): CommandTester
    {
        self::assertNotNull(self::$kernel);

        return new CommandTester((new Application(self::$kernel))->find('app:widget:reap-tests'));
    }
}
