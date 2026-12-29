<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

/**
 * What the opened step of an approved action tells its person, in the
 * language of the run. The model reads another text, in English and with
 * what it has to do next ({@see ChatToolResult::shownAs()}).
 */
enum ChatRunStepText: string
{
    private const VALUE = '%value%';

    private const TEXTS = [
        'done' => [
            'en' => 'Done.',
            'de' => 'Erledigt.',
            'es' => 'Hecho.',
            'fr' => 'C\'est fait.',
            'tr' => 'Tamamlandı.',
        ],
        'failed' => [
            'en' => 'That did not work.',
            'de' => 'Das hat nicht geklappt.',
            'es' => 'No funcionó.',
            'fr' => 'Cela n\'a pas fonctionné.',
            'tr' => 'İşlem başarısız oldu.',
        ],
        'not_done' => [
            'en' => 'Did not work: %value%',
            'de' => 'Nicht geklappt: %value%',
            'es' => 'No funcionó: %value%',
            'fr' => 'Échec : %value%',
            'tr' => 'Başarısız: %value%',
        ],
        'on_the_way' => [
            'en' => 'On the way: %value%',
            'de' => 'Unterwegs: %value%',
            'es' => 'En camino: %value%',
            'fr' => 'En cours d\'envoi : %value%',
            'tr' => 'Yolda: %value%',
        ],
        'valid_until' => [
            'en' => 'Valid until %value% UTC',
            'de' => 'Gültig bis %value% UTC',
            'es' => 'Válido hasta %value% UTC',
            'fr' => 'Valable jusqu\'au %value% UTC',
            'tr' => 'Son geçerlilik: %value% UTC',
        ],
        'already_in_calendar' => [
            'en' => 'The entry was already in the calendar.',
            'de' => 'Der Eintrag stand schon im Kalender.',
            'es' => 'La entrada ya estaba en el calendario.',
            'fr' => 'L\'entrée était déjà dans le calendrier.',
            'tr' => 'Kayıt zaten takvimdeydi.',
        ],
        'result_lost' => [
            'en' => 'This action ran, but its result was lost. Please check whether it worked.',
            'de' => 'Diese Aktion lief, aber ihr Ergebnis ging verloren. Bitte prüfe, ob sie geklappt hat.',
            'es' => 'Esta acción se ejecutó, pero se perdió su resultado. Comprueba si funcionó.',
            'fr' => 'Cette action a été exécutée, mais son résultat a été perdu. Vérifiez si elle a fonctionné.',
            'tr' => 'Bu işlem çalıştı, ancak sonucu kayboldu. Lütfen başarılı olup olmadığını kontrol edin.',
        ],
        'reason_lost' => [
            'en' => 'This action did not work, and the reason was lost. Please check what became of it before you ask for it again.',
            'de' => 'Diese Aktion hat nicht geklappt, und der Grund ging verloren. Bitte prüfe, was davon geschehen ist, bevor du noch einmal danach fragst.',
            'es' => 'Esta acción no funcionó y se perdió el motivo. Comprueba qué llegó a hacerse antes de volver a pedirla.',
            'fr' => 'Cette action n\'a pas fonctionné et la raison a été perdue. Vérifiez ce qui a été fait avant de la redemander.',
            'tr' => 'Bu işlem başarısız oldu ve nedeni kayboldu. Yeniden istemeden önce lütfen ne kadarının yapıldığını kontrol edin.',
        ],
        'details_lost' => [
            'en' => 'This action did not run: the details you approved can no longer be read in full. Please ask for it again.',
            'de' => 'Diese Aktion wurde nicht ausgeführt: Was du freigegeben hast, lässt sich nicht mehr vollständig lesen. Bitte frage noch einmal danach.',
            'es' => 'Esta acción no se ejecutó: los detalles que aprobaste ya no se pueden leer por completo. Vuelve a pedirla.',
            'fr' => 'Cette action n\'a pas été exécutée : les détails que vous avez approuvés ne peuvent plus être lus en entier. Veuillez la redemander.',
            'tr' => 'Bu işlem yapılmadı: onayladığınız ayrıntılar artık tam olarak okunamıyor. Lütfen yeniden isteyin.',
        ],
    ];

    case Done = 'done';
    case Failed = 'failed';
    case NotDone = 'not_done';
    case OnTheWay = 'on_the_way';
    case ValidUntil = 'valid_until';
    case AlreadyInCalendar = 'already_in_calendar';
    case ResultLost = 'result_lost';
    case ReasonLost = 'reason_lost';
    case DetailsLost = 'details_lost';

    /** @param string $value what the text names, for the ones that name something */
    public function in(string $locale, string $value = ''): string
    {
        $texts = self::TEXTS[$this->value];

        return str_replace(self::VALUE, $value, $texts[strtolower(substr($locale, 0, 2))] ?? $texts['en']);
    }

    /**
     * The text with the names it is about, or nothing when there are none.
     *
     * @param list<string> $names
     */
    public function naming(string $locale, array $names): string
    {
        return [] === $names ? '' : $this->in($locale, implode(', ', $names));
    }
}
