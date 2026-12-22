<?php

declare(strict_types=1);

namespace App\Service\Multitask\Skill;

use App\Service\Multitask\Plan\Capability;

/**
 * What the planner is told about skills that are switched off for the
 * account. Without it the capability is only missing from the list: no step
 * is planned and nobody tells the person why. The note is read by the
 * planner model alone, so it is best effort; a step planned anyway is
 * refused by its runner with the same message.
 */
final class SwitchedOffSkillsNote
{
    /** What a person calls each skill they decide on, as on the Skills page. */
    private const LABELS = [
        Capability::CalendarEvent->value => 'calendar entry',
        Capability::EmailMe->value => 'send mail',
        Capability::SaveToFolder->value => 'save to a folder',
        Capability::SaveToNotion->value => 'save to Notion',
    ];

    // Capability names are in backticks: a quoted name is how the list offers one.
    private const NOTE = <<<'TXT'
        Switched off for this account, NOT available: %s.
        NEVER plan a switched-off capability, whatever another rule or an example says, and do not reach the same result with another capability. When the message asks for one, plan the rest of the request as usual and end with a `compose_reply` reply node: its `inputs.text` is the answer so far (for example `$n1.text`) followed by one sentence, in the language of the user's message, that says this skill is switched off and that the setting is on the Skills page: [Skills](/skills). When nothing else was asked, that sentence is the whole reply. Never say that something was sent, saved or entered.
        TXT;

    public static function labelFor(string $capability): ?string
    {
        return self::LABELS[$capability] ?? null;
    }

    /**
     * @param list<string> $capabilities capability values, in the order of the list
     */
    public static function render(array $capabilities): string
    {
        $named = array_map(
            static fn (string $capability): string => sprintf('`%s` (%s)', $capability, self::LABELS[$capability] ?? $capability),
            $capabilities,
        );

        return sprintf(self::NOTE, implode(', ', $named));
    }
}
