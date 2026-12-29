<?php

declare(strict_types=1);

namespace App\Service\SavedTask;

/**
 * A Saved Task run that was not started. The message is the English line for
 * the log; a person reads the sentence of the reason in their own language
 * ({@see SavedTaskWording::refusal()}).
 */
final class SavedTaskDisabledException extends \RuntimeException
{
    public const FEATURE_OFF = 'feature_off';
    public const TASK_OFF = 'task_off';
    public const AGENT_PAUSED = 'agent_paused';
    public const AGENT_ARCHIVED = 'agent_archived';
    public const NO_ACCOUNT = 'no_account';

    private const IN_THE_LOG = [
        self::FEATURE_OFF => 'Saved Tasks are turned off',
        self::TASK_OFF => 'This task is turned off.',
        self::AGENT_PAUSED => 'This agent is paused.',
        self::AGENT_ARCHIVED => 'This agent is archived.',
        self::NO_ACCOUNT => 'This account cannot run Saved Tasks',
    ];

    /** One of the constants, or the message itself when the refusal has no constant. */
    public readonly string $reason;

    public function __construct(string $reason = self::FEATURE_OFF)
    {
        $this->reason = $reason;
        parent::__construct(self::IN_THE_LOG[$reason] ?? $reason);
    }
}
