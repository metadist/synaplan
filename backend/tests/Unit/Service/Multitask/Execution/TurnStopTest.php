<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Multitask\Execution;

use App\Entity\Message;
use App\Service\Exception\StreamCancelledException;
use App\Service\Media\MediaCancellationStore;
use App\Service\Multitask\Execution\NodeContext;
use App\Service\Multitask\Execution\TurnStop;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class TurnStopTest extends TestCase
{
    private MediaCancellationStore $stops;

    protected function setUp(): void
    {
        $this->stops = new MediaCancellationStore(new ArrayAdapter());
    }

    public function testAStoppedTurnEndsTheStep(): void
    {
        $this->stops->requestCancel(1, 'track-7');

        $this->expectException(StreamCancelledException::class);

        (new TurnStop($this->stops))->check($this->context(['track_id' => 'track-7']));
    }

    public function testATurnThatRunsIsLeftAlone(): void
    {
        $this->stops->requestCancel(1, 'track-8');
        $this->stops->requestCancel(2, 'track-7');
        $stop = new TurnStop($this->stops);

        $stop->check($this->context(['track_id' => 'track-7']));
        $stop->check($this->context(['track_id' => 7]));
        $stop->check($this->context([]));
        $stop->check($this->context(['track_id' => ' ']));

        $this->addToAssertionCount(1);
    }

    public function testAStepStoppedOnItsOwnDoesNotEndTheTurn(): void
    {
        $this->stops->requestCancel(1, 'track-7', 'n2');

        (new TurnStop($this->stops))->check($this->context(['track_id' => 'track-7']));

        $this->addToAssertionCount(1);
    }

    /**
     * @param array<string, mixed> $options
     */
    private function context(array $options): NodeContext
    {
        $message = new Message();
        $message->setText('Write the plan as a Word file');
        $message->setUserId(1);

        return new NodeContext($message, [], 1, ['language' => 'en'], $options);
    }
}
