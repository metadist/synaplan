<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Widget;

use App\Entity\Chat;
use App\Entity\File;
use App\Entity\Widget;
use App\Entity\WidgetSession;
use App\Repository\ChatRepository;
use App\Repository\VisitorUploadRepository;
use App\Repository\WidgetRepository;
use App\Repository\WidgetSessionRepository;
use App\Service\Chat\ChatDeletionService;
use App\Service\File\FileGroupDeletionService;
use App\Service\File\UserUploadPathBuilder;
use App\Service\Widget\VisitorUploadDeletion;
use App\Service\Widget\WidgetSessionErasure;
use App\Service\Widget\WidgetTestSessionCleanup;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

final class WidgetTestSessionCleanupTest extends TestCase
{
    private const OWNER = 7;

    /** @var list<int> the account each upload was deleted for */
    private array $deletedFor = [];

    /**
     * The id, the widget and the times are all that stays of a closed test.
     */
    public function testAClosedTestKeepsNothingItNamedCountedOrNoted(): void
    {
        $session = $this->test()
            ->setMessageCount(4)
            ->setFileCount(1)
            ->setLastMessagePreview('Order 4711')
            ->setTitle('Order 4711')
            ->setCountry('DE')
            ->setCustomFieldValues(['customer' => 'Ada'])
            ->setIsFavorite(true)
            ->takeOver(self::OWNER);

        self::assertTrue($this->cleanup($session, (new Widget())->setOwnerId(self::OWNER))->end('wdg_1', 'sess_1'));

        self::assertSame(
            [null, 0, 0, null, null, null, null, false, WidgetSession::MODE_AI, null, null],
            [
                $session->getChatId(),
                $session->getMessageCount(),
                $session->getFileCount(),
                $session->getLastMessagePreview(),
                $session->getTitle(),
                $session->getCountry(),
                $session->getCustomFieldValues(),
                $session->isFavorite(),
                $session->getMode(),
                $session->getHumanOperatorId(),
                $session->getLastHumanActivity(),
            ],
        );
    }

    /**
     * Uploads of earlier releases sit in the owner's search index. The
     * widget may be deleted by now; the test's chat still names the account.
     */
    public function testTheUploadsLeaveTheIndexOfTheWidgetsOwner(): void
    {
        $this->cleanup($this->test(), (new Widget())->setOwnerId(self::OWNER))->end('wdg_1', 'sess_1');
        $this->cleanup($this->test(), null)->end('wdg_1', 'sess_1');

        self::assertSame([self::OWNER, self::OWNER], $this->deletedFor);
    }

    private function test(): WidgetSession
    {
        return (new WidgetSession())->setWidgetId('wdg_1')->setSessionId('test_sess_1')->setChatId(3);
    }

    private function cleanup(WidgetSession $session, ?Widget $widget): WidgetTestSessionCleanup
    {
        $sessions = $this->createStub(WidgetSessionRepository::class);
        $sessions->method('findByWidgetAndSession')->willReturn($session);
        $widgets = $this->createStub(WidgetRepository::class);
        $widgets->method('findByWidgetId')->willReturn($widget);
        $chats = $this->createStub(ChatRepository::class);
        $chats->method('find')->willReturn((new Chat())->setUserId(self::OWNER)->setSource('widget'));
        $uploads = $this->createStub(VisitorUploadRepository::class);
        $uploads->method('ofSession')->willReturn([new File()]);
        $files = $this->createStub(FileGroupDeletionService::class);
        $files->method('deleteFile')->willReturnCallback(function (int $userId): void {
            $this->deletedFor[] = $userId;
        });
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('wrapInTransaction')->willReturnCallback(static fn (callable $work): mixed => $work());

        return new WidgetTestSessionCleanup($sessions, $widgets, $chats, new WidgetSessionErasure($this->createStub(ChatDeletionService::class), $uploads, new VisitorUploadDeletion($files, new UserUploadPathBuilder()), $em));
    }
}
