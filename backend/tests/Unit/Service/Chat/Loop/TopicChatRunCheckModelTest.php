<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Loop;

use App\Service\Chat\Loop\ChatRunState;
use App\Service\Chat\Loop\TopicChatRunCheckModel;
use App\Service\Research\Run\ResearchModelChoice;
use App\Service\Research\Run\ResearchModelLookup;
use PHPUnit\Framework\TestCase;

final class TopicChatRunCheckModelTest extends TestCase
{
    private const USER = 7;
    private const TOPIC_MODEL = 9;

    /** @var array<int, ResearchModelChoice> */
    private array $models = [];

    /** @var array<string, int> */
    private array $slots = [];

    protected function setUp(): void
    {
        $this->models = [self::TOPIC_MODEL => self::choice(self::TOPIC_MODEL, 'openai')];
        $this->slots = ['SORT' => self::TOPIC_MODEL];
    }

    public function testTheTopicModelChecks(): void
    {
        self::assertSame(self::TOPIC_MODEL, $this->pick()?->id);
    }

    public function testItAsksForThePersonsOwnSortSlot(): void
    {
        $asked = [];
        $lookup = $this->createStub(ResearchModelLookup::class);
        $lookup->method('slot')->willReturnCallback(function (int $user, string $slot) use (&$asked): ResearchModelChoice {
            $asked[] = [$user, $slot];

            return $this->models[self::TOPIC_MODEL];
        });
        (new TopicChatRunCheckModel($lookup))->pick(self::state());

        self::assertSame([[self::USER, 'SORT']], $asked);
    }

    public function testTheChatModelsOwnFamilyStillChecks(): void
    {
        $this->models[self::TOPIC_MODEL] = self::choice(self::TOPIC_MODEL, 'anthropic');

        self::assertSame(self::TOPIC_MODEL, $this->pick()?->id);
    }

    public function testNoTopicModelChecksNothing(): void
    {
        $this->slots = [];

        self::assertNull($this->pick());
    }

    public function testAModelThePersonMayNotUseOrThatIsDownChecksNothing(): void
    {
        $this->models[self::TOPIC_MODEL] = self::choice(self::TOPIC_MODEL, 'openai', allowed: false);
        self::assertNull($this->pick());

        $this->models[self::TOPIC_MODEL] = self::choice(self::TOPIC_MODEL, 'openai', healthy: false);
        self::assertNull($this->pick());
    }

    public function testARetiredModelHandsOverToItsSuccessor(): void
    {
        $this->models[self::TOPIC_MODEL] = self::choice(self::TOPIC_MODEL, 'openai', retired: true, successor: 12);
        $this->models[12] = self::choice(12, 'openai');

        self::assertSame(12, $this->pick()?->id);
    }

    public function testABrokenSuccessorChainChecksNothing(): void
    {
        $this->models[self::TOPIC_MODEL] = self::choice(self::TOPIC_MODEL, 'openai', retired: true, successor: 12);
        $this->models[12] = self::choice(12, 'openai', retired: true, successor: self::TOPIC_MODEL);

        self::assertNull($this->pick());
    }

    private function pick(): ?ResearchModelChoice
    {
        $lookup = $this->createStub(ResearchModelLookup::class);
        $lookup->method('slot')->willReturnCallback(fn (int $user, string $slot): ?ResearchModelChoice => isset($this->slots[$slot]) ? $this->models[$this->slots[$slot]] : null);
        $lookup->method('byId')->willReturnCallback(fn (int $user, int $id): ?ResearchModelChoice => $this->models[$id] ?? null);

        return (new TopicChatRunCheckModel($lookup))->pick(self::state());
    }

    private static function state(): ChatRunState
    {
        return new ChatRunState('01JD6Q3Z8Y9X7W6V5T4S3R2Q1P', self::USER, 11, null, 'anthropic', 'claude-x', 'en', '', [], 1);
    }

    private static function choice(int $id, string $family, bool $allowed = true, bool $healthy = true, bool $retired = false, ?int $successor = null): ResearchModelChoice
    {
        return new ResearchModelChoice($id, 'p', $family, $allowed, $healthy, $retired, $successor, null);
    }
}
