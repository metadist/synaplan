<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\Entity\File;
use App\Repository\ChatFileRepository;
use App\Service\File\FilePublicLinks;
use App\Service\Tool\Source\ChatRunSendToolSource;
use App\Service\Tool\ToolDescriptor;

/**
 * A run makes a public link to a file of its chat: anyone with the link
 * downloads the file until it ends. Only the person's own file gets one,
 * and every link asks first, even after "Always allow" for other sends
 * (§0 #187). The person revokes it under Files with the file's Share action.
 */
final readonly class ChatRunShareLink
{
    public const NAME = 'share_link';

    public const MAX_DAYS = 30;
    public const DEFAULT_DAYS = 7;

    public const NO_FILE = 'Pass the file_id of the file to share. Use list_files to find it. No link was made.';
    public const NOT_IN_CHAT = 'There is no file with this file_id in this chat. Use list_files to find it. No link was made.';
    public const NOT_OWN = 'Only a file of the person\'s own can get a public link; this one belongs to someone else in the project. No link was made.';
    public const BLOCKED = 'This file was removed from sharing after a content report and cannot get a public link. No link was made. Tell the person to contact support if they think this is a mistake.';
    public const NOT_AVAILABLE = 'Public links are not available for this account. No link was made.';

    public function __construct(
        private ChatFileRepository $files,
        private FilePublicLinks $links,
        private ChatRunSendGate $gate,
    ) {
    }

    /** @return array<string, mixed> */
    public function declaration(): array
    {
        return [
            'type' => 'function',
            'function' => [
                'name' => self::NAME,
                'description' => 'Make a public link to a file of this chat: anyone with the link downloads the file until it ends. Use it only when the person asks for a link to share. '
                    .'The person always approves first. A new link replaces the file\'s old one, and the person revokes it under Files with the file\'s Share action.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'file_id' => ['type' => 'integer', 'description' => 'file_id of the file, from create_document or list_files.'],
                        'days' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_DAYS, 'description' => 'Days until the link ends. Default 7, at most 30.'],
                    ],
                    'required' => ['file_id'],
                ],
            ],
        ];
    }

    /** @param array<string, mixed> $args */
    public function run(ChatRunScope $scope, ChatRunState $state, array $args, ?int $approvalId = null): ChatToolResult
    {
        $tool = ChatRunSendToolSource::SHARE_LINK;
        $args = $this->gate->arguments($state, $tool, $args, $approvalId);
        if ($args instanceof ChatToolResult) {
            return $args;
        }

        $userId = (int) $scope->user->getId();
        $id = ChatRunSendGate::ids($args['file_id'] ?? null)[0] ?? 0;
        if ($id <= 0) {
            return ChatToolResult::failed(self::NO_FILE);
        }
        $file = $scope->file($this->files, $id);
        if (!$file instanceof File) {
            return ChatToolResult::failed(self::NOT_IN_CHAT);
        }
        if ($file->getUserId() !== $userId) {
            return ChatToolResult::failed(self::NOT_OWN);
        }
        if ($this->links->isBlocked($file)) {
            return ChatToolResult::failed(self::BLOCKED);
        }
        $days = \is_int($args['days'] ?? null) || (\is_string($args['days'] ?? null) && ctype_digit($args['days'])) ? (int) $args['days'] : self::DEFAULT_DAYS;
        $days = max(1, min(self::MAX_DAYS, $days));

        $descriptor = $this->gate->descriptor($userId, $tool);
        if (!$descriptor instanceof ToolDescriptor) {
            return ChatToolResult::failed(self::NOT_AVAILABLE);
        }
        $waits = $this->gate->decide($scope, $state, $descriptor, [
            'file' => $file->getFileName(),
            'file_id' => $id,
            'days' => $days,
        ], null !== $approvalId, self::NOT_AVAILABLE, asksEveryTime: true);
        if (null !== $waits) {
            return $waits;
        }

        $began = hrtime(true);
        $link = $this->links->open($file, $days);
        $this->gate->ran($descriptor, $state, true, $began, $approvalId);

        $until = date('Y-m-d H:i', (int) $link->getExpires());
        $url = $this->links->url($link);

        return ChatToolResult::text(sprintf(
            'Public link to %s, valid for %d days (until %s UTC): %s Give the person this link exactly. Anyone with it can download the file; the person revokes it under Files with the file\'s Share action.',
            $file->getFileName(),
            $days,
            $until,
            $url,
        ))->shownAs(ChatRunStepText::PublicLink->in($state->locale, $file->getFileName()), $url, ChatRunStepText::ValidUntil->in($state->locale, $until))->named('Public link', 'skill');
    }
}
