<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Model;

use App\Entity\Model;
use App\Entity\User;
use App\Repository\ModelRepository;
use App\Service\Embedding\EmbeddingModelChangeGuard;
use App\Service\Model\Exception\InvalidPromptModelException;
use App\Service\Model\PromptModelEligibilityValidator;
use PHPUnit\Framework\TestCase;

/**
 * A prompt saved with a pin to a retired model stores the model that
 * replaced it, so an unrelated edit of that prompt no longer fails.
 */
final class PromptModelRetiredPinTest extends TestCase
{
    public function testARetiredPinIsSwappedForItsLiveSuccessor(): void
    {
        $validator = $this->validatorWithRetiredModel(successorId: 412);

        $metadata = $validator->withRetiredModelReplaced(['aiModel' => 61, 'tool_mcp' => true]);

        self::assertSame(['aiModel' => 412, 'tool_mcp' => true], $metadata);
    }

    public function testARetiredPinWithoutALiveSuccessorFallsBackToTheDefault(): void
    {
        $validator = $this->validatorWithRetiredModel(successorId: null);

        $metadata = $validator->withRetiredModelReplaced(['aiModel' => '61']);

        self::assertSame(PromptModelEligibilityValidator::NO_MODEL_OVERRIDE, $metadata['aiModel']);
    }

    /**
     * An operator may switch a model back on, so a pin to a model that was
     * only deactivated stays as it is and is still rejected on save.
     */
    public function testAPinToADeactivatedButNotRetiredModelIsKept(): void
    {
        $repository = self::createStub(ModelRepository::class);
        $repository->method('find')->willReturn($this->makeModel(tag: 'chat', active: 0));
        $repository->method('findLiveSuccessorId')->willReturn(412);
        $validator = new PromptModelEligibilityValidator($repository, self::createStub(EmbeddingModelChangeGuard::class));

        $metadata = $validator->withRetiredModelReplaced(['aiModel' => 42]);

        self::assertSame(['aiModel' => 42], $metadata);
        $this->expectException(InvalidPromptModelException::class);
        $validator->assertMetadataAllowed($this->makeUser('NEW'), $metadata);
    }

    public function testNoOverrideAndUnknownPinsAreLeftAlone(): void
    {
        $repository = self::createStub(ModelRepository::class);
        $repository->method('find')->willReturn(null);
        $validator = new PromptModelEligibilityValidator($repository, self::createStub(EmbeddingModelChangeGuard::class));

        self::assertSame(['aiModel' => -1], $validator->withRetiredModelReplaced(['aiModel' => -1]));
        self::assertSame(['aiModel' => 999], $validator->withRetiredModelReplaced(['aiModel' => 999]));
        self::assertSame(['tool_mcp' => true], $validator->withRetiredModelReplaced(['tool_mcp' => true]));
    }

    private function validatorWithRetiredModel(?int $successorId): PromptModelEligibilityValidator
    {
        $retired = $this->makeModel(tag: 'chat', active: 0);
        $retired->setRetiredOn(new \DateTimeImmutable('2026-11-03'));

        $repository = self::createStub(ModelRepository::class);
        $repository->method('find')->willReturn($retired);
        $repository->method('findLiveSuccessorId')->willReturn($successorId);

        return new PromptModelEligibilityValidator($repository, self::createStub(EmbeddingModelChangeGuard::class));
    }

    private function makeUser(string $level): User
    {
        $user = new User();
        $user->setUserLevel($level);

        return $user;
    }

    private function makeModel(string $tag, int $active): Model
    {
        $model = new Model();
        $model->setTag($tag);
        $model->setActive($active);

        return $model;
    }
}
