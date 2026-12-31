<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Project;

use App\Entity\Chat;
use App\Entity\ProjectFile;
use App\Entity\User;
use App\Service\File\Mail\MailFileIntake;
use App\Service\Project\ProjectChatScope;
use App\Service\Project\ProjectOverview;
use App\Service\Project\ProjectOverviewBlock;
use App\Tests\Trait\ProjectFixturesTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * §0 #173 against the real database: the overview of a project names what
 * its owner's files list shows and nothing of another account or project.
 */
final class ProjectOverviewTest extends KernelTestCase
{
    use ProjectFixturesTrait;

    /** One of them asks whether anybody else is in the project. */
    private const MAX_QUERIES = 5;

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

    public function testItNamesTheFilesGroupsAndOtherChatsOfThisProjectOnly(): void
    {
        $owner = $this->newUser('overview-owner');
        $project = $this->newProject($owner, 'Flat Hamburg');
        $project->describe('Buying and renovating the flat.');
        $this->newProjectFile($project, 'offer-carpenter.pdf');
        $mail = $this->newProjectFile($project, 'mail-from-bank.eml', type: 'eml');
        $this->newProjectFile($project, 'attachment-of-the-mail.pdf', MailFileIntake::SOURCE, (string) $mail->getId());
        $newest = $this->newProjectFile($project, 'floor-plan.jpg');
        $this->group($project->getId(), $newest->getId(), 'Plans');
        $current = $this->titled($owner, 'The chat that asks', $project->getId());
        $this->titled($owner, 'Financing', $project->getId());
        $this->titled($owner, '', $project->getId());

        $otherProject = $this->newProject($owner, 'Birthday');
        $this->newProjectFile($otherProject, 'guest-list.xlsx');
        $this->titled($owner, 'Catering', $otherProject->getId());
        $this->titled($owner, 'A plain chat', null);
        $stranger = $this->newUser('overview-stranger');
        $this->newProjectFile($this->newProject($stranger, 'Secret'), 'secret.pdf');
        $this->titled($stranger, 'Their chat', $project->getId());
        $this->em->flush();

        $block = static::getContainer()->get(ProjectOverview::class)->block($project, $current, (int) $owner->getId());

        self::assertStringContainsString('Name: "Flat Hamburg"', $block);
        self::assertStringContainsString('Description: "Buying and renovating the flat."', $block);
        self::assertStringContainsString('Files: 4', $block);
        self::assertStringContainsString('Groups: "Plans"', $block);
        self::assertStringContainsString('Newest files: "floor-plan.jpg", "mail-from-bank.eml", "offer-carpenter.pdf"', $block, 'an attachment follows its mail and is not named');
        self::assertStringContainsString('Latest other chats: "Financing"'."\n", $block, 'the chat that asks and a chat without a title are left out');
        foreach (['guest-list', 'Catering', 'A plain chat', 'secret', 'Their chat', 'Birthday'] as $foreign) {
            self::assertStringNotContainsString($foreign, $block);
        }
    }

    public function testTheTurnOfAProjectChatGetsTheBlockAndAChatOutsideGetsNone(): void
    {
        $owner = $this->newUser('overview-turn');
        $project = $this->newProject($owner, 'Kitchen');
        $scope = static::getContainer()->get(ProjectChatScope::class);
        if (null === $scope->forChat($this->newChat($owner, $project))) {
            self::markTestSkipped('Projects are off in this environment.');
        }

        $context = $scope->forChat($this->newChat($owner, $project));
        self::assertNotNull($context);
        self::assertNull($context->instructions);
        self::assertStringContainsString('Name: "Kitchen"', $context->overview);
        self::assertStringContainsString('Files: none yet', $context->overview);
        self::assertNull($scope->forChat($this->newChat($owner)));
    }

    public function testAFullProjectCostsAFixedNumberOfQueriesAndStaysUnderTheCap(): void
    {
        $owner = $this->newUser('overview-load');
        $project = $this->newProject($owner, str_repeat('N', 120));
        $long = str_repeat('Renovierungsangebot Küche ', 8);
        for ($i = 0; $i < 60; ++$i) {
            $file = $this->newProjectFile($project, $long.$i.'.pdf');
            $this->group($project->getId(), $file->getId(), mb_substr('Gruppe '.$i.' '.$long, 0, 64));
            $this->titled($owner, $long.$i, $project->getId());
        }
        $this->em->flush();
        $this->em->clear();

        $holder = static::getContainer()->get('doctrine.debug_data_holder');
        self::assertInstanceOf(DebugDataHolder::class, $holder);
        $holder->reset();
        $block = static::getContainer()->get(ProjectOverview::class)->block($project, null, (int) $owner->getId());

        self::assertLessThanOrEqual(self::MAX_QUERIES, \count($holder->getData()['default'] ?? []));
        self::assertLessThanOrEqual(ProjectOverviewBlock::MAX_LENGTH, mb_strlen($block));
        self::assertStringContainsString('Files: 60', $block);
    }

    private function titled(User $owner, string $title, ?int $projectId): Chat
    {
        $chat = new Chat();
        $chat->setUserId((int) $owner->getId());
        $chat->setTitle('' === $title ? null : $title);
        $chat->setProjectId($projectId);
        $this->em->persist($chat);
        $this->em->flush();

        return $chat;
    }

    private function group(?int $projectId, ?int $fileId, string $name): void
    {
        $row = $this->em->getRepository(ProjectFile::class)->findOneBy(['projectId' => $projectId, 'fileId' => $fileId]);
        self::assertInstanceOf(ProjectFile::class, $row);
        $row->placeByPerson($name);
    }
}
