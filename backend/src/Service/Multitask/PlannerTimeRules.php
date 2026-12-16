<?php

declare(strict_types=1);

namespace App\Service\Multitask;

/**
 * How the planner turns the clock into calendar fields.
 *
 * The rules are the same on every call, so they stay in the planner's system
 * prompt. The clock itself changes every minute and rides in the turn
 * context of the current message instead ({@see \App\Service\Prompt\TurnContextBlock}),
 * so the system prompt and the thread before the message stay one cacheable
 * prefix from call to call.
 */
final class PlannerTimeRules
{
    private function __construct()
    {
    }

    public static function forSystemPrompt(): string
    {
        return implode("\n", [
            '## Dates and times',
            'The current message begins with the user\'s current date and time and the time the message was received.',
            'For a calendar/meeting request, emit a "calendar_event" node with an absolute "start" as an ISO-8601 LOCAL datetime in the user\'s local timezone given there, plus the matching IANA "timezone" string. Do NOT convert the time to UTC and do NOT emit "UTC" unless that is genuinely the user\'s timezone.',
            'If the user did not name a clock time (an hour of day — "tomorrow" or "Freitag" alone is not enough), do NOT invent 09:00 or any other hour and do NOT emit calendar_event. Ask for the time in the same language as the latest user message. The one exception is an attached file that holds the time: then emit calendar_event without "start", depending on the file_analysis step that reads the file.',
            'The plan "language" field must match the latest user message, not the UI locale. A German request gets "de" even when the product UI is English.',
            'When a calendar_event node is emitted, set compose_reply inputs.text to "$nX.text" so the runner\'s confirmation (date, time, duration) is what the user sees.',
        ]);
    }
}
