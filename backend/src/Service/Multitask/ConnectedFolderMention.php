<?php

declare(strict_types=1);

namespace App\Service\Multitask;

use App\AI\Provider\ConnectedSystemSortVote;
use App\Entity\Message;
use App\Service\Agent\Policy\AssistantSkillGate;
use App\Service\Connection\PlannerChannel;
use App\Service\File\ConnectedFolderGuardCatalog;
use App\Service\Multitask\Plan\Capability;
use App\Service\Runtime\RuntimeProfile;
use Psr\Log\LoggerInterface;

/**
 * Whether a message names a connected folder the planner can read, or follows
 * a turn that read one.
 *
 * Only the planner can plan a `folder_fetch` step, so a single-step sorter
 * vote on "which files are in my Nextcloud?" ends in an answer that never
 * opened the folder. The folders are the ones `folder_fetch` offers: WebDAV
 * connections and linked clouds. Dropbox only takes files. No network call.
 */
final readonly class ConnectedFolderMention
{
    /** The channel key of a WebDAV folder whose product is not known. */
    private const GENERIC_KEY = 'folder';

    /**
     * The Connections page tells people to type the word "folder" for this
     * key. It is an everyday word too, so "a folder" or "a new folder" does
     * not count ("how do I delete a folder in Windows?").
     */
    private const GENERIC_FOLDER = '/(?<!\ba\s|\bany\s|\bnew\s|\bevery\s|\bempty\s|\banother\s)\bfolder\b'
        .'|\b(?:im|in\s+dem|aus\s+dem|(?:mein|unser|verbunden)\p{L}*)\s+(?:\p{L}+\s+)?ordner\b/iu';

    /**
     * Product names people use for a channel besides its key. An ownCloud
     * folder gets the key `nextcloud`
     * ({@see \App\Service\Connection\PlannerChannelCatalog::preferredKey()}).
     */
    private const PRODUCT_NAMES = [
        'nextcloud' => ['ownCloud'],
        self::GENERIC_KEY => ['WebDAV', 'Nextcloud', 'ownCloud', 'OpenCloud'],
    ];

    public function __construct(
        private ConnectedFolderGuardCatalog $folders,
        private TaskPlanStore $plans,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param array<string, mixed> $classification
     */
    public function namedOrContinued(?int $userId, Message $message, array $classification): bool
    {
        $folders = $this->readableFolders($userId, $classification);
        if ([] === $folders) {
            return false;
        }

        foreach ($folders as $folder) {
            if (self::names($folder, (string) $message->getText())) {
                $this->logger->info('ConnectedFolderMention: message names a connected folder, planning anyway', [
                    'user_id' => $userId,
                    'channel' => $folder->key,
                ]);

                return true;
            }
        }

        $chatId = $message->getChatId();
        $messageId = $message->getId();
        if (null === $chatId || null === $messageId || !$this->plans->previousTurnReadFolder($chatId, $messageId)) {
            return false;
        }

        $this->logger->info('ConnectedFolderMention: message follows a turn that read a folder, planning anyway', [
            'user_id' => $userId,
            'chat_id' => $chatId,
        ]);

        return true;
    }

    private static function names(PlannerChannel $folder, string $text): bool
    {
        // A second folder of the same product is `nextcloud-2`.
        $product = (string) preg_replace('/-\d+$/', '', $folder->key);
        foreach ([$folder->label, $folder->key, $product, ...(self::PRODUCT_NAMES[$product] ?? [])] as $name) {
            if (self::GENERIC_KEY !== mb_strtolower($name) && ConnectedSystemSortVote::containsWord($text, $name)) {
                return true;
            }
        }

        return self::GENERIC_KEY === $product && 1 === preg_match(self::GENERIC_FOLDER, $text);
    }

    /**
     * @param array<string, mixed> $classification
     *
     * @return list<PlannerChannel>
     */
    private function readableFolders(?int $userId, array $classification): array
    {
        if (null === $userId || $userId <= 0) {
            return [];
        }
        $profile = $classification['runtime_profile'] ?? null;
        if ($profile instanceof RuntimeProfile && !AssistantSkillGate::allows($profile, Capability::FolderFetch->value)) {
            return [];
        }

        try {
            return array_values(array_filter(
                $this->folders->folderSourcesForUser($userId),
                static fn (PlannerChannel $folder): bool => in_array(Capability::FolderFetch->value, $folder->capabilities, true),
            ));
        } catch (\Throwable $e) {
            $this->logger->warning('ConnectedFolderMention: lookup failed', [
                'user_id' => $userId,
                'error' => $e->getMessage(),
            ]);

            return [];
        }
    }
}
