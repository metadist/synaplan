<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Message\Handler\Media;

use App\Entity\Message;
use App\Service\Destination\RequestedFolderDelivery;
use App\Service\Message\Handler\Media\MediaModel;
use App\Service\Message\Handler\Media\MediaReferences;
use App\Service\Message\Handler\Media\MediaTurnRequest;
use App\Service\Message\Handler\Media\UnsavedMediaNote;
use PHPUnit\Framework\TestCase;

final class UnsavedMediaNoteTest extends TestCase
{
    public function testTheSentenceNamesTheCloudInThePersonsLanguage(): void
    {
        self::assertSame(
            [
                'Das Bild wurde nicht gespeichert: Nextcloud ist hier nicht verbunden. Unter Apps kannst du es verbinden.',
                'The video was not saved: Google Drive is not connected here. You can connect it under Apps.',
                'The image was not saved: nextcloud-2 is not connected here. You can connect it under Apps.',
                'Die Audiodatei wurde nicht gespeichert: Es ist kein Ordner verbunden. Unter Apps kannst du einen verbinden.',
            ],
            [
                UnsavedMediaNote::sentence('nextcloud', 'image', 'de'),
                UnsavedMediaNote::sentence('googledrive', 'video', 'it'),
                UnsavedMediaNote::sentence('nextcloud-2', 'image', 'en'),
                UnsavedMediaNote::sentence('', 'audio', 'de'),
            ],
        );
    }

    public function testOnlyARequestToSaveSomewhereMissingGetsTheSentence(): void
    {
        $folders = $this->createStub(RequestedFolderDelivery::class);
        $folders->method('missingFolderFor')->willReturnCallback(static fn (int $ownerId, string $text): ?string => str_contains($text, 'Nextcloud') ? 'nextcloud' : null);
        $note = new UnsavedMediaNote($folders);

        self::assertSame(
            ['The image was not saved: Nextcloud is not connected here. You can connect it under Apps.', null, null],
            [
                $note->forRequest($this->request('draw a fox and save it to my Nextcloud')),
                $note->forRequest($this->request('draw a fox and save it to my Nextcloud', ['skip_folder_delivery' => true])),
                $note->forRequest($this->request('draw a fox')),
            ],
        );
    }

    /**
     * @param array<string, mixed> $options
     */
    private function request(string $text, array $options = []): MediaTurnRequest
    {
        $message = $this->createStub(Message::class);
        $message->method('getUserId')->willReturn(7);
        $message->method('getText')->willReturn($text);

        return new MediaTurnRequest($message, [], ['language' => 'en'], $options, 'A fox', 'image', new MediaReferences([], [], null), new MediaModel(41, 'openai', 'gpt-image-1', []), 7);
    }
}
