<?php

declare(strict_types=1);

namespace App\Service\Message\Handler\Media;

use App\Entity\Message;
use App\Service\Destination\RequestedFolderDelivery;

/**
 * Tells the person that a generated file was not saved where they asked,
 * because the cloud they named takes no files here, or because an incognito
 * chat puts nothing in their folders. It is known before the render, so a
 * background job carries the sentence and the reply shows it at once.
 */
final readonly class UnsavedMediaNote
{
    private const CLOUDS = [
        'nextcloud' => 'Nextcloud',
        'owncloud' => 'ownCloud',
        'opencloud' => 'OpenCloud',
        'dropbox' => 'Dropbox',
        'webdav' => 'WebDAV',
    ];

    /** Clouds no folder here can be: the file cannot be saved there at all. */
    private const NOT_A_TARGET = [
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

    /** Turkish "to …", with the suffix each name takes. */
    private const TR_TO = ['onedrive' => '’a', 'googledrive' => '’a', 'icloud' => '’a', 'sharepoint' => '’e'];

    /** French past participles agree with the thing. */
    private const FR_SAVED = ['image' => 'enregistrée', 'video' => 'enregistrée', 'audio' => 'enregistré'];

    public function __construct(
        private RequestedFolderDelivery $folders,
    ) {
    }

    /**
     * The sentence for this request, or null when it asks for no save or a
     * folder takes the file. In an incognito chat no folder takes it. A plan
     * with its own save step says it there.
     */
    public function forRequest(MediaTurnRequest $request): ?string
    {
        if (!empty($request->options['skip_folder_delivery'])) {
            return null;
        }
        $text = (string) $request->message->getText();
        if (!empty($request->options['incognito'])) {
            return $this->folders->userAskedToSaveToFolder($text) ? self::incognitoSentence($request->mediaType, $request->language()) : null;
        }
        $cloud = $this->folders->missingFolderFor(Message::personOf($request->message), $text);

        return null === $cloud ? null : self::sentence($cloud, $request->mediaType, $request->language());
    }

    /** An incognito chat writes nothing for the person, as on the loop ({@see \App\Service\Chat\Loop\ChatRunIncognitoTools}). */
    public static function incognitoSentence(string $mediaType, string $lang): string
    {
        $things = self::THINGS[$lang] ?? self::THINGS['en'];
        $thing = $things[$mediaType] ?? $things['image'];
        $saved = self::FR_SAVED[$mediaType] ?? self::FR_SAVED['image'];

        return match ($lang) {
            'de' => $thing.' wurde nicht gespeichert: Ein Inkognito-Chat legt nichts in deinen Ordnern ab. Dafür brauchst du einen normalen Chat.',
            'es' => $thing.' no se ha guardado: un chat de incógnito no guarda nada en tus carpetas. Para eso, usa un chat normal.',
            'fr' => $thing.' n’a pas été '.$saved.' : un chat incognito n’enregistre rien dans vos dossiers. Utilisez un chat normal pour cela.',
            'tr' => $thing.' kaydedilmedi: Gizli sohbet klasörlerinize hiçbir şey kaydetmez. Bunun için normal bir sohbet kullanın.',
            default => $thing.' was not saved: an incognito chat puts nothing in your folders. Use a normal chat for that.',
        };
    }

    /**
     * @param string $cloud the name the message used, or '' when no folder is connected at all
     */
    public static function sentence(string $cloud, string $mediaType, string $lang): string
    {
        $things = self::THINGS[$lang] ?? self::THINGS['en'];
        $thing = $things[$mediaType] ?? $things['image'];
        $saved = self::FR_SAVED[$mediaType] ?? self::FR_SAVED['image'];

        if (isset(self::NOT_A_TARGET[$cloud])) {
            $name = self::NOT_A_TARGET[$cloud];

            return match ($lang) {
                'de' => $thing.' wurde nicht gespeichert: In '.$name.' kann Synaplan nicht speichern.',
                'es' => $thing.' no se ha guardado: Synaplan no puede guardar en '.$name.'.',
                'fr' => $thing.' n’a pas été '.$saved.' : Synaplan ne peut pas enregistrer dans '.$name.'.',
                'tr' => $thing.' kaydedilmedi: Synaplan '.$name.self::TR_TO[$cloud].' kaydedemez.',
                default => $thing.' was not saved: Synaplan cannot save to '.$name.'.',
            };
        }

        if ('' === $cloud) {
            return match ($lang) {
                'de' => $thing.' wurde nicht gespeichert: Es ist kein Ordner verbunden. Unter Apps kannst du einen verbinden.',
                'es' => $thing.' no se ha guardado: no hay ninguna carpeta conectada. Puedes conectar una en Apps.',
                'fr' => $thing.' n’a pas été '.$saved.' : aucun dossier n’est connecté. Vous pouvez en connecter un dans Apps.',
                'tr' => $thing.' kaydedilmedi: Bağlı bir klasör yok. Uygulamalar bölümünden bir klasör bağlayabilirsiniz.',
                default => $thing.' was not saved: no folder is connected. You can connect one under Apps.',
            };
        }

        $name = self::CLOUDS[$cloud] ?? $cloud;

        return match ($lang) {
            'de' => $thing.' wurde nicht gespeichert: Es ist kein '.$name.'-Ordner verbunden. Unter Apps kannst du einen verbinden.',
            'es' => $thing.' no se ha guardado: no hay ninguna carpeta de '.$name.' conectada. Puedes conectar una en Apps.',
            'fr' => $thing.' n’a pas été '.$saved.' : aucun dossier '.$name.' n’est connecté. Vous pouvez en connecter un dans Apps.',
            'tr' => $thing.' kaydedilmedi: Bağlı bir '.$name.' klasörü yok. Uygulamalar bölümünden bir klasör bağlayabilirsiniz.',
            default => $thing.' was not saved: no '.$name.' folder is connected. You can connect one under Apps.',
        };
    }
}
