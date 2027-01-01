<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

/**
 * What the chat says under an answer whose file had to be built anew for a
 * change ({@see ChatRunDocumentEdits}): the copy looks different from the
 * file the person gave. The model is not asked to say it, since it often
 * does not.
 */
final class ChatRunRebuilt
{
    private const MAX_HOPS = 20;

    private const SENTENCES = [
        'en' => 'Note: “%s” had to be built anew for this change. Images, charts, headers, footers or styles of the original may be missing in the copy. The original file is unchanged.',
        'de' => 'Hinweis: „%s“ musste für diese Änderung neu aufgebaut werden. Bilder, Diagramme, Kopf- und Fußzeilen oder Formatierungen des Originals können in der Kopie fehlen. Die Originaldatei ist unverändert.',
        'es' => 'Nota: para este cambio hubo que volver a crear «%s». En la copia pueden faltar imágenes, gráficos, encabezados, pies de página o estilos del original. El archivo original no ha cambiado.',
        'fr' => 'Remarque : « %s » a dû être recréé pour cette modification. Des images, des graphiques, des en-têtes, des pieds de page ou des styles de l’original peuvent manquer dans la copie. Le fichier d’origine reste inchangé.',
        'tr' => 'Not: Bu değişiklik için “%s” yeniden oluşturuldu. Kopyada özgün dosyanın resimleri, grafikleri, üst ve alt bilgileri veya stilleri eksik olabilir. Özgün dosya değişmedi.',
    ];

    /** One sentence for each such file, or an empty text. */
    public static function note(ChatRunState $state): string
    {
        $sentence = self::SENTENCES[strtolower(substr($state->locale, 0, 2))] ?? self::SENTENCES['en'];

        return implode("\n\n", array_map(static fn (string $name): string => sprintf($sentence, self::plain($name)), self::names($state)));
    }

    /** @return list<string> the files whose copy the person gets, those of the run this one goes on from first */
    public static function names(ChatRunState $state): array
    {
        $names = $state->rebuilt;
        foreach ($state->builtAnew as $copy => $name) {
            if (\in_array(self::last($state, $copy), $state->made, true)) {
                $names[] = $name;
            }
        }

        return array_values(array_unique($names));
    }

    /** The copy the person gets when a copy was changed again in the same answer. */
    private static function last(ChatRunState $state, int $file): int
    {
        for ($hops = 0; isset($state->changed[$file]) && $hops < self::MAX_HOPS; ++$hops) {
            $file = $state->changed[$file]['to'];
        }

        return $file;
    }

    /** A file name is text of the person: no markup, no second line. */
    private static function plain(string $name): string
    {
        return addcslashes(trim((string) preg_replace('/[\p{C}\s]+/u', ' ', $name)), '\\`*_[]<>|~#!');
    }
}
