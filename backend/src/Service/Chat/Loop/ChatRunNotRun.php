<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

/**
 * What the chat says when a run ended before the action its person had
 * approved. It stands under the sentence for why the run ended. It speaks of
 * that action only: an earlier one of the same run may have been done.
 */
final class ChatRunNotRun
{
    private const SENTENCES = [
        'en' => 'The last action you approved did not run.',
        'de' => 'Die Aktion, die du zuletzt freigegeben hast, wurde nicht ausgeführt.',
        'es' => 'La última acción que aprobaste no se ejecutó.',
        'fr' => 'La dernière action que vous avez approuvée n\'a pas été exécutée.',
        'tr' => 'Son onayladığınız işlem yapılmadı.',
    ];

    public static function sentence(string $locale): string
    {
        return self::SENTENCES[strtolower(substr($locale, 0, 2))] ?? self::SENTENCES['en'];
    }
}
