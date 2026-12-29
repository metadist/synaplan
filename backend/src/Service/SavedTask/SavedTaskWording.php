<?php

declare(strict_types=1);

namespace App\Service\SavedTask;

use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * What a Saved Task run tells its owner, in the account language: the
 * sentence in the run history, in the "Run now" toast and in the mails. A run
 * keeps the sentence it was given, so the language is the owner's at the time
 * of the run. A sentence a provider or a tool wrote goes in as it came.
 */
final readonly class SavedTaskWording
{
    private const DOMAIN = 'approvals';

    private const PREFIX = 'approval.task_run.';

    /** The refusals that have a sentence of their own, and where it is kept. */
    private const REFUSALS = [
        SavedTaskDisabledException::FEATURE_OFF => self::PREFIX.'refused.feature_off',
        SavedTaskDisabledException::TASK_OFF => self::PREFIX.'refused.task_off',
        SavedTaskDisabledException::AGENT_PAUSED => self::PREFIX.'refused.agent_paused',
        SavedTaskDisabledException::AGENT_ARCHIVED => self::PREFIX.'refused.agent_archived',
        SavedTaskDisabledException::NO_ACCOUNT => 'approval.refusal.no_account',
    ];

    public function __construct(
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * @param string                $sentence the key below `approval.task_run`
     * @param string|null           $locale   the owner's account language; English when nobody is known
     * @param array<string, string> $values   placeholder name => value
     */
    public function say(string $sentence, ?string $locale, array $values = []): string
    {
        $parameters = [];
        foreach ($values as $name => $value) {
            $parameters['%'.$name.'%'] = $value;
        }

        return $this->translator->trans(self::PREFIX.$sentence, $parameters, self::DOMAIN, $locale ?? 'en');
    }

    /** Why a run was not started. A refusal without a sentence of its own is shown as it came. */
    public function refusal(SavedTaskDisabledException $refusal, ?string $locale): string
    {
        $key = self::REFUSALS[$refusal->reason] ?? null;

        return null === $key ? $refusal->getMessage() : $this->translator->trans($key, [], self::DOMAIN, $locale ?? 'en');
    }
}
