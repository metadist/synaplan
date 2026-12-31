<?php

declare(strict_types=1);

namespace App\Service\Chat\Erasure;

use App\Repository\DesktopJobRepository;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * What the chat asked a computer of the person to do, and what came back. A
 * job that waits does not run any more. A computer that works on one can
 * finish it, and its result is refused, as after a cancelled job.
 *
 * Runs while the messages are still there, because a job can name one only.
 */
#[AsTaggedItem(priority: 74)]
final readonly class ChatDesktopJobEraser implements ChatDataEraserInterface
{
    public function __construct(
        private DesktopJobRepository $jobs,
    ) {
    }

    public function erase(ChatErasure $erasure): void
    {
        $this->jobs->deleteOfChats($erasure->chatIds);
    }

    public static function covers(): array
    {
        return ['BDESKTOPJOBS'];
    }
}
