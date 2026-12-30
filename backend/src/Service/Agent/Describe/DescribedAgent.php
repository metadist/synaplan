<?php

declare(strict_types=1);

namespace App\Service\Agent\Describe;

use App\Entity\Agent;

/** The draft made from a sentence, and what the person still has to look at. */
final readonly class DescribedAgent
{
    /** The sentence could not be read, so it became the instructions as it stands. */
    public const AS_TYPED = 'as_typed';
    /** The plan has no room for the question to the model, so the sentence stands as it was typed. */
    public const ALLOWANCE_USED = 'allowance_used';
    /** A schedule cannot run at the times asked for; the closest ones are set. */
    public const CLOSEST_TIMES = 'closest_times';
    /** Tasks are turned off here, so nothing runs by itself. */
    public const NO_SCHEDULES = 'no_schedules';
    /** No mailbox is connected yet. */
    public const CONNECT_MAILBOX = 'connect_mailbox';
    /** Several mailboxes are connected, and a sentence does not say which. */
    public const CHOOSE_MAILBOX = 'choose_mailbox';
    /** A sender was named without an address, and only an address is exact. */
    public const ADD_SENDER = 'add_sender';
    /** The result was wanted by mail, and what a mail starts puts it into a chat. */
    public const RESULT_IN_CHAT = 'result_in_chat';

    public const OPEN_POINTS = [
        self::AS_TYPED, self::ALLOWANCE_USED, self::CLOSEST_TIMES, self::NO_SCHEDULES,
        self::CONNECT_MAILBOX, self::CHOOSE_MAILBOX, self::ADD_SENDER, self::RESULT_IN_CHAT,
    ];

    /**
     * @param list<string>                                                                $openPoints of {@see OPEN_POINTS}
     * @param array{instruction: string, from: list<string>, contains: list<string>}|null $mail       what to do with which mails, while the mailbox is not chosen
     */
    public function __construct(public Agent $agent, public array $openPoints, public ?array $mail = null)
    {
    }
}
