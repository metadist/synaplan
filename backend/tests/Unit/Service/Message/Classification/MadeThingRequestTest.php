<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Message\Classification;

use App\Service\Message\Classification\MadeThingRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MadeThingRequestTest extends TestCase
{
    #[DataProvider('requestsToMakeSomething')]
    public function testARequestToMakeSomethingKeepsTheSorter(string $text): void
    {
        self::assertTrue(MadeThingRequest::matches($text), $text);
    }

    #[DataProvider('questions')]
    public function testAQuestionDoesNot(string $text): void
    {
        self::assertFalse(MadeThingRequest::matches($text), $text);
    }

    /**
     * @return iterable<array{string}>
     */
    public static function requestsToMakeSomething(): iterable
    {
        yield ['Mach mir ein kurzes Video von Wellen am Strand.'];
        yield ['Erstelle mir ein Bild von einem roten Fuchs im Schnee.'];
        yield ['Schreib mir eine Word-Datei mit einer Packliste für Bornholm.'];
        yield ['Mach mir aus meiner Urlaubsplanung ein PDF mit den wichtigsten Punkten.'];
        yield ['Erstelle mir bitte ein Dokument über Wärmepumpen.'];
        yield ['Can you draw me a picture of a cat?'];
        yield ['Write a report about our third quarter.'];
        yield ['Put that into an Excel sheet'];
        yield ['Crea una imagen de un perro en la playa'];
        yield ['Fais-moi une vidéo de la mer'];
        yield ['Bana bir kedi resmi çiz'];
        yield ['Ich brauche eine Präsentation zum Thema Solar'];
        yield ['Komponiere ein Lied über den Herbst'];
    }

    /**
     * @return iterable<array{string}>
     */
    public static function questions(): iterable
    {
        yield ['In einem Dokument habe ich mal das Budget für Projekt Aurora aufgeschrieben. Wie hoch war das?'];
        yield ['Was steht in meiner Projektnotiz über den Liefertermin?'];
        yield ['Ich habe mal irgendwo notiert, wie mein Ferienhaus heißt. Weißt du das noch?'];
        yield ['Explain in three sentences how photosynthesis works.'];
        yield ['What does the word serendipity mean?'];
        yield ['Wie mache ich einen guten Pizzateig?'];
        yield ['Which topics do my documents cover?'];
        yield ['Hallo, wie geht es dir?'];
        yield [''];
    }
}
