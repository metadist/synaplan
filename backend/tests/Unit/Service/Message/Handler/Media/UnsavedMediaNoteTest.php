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
                'Das Bild wurde nicht gespeichert: Es ist kein Nextcloud-Ordner verbunden. Unter Apps kannst du einen verbinden.',
                'The video was not saved: Synaplan cannot save to Google Drive.',
                'The image was not saved: no nextcloud-2 folder is connected. You can connect one under Apps.',
                'Die Audiodatei wurde nicht gespeichert: Es ist kein Ordner verbunden. Unter Apps kannst du einen verbinden.',
                'L’image n’a pas été enregistrée : aucun dossier Dropbox n’est connecté. Vous pouvez en connecter un dans Apps.',
                'Le fichier audio n’a pas été enregistré : Synaplan ne peut pas enregistrer dans OneDrive.',
                'Görsel kaydedilmedi: Synaplan SharePoint’e kaydedemez.',
                'Video kaydedilmedi: Bağlı bir Nextcloud klasörü yok. Uygulamalar bölümünden bir klasör bağlayabilirsiniz.',
            ],
            [
                UnsavedMediaNote::sentence('nextcloud', 'image', 'de'),
                UnsavedMediaNote::sentence('googledrive', 'video', 'it'),
                UnsavedMediaNote::sentence('nextcloud-2', 'image', 'en'),
                UnsavedMediaNote::sentence('', 'audio', 'de'),
                UnsavedMediaNote::sentence('dropbox', 'image', 'fr'),
                UnsavedMediaNote::sentence('onedrive', 'audio', 'fr'),
                UnsavedMediaNote::sentence('sharepoint', 'image', 'tr'),
                UnsavedMediaNote::sentence('nextcloud', 'video', 'tr'),
            ],
        );
    }

    public function testOnlyARequestToSaveSomewhereMissingGetsTheSentence(): void
    {
        $folders = $this->createStub(RequestedFolderDelivery::class);
        $folders->method('missingFolderFor')->willReturnCallback(static fn (int $ownerId, string $text): ?string => str_contains($text, 'Nextcloud') ? 'nextcloud' : null);
        $note = new UnsavedMediaNote($folders);

        self::assertSame(
            ['The image was not saved: no Nextcloud folder is connected. You can connect one under Apps.', null, null],
            [
                $note->forRequest($this->request('draw a fox and save it to my Nextcloud')),
                $note->forRequest($this->request('draw a fox and save it to my Nextcloud', ['skip_folder_delivery' => true])),
                $note->forRequest($this->request('draw a fox')),
            ],
        );
    }

    public function testAnIncognitoChatSaysItSavesNothingToAFolder(): void
    {
        $folders = $this->createStub(RequestedFolderDelivery::class);
        $folders->method('userAskedToSaveToFolder')->willReturnCallback(static fn (string $text): bool => str_contains($text, 'Nextcloud'));
        // A connected folder changes nothing: the incognito chat still saves nothing there.
        $folders->method('missingFolderFor')->willReturn(null);
        $note = new UnsavedMediaNote($folders);

        self::assertSame(
            ['The image was not saved: an incognito chat puts nothing in your folders. Use a normal chat for that.', null, null],
            [
                $note->forRequest($this->request('draw a fox and save it to my Nextcloud', ['incognito' => true])),
                $note->forRequest($this->request('draw a fox', ['incognito' => true])),
                $note->forRequest($this->request('draw a fox and save it to my Nextcloud', ['incognito' => true, 'skip_folder_delivery' => true])),
            ],
        );
        self::assertSame(
            [
                'Das Video wurde nicht gespeichert: Ein Inkognito-Chat legt nichts in deinen Ordnern ab. Dafür brauchst du einen normalen Chat.',
                'Le fichier audio n’a pas été enregistré : un chat incognito n’enregistre rien dans vos dossiers. Utilisez un chat normal pour cela.',
                'La imagen no se ha guardado: un chat de incógnito no guarda nada en tus carpetas. Para eso, usa un chat normal.',
                'Görsel kaydedilmedi: Gizli sohbet klasörlerinize hiçbir şey kaydetmez. Bunun için normal bir sohbet kullanın.',
            ],
            [
                UnsavedMediaNote::incognitoSentence('video', 'de'),
                UnsavedMediaNote::incognitoSentence('audio', 'fr'),
                UnsavedMediaNote::incognitoSentence('image', 'es'),
                UnsavedMediaNote::incognitoSentence('image', 'tr'),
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
