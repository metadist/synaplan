<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Loop;

use App\Entity\Chat;
use App\Entity\ProjectItem;
use App\Entity\User;
use App\Service\Chat\Loop\ChatRunProjectNotes;
use App\Service\Chat\Loop\ChatRunScope;
use App\Service\Chat\Loop\RegistryChatRunToolbox;
use App\Service\Project\Board\ProjectNotes;
use App\Service\Project\ProjectTurnContext;
use App\Service\Tool\Execution\ToolLimits;
use PHPUnit\Framework\TestCase;

/**
 * The notes that did not fit into the prompt stay readable word for word:
 * found by their words or read in sections.
 */
final class ChatRunProjectNotesTest extends TestCase
{
    private ChatRunProjectNotes $tool;

    protected function setUp(): void
    {
        $this->tool = new ChatRunProjectNotes();
    }

    public function testItIsOfferedOnlyWhileNotesAreLeftOut(): void
    {
        self::assertCount(1, $this->tool->declarations($this->scope($this->notes(50, 40))));

        $none = [
            'all notes are in the prompt' => $this->scope($this->notes(50, null)),
            'the board is off or there is no note' => $this->scope(null),
            'a chat outside a project' => new ChatRunScope($this->user(), new Chat(), null),
            'an incognito run' => new ChatRunScope($this->user(), null, $this->scope($this->notes(50, 40))->project, 'session-1'),
        ];
        foreach ($none as $why => $scope) {
            self::assertSame([], $this->tool->declarations($scope), $why);
            $result = $this->tool->run($scope, ['query' => 'bed']);
            self::assertTrue($result->failed, $why);
            self::assertSame(RegistryChatRunToolbox::NOT_AVAILABLE, $result->text, $why);
        }
    }

    public function testItFindsANoteThatIsNotInThePrompt(): void
    {
        $notes = $this->notes(130, 40);
        self::assertStringNotContainsString('"Bed 3 ', $notes->block());

        $result = $this->tool->run($this->scope($notes), ['query' => 'BED 3']);

        self::assertFalse($result->failed);
        self::assertStringContainsString('128. "Bed 3 has variety 21"', $result->text);
        self::assertStringContainsString('1 contain all of the words', $result->text);
        self::assertStringNotContainsString('"Bed 13 ', $result->text, 'a number is found as a number');
    }

    public function testWithoutANoteThatHasAllWordsItGivesTheOnesWithTheMost(): void
    {
        $scope = $this->scope($this->notes(20, 40));

        $some = $this->tool->run($scope, ['query' => 'variety 21 tulip'])->text;
        self::assertStringContainsString('1 contain 2 of the 3 words', $some);
        self::assertStringContainsString('"Bed 3 has variety 21"', $some);
        self::assertStringContainsString('No note at all contains: tulip.', $some, 'or a model reads on through every half match');
        self::assertStringNotContainsString('No note at all', $this->tool->run($scope, ['query' => 'bed 3 variety 28'])->text, 'each word is in some note');

        self::assertSame(ChatRunProjectNotes::NOTHING, $this->tool->run($scope, ['query' => 'tulip'])->text);
    }

    public function testReadingInSectionsReachesEveryNoteOnce(): void
    {
        $scope = $this->scope($this->notes(900, 40));
        $seen = [];
        $from = 1;
        $calls = 0;
        do {
            $text = $this->tool->run($scope, ['from' => $from])->text;
            self::assertLessThanOrEqual(ToolLimits::RESULT_CHARS, mb_strlen($text), 'the transcript cuts nothing off');
            preg_match_all('/^(\d+)\. "Bed/m', $text, $found);
            array_push($seen, ...array_map(\intval(...), $found[1]));
            $more = 1 === preg_match('/with from (\d+)\.$/', $text, $next);
            $from = (int) ($next[1] ?? 0);
        } while ($more && ++$calls < 50);

        self::assertGreaterThan(1, $calls);
        self::assertSame(range(1, 900), $seen);
        self::assertSame(ChatRunProjectNotes::NO_SUCH_NUMBER, $this->tool->run($scope, ['from' => 901])->text);
    }

    public function testItSaysWhatItNeedsAndWhereTheNextHitsAre(): void
    {
        $scope = $this->scope($this->notes(900, 40));
        foreach ([[], ['query' => ' '], ['query' => ['x']], ['from' => 0], ['from' => 'x']] as $args) {
            self::assertSame(ChatRunProjectNotes::NEEDS_INPUT, $this->tool->run($scope, $args)->text);
        }

        $first = $this->tool->run($scope, ['query' => 'variety'])->text;
        self::assertSame(1, preg_match('/with from (\d+)\.$/', $first, $next));
        self::assertStringContainsString("\n".$next[1].'. "Bed', $this->tool->run($scope, ['query' => 'variety', 'from' => $next[1]])->text);
    }

    private function notes(int $count, ?int $maxTokens): ProjectNotes
    {
        $items = [];
        for ($i = $count; $i >= 1; --$i) {
            $items[] = new ProjectItem('n-'.$i, 5, ProjectItem::KIND_NOTE, ProjectItem::STATE_OPEN, 'Bed '.$i.' has variety '.($i * 7), 'manual', 7);
        }
        $notes = ProjectNotes::of('Intro', $items, $maxTokens);
        self::assertNotNull($notes);

        return $notes->within(200_000);
    }

    private function scope(?ProjectNotes $notes): ChatRunScope
    {
        return new ChatRunScope($this->user(), new Chat(), new ProjectTurnContext('grp', 'Garden', null, '', $notes));
    }

    private function user(): User
    {
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(7);

        return $user;
    }
}
