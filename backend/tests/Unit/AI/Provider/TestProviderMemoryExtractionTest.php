<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\Provider;

use App\AI\Provider\TestProvider;
use App\AI\StructuredOutput\Schema\MemoryExtractionSchema;
use PHPUnit\Framework\TestCase;

final class TestProviderMemoryExtractionTest extends TestCase
{
    private const EXISTING = "\n\nExisting User Memories (with IDs for updates):\n"
        ."ID:41 [preferences] favorite_drink: tea\n"
        ."ID:42 [preferences] favorite_color: teal\n";

    public function testForgetDeletesTheMemoryWithThatKey(): void
    {
        $actions = $this->extract('Please forget: favorite_color', self::EXISTING);

        self::assertSame([['action' => 'delete', 'memory_id' => 42, 'category' => null, 'key' => null, 'value' => null]], $actions);
    }

    public function testForgetWithoutAMatchingMemoryDeletesNothing(): void
    {
        self::assertSame([], $this->extract('Please forget: favorite_food', self::EXISTING));
    }

    public function testForgetMatchesTheWholeKey(): void
    {
        self::assertSame([], $this->extract('Please forget: favorite', self::EXISTING));
    }

    public function testForgetFitsTheStructuredOutputSchema(): void
    {
        $result = (new TestProvider())->chat(
            [['role' => 'user', 'content' => $this->prompt('forget: favorite_drink', self::EXISTING)]],
            ['structured_output' => MemoryExtractionSchema::build()],
        );

        $decoded = json_decode($result['content'], true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(41, $decoded['memories'][0]['memory_id']);
        self::assertSame('delete', $decoded['memories'][0]['action']);
    }

    /**
     * @return array<mixed>
     */
    private function extract(string $message, string $existing): array
    {
        $result = (new TestProvider())->chat([['role' => 'user', 'content' => $this->prompt($message, $existing)]]);
        $decoded = json_decode($result['content'], true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    private function prompt(string $message, string $existing): string
    {
        return "Current Message (from the user):\n{$message}\n{$existing}\n\"action\": \"create\"";
    }
}
