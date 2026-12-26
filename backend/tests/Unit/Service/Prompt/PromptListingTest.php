<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Prompt;

use App\Entity\Prompt;
use App\Entity\User;
use App\Repository\PromptRepository;
use App\Service\Iam\IamConfig;
use App\Service\Prompt\PromptListing;
use PHPUnit\Framework\TestCase;

/**
 * Which prompts an account sees in its prompt list (#4146, moved out of
 * the controller): one per topic, its own before the system's, shared ones
 * only where the topic is still free.
 */
final class PromptListingTest extends TestCase
{
    private const USER = 7;

    public function testAPromptOfTheAccountReplacesTheSystemPromptOfItsTopicInPlace(): void
    {
        $listing = $this->listing(
            system: [self::prompt('analyze', 0), self::prompt('general', 0), self::prompt('mediamaker', 0)],
            owned: [self::prompt('general', self::USER), self::prompt('my-own', self::USER)],
            reachable: [self::prompt('shared-with-me', 9)],
            sharing: false,
        );

        self::assertSame([
            ['analyze', 0, true, false],
            ['general', self::USER, false, true],
            ['mediamaker', 0, true, false],
            ['my-own', self::USER, false, false],
        ], self::flat($listing->forUser($this->user())), 'without sharing, what others shared is not listed');
    }

    public function testWithSharingOnASharedPromptIsListedWhereItsTopicIsFree(): void
    {
        $listing = $this->listing(
            system: [self::prompt('general', 0)],
            owned: [self::prompt('my-own', self::USER)],
            reachable: [
                self::prompt('general', 0),
                self::prompt('my-own', self::USER),
                self::prompt('general', 9),
                self::prompt('my-own', 9),
                self::prompt('shared-with-me', 9),
                self::prompt('shared-with-me', 12),
            ],
            sharing: true,
        );

        self::assertSame([
            ['general', 0, true, false],
            ['my-own', self::USER, false, false],
            ['shared-with-me', 9, false, false],
        ], self::flat($listing->forUser($this->user())));
    }

    /**
     * @param list<array{prompt: Prompt, isDefault: bool, isUserOverride: bool}> $entries
     *
     * @return list<array{0: string, 1: int, 2: bool, 3: bool}>
     */
    private static function flat(array $entries): array
    {
        return array_map(static fn (array $e): array => [$e['prompt']->getTopic(), $e['prompt']->getOwnerId(), $e['isDefault'], $e['isUserOverride']], $entries);
    }

    private static function prompt(string $topic, int $ownerId): Prompt
    {
        return (new Prompt())->setTopic($topic)->setOwnerId($ownerId);
    }

    private function user(): User
    {
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(self::USER);

        return $user;
    }

    /**
     * @param list<Prompt> $system
     * @param list<Prompt> $owned
     * @param list<Prompt> $reachable
     */
    private function listing(array $system, array $owned, array $reachable, bool $sharing): PromptListing
    {
        $repository = $this->createStub(PromptRepository::class);
        $repository->method('findSystemForListing')->willReturn($system);
        $repository->method('findOwnedForListing')->willReturn($owned);
        $repository->method('findAllForUser')->willReturn($reachable);
        $iam = $this->createStub(IamConfig::class);
        $iam->method('isSharingEnabled')->willReturn($sharing);

        return new PromptListing($repository, $iam);
    }
}
