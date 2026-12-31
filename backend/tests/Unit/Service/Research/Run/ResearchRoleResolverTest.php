<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Research\Run;

use App\Entity\User;
use App\Service\Research\Run\ResearchDepth;
use App\Service\Research\Run\ResearchInputBudget;
use App\Service\Research\Run\ResearchModelChoice;
use App\Service\Research\Run\ResearchModelHints;
use App\Service\Research\Run\ResearchModelLookup;
use App\Service\Research\Run\ResearchRoleResolver;
use App\Service\Research\Run\ResearchWorld;
use App\Service\Research\Run\RoleUnavailable;
use PHPUnit\Framework\TestCase;

final class ResearchRoleResolverTest extends TestCase
{
    public function testReadingAndCheckingRunOnTheTopicModel(): void
    {
        $roles = $this->resolver(new FakeLookup(
            slots: [
                'SORT' => $this->choice(2, 'groq', 'openai'),
                'ANALYZE' => $this->choice(4, 'google', 'google'),
                'CHAT' => $this->choice(9, 'anthropic', 'anthropic'),
            ],
        ))->resolve($this->user(), ResearchDepth::Standard, new ResearchWorld(false), new ResearchModelHints(), null);

        $this->assertSame(2, $roles->reader);
        $this->assertSame(2, $roles->checker);
        $this->assertSame(2, $roles->sorter);
        $this->assertFalse($roles->checkerSameFamily);
        $this->assertSame([], $roles->disclosures);
    }

    public function testAnOldReadingOrCheckingBindingIsNeverRead(): void
    {
        $roles = $this->resolver(new FakeLookup(
            slots: [
                'READ' => $this->choice(1, 'openai', 'openai'),
                'VERIFY' => $this->choice(8, 'google', 'google'),
                'SORT' => $this->choice(2, 'groq', 'openai'),
                'CHAT' => $this->choice(9, 'anthropic', 'anthropic'),
            ],
        ))->resolve($this->user(), ResearchDepth::Standard, new ResearchWorld(false), new ResearchModelHints(), null);

        $this->assertSame(2, $roles->reader);
        $this->assertSame(2, $roles->checker);
    }

    public function testWithoutATopicModelTheDocumentModelThenTheChatModelStepsIn(): void
    {
        // Only a hinted sorter lets research run without a topic model.
        $roles = $this->resolver(new FakeLookup(
            slots: [
                'ANALYZE' => $this->choice(4, 'google', 'google'),
                'CHAT' => $this->choice(9, 'anthropic', 'anthropic'),
            ],
            byKey: ['groq:sorter' => $this->choice(3, 'groq', 'openai')],
        ))->resolve($this->user(), ResearchDepth::Standard, new ResearchWorld(false), new ResearchModelHints(sorter: 'groq:sorter'), null);
        $this->assertSame(4, $roles->reader);
        $this->assertSame(4, $roles->checker);
    }

    public function testWithoutATopicModelThereIsNoSorter(): void
    {
        $lookup = new FakeLookup(slots: ['CHAT' => $this->choice(9, 'anthropic', 'anthropic')]);

        $this->expectException(RoleUnavailable::class);
        $this->expectExceptionMessage('No model is available for sorting sources.');
        $this->resolver($lookup)->resolve($this->user(), ResearchDepth::Standard, new ResearchWorld(false), new ResearchModelHints(), null);
    }

    public function testARetiredBindingUsesItsSuccessor(): void
    {
        $roles = $this->resolver(new FakeLookup(
            slots: [
                'SORT' => $this->choice(2, 'groq', 'openai', retired: true, successorId: 5),
                'ANALYZE' => $this->choice(4, 'google', 'google'),
                'CHAT' => $this->choice(9, 'anthropic', 'anthropic'),
            ],
            byId: [5 => $this->choice(5, 'openai', 'openai')],
        ))->resolve($this->user(), ResearchDepth::Standard, new ResearchWorld(false), new ResearchModelHints(), null);

        $this->assertSame(5, $roles->reader);
        $this->assertSame(5, $roles->checker);
    }

    public function testADisallowedTopicModelIsSkippedForTheNextSlot(): void
    {
        $lookup = new FakeLookup(
            slots: [
                'SORT' => $this->choice(2, 'groq', 'openai', allowed: false),
                'ANALYZE' => $this->choice(4, 'google', 'google'),
                'CHAT' => $this->choice(9, 'anthropic', 'anthropic'),
            ],
        );

        $this->assertSame(4, $this->readerOf($lookup));
    }

    public function testAnUnhealthyTopicModelIsSkipped(): void
    {
        $lookup = new FakeLookup(
            slots: [
                'SORT' => $this->choice(2, 'groq', 'openai', healthy: false),
                'ANALYZE' => $this->choice(4, 'google', 'google'),
                'CHAT' => $this->choice(9, 'anthropic', 'anthropic'),
            ],
        );

        $this->assertSame(4, $this->readerOf($lookup));
    }

    public function testADesktopWorldRefusesAProviderItDoesNotAllow(): void
    {
        $lookup = new FakeLookup(
            slots: [
                'SORT' => $this->choice(2, 'groq', 'openai'),
                'ANALYZE' => $this->choice(4, 'google', 'google'),
                'CHAT' => $this->choice(9, 'anthropic', 'anthropic'),
            ],
            byId: [3 => $this->choice(3, 'ollama', 'openai')],
        );

        $this->expectException(RoleUnavailable::class);
        $this->expectExceptionMessage('No model is available for reading sources.');

        try {
            $this->resolver($lookup)->resolve($this->user(), ResearchDepth::Standard, new ResearchWorld(true, ['ollama']), new ResearchModelHints(), 3);
        } catch (RoleUnavailable $e) {
            $this->assertSame('reader', $e->role);
            throw $e;
        }
    }

    public function testACheckerOfTheWritersFamilyChecksAndSaysSo(): void
    {
        $roles = $this->resolver(new FakeLookup(
            slots: [
                'SORT' => $this->choice(2, 'anthropic', 'anthropic'),
                'CHAT' => $this->choice(9, 'anthropic', 'anthropic'),
            ],
        ))->resolve($this->user(), ResearchDepth::Standard, new ResearchWorld(false), new ResearchModelHints(), 9);

        $this->assertSame(2, $roles->checker);
        $this->assertTrue($roles->checkerSameFamily);
        $this->assertSame('same_family', $roles->disclosures[0]['code']);
    }

    public function testAModelWithoutAFamilyIsNotCalledTheWritersFamily(): void
    {
        $roles = $this->resolver(new FakeLookup(
            slots: [
                'SORT' => $this->choice(2, 'ollama', ''),
                'CHAT' => $this->choice(9, 'ollama', ''),
            ],
        ))->resolve($this->user(), ResearchDepth::Standard, new ResearchWorld(false), new ResearchModelHints(), 9);

        $this->assertFalse($roles->checkerSameFamily);
    }

    public function testA33kModelReadsOnlyWhatItsWindowHolds(): void
    {
        $this->assertSame(18300, (new ResearchInputBudget())->tokens('reader', 33000));

        $roles = $this->resolver(new FakeLookup(
            slots: [
                'SORT' => $this->choice(7, 'ollama', 'alibaba', contextWindow: 33000),
                'ANALYZE' => $this->choice(4, 'google', 'google'),
                'CHAT' => $this->choice(9, 'anthropic', 'anthropic'),
            ],
        ))->resolve($this->user(), ResearchDepth::Standard, new ResearchWorld(false), new ResearchModelHints(), 9);

        $this->assertSame(['code' => 'short_context', 'role' => 'reader', 'tokens' => 18300], $roles->disclosures[0]);
        $this->assertSame(33000, $roles->checkerWindow);
    }

    /** The sorter comes from a hint so the reader's own chain is what is tested. */
    private function readerOf(FakeLookup $lookup): int
    {
        return $this->resolver($lookup->with('groq:sorter', $this->choice(3, 'groq', 'openai')))
            ->resolve($this->user(), ResearchDepth::Standard, new ResearchWorld(false), new ResearchModelHints(sorter: 'groq:sorter'), null)->reader;
    }

    private function resolver(ResearchModelLookup $lookup): ResearchRoleResolver
    {
        return new ResearchRoleResolver($lookup);
    }

    private function user(): User
    {
        $user = new User();
        $id = new \ReflectionProperty(User::class, 'id');
        $id->setValue($user, 7);

        return $user;
    }

    private function choice(
        int $id,
        string $provider,
        string $family,
        bool $allowed = true,
        bool $healthy = true,
        bool $retired = false,
        ?int $successorId = null,
        ?int $contextWindow = 128000,
    ): ResearchModelChoice {
        return new ResearchModelChoice($id, $provider, $family, $allowed, $healthy, $retired, $successorId, $contextWindow);
    }
}

final class FakeLookup implements ResearchModelLookup
{
    /**
     * @param array<string, ResearchModelChoice|null> $slots
     * @param array<int, ResearchModelChoice>         $byId
     * @param array<string, ResearchModelChoice>      $byKey
     */
    public function __construct(
        private array $slots = [],
        private array $byId = [],
        private array $byKey = [],
    ) {
    }

    public function slot(int $userId, string $slot): ?ResearchModelChoice
    {
        return $this->slots[$slot] ?? null;
    }

    public function byKey(int $userId, string $catalogKey): ?ResearchModelChoice
    {
        return $this->byKey[$catalogKey] ?? null;
    }

    public function byId(int $userId, int $id): ?ResearchModelChoice
    {
        return $this->byId[$id] ?? null;
    }

    public function with(string $key, ResearchModelChoice $choice): self
    {
        return new self($this->slots, $this->byId, [...$this->byKey, $key => $choice]);
    }
}
