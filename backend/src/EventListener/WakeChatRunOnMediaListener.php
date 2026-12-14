<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Service\Chat\Loop\ChatRunMediaWake;
use App\Service\Media\MediaJobTerminalEvent;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * A picture, film or speech a chat run started has ended: wake the run if
 * it waits for it. A failure here never undoes the job's delivery; the run
 * reaper checks waiting runs on every tick.
 */
#[AsEventListener]
final readonly class WakeChatRunOnMediaListener
{
    public function __construct(
        private ChatRunMediaWake $wake,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(MediaJobTerminalEvent $event): void
    {
        $run = $event->job->chatRun();
        if (null === $run) {
            return;
        }
        try {
            $this->wake->jobEnded($run['run'], $event->job->getUserId());
        } catch (\Throwable $e) {
            $this->logger->warning('A chat run was not woken after its media job ended', ['run_id' => $run['run'], 'exception' => $e]);
        }
    }
}
