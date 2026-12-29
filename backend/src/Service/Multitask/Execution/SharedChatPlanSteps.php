<?php

declare(strict_types=1);

namespace App\Service\Multitask\Execution;

use App\Service\Chat\Shared\ChatWriters;
use App\Service\Chat\Shared\SharedChats;
use App\Service\Multitask\Plan\Capability;

/**
 * The plan steps of a chat several people write in: nobody's account is used
 * there (§0 #125). A step that sends, saves, reads a mailbox or a folder,
 * calls a connected tool or starts a research does not run, whoever asked for
 * it. Its card and a reply step that depends on it say why, in the language
 * of the message.
 *
 * What remains is what an incognito chat may do ({@see IncognitoPlanSteps}),
 * the search in the folder of the chat's project, and a question to the
 * person: unlike an incognito chat, this one stores its messages.
 *
 * And a plan ends with its running step when the person it works for may no
 * longer write in the chat, or when others came in who must not read what it
 * found before.
 */
final class SharedChatPlanSteps
{
    /** Short enough for the step's card, which shows at most 240 characters. */
    private const REFUSED = [
        'de' => 'Dieser Schritt lief nicht: In diesem Chat schreiben mehrere Personen. Darum nutzt er weder Mail, Kalender, Notion, Ordner noch verbundene Werkzeuge und startet keine Recherche. Dafür brauchst du einen eigenen Chat.',
        'es' => 'Este paso no se ha ejecutado: en este chat escriben varias personas. Por eso no usa correo, calendario, Notion, carpetas ni herramientas conectadas, ni inicia investigaciones. Para eso, usa un chat propio.',
        'fr' => 'Cette étape n’a pas été exécutée : plusieurs personnes écrivent dans ce chat. Il n’utilise donc ni e-mail, ni agenda, ni Notion, ni dossiers, ni outils connectés, et ne lance pas de recherche. Utilisez un chat à vous pour cela.',
        'tr' => 'Bu adım çalıştırılmadı: Bu sohbette birden fazla kişi yazıyor. Bu nedenle e-posta, takvim, Notion, klasör veya bağlı araç kullanmaz ve araştırma başlatmaz. Bunun için kendi sohbetinizi kullanın.',
        'en' => 'This step did not run: several people write in this chat, so it uses nobody’s mail, calendar, Notion, folders or connected tools and starts no research. Use a chat of your own for that.',
    ];

    private const ENDED = [
        'de' => 'Dieser Schritt lief nicht: Seit der Frage hat sich geändert, wer in diesem Chat schreiben kann.',
        'es' => 'Este paso no se ha ejecutado: desde la pregunta ha cambiado quién puede escribir en este chat.',
        'fr' => 'Cette étape n’a pas été exécutée : depuis la question, les personnes qui peuvent écrire dans ce chat ont changé.',
        'tr' => 'Bu adım çalıştırılmadı: Soru sorulduktan sonra bu sohbette kimlerin yazabileceği değişti.',
        'en' => 'This step did not run: who can write in this chat has changed since you asked.',
    ];

    /** In-memory flag of a step that did not run because the plan ended ({@see ChatWriters::mayGoOn()}). */
    private const META_ENDED = 'plan_ended_with_the_right';

    /** The failed result of a step such a chat does not run, or null when the step may run. */
    public static function refusal(Capability $capability, NodeContext $context, ?ChatWriters $writers = null): ?NodeResult
    {
        $language = $context->classification['language'] ?? null;
        if (false === $writers?->mayGoOnWith($context->message)) {
            return NodeResult::explainedFailure(self::in(self::ENDED, $language), [self::META_ENDED => true]);
        }

        return empty($context->options[SharedChats::TURN_OPTION]) || Capability::RagQuery === $capability || IncognitoPlanSteps::allows($capability)
            ? null
            : NodeResult::explainedFailure(self::sentence($language));
    }

    /**
     * Whether the answer of a plan that ended leaves out what this step
     * found: a mail, a file or a note was read for one person, and the
     * answer is for everybody in the chat.
     */
    public static function keepsBack(Capability $capability, NodeContext $context): bool
    {
        if (IncognitoPlanSteps::allows($capability)) {
            return false;
        }
        foreach ($context->allResults() as $result) {
            if (true === ($result->metadata[self::META_ENDED] ?? false)) {
                return true;
            }
        }

        return false;
    }

    public static function sentence(mixed $language): string
    {
        return self::in(self::REFUSED, $language);
    }

    /**
     * @param array<string, string> $sentences
     */
    private static function in(array $sentences, mixed $language): string
    {
        return $sentences[\is_string($language) ? $language : 'en'] ?? $sentences['en'];
    }
}
