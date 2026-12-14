<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\ForgetIncognitoSession;
use App\Service\Chat\Loop\IncognitoSessionKeeper;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class ForgetIncognitoSessionHandler
{
    public function __construct(private IncognitoSessionKeeper $keeper)
    {
    }

    public function __invoke(ForgetIncognitoSession $message): void
    {
        $this->keeper->forget($message->userId, $message->session, $message->token);
    }
}
