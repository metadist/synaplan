<?php

declare(strict_types=1);

namespace App\Service\RAG;

use App\Entity\Agent;
use App\Entity\AgentVersion;
use App\Entity\File;
use App\Entity\Message;
use App\Entity\Prompt;
use App\Entity\Share;
use App\Repository\AgentRepository;
use App\Repository\AgentVersionRepository;
use App\Repository\ChatRepository;
use App\Repository\FileRepository;
use App\Repository\GroupMemberRepository;
use App\Repository\MessageRepository;
use App\Repository\PromptRepository;
use App\Repository\ShareRepository;
use App\Service\Agent\AgentKnowledgeFolders;
use App\Service\Agent\Definition\AgentDefinition;
use App\Service\Iam\IamConfig;
use App\Service\Iam\Permission;
use App\Service\Iam\ResourceKind\AgentKind;
use App\Service\Iam\ResourceKind\AssistantKind;
use App\Service\Iam\ResourceKind\ConversationKind;
use App\Service\Iam\ResourceKind\KnowledgeFolderKind;
use App\Service\Project\Sharing\ProjectKnowledge;
use App\Service\RAG\VectorStorage\DTO\RagScope;

/**
 * Own files plus knowledge that is shared with this user at "Can use" or higher.
 *
 * With no folder named the own slice is the library: every own folder but
 * those of the account's projects. What a project holds is searched only
 * from inside it, where the caller names the project's folder.
 */
final readonly class RagScopeResolver
{
    public const PICKER_PREFIX = 'shared:';
    public const SHARED_FILE_REF = 'shared_file_ref';

    public function __construct(
        private IamConfig $iamConfig,
        private ShareRepository $shareRepository,
        private GroupMemberRepository $groupMemberRepository,
        private ChatRepository $chatRepository,
        private MessageRepository $messageRepository,
        private FileRepository $fileRepository,
        private PromptRepository $promptRepository,
        private AgentRepository $agentRepository,
        private AgentVersionRepository $agentVersionRepository,
        private ?ProjectKnowledge $projects = null,
    ) {
    }

    /**
     * @return list<RagScope>
     */
    public function resolve(int $userId, ?string $groupKey): array
    {
        $picker = self::parseSharedPicker($groupKey);
        if (null !== $picker) {
            if (!$this->iamConfig->isSharingEnabled($userId)
                || !$this->canUseFolder($userId, $picker[0], $picker[1])
            ) {
                return [$this->ownLibrary($userId)];
            }

            return [new RagScope($picker[0], $picker[1])];
        }

        $project = null === $groupKey ? null : $this->projects?->scopes($userId, $groupKey);
        if (null !== $project) {
            return $project;
        }

        $own = null === $groupKey ? $this->ownLibrary($userId) : new RagScope($userId, $groupKey);
        if (!$this->iamConfig->isSharingEnabled($userId)) {
            return [$own];
        }

        $scopes = [$own];
        foreach ($this->sharedFolderScopes($userId, $groupKey) as $scope) {
            $scopes[] = $scope;
        }
        foreach ($this->sharedAssistantFolderScopes($userId, $groupKey) as $scope) {
            $scopes[] = $scope;
        }
        foreach ($this->sharedConversationFileScopes($userId, $groupKey) as $scope) {
            $scopes[] = $scope;
        }

        return $this->dedupe($scopes);
    }

    /**
     * The account's own files outside every project, their own or one they are a member of.
     */
    public function ownLibrary(int $userId): RagScope
    {
        return new RagScope($userId, null, [], $this->projects?->foldersInAccount($userId) ?? []);
    }

    /**
     * Whether a live share, or a project both are in, still opens this file
     * of somebody else for the person.
     */
    public function reaches(int $userId, int $ownerId, ?string $groupKey, int $fileId): bool
    {
        $scopes = [
            ...$this->resolve($userId, null),
            ...(null === $groupKey ? [] : $this->projects?->scopes($userId, $groupKey) ?? []),
        ];
        foreach ($scopes as $scope) {
            if ($scope->ownerId === $ownerId
                && (null === $scope->groupKey || $scope->groupKey === $groupKey)
                && ([] === $scope->fileIds || \in_array($fileId, $scope->fileIds, true))
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * May $userId currently search the knowledge folder ({$ownerId}, {$groupKey})?
     *
     * Own folders are always usable; a foreign folder needs a live "use" share
     * (directly, or carried by a shared published assistant). Used by the agent
     * runtime resolver to drop folders the assistant owner has since lost access
     * to, so an assistant can never widen what its owner may read.
     */
    public function canUse(int $userId, int $ownerId, string $groupKey): bool
    {
        if ($ownerId === $userId) {
            return true;
        }
        if (!$this->iamConfig->isSharingEnabled($userId)) {
            return false;
        }

        return $this->canUseFolder($userId, $ownerId, $groupKey);
    }

    /**
     * A shared-folder picker key the caller may search. A plain folder key
     * names the caller's own folder and is always allowed. Unlike resolve(),
     * a refused picker does not fall back to the caller's whole library.
     */
    public function canUsePickerKey(int $userId, string $groupKey): bool
    {
        $picker = self::parseSharedPicker($groupKey);

        return null === $picker || $this->canUse($userId, $picker[0], $picker[1]);
    }

    public static function sharedPickerKey(int $ownerId, string $folder): string
    {
        return self::PICKER_PREFIX.$ownerId.':'.$folder;
    }

    /**
     * @return array{0: int, 1: string}|null
     */
    public static function parseSharedPicker(?string $groupKey): ?array
    {
        if (null === $groupKey || !str_starts_with($groupKey, self::PICKER_PREFIX)) {
            return null;
        }
        $rest = substr($groupKey, strlen(self::PICKER_PREFIX));
        $pos = strpos($rest, ':');
        if (false === $pos) {
            return null;
        }
        $ownerRaw = substr($rest, 0, $pos);
        $folder = substr($rest, $pos + 1);
        if ('' === $ownerRaw || '' === $folder || !ctype_digit($ownerRaw)) {
            return null;
        }

        return [(int) $ownerRaw, $folder];
    }

    /**
     * @return list<RagScope>
     */
    private function sharedFolderScopes(int $userId, ?string $groupKey): array
    {
        $out = [];
        foreach ($this->sharesReaching($userId, KnowledgeFolderKind::KEY) as $share) {
            $permission = Permission::tryFrom($share->getPermission());
            if (null === $permission || !$permission->implies(Permission::Use)) {
                continue;
            }
            $parsed = KnowledgeFolderKind::parseId($share->getResourceId());
            if (null === $parsed) {
                continue;
            }
            [$ownerId, $folderKey] = $parsed;
            if (null !== $groupKey && $groupKey !== $folderKey) {
                continue;
            }
            $out[] = new RagScope($ownerId, $folderKey);
        }

        return $out;
    }

    /**
     * TASKPROMPT:{topic} of an assistant shared with "Can use".
     *
     * @return list<RagScope>
     */
    private function sharedAssistantFolderScopes(int $userId, ?string $groupKey): array
    {
        $out = [];
        foreach ($this->sharesReaching($userId, AssistantKind::KEY) as $share) {
            $permission = Permission::tryFrom($share->getPermission());
            if (null === $permission || !$permission->implies(Permission::Use)) {
                continue;
            }
            if (!ctype_digit($share->getResourceId())) {
                continue;
            }
            $prompt = $this->promptRepository->find((int) $share->getResourceId());
            if (!$prompt instanceof Prompt) {
                continue;
            }
            $folder = AssistantKind::knowledgeFolder($prompt->getTopic());
            if (null !== $groupKey && $groupKey !== $folder) {
                continue;
            }
            $out[] = new RagScope($prompt->getOwnerId(), $folder);
        }

        return $out;
    }

    /**
     * Files from conversations that currently reach this user with "Can use".
     *
     * A copy made with "continue as copy" stores {@see self::SHARED_FILE_REF}
     * so the UI can show the owner's attachments, but the ref alone never
     * widens a RAG scope: once the owner revokes the share, the files drop
     * out of the next search.
     *
     * @return list<RagScope>
     */
    private function sharedConversationFileScopes(int $userId, ?string $groupKey): array
    {
        $byOwnerFolder = [];
        $loose = [];

        foreach ($this->sharesReaching($userId, ConversationKind::KEY) as $share) {
            $permission = Permission::tryFrom($share->getPermission());
            if (null === $permission || !$permission->implies(Permission::Use)) {
                continue;
            }
            if (!ctype_digit($share->getResourceId())) {
                continue;
            }
            $chat = $this->chatRepository->find((int) $share->getResourceId());
            if (null === $chat) {
                continue;
            }
            $this->collectChatFiles((int) $chat->getId(), $byOwnerFolder, $loose);
        }

        $scopes = [];
        foreach ($byOwnerFolder as $key => $fileIds) {
            [$ownerId, $folder] = explode("\0", $key, 2);
            if (null !== $groupKey && $groupKey !== $folder) {
                continue;
            }
            $scopes[] = new RagScope((int) $ownerId, $folder, array_values(array_unique($fileIds)));
        }
        foreach ($loose as $ownerId => $fileIds) {
            if (null !== $groupKey) {
                continue;
            }
            $scopes[] = new RagScope((int) $ownerId, null, array_values(array_unique($fileIds)));
        }

        return $scopes;
    }

    /**
     * @param array<string, list<int>> $byOwnerFolder
     * @param array<int, list<int>>    $loose
     */
    private function collectChatFiles(int $chatId, array &$byOwnerFolder, array &$loose): void
    {
        /** @var list<Message> $messages */
        $messages = $this->messageRepository->findBy(['chatId' => $chatId]);
        foreach ($messages as $message) {
            foreach ($message->getFiles() as $file) {
                $this->indexFile($file, $byOwnerFolder, $loose);
            }
            $messageId = $message->getId();
            if (null === $messageId) {
                continue;
            }
            foreach ($this->fileRepository->findBy(['messageId' => $messageId]) as $file) {
                $this->indexFile($file, $byOwnerFolder, $loose);
            }
        }
    }

    /**
     * @param array<string, list<int>> $byOwnerFolder
     * @param array<int, list<int>>    $loose
     */
    private function indexFile(File $file, array &$byOwnerFolder, array &$loose): void
    {
        $id = (int) $file->getId();
        $ownerId = $file->getUserId();
        $folder = $file->getGroupKey();
        if (null !== $folder && '' !== $folder) {
            $byOwnerFolder[$ownerId."\0".$folder][] = $id;

            return;
        }
        $loose[$ownerId][] = $id;
    }

    private function canUseFolder(int $userId, int $ownerId, string $groupKey): bool
    {
        if ($ownerId === $userId) {
            return true;
        }
        $resourceId = KnowledgeFolderKind::resourceId($ownerId, $groupKey);
        if (null === KnowledgeFolderKind::parseId($resourceId)) {
            return false;
        }
        foreach ($this->sharesReaching($userId, KnowledgeFolderKind::KEY) as $share) {
            if ($share->getResourceId() !== $resourceId) {
                continue;
            }
            $permission = Permission::tryFrom($share->getPermission());
            if (null !== $permission && $permission->implies(Permission::Use)) {
                return true;
            }
        }

        return $this->canUseAgentFolder($userId, $ownerId, $groupKey);
    }

    /**
     * A published assistant shared at "Can use" carries its owner's knowledge
     * folders with it — the recipient searches them while chatting with that
     * assistant, and only those (what the published version declares).
     */
    private function canUseAgentFolder(int $userId, int $ownerId, string $groupKey): bool
    {
        foreach ($this->sharesReaching($userId, AgentKind::KEY) as $share) {
            $permission = Permission::tryFrom($share->getPermission());
            if (null === $permission || !$permission->implies(Permission::Use)) {
                continue;
            }
            if (!ctype_digit($share->getResourceId())) {
                continue;
            }
            $agent = $this->agentRepository->find((int) $share->getResourceId());
            if (!$agent instanceof Agent || $agent->getOwnerId() !== $ownerId || $agent->isArchived()) {
                continue;
            }
            $versionId = $agent->getPublishedVersionId();
            $version = null === $versionId ? null : $this->agentVersionRepository->find($versionId);
            if (!$version instanceof AgentVersion) {
                continue;
            }
            $folders = AgentKnowledgeFolders::ownerFolders($agent, new AgentDefinition($version->getDefinition()));
            if (in_array($groupKey, $folders, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<Share>
     */
    private function sharesReaching(int $userId, string $kind): array
    {
        $groupIds = array_map(
            static fn ($m): int => $m->getGroupId(),
            $this->groupMemberRepository->findByUserId($userId),
        );

        return $this->shareRepository->findForSubjects($userId, $groupIds, $kind);
    }

    /**
     * @param list<RagScope> $scopes
     *
     * @return list<RagScope>
     */
    private function dedupe(array $scopes): array
    {
        $seen = [];
        $out = [];
        foreach ($scopes as $scope) {
            $key = $scope->ownerId.'|'.($scope->groupKey ?? '').'|'.implode(',', $scope->fileIds).'|'.implode(',', $scope->exceptGroupKeys);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $out[] = $scope;
        }

        return $out;
    }
}
