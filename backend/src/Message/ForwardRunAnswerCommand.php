<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Sends the posted answer of a chat run to the channel its chat comes from.
 */
final readonly class ForwardRunAnswerCommand
{
    /**
     * @param string $text   the whole answer, with what earlier runs wrote into the same message
     * @param int    $goesOn how many characters of it a run that goes on starts its own answer with
     */
    public function __construct(
        public string $runId,
        public int $messageId,
        public string $text,
        public int $goesOn,
    ) {
    }
}
