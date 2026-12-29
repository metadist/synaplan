<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\Entity\File;
use App\Repository\ChatFileRepository;
use App\Service\File\ConversationFileCatalog;
use App\Service\Mcp\McpClientConfig;
use App\Service\Mcp\McpClientException;
use App\Service\Mcp\Notion\NotionActionException;
use App\Service\Mcp\Notion\NotionFileUpload;
use App\Service\Mcp\Notion\NotionGateway;
use App\Service\Multitask\MultitaskRoutingConfig;
use App\Service\Multitask\Plan\Capability;
use App\Service\Tool\Source\SkillToolSource;
use App\Service\Tool\ToolDescriptor;
use Psr\Log\LoggerInterface;

/**
 * A run saves a text and files of its chat as a new page under a Notion
 * page the person names by link. It writes only with the person's own
 * Notion connection, and the connection's own rule for create-pages
 * decides (run, ask first, or blocked), as for every Notion tool (§0 #187).
 * "Save to Notion" switched off on the Skills page refuses it before that.
 * Offered only while the MCP client is on (`MCP.CLIENT_ENABLED`) and the
 * person may act through connected tools (`MULTITASK.MCP_ACTION_ENABLED`),
 * as the planner's Notion step.
 */
final readonly class ChatRunNotion
{
    public const NAME = 'save_to_notion';

    public const MAX_FILES = 5;

    public const NO_NOTION = 'Notion is not connected to this account, so nothing was saved. The person connects it under Apps → Notion.';
    public const NO_PAGE = 'Pass the link of the Notion page the person named as "page". Ask the person for it; never guess one. Nothing was saved.';
    public const NO_TEXT = 'Pass a text or files to save. Nothing was saved.';
    public const TOO_MANY = 'Pass at most five files in one call. Nothing was saved.';
    public const NOT_IN_CHAT = 'There is no file with this file_id in this chat. Use list_files to find it. Nothing was saved.';
    public const MISSING = 'The file is no longer stored, so it cannot be saved.';
    public const NOT_AVAILABLE = 'Creating Notion pages is not available for this account. Nothing was saved.';

    private const CREATE_TOOL = 'create-pages';
    private const TITLE_CHARS = 200;
    private const CONTENT_CHARS = 50000;

    public function __construct(
        private NotionGateway $notion,
        private NotionFileUpload $upload,
        private ChatFileRepository $files,
        private ConversationFileCatalog $catalog,
        private ChatRunSendGate $gate,
        private LoggerInterface $logger,
        private MultitaskRoutingConfig $routing,
        private McpClientConfig $client,
    ) {
    }

    public function offered(ChatRunScope $scope): bool
    {
        $userId = (int) $scope->user->getId();

        return $this->client->isClientEnabled($userId)
            && $this->routing->isFeatureEnabled(MultitaskRoutingConfig::KEY_MCP_ACTION_ENABLED, $userId, false);
    }

    /** @return array<string, mixed>|null null while the MCP client is off or the person may not act through connected tools */
    public function declaration(ChatRunScope $scope): ?array
    {
        if (!$this->offered($scope)) {
            return null;
        }
        $connected = null !== $this->notion->writable((int) $scope->user->getId());

        return [
            'type' => 'function',
            'function' => [
                'name' => self::NAME,
                'description' => 'Save a text and files of this chat as a new page under a Notion page. Use it only when the person asks to put something into Notion, with the link of the page it goes under, from the person. '
                    .'The person may be asked to approve first. '
                    .($connected ? 'Notion is connected.' : 'Notion is not connected right now: the person connects it themselves under Apps → Notion.'),
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'page' => ['type' => 'string', 'description' => 'Link of the Notion page the new page goes under.'],
                        'title' => ['type' => 'string'],
                        'content' => ['type' => 'string', 'description' => 'The text of the page, Markdown.'],
                        'file_ids' => ['type' => 'array', 'items' => ['type' => 'integer'], 'maxItems' => self::MAX_FILES, 'description' => 'file_id of each file to put on the page, from create_document or list_files.'],
                    ],
                    'required' => ['page', 'title'],
                ],
            ],
        ];
    }

    /**
     * Whether an approval waits for this action. It asks under the name of the
     * connection's tool, with arguments of its own ("page", not "parent" and
     * "pages"), so the person reads it as an action of Synaplan.
     *
     * @param array<string, mixed> $args
     */
    public static function asksFor(string $tool, array $args): bool
    {
        return 1 === preg_match('/^mcp:\d+:(?:.*-)?'.self::CREATE_TOOL.'$/', $tool)
            && isset($args['page'], $args['title']) && !isset($args['parent']) && !isset($args['pages']);
    }

    /** @param array<string, mixed> $args */
    public function run(ChatRunScope $scope, ChatRunState $state, array $args, ?int $approvalId = null): ChatToolResult
    {
        if (!$this->offered($scope)) {
            // Switched off since the model was offered the tool, or since the
            // person approved the call: the card says it did not run.
            $this->gate->gone($approvalId);

            return ChatToolResult::failed(self::NOT_AVAILABLE);
        }
        $off = $this->gate->switchedOff($scope, SkillToolSource::nameFor(Capability::SaveToNotion), $approvalId);
        if (null !== $off) {
            return $off;
        }
        $userId = (int) $scope->user->getId();
        $server = $this->notion->writable($userId);
        if (null === $server) {
            // Disconnected since the person approved the call: the card says
            // it did not run.
            $this->gate->gone($approvalId);

            return ChatToolResult::failed(self::NO_NOTION);
        }
        $tool = $this->notion->descriptorName($server, self::CREATE_TOOL);
        $args = $this->gate->arguments($state, $tool, $args, $approvalId);
        if ($args instanceof ChatToolResult) {
            return $args;
        }

        $request = self::request($args);
        if (\is_string($request)) {
            return ChatToolResult::failed($request);
        }
        [$parentId, $title, $content, $ids] = $request;
        $send = [];
        foreach ($ids as $id) {
            $file = $scope->file($this->files, $id);
            if (!$file instanceof File) {
                return ChatToolResult::failed(self::NOT_IN_CHAT);
            }
            $path = $this->catalog->absolutePath($file);
            if (null === $path) {
                return ChatToolResult::failed(self::MISSING);
            }
            $send[] = ['path' => $path, 'name' => $file->getFileName()];
        }

        $descriptor = $this->gate->descriptor($userId, $tool);
        if (!$descriptor instanceof ToolDescriptor) {
            $this->gate->gone($approvalId);

            return ChatToolResult::failed(self::NOT_AVAILABLE);
        }
        // The page goes in as its link, so the person can open it from the card.
        $waits = $this->gate->decide($scope, $state, $descriptor, [
            'page' => NotionGateway::pageUrl($parentId),
            'title' => $title,
            'content' => $content,
            'files' => implode(', ', array_column($send, 'name')),
            'file_ids' => $ids,
        ], null !== $approvalId, self::NOT_AVAILABLE);
        if (null !== $waits) {
            return $waits;
        }

        $began = hrtime(true);
        try {
            $blocks = array_map(fn (array $file): string => $this->upload->upload($server, $file['path'], $file['name']), $send);
            $body = trim($content."\n\n".implode("\n", $blocks));
            $answer = $this->notion->call($server, self::CREATE_TOOL, [
                'parent' => ['page_id' => $parentId],
                'pages' => [['properties' => ['title' => $title], 'content' => $body]],
            ]);
        } catch (NotionActionException|McpClientException $e) {
            $this->logger->warning('ChatRunNotion: the page was not created', ['user' => $userId, 'error' => $e->getMessage()]);
            $this->gate->ran($descriptor, $state, false, $began, $approvalId);

            $reason = mb_substr($e->getMessage(), 0, 200);

            return ChatToolResult::failed('Notion did not create the page: '.$reason.'. Tell the person it did not work.')->shownAs(ChatRunStepText::Failed->in($state->locale), ChatRunStepText::Reason->in($state->locale, $reason))->named('Save to Notion', 'mcp');
        }
        $this->gate->ran($descriptor, $state, true, $began, $approvalId);
        $url = NotionGateway::createdUrl($answer) ?? NotionGateway::pageUrl($parentId);

        return ChatToolResult::text(sprintf('Saved the new Notion page "%s"%s: %s', $title, [] === $send ? '' : ' with '.\count($send).' file(s)', $url))->shownAs(ChatRunStepText::Done->in($state->locale), $url)->named('Save to Notion', 'mcp');
    }

    /**
     * @param array<string, mixed> $args the model's, or the ones the card showed
     *
     * @return array{0: string, 1: string, 2: string, 3: list<int>}|string the page, or what the run is told
     */
    private static function request(array $args): array|string
    {
        $parentId = \is_string($args['page'] ?? null) ? NotionGateway::pageId($args['page']) : null;
        if (null === $parentId) {
            return self::NO_PAGE;
        }
        $title = \is_string($args['title'] ?? null) ? trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $args['title'])) : '';
        $title = '' === $title ? 'Synaplan · '.date('Y-m-d H:i') : mb_substr($title, 0, self::TITLE_CHARS);
        $content = $args['content'] ?? '';
        $content = \is_string($content) ? mb_substr(trim($content), 0, self::CONTENT_CHARS) : '';
        $ids = ChatRunSendGate::ids($args['file_ids'] ?? []);
        if ('' === $content && [] === $ids) {
            return self::NO_TEXT;
        }
        if (\count($ids) > self::MAX_FILES) {
            return self::TOO_MANY;
        }

        return [$parentId, $title, $content, $ids];
    }
}
