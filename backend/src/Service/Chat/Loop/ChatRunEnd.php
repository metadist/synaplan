<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

/**
 * Why a chat run ended, and the one true sentence the chat shows for it when
 * the run has no answer of its own to deliver. A run its person stopped, or
 * answered with a chat message, says nothing more: it has no sentence.
 */
enum ChatRunEnd: string
{
    private const SENTENCES = [
        'no_progress' => [
            'en' => 'I stopped because I was not getting closer to an answer.',
            'de' => 'Ich habe aufgehört, weil ich einer Antwort nicht näher kam.',
            'es' => 'Me detuve porque no me acercaba a una respuesta.',
            'fr' => 'Je me suis arrêté, car je ne me rapprochais pas d\'une réponse.',
            'tr' => 'Bir cevaba yaklaşamadığım için durdum.',
        ],
        'finish_fallback' => [
            'en' => 'I could not write the final summary, so this is the last answer I had.',
            'de' => 'Ich konnte die Zusammenfassung nicht schreiben; das ist meine letzte Antwort.',
            'es' => 'No pude escribir el resumen final; esta es la última respuesta que tenía.',
            'fr' => 'Je n\'ai pas pu écrire le résumé final ; voici ma dernière réponse.',
            'tr' => 'Son özeti yazamadım; elimdeki son cevap bu.',
        ],
        'cost_limit' => [
            'en' => 'I stopped at the cost limit for one answer.',
            'de' => 'Ich habe beim Kostenlimit für eine Antwort aufgehört.',
            'es' => 'Me detuve en el límite de coste por respuesta.',
            'fr' => 'Je me suis arrêté à la limite de coût par réponse.',
            'tr' => 'Cevap başına maliyet sınırında durdum.',
        ],
        'payer_empty' => [
            'en' => 'I stopped because the monthly budget is almost used up.',
            'de' => 'Ich habe aufgehört, weil das Monatsbudget fast aufgebraucht ist.',
            'es' => 'Me detuve porque el presupuesto mensual está casi agotado.',
            'fr' => 'Je me suis arrêté, car le budget mensuel est presque épuisé.',
            'tr' => 'Aylık bütçe neredeyse tükendiği için durdum.',
        ],
        'circling' => [
            'en' => 'I stopped because I was going in circles.',
            'de' => 'Ich habe aufgehört, weil ich mich im Kreis gedreht habe.',
            'es' => 'Me detuve porque estaba dando vueltas en círculo.',
            'fr' => 'Je me suis arrêté, car je tournais en rond.',
            'tr' => 'Aynı yerde döndüğüm için durdum.',
        ],
        'context_full' => [
            'en' => 'I stopped because the conversation got too long to keep working.',
            'de' => 'Ich habe aufgehört, weil das Gespräch zu lang wurde, um weiterzuarbeiten.',
            'es' => 'Me detuve porque la conversación se hizo demasiado larga para seguir trabajando.',
            'fr' => 'Je me suis arrêté, car la conversation est devenue trop longue pour continuer.',
            'tr' => 'Konuşma çalışmaya devam edemeyeceğim kadar uzadığı için durdum.',
        ],
        'loop_off' => [
            'en' => 'Stopped: an administrator turned off long chat runs.',
            'de' => 'Gestoppt: Ein Administrator hat lange Chat-Läufe ausgeschaltet.',
            'es' => 'Detenido: un administrador desactivó las ejecuciones largas del chat.',
            'fr' => 'Arrêté : un administrateur a désactivé les exécutions longues du chat.',
            'tr' => 'Durduruldu: bir yönetici uzun sohbet çalıştırmalarını kapattı.',
        ],
        'budget_used' => [
            'en' => 'I stopped because the monthly budget is used up.',
            'de' => 'Ich habe aufgehört, weil das Monatsbudget aufgebraucht ist.',
            'es' => 'Me detuve porque el presupuesto mensual se ha agotado.',
            'fr' => 'Je me suis arrêté, car le budget mensuel est épuisé.',
            'tr' => 'Aylık bütçe tükendiği için durdum.',
        ],
        'account_gone' => [
            'en' => 'Interrupted: this account can no longer use the chat.',
            'de' => 'Unterbrochen: Dieses Konto kann den Chat nicht mehr nutzen.',
            'es' => 'Interrumpido: esta cuenta ya no puede usar el chat.',
            'fr' => 'Interrompu : ce compte ne peut plus utiliser le chat.',
            'tr' => 'Kesildi: bu hesap artık sohbeti kullanamıyor.',
        ],
        'chat_gone' => [
            'en' => 'Interrupted: this chat no longer exists.',
            'de' => 'Unterbrochen: Diesen Chat gibt es nicht mehr.',
            'es' => 'Interrumpido: este chat ya no existe.',
            'fr' => 'Interrompu : ce chat n\'existe plus.',
            'tr' => 'Kesildi: bu sohbet artık yok.',
        ],
        'chat_shared' => [
            'en' => 'Interrupted: several people write in this chat now, so work that began before does not go on here. Please ask again.',
            'de' => 'Unterbrochen: In diesem Chat schreiben jetzt mehrere Personen. Arbeit, die vorher begann, geht hier darum nicht weiter. Bitte frage noch einmal.',
            'es' => 'Interrumpido: ahora varias personas escriben en este chat, así que el trabajo que empezó antes no continúa aquí. Pregunta de nuevo.',
            'fr' => 'Interrompu : plusieurs personnes écrivent maintenant dans ce chat, le travail commencé avant ne se poursuit donc pas ici. Posez à nouveau votre question.',
            'tr' => 'Kesildi: bu sohbette artık birden fazla kişi yazıyor, bu yüzden daha önce başlayan iş burada devam etmiyor. Lütfen yeniden sorun.',
        ],
        'model_failed' => [
            'en' => 'The AI model did not answer, so I could not finish. Please send your message again.',
            'de' => 'Das KI-Modell hat nicht geantwortet, deshalb konnte ich nicht fertig werden. Bitte sende deine Nachricht noch einmal.',
            'es' => 'El modelo de IA no respondió, así que no pude terminar. Envía tu mensaje de nuevo.',
            'fr' => 'Le modèle d\'IA n\'a pas répondu, je n\'ai donc pas pu terminer. Renvoyez votre message.',
            'tr' => 'Yapay zekâ modeli yanıt vermedi, bu yüzden bitiremedim. Lütfen mesajınızı yeniden gönderin.',
        ],
        'worker_lost' => [
            'en' => 'Interrupted: the work stopped on the server before it was done. Please send your message again.',
            'de' => 'Unterbrochen: Die Arbeit brach auf dem Server ab, bevor sie fertig war. Bitte sende deine Nachricht noch einmal.',
            'es' => 'Interrumpido: el trabajo se detuvo en el servidor antes de terminar. Envía tu mensaje de nuevo.',
            'fr' => 'Interrompu : le travail s\'est arrêté sur le serveur avant la fin. Renvoyez votre message.',
            'tr' => 'Kesildi: iş bitmeden sunucuda durdu. Lütfen mesajınızı yeniden gönderin.',
        ],
    ];

    /** Instead of the budget in a chat several people write in, where the others read the sentence too. */
    private const SHARED_LIMIT = [
        'en' => 'I stopped because a usage limit is reached.',
        'de' => 'Ich habe aufgehört, weil ein Nutzungslimit erreicht ist.',
        'es' => 'Me detuve porque se ha alcanzado un límite de uso.',
        'fr' => 'Je me suis arrêté, car une limite d\'utilisation est atteinte.',
        'tr' => 'Bir kullanım sınırına ulaşıldığı için durdum.',
    ];

    case Answered = 'answered';
    case Finished = 'finished';
    case NoProgress = 'no_progress';
    case FinishFallback = 'finish_fallback';
    /** The cost limit per answer of a run stored before §0 #170; no run ends with it any more. */
    case CostLimit = 'cost_limit';
    case PayerEmpty = 'payer_empty';
    case Circling = 'circling';
    case ContextFull = 'context_full';
    case StoppedByUser = 'stopped_by_user';

    /** The run had asked its person, and they answered with a chat message: that message's turn goes on. */
    case AnsweredInChat = 'answered_in_chat';
    case LoopOff = 'loop_off';
    case BudgetUsed = 'budget_used';
    case AccountGone = 'account_gone';
    case ChatGone = 'chat_gone';

    /** Others came into the chat since the run began. An approval and a research asked for before say the same. */
    case ChatShared = 'chat_shared';
    case WorkerLost = 'worker_lost';
    case ModelFailed = 'model_failed';

    public function status(): ChatRunStatus
    {
        return match ($this) {
            self::Answered, self::Finished, self::NoProgress, self::FinishFallback, self::Circling, self::ContextFull, self::AnsweredInChat => ChatRunStatus::Completed,
            self::StoppedByUser, self::LoopOff => ChatRunStatus::Stopped,
            self::BudgetUsed, self::CostLimit, self::PayerEmpty => ChatRunStatus::BudgetUsed,
            self::AccountGone, self::ChatGone, self::ChatShared, self::WorkerLost => ChatRunStatus::Interrupted,
            self::ModelFailed => ChatRunStatus::Failed,
        };
    }

    /** The reason names the budget of the person who asked. */
    public function isAboutTheBudget(): bool
    {
        return ChatRunStatus::BudgetUsed === $this->status();
    }

    /** The sentence posted when the run ends without an answer, in the person's language. */
    public function sentence(string $locale, bool $shared = false): string
    {
        $lang = strtolower(substr($locale, 0, 2));
        $texts = $shared && $this->isAboutTheBudget() ? self::SHARED_LIMIT : (self::SENTENCES[$this->value] ?? null);
        if (null === $texts) {
            return '';
        }

        return $texts[$lang] ?? $texts['en'];
    }
}
