<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Multitask\Execution;

use App\Service\Multitask\Execution\StructuredField;
use PHPUnit\Framework\TestCase;

final class StructuredFieldTest extends TestCase
{
    public function testReadsTopLevelFieldFirst(): void
    {
        self::assertSame('top', StructuredField::from('{"id":"top","results":[{"id":"row"}]}', 'id'));
    }

    public function testFallsBackToFirstRowAndToIdForIdFields(): void
    {
        $json = '{"results":[{"id":"a1","title":"First"},{"id":"b2","title":"Second"}]}';

        self::assertSame('a1', StructuredField::from($json, 'page_id'));
        self::assertSame('a1', StructuredField::from($json, 'pageId'));
        self::assertSame('First', StructuredField::from($json, 'title'));
        self::assertSame('a1', StructuredField::from('[{"id":"a1"}]', 'id'));
    }

    public function testReturnsNullForProseOrMissingField(): void
    {
        self::assertNull(StructuredField::from('just text', 'id'));
        self::assertNull(StructuredField::from('{"results":[]}', 'page_id'));
        self::assertNull(StructuredField::from('{"results":[{"title":"x"}]}', 'page_id'));
    }

    public function testReadsTheStructuredResultAfterAConnectedSystemsText(): void
    {
        $hit = ['path' => 'Documents/travel-policy.md', 'space' => '2484$9228', 'spaceName' => 'Test User'];
        $read = "Test User: Documents/travel-policy.md: … hotels\n\n".StructuredField::STRUCTURED_MARKER.json_encode(['filter' => ['query' => 'travel'], 'hits' => [$hit]]);

        self::assertSame('Documents/travel-policy.md', StructuredField::from($read, 'path'));
        self::assertSame('2484$9228', StructuredField::from($read, 'space'));
        self::assertSame('Test User', StructuredField::from(StructuredField::STRUCTURED_MARKER.json_encode($hit), 'spaceName'));
    }

    public function testATextThatStartsLikeJsonStillReadsTheStructuredResult(): void
    {
        $hit = ['path' => 'Projects/Apollo/notes.md', 'space' => '2484$9228'];

        foreach (['[Notes](https://cloud.example/f/1) in Projects/Apollo', '{draft} Projects/Apollo/notes.md'] as $text) {
            $read = $text."\n\n".StructuredField::STRUCTURED_MARKER.json_encode(['hits' => [$hit]]);

            self::assertSame('Projects/Apollo/notes.md', StructuredField::from($read, 'path'), $text);
        }
        self::assertSame('x', StructuredField::from('[{"path":"x"}]', 'path'));
    }

    public function testAMarkerInsideProseOrACutResultReadsNothing(): void
    {
        self::assertNull(StructuredField::from('The note says Structured result: {"path":"x"}', 'path'));
        self::assertNull(StructuredField::from("Files\n\n".StructuredField::STRUCTURED_MARKER.'{"hits":[{"path":"a.md"', 'path'));
        self::assertNull(StructuredField::from("Files\n\n".StructuredField::STRUCTURED_MARKER.'see above', 'path'));
    }

    public function testDetectsUnresolvedPlaceholdersInNestedArguments(): void
    {
        self::assertTrue(StructuredField::hasUnresolved(['page_id' => '$n1.page_id']));
        self::assertTrue(StructuredField::hasUnresolved(['properties' => ['title' => '${n2.title}']]));
        self::assertFalse(StructuredField::hasUnresolved(['page_id' => '39797ad6', 'price' => '$5.00', 'note' => 'costs $n1.page_id today']));
    }
}
