<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Stream;

use App\Entity\Chat;
use App\Entity\Project;
use App\Entity\User;
use App\Entity\WidgetSession;
use App\Repository\MessageRepository;
use App\Repository\ProjectFileRepository;
use App\Repository\ProjectRepository;
use App\Repository\ShareRepository;
use App\Service\Chat\GuestSessionService;
use App\Service\Chat\Loop\ChatRunMessageAnswer;
use App\Service\Chat\Stream\StreamAttachmentGate;
use App\Service\Chat\Stream\StreamCaller;
use App\Service\Chat\Stream\StreamGuestTrial;
use App\Service\Chat\Stream\StreamMessageMeta;
use App\Service\Chat\Stream\StreamTurnOptions;
use App\Service\Chat\Stream\StreamTurnPreparer;
use App\Service\Chat\Stream\StreamTurnRequest;
use App\Service\Chat\Stream\StreamTurnState;
use App\Service\Chat\Stream\StreamUserInput;
use App\Service\Infrastructure\PerfTimer;
use App\Service\Message\MessageForwardingService;
use App\Service\Project\File\ProjectFileIntake;
use App\Service\Project\ProjectChatScope;
use App\Service\Project\ProjectOverview;
use App\Service\Project\ProjectsAccess;
use App\Service\Project\ProjectsConfig;
use App\Service\Project\Sharing\ProjectChatReaders;
use App\Service\Project\Sharing\ProjectFileSight;
use App\Service\Project\Sharing\ProjectMembers;
use App\Tests\Support\ChatOfOnePerson;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * The knowledge-base folder picked in the chat composer (`ragGroupKey`,
 * PR #1036) scopes the turn's retrieval.
 *
 * The contract pinned here:
 *   - A non-empty key from a normal (non-widget) chat is forwarded into
 *     `processingOptions['rag_group_key']`.
 *   - Widget mode must NEVER honour a caller-supplied key — an embedded
 *     widget is locked to its own folder (`WIDGET:<id>`), with or without
 *     a key in the request, and cannot widen or redirect retrieval.
 *   - An empty/null key from a normal chat is a no-op.
 */
final class StreamRagGroupKeyTest extends TestCase
{
    public function testForwardsKeyForNormalChat(): void
    {
        $options = $this->processingOptions(false, 'kb-research');

        $this->assertSame('kb-research', $options['rag_group_key']);
        $this->assertTrue($options['defer_memory_extraction'], 'the other options must be preserved');
    }

    public function testWidgetModeCannotOverrideRagGroup(): void
    {
        $options = $this->processingOptions(true, 'kb-research');

        $this->assertSame('WIDGET:wdg_stream', $options['rag_group_key']);
        $this->assertTrue($options['is_widget_mode']);
    }

    public function testAWidgetSearchesItsOwnFolderWithoutAKeyInTheRequest(): void
    {
        foreach ([null, ''] as $requested) {
            $options = $this->processingOptions(true, $requested);

            self::assertSame('WIDGET:wdg_stream', $options['rag_group_key'], 'The same folder as on the widget\'s message route.');
        }
    }

    public function testEmptyKeyIsNoOp(): void
    {
        $this->assertArrayNotHasKey('rag_group_key', $this->processingOptions(false, ''));
        $this->assertArrayNotHasKey('rag_group_key', $this->processingOptions(false, null));
    }

    public function testProjectFolderIsPinnedAgainstTheRequestParameter(): void
    {
        $project = new Project(0, 'Kitchen', 'u-1', 'project:u-1');
        $chat = (new Chat())->setUserId(0)->setProjectId(5);
        $options = $this->processingOptions(false, 'someone-elses-folder', $chat, true, $project);

        self::assertSame('project:u-1', $options['rag_group_key']);
        self::assertSame('[overview]', $options['project_overview'], 'a project without instructions still tells the turn what it is');
        self::assertNull($options['project_instructions']);
    }

    public function testProjectChatWithFlagOffKeepsThePlainBehaviour(): void
    {
        $project = new Project(0, 'Kitchen', 'u-1', 'project:u-1');
        $chat = (new Chat())->setUserId(0)->setProjectId(5);
        $options = $this->processingOptions(false, null, $chat, false, $project);

        self::assertArrayNotHasKey('rag_group_key', $options);
        self::assertArrayNotHasKey('project_instructions', $options);
        self::assertArrayNotHasKey('project_overview', $options);
    }

    /**
     * @return array<string, mixed>
     */
    private function processingOptions(bool $widget, ?string $ragGroupKey, ?Chat $chat = null, bool $projectsOn = false, ?Project $project = null): array
    {
        $caller = new StreamCaller(new User(), 'en', widgetSession: $widget ? (new WidgetSession())->setWidgetId('wdg_stream') : null);
        $turn = new StreamTurnRequest(
            caller: $caller,
            chatId: '7',
            trackId: '4242',
            input: new StreamUserInput('Hello'),
            options: new StreamTurnOptions(ragGroupKey: $ragGroupKey),
        );

        $config = $this->createStub(ProjectsConfig::class);
        $config->method('isEnabled')->willReturn($projectsOn);
        $config->method('instructionsMaxChars')->willReturn(4000);
        $repo = $this->createStub(ProjectRepository::class);
        $repo->method('findById')->willReturn($project);
        $access = $this->createStub(ProjectsAccess::class);
        $access->method('allowsOwner')->willReturn($projectsOn);

        $overview = $this->createStub(ProjectOverview::class);
        $overview->method('block')->willReturn('[overview]');

        $members = $this->createStub(ProjectMembers::class);
        $members->method('has')->willReturnCallback(static fn (Project $in, int $userId): bool => $userId === $in->getUserId());
        $preparer = new StreamTurnPreparer(
            $this->createStub(EntityManagerInterface::class),
            $this->createStub(MessageForwardingService::class),
            new StreamMessageMeta(new NullLogger()),
            new NullLogger(),
            new ProjectChatScope($config, $repo, $access, $overview, $this->createStub(\App\Repository\ProjectBriefRepository::class), $this->createStub(\App\Service\Project\Board\ProjectBoardContext::class), $this->createStub(\App\Service\Project\Board\ProjectNotesContext::class), ChatOfOnePerson::shared(), new ProjectChatReaders($repo, $access, $members, $this->createStub(ProjectFileSight::class), $this->createStub(ProjectFileRepository::class), $this->createStub(ShareRepository::class))),
            new StreamAttachmentGate($this->createStub(MessageRepository::class)),
            $this->createStub(ProjectFileIntake::class),
            $this->createStub(ChatRunMessageAnswer::class),
            new StreamGuestTrial($this->createStub(GuestSessionService::class)),
            ChatOfOnePerson::turns(),
        );

        $state = new StreamTurnState($turn, new PerfTimer(), ['id' => null, 'name' => null, 'provider' => null]);
        $state->chat = $chat;

        return $preparer->processingOptions($turn, $state);
    }
}
