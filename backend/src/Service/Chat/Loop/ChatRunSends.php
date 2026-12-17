<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

/**
 * What a run sends out of its chat: files into a connected folder
 * ({@see ChatRunFolders}) or a linked cloud ({@see ChatRunPlatform}),
 * calendar entries ({@see ChatRunCalendar}), a mail ({@see ChatRunMail}),
 * a public link ({@see ChatRunShareLink}) and a Notion page
 * ({@see ChatRunNotion}). Each passes the approval policy first (§0 #187).
 */
final readonly class ChatRunSends
{
    public const NAMES = [
        ChatRunFolders::NAME,
        ChatRunCalendar::NAME,
        ChatRunMail::NAME,
        ChatRunShareLink::NAME,
        ChatRunPlatform::NAME,
        ChatRunNotion::NAME,
    ];

    public function __construct(
        private ChatRunFolders $folders,
        private ChatRunCalendar $calendar,
        private ChatRunMail $mail,
        private ChatRunShareLink $shareLink,
        private ChatRunPlatform $platform,
        private ChatRunNotion $notion,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function declarations(ChatRunScope $scope): array
    {
        $platform = $this->platform->declaration($scope);
        $notion = $this->notion->declaration($scope);

        return [
            $this->folders->declaration($scope),
            $this->calendar->declaration($scope),
            $this->mail->declaration($scope),
            $this->shareLink->declaration(),
            ...(null === $platform ? [] : [$platform]),
            ...(null === $notion ? [] : [$notion]),
        ];
    }

    /** @param array<string, mixed> $args */
    public function run(ChatRunScope $scope, ChatRunState $state, string $name, array $args, ?int $approvalId): ChatToolResult
    {
        return match ($name) {
            ChatRunCalendar::NAME => $this->calendar->run($scope, $state, $args, $approvalId),
            ChatRunMail::NAME => $this->mail->run($scope, $state, $args, $approvalId),
            ChatRunShareLink::NAME => $this->shareLink->run($scope, $state, $args, $approvalId),
            ChatRunPlatform::NAME => $this->platform->run($scope, $state, $args, $approvalId),
            ChatRunNotion::NAME => $this->notion->run($scope, $state, $args, $approvalId),
            default => $this->folders->run($scope, $state, $args, $approvalId),
        };
    }
}
