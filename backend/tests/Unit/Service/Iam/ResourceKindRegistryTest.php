<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Iam;

use App\Repository\AgentRepository;
use App\Repository\ChatRepository;
use App\Repository\FileRepository;
use App\Repository\ModerationBlockRepository;
use App\Repository\PromptRepository;
use App\Repository\WidgetRepository;
use App\Service\Chat\Shared\WritableChats;
use App\Service\File\KnowledgeFolderLabels;
use App\Service\Iam\ConversationFeedbackCleanup;
use App\Service\Iam\Exception\UnknownResourceKindException;
use App\Service\Iam\Permission;
use App\Service\Iam\ResourceKind\ConversationKind;
use App\Service\Iam\ResourceKind\KnowledgeFolderKind;
use App\Service\Iam\ResourceKind\ResourceKindRegistry;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class ResourceKindRegistryTest extends TestCase
{
    public function testKnowledgeFolderParsesOwnerPrefix(): void
    {
        $files = $this->createMock(FileRepository::class);
        $files->expects(self::once())
            ->method('existsForUserAndGroupKey')
            ->with(7, 'TASKPROMPT:sales')
            ->willReturn(true);

        $kind = new KnowledgeFolderKind($files, $this->folderLabels());

        self::assertSame('knowledge_folder', $kind->key());
        self::assertSame(7, $kind->ownerId('7:TASKPROMPT:sales'));
        self::assertNull($kind->ownerId('not-an-id'));
        self::assertSame(
            [Permission::Read, Permission::Use, Permission::Edit, Permission::Manage],
            $kind->supportedPermissions(),
        );
    }

    public function testTheFolderOfAProjectIsNoKnowledgeFolder(): void
    {
        $files = $this->createStub(FileRepository::class);
        $files->method('existsForUserAndGroupKey')->willReturn(true);
        $project = 'project:0b7e2c1a-5d3f-4a6b-8c9d-1e2f3a4b5c6d';
        $files->method('getGroupCountsByUser')->willReturn([$project => 3, 'project:notes' => 1]);
        $kind = new KnowledgeFolderKind($files, $this->folderLabels());

        self::assertNull($kind->ownerId('7:'.$project));
        self::assertSame(7, $kind->ownerId('7:project:notes'), 'An ordinary folder may be called that.');
        self::assertSame(['7:project:notes'], array_map(static fn ($card) => $card->id, iterator_to_array($kind->listOwnedBy(7), false)));
    }

    public function testAKnowledgeFolderCardCarriesTheOwnersLabelNextToTheKey(): void
    {
        $files = $this->createStub(FileRepository::class);
        $files->method('getGroupCountsByUser')->willReturn(['TASKPROMPT:w_3f9a1c2b7d4e5f' => 2, 'Contracts' => 1]);
        $widgets = $this->createStub(WidgetRepository::class);
        $widgets->method('findNamesByTaskPromptTopics')->willReturn(['w_3f9a1c2b7d4e5f' => 'Support widget']);
        $kind = new KnowledgeFolderKind($files, $this->folderLabels($widgets));

        $card = $kind->describe('7:TASKPROMPT:w_3f9a1c2b7d4e5f');
        $owned = iterator_to_array($kind->listOwnedBy(7), false);

        self::assertSame('TASKPROMPT:w_3f9a1c2b7d4e5f', $card->name);
        self::assertSame(['fileCount' => 2, 'ownerId' => 7, 'label' => 'Support widget'], $card->meta);
        self::assertSame(['Support widget', 'Contracts'], array_map(static fn ($c) => $c->meta['label'], $owned));
    }

    public function testConversationSupportsReadAndUse(): void
    {
        $kind = new ConversationKind(
            $this->createStub(ChatRepository::class),
            $this->createStub(ConversationFeedbackCleanup::class),
            new NullLogger(),
            $this->createStub(ModerationBlockRepository::class),
            $this->createStub(WritableChats::class),
        );

        self::assertSame('conversation', $kind->key());
        self::assertSame([Permission::Read, Permission::Use], $kind->supportedPermissions());
    }

    public function testUnknownKindNamesTheKey(): void
    {
        $registry = new ResourceKindRegistry([]);

        $this->expectException(UnknownResourceKindException::class);
        $this->expectExceptionMessage('widget');
        $registry->get('widget');
    }

    private function folderLabels(?WidgetRepository $widgets = null): KnowledgeFolderLabels
    {
        return new KnowledgeFolderLabels(
            $this->createStub(AgentRepository::class),
            $widgets ?? $this->createStub(WidgetRepository::class),
            $this->createStub(PromptRepository::class),
        );
    }
}
