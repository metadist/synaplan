<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\SavedTask;

use App\Entity\User;
use App\Repository\SavedTaskRunRepository;
use App\Repository\UserRepository;
use App\Service\SavedTask\SavedTaskAbandonedRuns;
use App\Tests\Support\ApprovalsTranslator;
use PHPUnit\Framework\TestCase;

/**
 * A run that lost its process says so in the language of the task's owner
 * (#4136).
 */
final class SavedTaskAbandonedRunsTest extends TestCase
{
    private const GERMAN = 'Dieser Lauf wurde unterbrochen, zum Beispiel durch einen Neustart des Servers, und nicht beendet. Was er schon erledigt hatte, bleibt erledigt. Mit „Jetzt ausführen“ startest du ihn neu.';
    private const ENGLISH = 'This run was interrupted, for example by a server restart, and did not finish. Anything it had already done stays done. Use Run now to start it again.';

    public function testEachOwnerReadsTheSentenceInTheirLanguage(): void
    {
        $cutoff = new \DateTimeImmutable('2026-10-05 05:30:00', new \DateTimeZone('UTC'));
        $calls = [];
        $runs = $this->createStub(SavedTaskRunRepository::class);
        // Owner 4 has no account any more.
        $runs->method('ownersOfAbandoned')->willReturn([1, 2, 3, 4]);
        $runs->method('failAbandoned')->willReturnCallback(function (\DateTimeImmutable $before, string $error, ?array $ownerIds = null) use (&$calls, $cutoff): int {
            self::assertSame($cutoff, $before);
            $calls[] = [$error, $ownerIds];

            return null === $ownerIds ? 1 : count($ownerIds);
        });
        $users = $this->createStub(UserRepository::class);
        $users->method('find')->willReturnCallback(fn (int $id): ?User => match ($id) {
            1, 3 => $this->owner('de'),
            2 => $this->owner('en'),
            default => null,
        });

        $ended = (new SavedTaskAbandonedRuns($runs, $users, ApprovalsTranslator::taskWording()))->end($cutoff);

        self::assertSame([
            [self::GERMAN, [1, 3]],
            [self::ENGLISH, [2, 4]],
            // Last, the runs whose task is gone.
            [self::ENGLISH, null],
        ], $calls);
        self::assertSame(5, $ended);
    }

    public function testWithoutAbandonedRunsOfAnOwnerOnlyTheRestIsSwept(): void
    {
        $calls = [];
        $runs = $this->createStub(SavedTaskRunRepository::class);
        $runs->method('ownersOfAbandoned')->willReturn([]);
        $runs->method('failAbandoned')->willReturnCallback(function (\DateTimeImmutable $before, string $error, ?array $ownerIds = null) use (&$calls): int {
            $calls[] = $ownerIds;

            return 0;
        });

        $ended = (new SavedTaskAbandonedRuns($runs, $this->createStub(UserRepository::class), ApprovalsTranslator::taskWording()))
            ->end(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));

        self::assertSame([null], $calls);
        self::assertSame(0, $ended);
    }

    private function owner(string $locale): User
    {
        $owner = $this->createStub(User::class);
        $owner->method('getLocale')->willReturn($locale);

        return $owner;
    }
}
