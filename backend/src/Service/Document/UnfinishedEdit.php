<?php

declare(strict_types=1);

namespace App\Service\Document;

/** What the person reads below a changed file when a limit ended the change before the model was done. */
final class UnfinishedEdit
{
    private const SENTENCES = [
        'en' => 'Note: this change took longer than one answer allows, so a part of it may be missing. Please check the file and ask again for what is missing.',
        'de' => 'Hinweis: Diese Änderung hat länger gedauert, als eine Antwort erlaubt. Ein Teil kann deshalb fehlen. Bitte prüfe die Datei und frage nach dem, was noch fehlt.',
        'es' => 'Nota: este cambio ha tardado más de lo que permite una respuesta, por lo que puede faltar una parte. Revisa el archivo y vuelve a pedir lo que falte.',
        'fr' => 'Remarque : cette modification a pris plus de temps qu’une réponse n’en permet, une partie peut donc manquer. Vérifiez le fichier et redemandez ce qui manque.',
        'tr' => 'Not: Bu değişiklik bir yanıtın izin verdiğinden uzun sürdü, bu yüzden bir kısmı eksik olabilir. Lütfen dosyayı kontrol edin ve eksik olanı yeniden isteyin.',
    ];

    private function __construct()
    {
    }

    public static function note(string $language): string
    {
        return self::SENTENCES[strtolower(substr($language, 0, 2))] ?? self::SENTENCES['en'];
    }
}
