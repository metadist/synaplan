<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

/**
 * What the chat says when a run ended before the action its person had
 * approved. It stands under the sentence for why the run ended.
 */
final class ChatRunNotRun
{
    private const SENTENCES = [
        'en' => 'The action you approved did not run: nothing was sent or changed.',
        'de' => 'Die Aktion, die du freigegeben hast, wurde nicht ausgeführt: Es wurde nichts gesendet oder geändert.',
        'es' => 'La acción que aprobaste no se ejecutó: no se envió ni se cambió nada.',
        'fr' => 'L\'action que vous avez approuvée n\'a pas été exécutée : rien n\'a été envoyé ni modifié.',
        'tr' => 'Onayladığınız işlem yapılmadı: hiçbir şey gönderilmedi veya değiştirilmedi.',
    ];

    public static function sentence(string $locale): string
    {
        return self::SENTENCES[strtolower(substr($locale, 0, 2))] ?? self::SENTENCES['en'];
    }
}
