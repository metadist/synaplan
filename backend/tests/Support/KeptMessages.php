<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * A queue that keeps its messages, so the test decides when one is handled.
 */
final class KeptMessages implements MessageBusInterface
{
    /** @var list<object> */
    public array $sent = [];

    public function dispatch(object $message, array $stamps = []): Envelope
    {
        $this->sent[] = $message;

        return new Envelope($message, $stamps);
    }
}
