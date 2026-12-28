<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Command\ReapWidgetTestsCommand;
use App\Entity\WidgetSession;
use App\Repository\WidgetSessionRepository;
use App\Tests\Trait\CreatesTestEntities;
use App\Tests\Trait\CreatesWidgetTests;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A test is left out of the owner's lists and counts, and it is deleted.
 * A visitor is neither: an id that only looks like a test's does not hide
 * the conversation from the owner.
 */
final class WidgetSessionRepositoryTest extends KernelTestCase
{
    use CreatesTestEntities;
    use CreatesWidgetTests;

    private WidgetSessionRepository $sessions;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->sessions = static::getContainer()->get(WidgetSessionRepository::class);
    }

    protected function tearDown(): void
    {
        $this->removeCreatedEntities();
        parent::tearDown();
    }

    public function testOnlyATestIsLeftOutOfTheListAndTheCounts(): void
    {
        $widget = $this->widgetOf($this->createUser('widget-list'));
        foreach (['test_sess_1', 'testing-visitor', 'testXvisitor', 'sess_visitor'] as $id) {
            $this->sessionOn($widget, $id, null, time())->setMessageCount(2);
        }
        $this->em->flush();
        $widgetId = $widget->getWidgetId();

        $listed = $this->sessions->findSessionsByWidget($widgetId);
        $ids = array_map(static fn (WidgetSession $session): string => $session->getSessionId(), $listed['sessions']);
        sort($ids);

        self::assertSame(['sess_visitor', 'testXvisitor', 'testing-visitor'], $ids);
        self::assertSame(3, $listed['total']);
        self::assertSame(3, $this->sessions->countActiveSessionsByWidget($widgetId));
        self::assertSame(6, $this->sessions->getTotalMessageCountByWidget($widgetId));
    }

    public function testTheCleanUpIsOfferedIdleTestsOnly(): void
    {
        $widget = $this->widgetOf($this->createUser('widget-idle'));
        $idle = time() - ReapWidgetTestsCommand::IDLE_HOURS * 3600 - 60;
        $rows = [];
        foreach (['test_left' => $idle, 'test_running' => time(), 'testing-visitor' => $idle, 'sess_visitor' => $idle] as $id => $lastMessage) {
            $rows[$id] = (int) $this->sessionOn($widget, $id, null, $lastMessage)->getId();
        }

        $offered = $this->sessions->idleTestsAfter($rows['test_left'] - 1, time() - ReapWidgetTestsCommand::IDLE_HOURS * 3600, 50);

        self::assertSame('test_left', $offered[$rows['test_left']] ?? null);
        self::assertSame([], array_intersect_key($offered, array_flip([$rows['test_running'], $rows['testing-visitor'], $rows['sess_visitor']])));
    }
}
