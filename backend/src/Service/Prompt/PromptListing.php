<?php

declare(strict_types=1);

namespace App\Service\Prompt;

use App\Entity\Prompt;
use App\Entity\User;
use App\Repository\PromptRepository;
use App\Service\Iam\IamConfig;

/**
 * Which prompts an account sees in its prompt list, one per topic.
 *
 * - Every system prompt, in every language.
 * - The account's own prompts, also in every language: an override must
 *   stay visible when the UI language changes, otherwise it is hidden and
 *   creating it again answers 409. A prompt of the account replaces the
 *   system prompt of its topic.
 * - With sharing on, prompts others shared with the account, for topics
 *   the list does not hold yet.
 */
final readonly class PromptListing
{
    public function __construct(
        private PromptRepository $promptRepository,
        private IamConfig $iamConfig,
    ) {
    }

    /**
     * @return list<array{prompt: Prompt, isDefault: bool, isUserOverride: bool}> in the order of the list
     */
    public function forUser(User $user): array
    {
        $userId = (int) $user->getId();
        $byTopic = [];

        foreach ($this->promptRepository->findSystemForListing() as $prompt) {
            $byTopic[$prompt->getTopic()] = ['prompt' => $prompt, 'isDefault' => true, 'isUserOverride' => false];
        }

        foreach ($this->promptRepository->findOwnedForListing($userId) as $prompt) {
            $topic = $prompt->getTopic();
            $byTopic[$topic] = ['prompt' => $prompt, 'isDefault' => false, 'isUserOverride' => isset($byTopic[$topic])];
        }

        if ($this->iamConfig->isSharingEnabled($userId)) {
            foreach ($this->promptRepository->findAllForUser($userId) as $prompt) {
                if ($prompt->getOwnerId() === $userId || 0 === $prompt->getOwnerId() || isset($byTopic[$prompt->getTopic()])) {
                    continue;
                }
                $byTopic[$prompt->getTopic()] = ['prompt' => $prompt, 'isDefault' => false, 'isUserOverride' => false];
            }
        }

        return array_values($byTopic);
    }
}
