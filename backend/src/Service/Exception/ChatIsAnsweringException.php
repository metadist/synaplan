<?php

declare(strict_types=1);

namespace App\Service\Exception;

/**
 * Another answer is being written in the chat, and this request cannot wait for its turn.
 */
final class ChatIsAnsweringException extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('Another answer is being written in this chat');
    }
}
