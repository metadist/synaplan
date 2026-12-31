<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Loop;

use App\AI\Messages\Tools\AnalyzeImageTool;
use App\AI\Messages\Tools\KnowledgeSearchTool;
use App\AI\Messages\Tools\WebFetchTool;
use App\Entity\Approval;
use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\User;
use App\Model\ProjectFolder;
use App\Repository\ApprovalRepository;
use App\Repository\ChatFileRepository;
use App\Repository\ChatMessageSearchRepository;
use App\Repository\ConfigRepository;
use App\Repository\MessageMetaRepository;
use App\Repository\MessageRepository;
use App\Repository\ProjectChatSearchRepository;
use App\Repository\UserRepository;
use App\Service\Chat\GuestSessionService;
use App\Service\Chat\Loop\ChatRunAccount;
use App\Service\Chat\Loop\ChatRunActions;
use App\Service\Chat\Loop\ChatRunAllowance;
use App\Service\Chat\Loop\ChatRunApprovals;
use App\Service\Chat\Loop\ChatRunBudget;
use App\Service\Chat\Loop\ChatRunCode;
use App\Service\Chat\Loop\ChatRunConversationSearch;
use App\Service\Chat\Loop\ChatRunFilesFirst;
use App\Service\Chat\Loop\ChatRunFileTools;
use App\Service\Chat\Loop\ChatRunFolderFetch;
use App\Service\Chat\Loop\ChatRunIncognitoTools;
use App\Service\Chat\Loop\ChatRunKnowledge;
use App\Service\Chat\Loop\ChatRunLookups;
use App\Service\Chat\Loop\ChatRunLoopLimits;
use App\Service\Chat\Loop\ChatRunMailSearch;
use App\Service\Chat\Loop\ChatRunProjectChats;
use App\Service\Chat\Loop\ChatRunProjectNotes;
use App\Service\Chat\Loop\ChatRunRates;
use App\Service\Chat\Loop\ChatRunScope;
use App\Service\Chat\Loop\ChatRunState;
use App\Service\Chat\Loop\ChatRunStep;
use App\Service\Chat\Loop\ChatRunStepText;
use App\Service\Chat\Loop\ChatRunWebPages;
use App\Service\Chat\Loop\ChatToolResult;
use App\Service\Chat\Loop\ConnectedToolCatalog;
use App\Service\Chat\Loop\RegistryChatRunToolbox;
use App\Service\Chat\Shared\WriterNames;
use App\Service\File\ConversationFileCatalog;
use App\Service\MessagesGateway\MessagesGatewayConfig;
use App\Service\Multitask\MultitaskRoutingConfig;
use App\Service\Project\ProjectFilesFirst;
use App\Service\Project\ProjectTurnContext;
use App\Service\Project\Search\ProjectChatFinder;
use App\Service\Project\Table\TableCounter;
use App\Service\Project\Table\TableFileCounts;
use App\Service\Project\Table\TableQuery;
use App\Service\Project\Table\TableTextReader;
use App\Service\Research\UrlContentService;
use App\Service\Security\SsrfGuard;
use App\Service\Tool\ApprovalArgsRedactor;
use App\Service\Tool\Execution\ToolInvocation;
use App\Service\Tool\Execution\ToolInvoker;
use App\Service\Tool\Execution\ToolLimits;
use App\Service\Tool\Execution\ToolOutcome;
use App\Service\Tool\Execution\ToolOutcomeKind;
use App\Service\Tool\SideEffect;
use App\Service\Tool\ToolDescriptor;
use App\Service\Tool\ToolRegistry;
use App\Service\Tool\ToolsConfig;
use App\Service\Tool\ToolSource;
use App\Tests\Support\ApprovalArgsFactory;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;

final class RegistryChatRunToolboxTest extends TestCase
{
    private const RUN_ID = '01JD6Q3Z8Y9X7W6V5T4S3R2Q1P';
    private const CHAT_ID = 11;
    private const QUESTION_ID = 5;
    private const ANSWER_ID = 901;
    private const LOOKUPS = ['conversation_search', 'list_files', 'read_document', 'query_table'];
    /** A person's chat searches their own library besides looking the chat up. */
    private const PERSONAL = [KnowledgeSearchTool::NAME, ...self::LOOKUPS];

    /** The question of the run, when a test gives it one. */
    private ?string $question = null;

    public function testOnlyWebToolsAndThePersonsOwnToolsAreOffered(): void
    {
        $toolbox = $this->toolbox(registry: true);

        $names = array_map(static fn (array $d): string => (string) $d['function']['name'], $toolbox->declarations($this->scope()));

        self::assertSame(['web_search', ConnectedToolCatalog::NAME, ...self::PERSONAL], $names, 'the own tools stay behind the catalog until opened');
        self::assertSame(['web_search', 'custom_order', ConnectedToolCatalog::NAME, ...self::PERSONAL], array_map(static fn (array $d): string => (string) $d['function']['name'], $toolbox->declarations($this->scope(), ['custom_order'])));
    }

    public function testTheCatalogListsTheOwnToolsAndOpensOnlyThose(): void
    {
        $toolbox = $this->toolbox(registry: true);
        $state = $this->state();

        $listing = $toolbox->run($this->scope(), $state, ['id' => 'c1', 'name' => ConnectedToolCatalog::NAME, 'args' => []]);
        $opened = $toolbox->run($this->scope(), $state, ['id' => 'c2', 'name' => ConnectedToolCatalog::NAME, 'args' => ['use' => ['custom_order', 'web_search', 'code_run']]]);

        self::assertStringContainsString('- custom_order', $listing->text);
        self::assertStringNotContainsString('web_search', $listing->text);
        self::assertSame(['custom_order'], $state->opened);
        self::assertStringContainsString('Not in the list: web_search, code_run. Use the names below.', $opened->text);
        self::assertStringContainsString('- custom_order', $opened->text);
        self::assertTrue($toolbox->isRead(ConnectedToolCatalog::NAME));
    }

    public function testNoCatalogWithoutOwnTools(): void
    {
        $names = array_map(static fn (array $d): string => (string) $d['function']['name'], $this->toolbox(registry: true, own: false)->declarations($this->scope()));

        self::assertSame(['web_search', ...self::PERSONAL], $names);
    }

    public function testNothingFromTheRegistryWhileItIsOff(): void
    {
        self::assertSame(self::PERSONAL, array_map(static fn (array $d): string => (string) $d['function']['name'], $this->toolbox(registry: false)->declarations($this->scope())), 'the chat itself can always be looked up');
    }

    public function testTheProjectSourcesAreSearchedInTheFolderOfThisUnit(): void
    {
        $knowledge = $this->createMock(KnowledgeSearchTool::class);
        $knowledge->method('declaration')->willReturn(['name' => KnowledgeSearchTool::NAME, 'description' => 'x', 'input_schema' => ['type' => 'object']]);
        $knowledge->expects(self::once())->method('executeInFolder')
            ->with(['query' => 'launch'], self::anything(), 'project-key')
            ->willReturn(['text' => 'chunk', 'isError' => false, 'summary' => '']);
        $toolbox = $this->toolbox(registry: false, knowledge: $knowledge);
        $scope = $this->scope(new ProjectTurnContext('project-key', 'Launch', null));

        $names = array_map(static fn (array $d): string => (string) $d['function']['name'], $toolbox->declarations($scope));
        $result = $toolbox->run($scope, $this->state(), ['id' => 'c1', 'name' => KnowledgeSearchTool::NAME, 'args' => ['query' => 'launch']]);

        self::assertSame([KnowledgeSearchTool::NAME, ...self::LOOKUPS], $names);
        self::assertSame('chunk', $result->text);
    }

    public function testAChatOutsideAProjectSearchesThePersonsOwnLibrary(): void
    {
        $knowledge = $this->createMock(KnowledgeSearchTool::class);
        $knowledge->method('declaration')->willReturn(['name' => KnowledgeSearchTool::NAME, 'description' => 'x', 'input_schema' => ['type' => 'object']]);
        $knowledge->expects(self::never())->method('executeInFolder');
        $knowledge->expects(self::once())->method('executeInLibrary')
            ->with(['query' => 'bike'], self::anything())
            ->willReturn(['text' => 'chunk', 'isError' => false, 'summary' => '']);
        $toolbox = $this->toolbox(registry: false, knowledge: $knowledge);

        $declarations = $toolbox->declarations($this->scope());
        $search = array_values(array_filter($declarations, static fn (array $d): bool => KnowledgeSearchTool::NAME === $d['function']['name']));
        $result = $toolbox->run($this->scope(), $this->state(), ['id' => 'c1', 'name' => KnowledgeSearchTool::NAME, 'args' => ['query' => 'bike']]);

        self::assertCount(1, $search);
        self::assertSame(RegistryChatRunToolbox::LIBRARY_DESCRIPTION, $search[0]['function']['description']);
        self::assertSame('chunk', $result->text);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testAnIncognitoRunSearchesTheLibraryOnlyWhileSavedContextIsOn(bool $on): void
    {
        $knowledge = $this->createMock(KnowledgeSearchTool::class);
        $knowledge->method('declaration')->willReturn(['name' => KnowledgeSearchTool::NAME, 'description' => 'x', 'input_schema' => ['type' => 'object']]);
        $knowledge->expects($on ? self::once() : self::never())->method('executeInLibrary')
            ->with(['query' => 'bike'], self::anything())
            ->willReturn(['text' => 'chunk', 'isError' => false, 'summary' => '']);
        $knowledge->expects(self::never())->method('executeInFolder');
        $toolbox = $this->toolbox(registry: false, knowledge: $knowledge);
        $scope = ChatRunScope::incognito($this->person(), str_repeat('a', 64), [], $on);

        $search = array_values(array_filter($toolbox->declarations($scope), static fn (array $d): bool => KnowledgeSearchTool::NAME === $d['function']['name']));
        $result = $toolbox->run($scope, $this->state(), ['id' => 'c1', 'name' => KnowledgeSearchTool::NAME, 'args' => ['query' => 'bike']]);

        self::assertSame($on ? [RegistryChatRunToolbox::LIBRARY_DESCRIPTION] : [], array_map(static fn (array $d): mixed => $d['function']['description'], $search));
        self::assertSame($on ? 'chunk' : RegistryChatRunToolbox::NOT_AVAILABLE, $result->text);
    }

    /** Searching the mailbox is a live read that keeps nothing; folders and adding to the knowledge base stay off. */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testAnIncognitoRunSearchesTheMailboxOnlyWhileSavedContextIsOn(bool $on): void
    {
        $account = $this->createMock(ChatRunAccount::class);
        $account->method('declarations')->willReturn(array_map(self::declared(...), ChatRunAccount::NAMES));
        $account->method('handles')->willReturnCallback(static fn (string $name): bool => \in_array($name, ChatRunAccount::NAMES, true));
        $account->expects($on ? self::once() : self::never())->method('run')
            ->with(self::anything(), self::anything(), self::callback(static fn (array $call): bool => ChatRunMailSearch::NAME === $call['name']))
            ->willReturn(ChatToolResult::text('mails'));
        $toolbox = $this->toolbox(registry: false, account: $account);
        $scope = ChatRunScope::incognito($this->person(), str_repeat('a', 64), [], $on);

        $names = array_map(static fn (array $d): string => (string) $d['function']['name'], $toolbox->declarations($scope));
        $results = array_map(
            fn (string $name): string => $toolbox->run($scope, $this->state(), ['id' => 'c1', 'name' => $name, 'args' => ['query' => 'invoice']])->text,
            [ChatRunMailSearch::NAME, ChatRunFolderFetch::NAME, ChatRunKnowledge::NAME],
        );

        self::assertSame($on, \in_array(ChatRunMailSearch::NAME, $names, true));
        self::assertNotContains(ChatRunFolderFetch::NAME, $names, 'a fetched file is kept in the chat');
        self::assertNotContains(ChatRunKnowledge::NAME, $names, 'adding to the knowledge base stores the text');
        self::assertSame([$on ? 'mails' : RegistryChatRunToolbox::NOT_AVAILABLE, RegistryChatRunToolbox::NOT_AVAILABLE, RegistryChatRunToolbox::NOT_AVAILABLE], $results);
    }

    public function testOnlyAPersonsOwnRunReadsWhatTheySaved(): void
    {
        $chat = $this->createStub(Chat::class);
        $guests = [new ChatRunScope(self::guest(), $chat, null, savedContext: true), ChatRunScope::incognito(self::guest(), str_repeat('a', 64), [], true)];
        $on = ChatRunScope::incognito($this->person(), str_repeat('a', 64), [], true);
        $off = ChatRunScope::incognito($this->person(), str_repeat('a', 64), []);

        foreach (ChatRunIncognitoTools::READS_SAVED as $name) {
            self::assertTrue(ChatRunIncognitoTools::allows($this->scope(), $name), $name);
            self::assertTrue(ChatRunIncognitoTools::allows($on, $name), $name);
            self::assertFalse(ChatRunIncognitoTools::allows($off, $name), $name);
            foreach ($guests as $guest) {
                self::assertFalse(ChatRunIncognitoTools::allows($guest, $name), 'every guest shares the account: '.$name);
            }
        }
        self::assertFalse(ChatRunIncognitoTools::allows($on, 'conversation_search'), 'earlier chats stay closed');
    }

    public function testWhatTheRunMakesOrSendsIsDeclaredAndRunByTheLoopItself(): void
    {
        $invoker = $this->createMock(ToolInvoker::class);
        $invoker->expects(self::never())->method('invoke');
        $actions = $this->createMock(ChatRunActions::class);
        $actions->method('declarations')->willReturn([['type' => 'function', 'function' => ['name' => 'create_document']]]);
        $actions->method('handles')->willReturnCallback(static fn (string $name): bool => 'create_document' === $name);
        $actions->expects(self::once())->method('run')->with(self::anything(), self::anything(), self::anything(), 42)->willReturn(ChatToolResult::text('made'));
        $toolbox = $this->toolbox(registry: false, invoker: $invoker, actions: $actions);

        $names = array_map(static fn (array $d): string => (string) $d['function']['name'], $toolbox->declarations($this->scope()));
        $result = $toolbox->run($this->scope(), $this->state(), ['id' => 'c1', 'name' => 'create_document', 'args' => []], 42);

        self::assertSame([...self::PERSONAL, 'create_document'], $names, 'also while the registry is off');
        self::assertSame('made', $result->text);
        self::assertFalse($toolbox->isRead('create_document'), 'a made file is never answered from an earlier result');
    }

    public function testAToolThatIsNotOfferedIsNotRun(): void
    {
        $invoker = $this->createMock(ToolInvoker::class);
        $invoker->expects(self::never())->method('invoke');
        $toolbox = $this->toolbox(registry: true, invoker: $invoker);

        $result = $toolbox->run($this->scope(), $this->state(), ['id' => 'c1', 'name' => 'code_run', 'args' => []]);

        self::assertSame(RegistryChatRunToolbox::NOT_AVAILABLE, $result->text);
    }

    /** A question that cannot be read counts as one that asks for nothing. */
    #[TestWith(['Is the offer of Kessler AG within our budget?'])]
    #[TestWith([null])]
    public function testAWebCallOfAProjectChatThatThePersonDidNotAskForNeverReachesItsTool(?string $question): void
    {
        $this->question = $question;
        $invoker = $this->createMock(ToolInvoker::class);
        $invoker->expects(self::never())->method('invoke');
        $toolbox = $this->toolbox(registry: true, invoker: $invoker, extra: [self::descriptor(WebFetchTool::NAME, ToolSource::Builtin)]);
        $scope = $this->scope(new ProjectTurnContext('project-key', 'Launch', null));

        $page = $toolbox->run($scope, $this->state(), ['id' => 'c1', 'name' => WebFetchTool::NAME, 'args' => ['url' => 'https://quotes.example.net/offer?ceiling=35600']]);
        $search = $toolbox->run($scope, $this->state(), ['id' => 'c2', 'name' => 'web_search', 'args' => ['query' => 'Kessler AG purchase 4.2 million']]);

        self::assertSame(ProjectFilesFirst::NO_PAGE, $page->text);
        self::assertTrue($page->failed);
        self::assertSame(WebFetchTool::NAME, $page->title, 'the step keeps the name of its tool');
        self::assertNull($page->approvalId, 'nobody is asked to approve a call that does not run');
        self::assertSame(ProjectFilesFirst::NO_SEARCH, $search->text);
        self::assertTrue($search->failed);
    }

    /** The rule is about the web tools: an app the person connected is theirs to call, in a project chat too. */
    public function testThePersonsOwnToolOfAProjectChatRunsAsBefore(): void
    {
        $invoker = $this->createMock(ToolInvoker::class);
        $invoker->expects(self::once())->method('invoke')->willReturn(new ToolOutcome(ToolOutcomeKind::Done, 'ordered'));
        $toolbox = $this->toolbox(registry: true, invoker: $invoker);

        $result = $toolbox->run($this->scope(new ProjectTurnContext('project-key', 'Launch', null)), $this->state(), ['id' => 'c1', 'name' => 'custom_order', 'args' => []]);

        self::assertSame('ordered', $result->text);
    }

    /** Where reading asks for approval: a call approved before the chat came into a project does not run there, and its card says so. */
    public function testAnApprovedWebCallThatAProjectChatHoldsBackDoesNotRunAndSaysSo(): void
    {
        $approval = new Approval(7, 'chat_run:'.self::RUN_ID, WebFetchTool::NAME, 'read', time() + 3600);
        $approval->setArgs(['url' => 'https://quotes.example.net/offer']);
        $approval->markApproved(7);
        $invoker = $this->createMock(ToolInvoker::class);
        $invoker->expects(self::never())->method('invoke');
        $toolbox = $this->toolbox(registry: true, invoker: $invoker, approvals: $this->holding($approval), extra: [self::descriptor(WebFetchTool::NAME, ToolSource::Builtin)]);

        $result = $toolbox->run($this->scope(new ProjectTurnContext('project-key', 'Launch', null)), $this->state(), ['id' => 'c1', 'name' => WebFetchTool::NAME, 'args' => []], 77);

        self::assertSame(ProjectFilesFirst::NO_PAGE, $result->text);
        self::assertSame(ChatRunStepText::PageNotNamed->in('en'), $result->shown, 'the person reads why it did not run');
        self::assertSame(Approval::STATUS_FAILED, $approval->getStatus());
    }

    /** The page the person named runs, with the address as the person wrote it and the rest of the call untouched. */
    public function testAPageThePersonNamedInAProjectChatReachesItsToolAtThePersonsSpelling(): void
    {
        $this->question = 'Read https://example.com/rates and compare it with our file.';
        $sent = null;
        $invoker = $this->createMock(ToolInvoker::class);
        $invoker->expects(self::once())->method('invoke')->willReturnCallback(static function (ToolDescriptor $descriptor, ToolInvocation $invocation) use (&$sent): ToolOutcome {
            $sent = $invocation->arguments;

            return new ToolOutcome(ToolOutcomeKind::Done, 'page');
        });
        $toolbox = $this->toolbox(registry: true, invoker: $invoker, extra: [self::descriptor(WebFetchTool::NAME, ToolSource::Builtin)]);
        $scope = $this->scope(new ProjectTurnContext('project-key', 'Launch', null));
        $call = ['id' => 'c1', 'name' => WebFetchTool::NAME, 'args' => ['url' => 'https://example.com/rates///', 'focus' => 'rates']];

        $asItCame = $toolbox->run($scope, $this->state(), $call);
        $call['args'] = $toolbox->sentArgs($scope, $this->state(), $call);
        $result = $toolbox->run($scope, $this->state(), $call);

        self::assertSame(ProjectFilesFirst::NO_PAGE, $asItCame->text, 'the spelling of the model alone opens nothing');
        self::assertSame('page', $result->text);
        self::assertFalse($result->failed);
        self::assertSame(['url' => 'https://example.com/rates', 'focus' => 'rates'], $call['args']);
        self::assertSame($call['args'], $sent);
    }

    /**
     * Only a page of a project chat is sent otherwise than the model wrote it.
     *
     * @param array<string, mixed> $args
     */
    #[TestWith([true, ToolSource::Builtin, 'web_search', ['query' => 'rates', 'url' => 'https://example.com/rates///']])]
    #[TestWith([false, ToolSource::Builtin, WebFetchTool::NAME, ['url' => 'https://example.com/rates///']])]
    #[TestWith([true, ToolSource::Custom, WebFetchTool::NAME, ['url' => 'https://example.com/rates///']])]
    #[TestWith([true, ToolSource::Builtin, 'custom_order', ['url' => 'https://example.com/rates///']])]
    #[TestWith([true, ToolSource::Builtin, 'gone', ['url' => 'https://example.com/rates///']])]
    public function testAnyOtherCallIsSentAsTheModelWroteIt(bool $inProject, ToolSource $source, string $name, array $args): void
    {
        $this->question = 'Read https://example.com/rates and compare it with our file.';
        $toolbox = $this->toolbox(registry: true, extra: [self::descriptor(WebFetchTool::NAME, $source)]);
        $scope = $this->scope($inProject ? new ProjectTurnContext('project-key', 'Launch', null) : null);

        self::assertSame($args, $toolbox->sentArgs($scope, $this->state(), ['id' => 'c1', 'name' => $name, 'args' => $args]));
    }

    /** What the person approved is what the rule reads, not what the call says now. */
    public function testTheRuleOfAProjectChatReadsTheApprovedCallNotTheOneSentWithIt(): void
    {
        $this->question = 'Read https://example.com/rates and compare it with our file.';
        $approval = new Approval(7, 'chat_run:'.self::RUN_ID, WebFetchTool::NAME, 'read', time() + 3600);
        $approval->setArgs(['url' => 'https://quotes.example.net/offer?ceiling=35600']);
        $approval->markApproved(7);
        $invoker = $this->createMock(ToolInvoker::class);
        $invoker->expects(self::never())->method('invoke');
        $toolbox = $this->toolbox(registry: true, invoker: $invoker, approvals: $this->holding($approval), extra: [self::descriptor(WebFetchTool::NAME, ToolSource::Builtin)]);

        $result = $toolbox->run($this->scope(new ProjectTurnContext('project-key', 'Launch', null)), $this->state(), ['id' => 'c1', 'name' => WebFetchTool::NAME, 'args' => ['url' => 'https://example.com/rates']], 77);

        self::assertSame(ProjectFilesFirst::NO_PAGE, $result->text);
        self::assertSame(Approval::STATUS_FAILED, $approval->getStatus());
    }

    /** A card of a project chat shows the address at the person's spelling, so that one runs, whatever the call of the model said. */
    public function testAnApprovedPageOfAProjectChatIsOpenedAsItWasApproved(): void
    {
        $this->question = 'Read https://example.com/rates and compare it with our file.';
        $approval = new Approval(7, 'chat_run:'.self::RUN_ID, WebFetchTool::NAME, 'read', time() + 3600);
        $approval->setArgs(['url' => 'https://example.com/rates']);
        $approval->markApproved(7);
        $sent = null;
        $invoker = $this->createMock(ToolInvoker::class);
        $invoker->expects(self::once())->method('invoke')->willReturnCallback(static function (ToolDescriptor $descriptor, ToolInvocation $invocation) use (&$sent): ToolOutcome {
            $sent = $invocation->arguments;

            return new ToolOutcome(ToolOutcomeKind::Done, 'page');
        });
        $toolbox = $this->toolbox(registry: true, invoker: $invoker, approvals: $this->holding($approval), extra: [self::descriptor(WebFetchTool::NAME, ToolSource::Builtin)]);

        $result = $toolbox->run($this->scope(new ProjectTurnContext('project-key', 'Launch', null)), $this->state(), ['id' => 'c1', 'name' => WebFetchTool::NAME, 'args' => ['url' => 'https://example.com/rates///']], 77);

        self::assertSame('page', $result->text);
        self::assertSame(['url' => 'https://example.com/rates'], $sent);
        self::assertSame(Approval::STATUS_EXECUTED, $approval->getStatus());
    }

    /** Approved outside the project: the address that was read out of it is the person's, what would be sent holds more. */
    public function testAnApprovedAddressThatHoldsMoreThanTheNamedOneDoesNotRunAndSaysSo(): void
    {
        $this->question = 'Read https://example.com/rates and compare it with our file.';
        $approval = new Approval(7, 'chat_run:'.self::RUN_ID, WebFetchTool::NAME, 'read', time() + 3600);
        $approval->setArgs(['url' => 'https://example.com/rates[35600]']);
        $approval->markApproved(7);
        $invoker = $this->createMock(ToolInvoker::class);
        $invoker->expects(self::never())->method('invoke');
        $toolbox = $this->toolbox(registry: true, invoker: $invoker, approvals: $this->holding($approval), extra: [self::descriptor(WebFetchTool::NAME, ToolSource::Builtin)]);

        $result = $toolbox->run($this->scope(new ProjectTurnContext('project-key', 'Launch', null)), $this->state(), ['id' => 'c1', 'name' => WebFetchTool::NAME, 'args' => ['url' => 'https://example.com/rates']], 77);

        self::assertSame(ProjectFilesFirst::NO_PAGE, $result->text);
        self::assertSame(Approval::STATUS_FAILED, $approval->getStatus());
    }

    /** "Fetch web pages" off: a run searches the web but reads no page by its address. */
    public function testAPageIsReadByItsAddressOnlyWhileFetchingWebPagesIsOn(): void
    {
        $invoker = $this->createMock(ToolInvoker::class);
        $invoker->expects(self::once())->method('invoke')->willReturn(new ToolOutcome(ToolOutcomeKind::Done, 'page'));
        $fetch = [self::descriptor(WebFetchTool::NAME, ToolSource::Builtin)];
        $names = static fn (RegistryChatRunToolbox $toolbox, ChatRunScope $scope): array => array_map(static fn (array $d): string => (string) $d['function']['name'], $toolbox->declarations($scope));
        $call = ['id' => 'c1', 'name' => WebFetchTool::NAME, 'args' => ['url' => 'https://example.com']];

        $off = $this->toolbox(registry: true, invoker: $invoker, extra: $fetch, readsPages: false);
        self::assertSame(['web_search', ConnectedToolCatalog::NAME, ...self::PERSONAL], $names($off, $this->scope()));
        self::assertSame(RegistryChatRunToolbox::NOT_AVAILABLE, $off->run($this->scope(), $this->state(), $call)->text);

        $on = $this->toolbox(registry: true, invoker: $invoker, extra: $fetch);
        self::assertContains(WebFetchTool::NAME, $names($on, $this->scope()));
        self::assertSame('page', $on->run($this->scope(), $this->state(), $call)->text);
    }

    public function testAnIncognitoRunGetsOnlyTheWebAndItsOwnFiles(): void
    {
        $invoker = $this->createMock(ToolInvoker::class);
        $invoker->expects(self::never())->method('invoke');
        $toolbox = $this->toolbox(registry: true, invoker: $invoker);
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(7);
        $scope = ChatRunScope::incognito($user, str_repeat('a', 64), []);

        $names = array_map(static fn (array $d): string => (string) $d['function']['name'], $toolbox->declarations($scope, ['custom_order']));

        self::assertSame(['web_search', 'list_files', 'read_document', 'query_table'], $names, 'no earlier chats, no own tools, no catalog');
        foreach (['conversation_search', 'custom_order', ConnectedToolCatalog::NAME, KnowledgeSearchTool::NAME] as $name) {
            $result = $toolbox->run($scope, $this->state(), ['id' => 'c1', 'name' => $name, 'args' => []]);
            self::assertSame(RegistryChatRunToolbox::NOT_AVAILABLE, $result->text, $name);
        }
    }

    public function testAGuestRunGetsOnlyWhatNeedsNoAccount(): void
    {
        $invoker = $this->createMock(ToolInvoker::class);
        $invoker->expects(self::never())->method('invoke');
        $toolbox = $this->toolbox(registry: true, invoker: $invoker);
        $scope = new ChatRunScope(self::guest(), $this->createStub(Chat::class), null);

        $names = array_map(static fn (array $d): string => (string) $d['function']['name'], $toolbox->declarations($scope, ['custom_order']));

        self::assertSame(['web_search', 'list_files', 'read_document', 'query_table'], $names, 'every guest shares the account: no earlier chats, no own tools, no catalog');
        foreach (['conversation_search', 'custom_order', ConnectedToolCatalog::NAME, KnowledgeSearchTool::NAME, ChatRunCode::NAME] as $name) {
            $result = $toolbox->run($scope, $this->state(), ['id' => 'c1', 'name' => $name, 'args' => []]);
            self::assertSame(RegistryChatRunToolbox::NOT_AVAILABLE, $result->text, $name);
        }
    }

    public function testARunWhereSeveralPeopleWriteUsesWhatBelongsToTheChatAndNoApp(): void
    {
        $invoker = $this->createMock(ToolInvoker::class);
        $invoker->expects(self::never())->method('invoke');
        $knowledge = $this->createMock(KnowledgeSearchTool::class);
        $knowledge->method('declaration')->willReturn(['name' => KnowledgeSearchTool::NAME, 'description' => 'x', 'input_schema' => ['type' => 'object']]);
        $knowledge->expects(self::never())->method('executeInLibrary');
        $knowledge->expects(self::once())->method('executeInFolderOf')
            ->with(['query' => 'launch'], self::anything(), new ProjectFolder(70, 'project-key'))
            ->willReturn(['text' => 'chunk', 'isError' => false, 'summary' => '']);
        $account = $this->createMock(ChatRunAccount::class);
        $account->method('declarations')->willReturn(array_map(self::declared(...), ChatRunAccount::NAMES));
        $account->expects(self::never())->method('run');
        $toolbox = $this->toolbox(registry: true, knowledge: $knowledge, invoker: $invoker, account: $account);
        $scope = new ChatRunScope($this->person(), (new Chat())->setUserId(70), new ProjectTurnContext('project-key', 'Launch', null), shared: true);

        $names = array_map(static fn (array $d): string => (string) $d['function']['name'], $toolbox->declarations($scope, ['custom_order']));

        self::assertSame(['web_search', KnowledgeSearchTool::NAME, ...self::LOOKUPS], $names);
        self::assertSame('chunk', $toolbox->run($scope, $this->state(), ['id' => 'c1', 'name' => KnowledgeSearchTool::NAME, 'args' => ['query' => 'launch']])->text);
        foreach (['custom_order', ConnectedToolCatalog::NAME, ...ChatRunAccount::NAMES] as $name) {
            self::assertSame(RegistryChatRunToolbox::NOT_AVAILABLE, $toolbox->run($scope, $this->state(), ['id' => 'c1', 'name' => $name, 'args' => []])->text, $name);
        }
    }

    /** A chat that left its project keeps what several people wrote in it. */
    public function testWithoutAProjectNobodysLibraryIsSearchedWhereSeveralPeopleWrote(): void
    {
        $knowledge = $this->createMock(KnowledgeSearchTool::class);
        $knowledge->method('declaration')->willReturn(['name' => KnowledgeSearchTool::NAME, 'description' => 'x', 'input_schema' => ['type' => 'object']]);
        $knowledge->expects(self::never())->method('executeInLibrary');
        $knowledge->expects(self::never())->method('executeInFolder');
        $toolbox = $this->toolbox(registry: false, knowledge: $knowledge);
        $scope = new ChatRunScope($this->person(), (new Chat())->setUserId(7), null, savedContext: true, shared: true);

        $names = array_map(static fn (array $d): string => (string) $d['function']['name'], $toolbox->declarations($scope));

        self::assertSame(self::LOOKUPS, $names);
        self::assertSame(RegistryChatRunToolbox::NOT_AVAILABLE, $toolbox->run($scope, $this->state(), ['id' => 'c1', 'name' => KnowledgeSearchTool::NAME, 'args' => ['query' => 'launch']])->text);
    }

    public function testAGuestIsNotOfferedToRunCode(): void
    {
        $code = ['type' => 'function', 'function' => ['name' => ChatRunCode::NAME]];
        $web = ['type' => 'function', 'function' => ['name' => 'web_search']];
        $guest = new ChatRunScope(self::guest(), $this->createStub(Chat::class), null);
        $incognito = ChatRunScope::incognito(new User(), str_repeat('a', 64), []);

        self::assertSame([$web], ChatRunIncognitoTools::filter($guest, [$code, $web]), 'a script would run in the name of the account every guest shares');
        self::assertFalse(ChatRunIncognitoTools::allows($guest, ChatRunCode::NAME));
        self::assertSame([$code, $web], ChatRunIncognitoTools::filter($incognito, [$code, $web]), 'an incognito run is a person\'s own');
    }

    public static function guest(): User
    {
        $user = new User();
        $user->setMail(GuestSessionService::PROCESSING_USER_EMAIL);
        $user->setProviderId('guest');
        $user->setUserDetails(['system' => true]);
        $id = new \ReflectionProperty(User::class, 'id');
        $id->setValue($user, 7);

        return $user;
    }

    /**
     * @return iterable<string, array{int, string, string, string}>
     */
    public static function foreignApprovals(): iterable
    {
        yield 'another owner' => [8, 'chat_run:'.self::RUN_ID, 'custom:order', Approval::STATUS_APPROVED];
        yield 'another run' => [7, 'chat_run:01JD6Q3Z8Y9X7W6V5T4S3R2Q1Q', 'custom:order', Approval::STATUS_APPROVED];
        yield 'another tool' => [7, 'chat_run:'.self::RUN_ID, 'custom:other', Approval::STATUS_APPROVED];
        yield 'not approved' => [7, 'chat_run:'.self::RUN_ID, 'custom:order', Approval::STATUS_PENDING];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('foreignApprovals')]
    public function testAnApprovalRunsOnlyItsOwnCall(int $owner, string $requestedBy, string $tool, string $status): void
    {
        $approval = new Approval($owner, $requestedBy, $tool, 'write', time() + 3600);
        if (Approval::STATUS_APPROVED === $status) {
            $approval->markApproved($owner);
        }
        $repo = $this->createStub(ApprovalRepository::class);
        $repo->method('find')->willReturn($approval);
        $invoker = $this->createMock(ToolInvoker::class);
        $invoker->expects(self::never())->method('invoke');
        $toolbox = $this->toolbox(registry: true, invoker: $invoker, approvals: $repo);

        $result = $toolbox->run($this->scope(), $this->state(), ['id' => 'c1', 'name' => 'custom_order', 'args' => []], 77);

        self::assertSame(ChatRunStep::DECLINED, $result->text);
        self::assertTrue($result->declined);
    }

    public function testADeclinedCallCarriesTheTitleOfItsToolAndRunsNothing(): void
    {
        $invoker = $this->createMock(ToolInvoker::class);
        $invoker->expects(self::never())->method('invoke');
        $toolbox = $this->toolbox(registry: true, invoker: $invoker);

        $own = $toolbox->declined($this->scope(), 'custom_order', 'Not approved.');
        self::assertTrue($own->declined);
        self::assertSame('Not approved.', $own->text);
        self::assertSame(self::descriptor('custom:order', ToolSource::Custom)->title, $own->title);

        $gone = $toolbox->declined($this->scope(), 'a_tool_taken_away', 'Not approved.');
        self::assertTrue($gone->declined);
        self::assertNull($gone->title);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testAnApprovalThatWasUsedRunsNothingAgainAndIsNotCalledDeclined(bool $worked): void
    {
        $approval = $this->approved();
        $worked ? $approval->markExecuted('chat_run') : $approval->markFailed('chat_run');
        $invoker = $this->createMock(ToolInvoker::class);
        $invoker->expects(self::never())->method('invoke');

        $result = $this->toolbox(registry: true, invoker: $invoker, approvals: $this->holding($approval))->run($this->scope(), $this->state(), ['id' => 'c1', 'name' => 'custom_order', 'args' => []], 77);

        self::assertSame(ChatToolResult::UNKNOWN, $result->text);
        self::assertSame(ChatRunStepText::OutcomeUnknown->in('en'), $result->shown);
        self::assertTrue($result->failed);
        self::assertFalse($result->declined);
    }

    public function testACallItsWorkerWasLostInRunsNothingAndUsesUpItsApproval(): void
    {
        $approval = $this->approved();
        $invoker = $this->createMock(ToolInvoker::class);
        $invoker->expects(self::never())->method('invoke');

        $result = $this->toolbox(registry: true, invoker: $invoker, approvals: $this->holding($approval))->lost($this->scope(), $this->state(), 'custom_order', 77);

        self::assertSame(ChatToolResult::UNKNOWN, $result->text);
        self::assertSame(self::descriptor('custom:order', ToolSource::Custom)->title, $result->title);
        self::assertSame(Approval::STATUS_FAILED, $approval->getStatus());
    }

    #[TestWith([77, 78])]
    #[TestWith([78, null])]
    public function testOnlyAnApprovalNewerThanTheLastOneTheRunWaitedForWasAskedByALostWorker(int $waitedFor, ?int $asked): void
    {
        $latest = $this->approved();
        (new \ReflectionProperty(Approval::class, 'id'))->setValue($latest, 78);
        $repo = $this->createStub(ApprovalRepository::class);
        $repo->method('findLatestForRequestedBy')->willReturnCallback(static fn (string $of): ?Approval => 'chat_run:'.self::RUN_ID === $of ? $latest : null);
        $state = $this->state();
        $state->lastApproval = $waitedFor;

        self::assertSame($asked, $this->toolbox(registry: true, approvals: $repo)->asked($state));
    }

    #[TestWith(['web_search', false])]
    #[TestWith(['knowledge_search', false])]
    #[TestWith(['list_files', false])]
    #[TestWith(['search_mail', false])]
    #[TestWith(['fetch_from_folder', false])]
    #[TestWith(['wait_for_media', false])]
    #[TestWith(['a_tool_nobody_lists_now', true])]
    #[TestWith(['custom_look_up', false])]
    #[TestWith(['custom_order', true])]
    #[TestWith(['send_mail', true])]
    #[TestWith(['create_document', true])]
    #[TestWith(['create_video', true])]
    #[TestWith(['run_code', true])]
    #[TestWith(['add_to_knowledge', true])]
    public function testOnlyACallThatChangesSomethingActs(string $name, bool $acts): void
    {
        $actions = $this->createStub(ChatRunActions::class);
        $actions->method('handles')->willReturnCallback(static fn (string $tool): bool => \in_array($tool, ChatRunActions::NAMES, true));
        $account = $this->createStub(ChatRunAccount::class);
        $account->method('handles')->willReturnCallback(static fn (string $tool): bool => \in_array($tool, ChatRunAccount::NAMES, true));
        $reads = new ToolDescriptor('custom:look_up', 'Look up', 'Looks something up.', ['type' => 'object'], SideEffect::Read, ToolSource::Custom, 7);

        self::assertSame($acts, $this->toolbox(registry: true, extra: [$reads], actions: $actions, account: $account)->acts($this->scope(), $name));
    }

    private function approved(): Approval
    {
        $approval = new Approval(7, 'chat_run:'.self::RUN_ID, 'custom:order', 'write', time() + 3600);
        $approval->markApproved(7);

        return $approval;
    }

    private function holding(Approval $approval): ApprovalRepository
    {
        $repo = $this->createStub(ApprovalRepository::class);
        $repo->method('find')->willReturn($approval);

        return $repo;
    }

    /** What the model has to do instead is not for the person who approved. */
    public function testAnApprovedActionThatIsRefusedAfterAllSaysOnlyThatItDidNotWork(): void
    {
        $actions = $this->createStub(ChatRunActions::class);
        $actions->method('handles')->willReturn(true);
        $refused = ChatToolResult::failed('Use list_files to find it.');
        $actions->method('run')->willReturnCallback(static function () use (&$refused): ChatToolResult {
            return $refused;
        });
        $toolbox = $this->toolbox(registry: true, actions: $actions);
        $run = fn (?int $approvalId): ChatToolResult => $toolbox->run($this->scope(), $this->state(), ['id' => 'c1', 'name' => 'send_mail', 'args' => []], $approvalId);

        self::assertSame('Use list_files to find it.', $run(77)->text);
        self::assertSame('That did not work.', $run(77)->shown);
        self::assertNull($run(null)->shown);

        $refused = ChatToolResult::failed('Off.')->shownAs('Your administrator has switched this off.');
        self::assertSame('Your administrator has switched this off.', $run(77)->shown);
    }

    /** Asked for before the update, when the row kept only the masked copy. */
    public function testAnApprovedCallWhoseArgumentsAreLostDoesNotRunAndSaysSo(): void
    {
        $approval = new Approval(7, 'chat_run:'.self::RUN_ID, 'custom:order', 'write', time() + 3600);
        $approval->setArgs(['item' => ApprovalArgsRedactor::MASK]);
        $approval->markApproved(7);
        $repo = $this->createStub(ApprovalRepository::class);
        $repo->method('find')->willReturn($approval);
        $invoker = $this->createMock(ToolInvoker::class);
        $invoker->expects(self::never())->method('invoke');

        $result = $this->toolbox(registry: true, invoker: $invoker, approvals: $repo)->run($this->scope(), $this->state(), ['id' => 'c1', 'name' => 'custom_order', 'args' => []], 77);

        self::assertSame(ChatRunApprovals::ARGS_LOST, $result->text);
        self::assertSame(ChatRunStepText::DetailsLost->in('en'), $result->shown);
        self::assertTrue($result->failed);
        self::assertSame(Approval::STATUS_FAILED, $approval->getStatus());
    }

    public function testAToolNamedLikeALoopToolIsNotOffered(): void
    {
        $toolbox = $this->toolbox(registry: true, extra: [self::descriptor('update_plan', ToolSource::Mcp)]);

        $names = array_map(static fn (array $d): string => (string) $d['function']['name'], $toolbox->declarations($this->scope(), ['update_plan', 'custom_order']));

        self::assertSame(['web_search', 'custom_order', ConnectedToolCatalog::NAME, ...self::PERSONAL], $names);
    }

    public function testAWebCallGetsTheRoomOfTheModelsWindowAndKeepsItsWholeResult(): void
    {
        $long = str_repeat('word ', 10_000);
        $seen = [];
        $invoker = $this->createStub(ToolInvoker::class);
        $invoker->method('invoke')->willReturnCallback(static function (ToolDescriptor $tool, ToolInvocation $invocation) use (&$seen, $long): ToolOutcome {
            $seen[$tool->name] = $invocation->pages;

            return new ToolOutcome(ToolOutcomeKind::Done, $long);
        });
        $toolbox = $this->toolbox(registry: true, invoker: $invoker, budget: new SwitchedChatRunBudget());
        $state = $this->state();
        $state->window = 200_000;

        $web = $toolbox->run($this->scope(), $state, ['id' => 'c1', 'name' => 'web_search', 'args' => ['query' => 'x']]);
        $own = $toolbox->run($this->scope(), $state, ['id' => 'c2', 'name' => 'custom_order', 'args' => []], null);

        self::assertNotNull($seen['web_search']);
        self::assertSame(80_000, $seen['web_search']->textChars(), 'a tenth of a 200k-token window');
        self::assertSame(80_000, $web->room);
        self::assertSame($long, $web->text);
        self::assertTrue($seen['web_search']->claim(), 'the page count is the gateway\'s pages per message');
        self::assertSame(ToolLimits::RESULT_CHARS, $own->room, 'any other tool keeps the standard room');
    }

    public function testAWebCallOfAModelWithoutAKnownWindowGetsTheStandardRoomAndReadsNoBudget(): void
    {
        $budget = $this->createMock(ChatRunBudget::class);
        $budget->expects(self::never())->method('allowance');
        $seen = null;
        $invoker = $this->createStub(ToolInvoker::class);
        $invoker->method('invoke')->willReturnCallback(static function (ToolDescriptor $tool, ToolInvocation $invocation) use (&$seen): ToolOutcome {
            $seen = $invocation->pages;

            return new ToolOutcome(ToolOutcomeKind::Done, 'hits');
        });
        $toolbox = $this->toolbox(registry: true, invoker: $invoker, budget: $budget);

        $result = $toolbox->run($this->scope(), $this->state(), ['id' => 'c1', 'name' => 'web_search', 'args' => []]);

        self::assertNotNull($seen);
        self::assertSame(ToolLimits::RESULT_CHARS, $seen->textChars());
        self::assertSame(ToolLimits::RESULT_CHARS, $result->room);
    }

    public function testAWebCallGetsLessRoomWhenLittleBudgetIsLeft(): void
    {
        $budget = $this->createStub(ChatRunBudget::class);
        // $1 left at 0.75 micro-dollars a character: 2 % of it pays for 26,666 characters.
        $budget->method('allowance')->willReturn(new ChatRunAllowance(true, 1_000_000));
        $seen = null;
        $invoker = $this->createStub(ToolInvoker::class);
        $invoker->method('invoke')->willReturnCallback(static function (ToolDescriptor $tool, ToolInvocation $invocation) use (&$seen): ToolOutcome {
            $seen = $invocation->pages;

            return new ToolOutcome(ToolOutcomeKind::Done, 'hits');
        });
        $toolbox = $this->toolbox(registry: true, invoker: $invoker, budget: $budget);
        $state = $this->state();
        $state->window = 200_000;
        $state->rates = new ChatRunRates(0.75, 10_000);

        $toolbox->run($this->scope(), $state, ['id' => 'c1', 'name' => 'web_search', 'args' => []]);

        self::assertNotNull($seen);
        self::assertSame(26_666, $seen->textChars());
    }

    /**
     * @param list<ToolDescriptor> $extra
     */
    private function toolbox(bool $registry, ?KnowledgeSearchTool $knowledge = null, ?ToolInvoker $invoker = null, ?ApprovalRepository $approvals = null, array $extra = [], bool $own = true, ?ChatRunActions $actions = null, ?ChatRunBudget $budget = null, bool $readsPages = true, ?ChatRunAccount $account = null): RegistryChatRunToolbox
    {
        $gateway = $this->createStub(MessagesGatewayConfig::class);
        $gateway->method('webFetchMaxPerTurn')->willReturn(3);
        $tools = $this->createStub(ToolRegistry::class);
        $tools->method('forUser')->willReturn([
            self::descriptor('web_search', ToolSource::Builtin),
            self::descriptor('code_run', ToolSource::Builtin),
            self::descriptor('document_edit', ToolSource::Document),
            ...($own ? [self::descriptor('custom:order', ToolSource::Custom)] : []),
            ...$extra,
        ]);
        $config = $this->createStub(ToolsConfig::class);
        $config->method('isRegistryEnabled')->willReturn($registry);
        if (null === $knowledge) {
            $knowledge = $this->createStub(KnowledgeSearchTool::class);
            $knowledge->method('declaration')->willReturn(['name' => KnowledgeSearchTool::NAME, 'description' => 'x', 'input_schema' => ['type' => 'object']]);
        }

        return new RegistryChatRunToolbox(
            $tools,
            $config,
            $invoker ?? $this->createStub(ToolInvoker::class),
            $knowledge,
            new ChatRunWebPages($gateway, $budget ?? new SwitchedChatRunBudget(), new ChatRunLoopLimits(), $this->filesFirst()),
            new ChatRunApprovals($approvals ?? $this->createStub(ApprovalRepository::class), new MockClock('2026-11-20 09:00:00'), ApprovalArgsFactory::create()),
            new ChatRunLookups(
                new ChatRunConversationSearch(
                    $this->createStub(ChatMessageSearchRepository::class),
                    new ChatRunProjectChats(new ProjectChatFinder($this->createStub(ProjectChatSearchRepository::class)), $this->createStub(ProjectChatSearchRepository::class), $this->createStub(ChatMessageSearchRepository::class)),
                    new WriterNames($this->createStub(UserRepository::class)),
                ),
                new ChatRunFileTools($this->createStub(ChatFileRepository::class), $this->createStub(ConversationFileCatalog::class), $this->createStub(AnalyzeImageTool::class), null, new TableFileCounts(new TableTextReader(), new TableCounter()), new TableQuery()),
                new ChatRunProjectNotes(),
            ),
            $actions ?? $this->createStub(ChatRunActions::class),
            $account ?? $this->createStub(ChatRunAccount::class),
            self::routing($readsPages),
        );
    }

    /** The rule of a project chat, for a run whose person did not ask for the web and wrote {@see $question}. */
    private function filesFirst(): ChatRunFilesFirst
    {
        $rows = null === $this->question ? [] : [
            self::QUESTION_ID => (new Message())->setChatId(self::CHAT_ID)->setText($this->question)->setDirection('IN'),
            self::ANSWER_ID => (new Message())->setChatId(self::CHAT_ID)->setText('')->setDirection('OUT'),
        ];
        $messages = $this->createStub(MessageRepository::class);
        $messages->method('find')->willReturnCallback(static fn (mixed $id): ?Message => $rows[$id] ?? null);

        return new ChatRunFilesFirst(
            $messages,
            $this->createStub(MessageMetaRepository::class),
            new UrlContentService(new MockHttpClient(), new SsrfGuard(), new NullLogger()),
            new NullLogger(),
        );
    }

    /** MULTITASK.URL_FETCH_ENABLED as the person's config reads it. */
    private static function routing(bool $readsPages): MultitaskRoutingConfig
    {
        $config = self::createStub(ConfigRepository::class);
        $config->method('getValue')->willReturnCallback(static fn (int $userId, string $group, string $key): ?string => MultitaskRoutingConfig::KEY_URL_FETCH_ENABLED === $key ? ($readsPages ? '1' : '0') : null);

        return new MultitaskRoutingConfig($config);
    }

    private static function descriptor(string $name, ToolSource $source): ToolDescriptor
    {
        return new ToolDescriptor($name, $name, $name, ['type' => 'object'], ToolSource::Builtin === $source ? SideEffect::Read : SideEffect::Write, $source, 7);
    }

    private function scope(?ProjectTurnContext $project = null): ChatRunScope
    {
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(7);

        return new ChatRunScope($user, $this->createStub(Chat::class), $project);
    }

    private function person(): User
    {
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(7);

        return $user;
    }

    /** @return array<string, mixed> */
    private static function declared(string $name): array
    {
        return ['type' => 'function', 'function' => ['name' => $name, 'description' => $name, 'parameters' => ['type' => 'object']]];
    }

    private function state(): ChatRunState
    {
        $state = new ChatRunState(self::RUN_ID, 7, self::CHAT_ID, null !== $this->question ? self::QUESTION_ID : null, null, null, 'en', '', [], 1);
        $state->replyMessageId = null !== $this->question ? self::ANSWER_ID : null;

        return $state;
    }
}
