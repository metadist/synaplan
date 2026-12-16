<?php

declare(strict_types=1);

namespace App\Service\Message\Handler\Media;

use App\Service\Destination\RequestedFolderDelivery;

/**
 * Tells the person that a generated file was not saved where they asked,
 * because the cloud they named takes no files here. It is known before the
 * render, so a background job carries the sentence and the reply shows it
 * at once.
 */
final readonly class UnsavedMediaNote
{
    private const CLOUDS = [
        'nextcloud' => 'Nextcloud',
        'owncloud' => 'ownCloud',
        'opencloud' => 'OpenCloud',
        'dropbox' => 'Dropbox',
        'webdav' => 'WebDAV',
        'onedrive' => 'OneDrive',
        'googledrive' => 'Google Drive',
        'icloud' => 'iCloud',
        'sharepoint' => 'SharePoint',
    ];

    private const THINGS = [
        'de' => ['image' => 'Das Bild', 'video' => 'Das Video', 'audio' => 'Die Audiodatei'],
        'es' => ['image' => 'La imagen', 'video' => 'El vídeo', 'audio' => 'El audio'],
        'fr' => ['image' => 'L’image', 'video' => 'La vidéo', 'audio' => 'Le fichier audio'],
        'tr' => ['image' => 'Görsel', 'video' => 'Video', 'audio' => 'Ses dosyası'],
        'en' => ['image' => 'The image', 'video' => 'The video', 'audio' => 'The audio'],
    ];

    public function __construct(
        private RequestedFolderDelivery $folders,
    ) {
    }

    /**
     * The sentence for this request, or null when it asks for no save or a
     * folder takes the file. A plan with its own save step says it there.
     */
    public function forRequest(MediaTurnRequest $request): ?string
    {
        if (!empty($request->options['skip_folder_delivery'])) {
            return null;
        }
        $cloud = $this->folders->missingFolderFor($request->message->getUserId(), (string) $request->message->getText());

        return null === $cloud ? null : self::sentence($cloud, $request->mediaType, $request->language());
    }

    /**
     * @param string $cloud the name the message used, or '' when no folder is connected at all
     */
    public static function sentence(string $cloud, string $mediaType, string $lang): string
    {
        $things = self::THINGS[$lang] ?? self::THINGS['en'];
        $thing = $things[$mediaType] ?? $things['image'];
        $name = self::CLOUDS[$cloud] ?? $cloud;

        if ('' === $name) {
            return match ($lang) {
                'de' => $thing.' wurde nicht gespeichert: Es ist kein Ordner verbunden. Unter Apps kannst du einen verbinden.',
                'es' => $thing.' no se ha guardado: no hay ninguna carpeta conectada. Puedes conectar una en Apps.',
                'fr' => $thing.' n’a pas été enregistré(e) : aucun dossier n’est connecté. Tu peux en connecter un dans Apps.',
                'tr' => $thing.' kaydedilmedi: Bağlı bir klasör yok. Uygulamalar bölümünden bir klasör bağlayabilirsin.',
                default => $thing.' was not saved: no folder is connected. You can connect one under Apps.',
            };
        }

        return match ($lang) {
            'de' => $thing.' wurde nicht gespeichert: '.$name.' ist hier nicht verbunden. Unter Apps kannst du es verbinden.',
            'es' => $thing.' no se ha guardado: '.$name.' no está conectado aquí. Puedes conectarlo en Apps.',
            'fr' => $thing.' n’a pas été enregistré(e) : '.$name.' n’est pas connecté ici. Tu peux le connecter dans Apps.',
            'tr' => $thing.' kaydedilmedi: '.$name.' burada bağlı değil. Uygulamalar bölümünden bağlayabilirsin.',
            default => $thing.' was not saved: '.$name.' is not connected here. You can connect it under Apps.',
        };
    }
}
