<?php

declare(strict_types=1);

namespace App\Service\Document;

/** What the person reads below a change that became a new file, because somebody saved the one it was made from. */
final class SavedMeanwhile
{
    private const SENTENCES = [
        'en' => 'Note: the file was changed while I worked on it. I left it as it is now. My change is in this new file, which was made from the version before.',
        'de' => 'Hinweis: Die Datei wurde geändert, während ich daran gearbeitet habe. Ich habe sie so gelassen, wie sie jetzt ist. Meine Änderung steht in dieser neuen Datei, die aus der vorherigen Version entstanden ist.',
        'es' => 'Nota: el archivo se modificó mientras yo trabajaba en él. Lo he dejado como está ahora. Mi cambio está en este archivo nuevo, creado a partir de la versión anterior.',
        'fr' => 'Remarque : le fichier a été modifié pendant que j’y travaillais. Je l’ai laissé tel qu’il est maintenant. Ma modification se trouve dans ce nouveau fichier, créé à partir de la version précédente.',
        'tr' => 'Not: Ben üzerinde çalışırken dosya değiştirildi. Dosyayı şu anki haliyle bıraktım. Değişikliğim, önceki sürümden oluşturulan bu yeni dosyada.',
    ];

    private function __construct()
    {
    }

    public static function note(string $language): string
    {
        return self::SENTENCES[strtolower(substr($language, 0, 2))] ?? self::SENTENCES['en'];
    }
}
