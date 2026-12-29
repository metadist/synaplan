<?php

declare(strict_types=1);

namespace App\Service\Multitask\Execution\Runner;

use App\Entity\McpServerConfig;
use App\Entity\Message;
use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\Mcp\McpClientConfig;
use App\Service\Mcp\McpClientException;
use App\Service\Mcp\Notion\NotionActionException;
use App\Service\Mcp\Notion\NotionFileUpload;
use App\Service\Mcp\Notion\NotionGateway;
use App\Service\Multitask\Execution\NodeContext;
use App\Service\Multitask\Execution\NodeResult;
use App\Service\Multitask\Execution\StepApprovalGate;
use App\Service\Multitask\Execution\TaskRunner;
use App\Service\Multitask\MultitaskRoutingConfig;
use App\Service\Multitask\Plan\Capability;
use App\Service\Multitask\Plan\TaskNode;
use App\Service\Multitask\Skill\SkillDescriptor;
use App\Service\Tool\Policy\PolicyOutcome;
use App\Service\Tool\Source\SkillToolSource;
use App\Service\Tool\ToolExecutionGate;
use Psr\Log\LoggerInterface;

/**
 * `save_to_notion` runner — puts a step's text and files on a new Notion page
 * under the page the person picked. No model call.
 *
 * Inputs: `text` (`$nX.text`) and `attachments` (`$nX.file`). Params: `page`
 * (Notion link or id of the parent page), optional `title`.
 *
 * The step runs only while the MCP client and "Act in connected tools"
 * (`MULTITASK.MCP_ACTION_ENABLED`) are on for the person, also when a Saved
 * Task names it in its own steps, where no planner hid it. Then the Notion
 * connection's own permission for `create-pages` governs the step: Block
 * refuses before anything is uploaded, Approve makes a saved task wait for
 * approval and refuses in a chat reply, which cannot ask yet.
 */
final readonly class SaveToNotionRunner implements TaskRunner
{
    private const MAX_CONTENT_CHARS = 100000;
    private const CREATE_TOOL = 'create-pages';

    public function __construct(
        private NotionGateway $gateway,
        private NotionFileUpload $upload,
        private UploadedNodeFiles $files,
        private LoggerInterface $logger,
        private MultitaskRoutingConfig $routing,
        private McpClientConfig $clientConfig,
        private ToolExecutionGate $executionGate,
        private UserRepository $users,
        private ?StepApprovalGate $approvalGate = null,
    ) {
    }

    public function supportedCapabilities(): array
    {
        return [Capability::SaveToNotion];
    }

    /**
     * @return list<SkillDescriptor>
     */
    public function describe(): array
    {
        return [
            new SkillDescriptor(
                Capability::SaveToNotion,
                'Put the result on a new Notion page under a page the user names by link. ONLY when the user explicitly asks to save or deliver the result to Notion and gives the Notion page link. Inputs: text ($nX.text) and attachments ($nX.file). params.page is that Notion link, params.title an optional page title. Never the reply node.',
                dynamicNote: fn (?int $userId, array $context): ?string => $this->renderAvailabilityNote($userId),
                enabledFlag: MultitaskRoutingConfig::KEY_MCP_ACTION_ENABLED,
                enabledDefault: false,
                requiresDynamicNote: true,
            ),
        ];
    }

    public function run(TaskNode $node, NodeContext $context): NodeResult
    {
        $userId = (int) ($context->userId ?? Message::personOf($context->message));
        if (!$this->clientConfig->isClientEnabled($userId)) {
            return NodeResult::failed($this->executionGate->refusal('notion_client_off', $this->localeOf($userId)));
        }
        if (!$this->routing->isFeatureEnabled(MultitaskRoutingConfig::KEY_MCP_ACTION_ENABLED, $userId, false)) {
            return NodeResult::failed($this->executionGate->refusal('notion_act_off', $this->localeOf($userId)));
        }
        $page = is_string($node->params['page'] ?? null) ? trim($node->params['page']) : '';
        $parentId = NotionGateway::pageId($page);
        if (null === $parentId) {
            return NodeResult::failed('no Notion page link is set for this step — nothing was saved to Notion');
        }
        $server = $this->gateway->writable($userId);
        if (null === $server) {
            return NodeResult::failed('Notion is not connected — connect it under Apps → Notion. Nothing was saved to Notion');
        }
        $permission = $this->gateway->permission($server, self::CREATE_TOOL);
        if (PolicyOutcome::Block === $permission) {
            return NodeResult::failed($this->permissionRefusal('notion_create_blocked', $userId, $server));
        }
        $askRefusal = PolicyOutcome::Approve === $permission
            ? $this->permissionRefusal('notion_asks_first', $userId, $server)
            : null;
        if (null !== $askRefusal && null === $this->approvalGate) {
            return NodeResult::failed($askRefusal);
        }

        $inputs = $context->resolveInputs($node);
        $text = is_string($inputs['text'] ?? null) ? trim($inputs['text']) : '';
        $attachments = $inputs['attachments'] ?? [];
        if ('' === $text && [] === $attachments) {
            [$text, $attachments] = $this->fromDependencies($node, $context);
        }
        $files = $this->files->resolve($attachments, $userId);
        if ('' === $text && [] === $files) {
            return NodeResult::failed('nothing to save: the previous steps produced no text and no file');
        }

        $title = $this->title($node);
        $gated = $this->approvalGate?->consult($context, $node, SkillToolSource::nameFor(Capability::SaveToNotion), [
            'page' => $page,
            'title' => $title,
            'content' => $text,
            'files' => implode(', ', array_column($files, 'name')),
        ], $askRefusal);
        if (null !== $gated) {
            return $gated;
        }

        $blocks = [];
        foreach ($files as $file) {
            try {
                $blocks[] = $this->upload->upload($server, $file['path'], $file['name']);
            } catch (NotionActionException $e) {
                return NodeResult::failed($e->getMessage());
            }
        }

        $content = mb_substr($text, 0, self::MAX_CONTENT_CHARS);
        if ([] !== $blocks) {
            $content = trim($content."\n\n".implode("\n", $blocks));
        }

        try {
            $answer = $this->gateway->call($server, 'create-pages', [
                'parent' => ['page_id' => $parentId],
                'pages' => [['properties' => ['title' => $title], 'content' => $content]],
            ]);
        } catch (McpClientException $e) {
            $this->logger->warning('SaveToNotionRunner: page could not be created', ['user_id' => $userId, 'error' => $e->getMessage()]);

            return NodeResult::failed('Notion did not create the page: '.mb_substr($e->getMessage(), 0, 200).'. Nothing was saved to Notion');
        }

        $url = NotionGateway::createdUrl($answer) ?? NotionGateway::pageUrl($parentId);
        $message = [] === $files
            ? sprintf('Saved the result to the new Notion page "%s" (%s).', $title, $url)
            : sprintf('Saved the result and %d file(s) to the new Notion page "%s" (%s).', count($files), $title, $url);
        $context->streamChunk($message);

        return NodeResult::ok($message, [], ['notion_url' => $url, 'files_saved' => count($files)]);
    }

    /** A refusal the connection's own permission caused, ending with the link to change it. */
    private function permissionRefusal(string $key, int $userId, McpServerConfig $server): string
    {
        $locale = $this->localeOf($userId);

        return $this->executionGate->refusal($key, $locale)
            .' '.$this->executionGate->permissionsLink((int) $server->getId(), $server->getUrl(), $locale);
    }

    private function localeOf(int $userId): string
    {
        $owner = $this->users->find($userId);

        return $owner instanceof User ? $owner->getLocale() : 'en';
    }

    /**
     * A step added in the Steps editor maps no inputs: it saves what the
     * steps it depends on produced.
     *
     * @return array{0: string, 1: list<mixed>}
     */
    private function fromDependencies(TaskNode $node, NodeContext $context): array
    {
        $texts = [];
        $files = [];
        foreach ($node->dependsOn as $dependencyId) {
            $result = $context->getResult($dependencyId);
            if (null === $result) {
                continue;
            }
            if (is_string($result->text) && '' !== trim($result->text)) {
                $texts[] = trim($result->text);
            }
            foreach ($result->files as $file) {
                $files[] = $file;
            }
        }

        return [implode("\n\n", $texts), $files];
    }

    private function title(TaskNode $node): string
    {
        $title = is_string($node->params['title'] ?? null) ? trim($node->params['title']) : '';

        return '' !== $title ? mb_substr($title, 0, 200) : 'Synaplan · '.date('Y-m-d H:i');
    }

    /**
     * SkillCatalogFactory builds runners without constructors in DB-free
     * tests, so an injected dependency must degrade to "no note".
     */
    private function renderAvailabilityNote(?int $userId): ?string
    {
        if (null === $userId || $userId <= 0) {
            return null;
        }
        try {
            $server = $this->gateway->writable($userId);
            if (null === $server || PolicyOutcome::Block === $this->gateway->permission($server, self::CREATE_TOOL)) {
                return null;
            }
        } catch (\Throwable) {
            return null;
        }

        return '  Notion is connected. Use save_to_notion only with a Notion page link the user gave.';
    }
}
