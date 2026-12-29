<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Memory;

use App\Entity\Message;
use App\Repository\UserMemoryRepository;
use App\Service\Memory\MemoryCitationFilter;
use App\Service\Project\ProjectMemoryWall;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * #3527: an answer does not keep the citation of a memory that is gone.
 */
final class MemoryCitationFilterTest extends TestCase
{
    private const USER_ID = 7;

    public function testAnAnswerWithoutCitationsIsNotLookedAt(): void
    {
        self::assertSame('Grün. [Message:12]', $this->filter($this->neverAsked())->dropGone('Grün. [Message:12]', $this->question(), []));
    }

    public function testACitationOfALoadedMemoryNeedsNoLookup(): void
    {
        $text = 'Deine Lieblingsfarbe ist grün. [Memory:42]';

        self::assertSame($text, $this->filter($this->neverAsked())->dropGone($text, $this->question(), [['id' => 42, 'key' => 'favorite_color']]));
    }

    public function testACitationOfADeletedMemoryIsTakenOut(): void
    {
        self::assertSame(
            'Deine Lieblingsfarbe ist Teal. Du wohnst in Berlin. [Memory:42]',
            $this->filter($this->storing(self::USER_ID, [1796649562357527], []))->dropGone(
                'Deine Lieblingsfarbe ist Teal. [Memory:1796649562357527] Du wohnst in Berlin. [Memory:42]',
                $this->question(),
                [['id' => 42]],
            ),
        );
    }

    public function testACitationOfAMemoryThatStillExistsStaysThoughTheTurnDidNotLoadIt(): void
    {
        self::assertSame(
            'Teal. Berlin [Memory:43].',
            $this->filter($this->storing(self::USER_ID, [42, 43], [43]))
                ->dropGone('Teal [Memory:42]. Berlin [Memory:43].', $this->question(), []),
        );
    }

    public function testAnIdTheModelCutShortCountsAsTheLoadedMemoryItStarts(): void
    {
        $text = 'Grün. [Memory:1796649562...]';

        self::assertSame($text, $this->filter($this->neverAsked())->dropGone($text, $this->question(), [['id' => 1796649562357527]]));
    }

    public function testAShortIdIsNoPrefixOfALoadedOne(): void
    {
        self::assertSame(
            'Grün.',
            $this->filter($this->storing(self::USER_ID, [17], []))->dropGone('Grün. [Memory:17]', $this->question(), [['id' => 1796649562357527]]),
        );
    }

    public function testANumberNoIdCanHoldIsTakenOutWithoutALookup(): void
    {
        self::assertSame(
            'Grün.',
            $this->filter($this->neverAsked())->dropGone('Grün. [Memory:99999999999999999999999]', $this->question(), []),
        );
    }

    public function testBehindTheProjectWallNoMemoryIsRead(): void
    {
        $wall = $this->createStub(ProjectMemoryWall::class);
        $wall->method('holds')->willReturn(true);

        self::assertSame('Teal. [Memory:42]', $this->filter($this->neverAsked(), $wall)->dropGone('Teal. [Memory:42]', $this->question(), []));
    }

    public function testAFailedLookupKeepsTheAnswerAsItIs(): void
    {
        $memories = $this->createStub(UserMemoryRepository::class);
        $memories->method('filterActiveIds')->willThrowException(new \RuntimeException('database gone'));

        self::assertSame('Teal. [Memory:42]', $this->filter($memories)->dropGone('Teal. [Memory:42]', $this->question(), []));
    }

    public function testTheMemoriesOfThePersonWhoAskedAreMeant(): void
    {
        $question = $this->question();
        $question->setAuthorId(11);

        self::assertSame('Teal. [Memory:42]', $this->filter($this->storing(11, [42], [42]))->dropGone('Teal. [Memory:42]', $question, []));
    }

    private function filter(UserMemoryRepository $memories, ?ProjectMemoryWall $wall = null): MemoryCitationFilter
    {
        return new MemoryCitationFilter($memories, $wall ?? $this->createStub(ProjectMemoryWall::class), new NullLogger());
    }

    private function neverAsked(): UserMemoryRepository
    {
        $memories = $this->createMock(UserMemoryRepository::class);
        $memories->expects(self::never())->method('filterActiveIds');

        return $memories;
    }

    /**
     * @param list<int> $asked
     * @param list<int> $stored
     */
    private function storing(int $userId, array $asked, array $stored): UserMemoryRepository
    {
        $memories = $this->createMock(UserMemoryRepository::class);
        $memories->expects(self::once())->method('filterActiveIds')->with($userId, $asked)->willReturn($stored);

        return $memories;
    }

    private function question(): Message
    {
        $message = new Message();
        $message->setUserId(self::USER_ID);

        return $message;
    }
}
