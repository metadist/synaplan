<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Project;

use App\Service\Project\ProjectFilesFirst;
use App\Service\Project\ProjectTurnContext;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ProjectFilesFirstTest extends TestCase
{
    private const PROJECT = [ProjectTurnContext::TURN_OPTION => true];

    public function testAPlainChatIsNeverHeldToItsFiles(): void
    {
        self::assertFalse(ProjectFilesFirst::holds([], [], 'What does the report say about Kessler AG?'));
    }

    public function testAProjectChatStaysWithItsFilesWhenNobodyAskedForTheWeb(): void
    {
        self::assertTrue(ProjectFilesFirst::holds(self::PROJECT, ['web_search' => true], 'What does the report say about Kessler AG?'));
    }

    public function testTheMarkMustBeTheServersBoolean(): void
    {
        self::assertFalse(ProjectFilesFirst::holds([ProjectTurnContext::TURN_OPTION => '1']));
    }

    /**
     * @param array<string, mixed> $options
     * @param array<string, mixed> $classification
     */
    #[DataProvider('requests')]
    public function testThePersonsOwnRequestOpensTheWeb(array $options, array $classification, ?string $text): void
    {
        self::assertFalse(ProjectFilesFirst::holds(self::PROJECT + $options, $classification, $text));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array<string, mixed>, ?string}>
     */
    public static function requests(): iterable
    {
        yield 'the chat toggle' => [['web_search' => true], [], 'Kessler AG'];
        yield 'the /search command' => [['force_web_search' => true], [], 'Kessler AG'];
        yield 'the command, read by the sorter' => [[], ['force_web_search' => true], 'Kessler AG'];
        yield 'asked for in words' => [[], [], 'Search the web for the current transfer tax in Brandenburg'];
    }
}
