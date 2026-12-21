<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Project;

use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\Project;
use App\Service\Project\ProjectService;
use App\Tests\Trait\ProjectFixturesTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Deleting a project together with its chats: the chats have messages, as
 * every chat a person wrote in has, and there may be more than one.
 */
final class ProjectDeleteWithChatsTest extends KernelTestCase
{
    use ProjectFixturesTrait;

    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
    }

    protected function entityManager(): EntityManagerInterface
    {
        return $this->em;
    }

    public function testAProjectIsDeletedWithChatsThatHaveMessages(): void
    {
        $owner = $this->newUser('project-delete-chats');
        $project = $this->newProject($owner);
        $projectId = (int) $project->getId();
        $first = $this->newChat($owner, $project);
        $second = $this->newChat($owner, $project);
        $chatIds = [(int) $first->getId(), (int) $second->getId()];
        $this->say($first, 'IN', 'I need a rake by Friday.');
        $this->say($first, 'OUT', 'Buy a rake by Friday.');
        $this->say($second, 'IN', 'And a hose.');

        static::getContainer()->get(ProjectService::class)->delete($project, ProjectService::CHATS_DELETE);

        $this->em->clear();
        self::assertNull($this->em->find(Project::class, $projectId));
        foreach ($chatIds as $chatId) {
            self::assertNull($this->em->find(Chat::class, $chatId));
            self::assertSame(0, $this->em->getRepository(Message::class)->count(['chatId' => $chatId]));
        }
    }

    public function testKeptChatsLeaveTheProjectWithTheirMessages(): void
    {
        $owner = $this->newUser('project-keep-chats');
        $project = $this->newProject($owner);
        $projectId = (int) $project->getId();
        $chat = $this->newChat($owner, $project);
        $chatId = (int) $chat->getId();
        $this->say($chat, 'IN', 'I need a rake by Friday.');

        static::getContainer()->get(ProjectService::class)->delete($project, ProjectService::CHATS_KEEP);

        $this->em->clear();
        self::assertNull($this->em->find(Project::class, $projectId));
        $kept = $this->em->find(Chat::class, $chatId);
        self::assertInstanceOf(Chat::class, $kept);
        self::assertNull($kept->getProjectId());
        self::assertSame(1, $this->em->getRepository(Message::class)->count(['chatId' => $chatId]));
    }

    private function say(Chat $chat, string $direction, string $text): void
    {
        static $at = 1_700_100_000;
        $message = (new Message())
            ->setUserId($chat->getUserId())
            ->setChat($chat)
            ->setText($text)
            ->setDirection($direction)
            ->setTrackingId(++$at)
            ->setProviderIndex('WEB')
            ->setTopic('CHAT')
            ->setDateTime(date('YmdHis', $at))
            ->setUnixTimestamp($at);
        $this->em->persist($message);
        $this->em->flush();
    }
}
