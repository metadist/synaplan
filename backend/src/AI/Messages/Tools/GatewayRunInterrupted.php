<?php

declare(strict_types=1);

namespace App\AI\Messages\Tools;

use App\AI\Messages\MessagesUsage;

/**
 * A tool loop of the Messages gateway that ended by a failure after at least
 * one round was answered (#4140).
 *
 * The gateway writes its usage row after the whole run, so a failure in a
 * later round used to lose the rounds before it: the operator paid the
 * provider for them and the account was charged nothing. The loop hands the
 * usage of those rounds out with the failure. The gateway bills it and goes
 * on with {@see $cause}, so the client is told what it was told before.
 */
final class GatewayRunInterrupted extends \RuntimeException
{
    /** What the metadata of the usage row says under `status`, next to the `cancelled` of a stopped stream. */
    public const ROW_STATUS = 'interrupted';

    public function __construct(
        public readonly MessagesUsage $usage,
        public readonly \Throwable $cause,
    ) {
        parent::__construct($cause->getMessage(), 0, $cause);
    }

    /**
     * The failure as it came when no round was answered before it, and the
     * failure with the usage of those rounds otherwise.
     */
    public static function after(MessagesUsage $soFar, \Throwable $failure): \Throwable
    {
        return $soFar->shouldMeter() ? new self($soFar, $failure) : $failure;
    }
}
