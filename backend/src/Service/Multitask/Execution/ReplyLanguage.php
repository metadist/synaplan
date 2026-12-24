<?php

declare(strict_types=1);

namespace App\Service\Multitask\Execution;

use App\Model\AccountLanguage;

/**
 * The language of the sentences a run writes itself: that a step waits, that
 * a step failed, that the answer could not be finished.
 *
 * A chat turn answers in the language of the message. A Saved Task run has no
 * such message: its text is the task's instruction, written once, and nobody
 * typed it now. Its sentences follow the account language of the task's
 * owner, as the refusals of its steps do.
 */
final class ReplyLanguage
{
    /** Run option: the stored account language of the owner of a Saved Task run. */
    public const ACCOUNT_OPTION = 'account_language';

    private const FALLBACK = 'en';

    public static function of(NodeContext $context): string
    {
        if (true === ($context->options['saved_task'] ?? false)) {
            $account = AccountLanguage::normalize($context->options[self::ACCOUNT_OPTION] ?? null);
            if (null !== $account) {
                return $account;
            }
        }
        $classified = $context->classification['language'] ?? null;

        return is_string($classified) ? $classified : ($context->message->getLanguage() ?: self::FALLBACK);
    }

    /**
     * The option for a run of this owner. An account without a stored
     * language adds nothing, and the run keeps the language of its message.
     *
     * @return array<string, string>
     */
    public static function optionFor(?string $accountLanguage): array
    {
        $language = AccountLanguage::normalize($accountLanguage);

        return null === $language ? [] : [self::ACCOUNT_OPTION => $language];
    }
}
