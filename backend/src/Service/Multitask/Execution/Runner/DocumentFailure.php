<?php

declare(strict_types=1);

namespace App\Service\Multitask\Execution\Runner;

use App\AI\Exception\ChatFailureClassifier;
use App\AI\Exception\ChatFailureReason;
use App\AI\Exception\ProviderException;
use App\Service\Multitask\Execution\NodeResult;
use App\Service\Multitask\Execution\Recovery\ModelFallbackRunner;

/**
 * The result of a document step whose model did not deliver a file.
 *
 * The error is one plain sentence for the person, in the run's language:
 * it stands on the step's card and in the reply. The metadata says whether
 * another model could do better, so the step can be run again.
 */
final readonly class DocumentFailure
{
    private const TIMEOUT = 'timeout';
    private const UNAVAILABLE = 'unavailable';
    private const UNUSABLE = 'unusable';
    private const OWN_ERROR = 'own_error';

    /**
     * kind => [first model only, other models tried too] => language => sentence.
     * An error of our own has one sentence: no other model is tried for it.
     */
    private const TEXT = [
        self::TIMEOUT => [
            [
                'en' => 'I could not create the document: the AI model did not answer in time. Please try again in a few minutes.',
                'de' => 'Ich konnte das Dokument nicht erstellen: Das KI-Modell hat nicht rechtzeitig geantwortet. Bitte versuche es in ein paar Minuten noch einmal.',
                'es' => 'No pude crear el documento: el modelo de IA no respondió a tiempo. Inténtalo de nuevo en unos minutos.',
                'fr' => 'Je n’ai pas pu créer le document : le modèle d’IA n’a pas répondu à temps. Veuillez réessayer dans quelques minutes.',
                'tr' => 'Belgeyi oluşturamadım: yapay zekâ modeli zamanında yanıt vermedi. Lütfen birkaç dakika sonra tekrar dene.',
            ],
            [
                'en' => 'I could not create the document: the AI model did not answer in time, and neither did the other models I tried. Please try again in a few minutes.',
                'de' => 'Ich konnte das Dokument nicht erstellen: Das KI-Modell hat nicht rechtzeitig geantwortet, und die anderen Modelle, die ich versucht habe, auch nicht. Bitte versuche es in ein paar Minuten noch einmal.',
                'es' => 'No pude crear el documento: el modelo de IA no respondió a tiempo, y los otros modelos que probé tampoco. Inténtalo de nuevo en unos minutos.',
                'fr' => 'Je n’ai pas pu créer le document : le modèle d’IA n’a pas répondu à temps, et les autres modèles que j’ai essayés non plus. Veuillez réessayer dans quelques minutes.',
                'tr' => 'Belgeyi oluşturamadım: yapay zekâ modeli zamanında yanıt vermedi, denediğim diğer modeller de yanıt vermedi. Lütfen birkaç dakika sonra tekrar dene.',
            ],
        ],
        self::UNAVAILABLE => [
            [
                'en' => 'I could not create the document: the AI model is not available right now. Please try again in a few minutes.',
                'de' => 'Ich konnte das Dokument nicht erstellen: Das KI-Modell ist gerade nicht erreichbar. Bitte versuche es in ein paar Minuten noch einmal.',
                'es' => 'No pude crear el documento: el modelo de IA no está disponible en este momento. Inténtalo de nuevo en unos minutos.',
                'fr' => 'Je n’ai pas pu créer le document : le modèle d’IA n’est pas disponible pour le moment. Veuillez réessayer dans quelques minutes.',
                'tr' => 'Belgeyi oluşturamadım: yapay zekâ modeli şu anda kullanılamıyor. Lütfen birkaç dakika sonra tekrar dene.',
            ],
            [
                'en' => 'I could not create the document: the AI model is not available right now, and neither are the other models I tried. Please try again in a few minutes.',
                'de' => 'Ich konnte das Dokument nicht erstellen: Das KI-Modell ist gerade nicht erreichbar, und die anderen Modelle, die ich versucht habe, auch nicht. Bitte versuche es in ein paar Minuten noch einmal.',
                'es' => 'No pude crear el documento: el modelo de IA no está disponible en este momento, y los otros modelos que probé tampoco. Inténtalo de nuevo en unos minutos.',
                'fr' => 'Je n’ai pas pu créer le document : le modèle d’IA n’est pas disponible pour le moment, et les autres modèles que j’ai essayés non plus. Veuillez réessayer dans quelques minutes.',
                'tr' => 'Belgeyi oluşturamadım: yapay zekâ modeli şu anda kullanılamıyor, denediğim diğer modeller de kullanılamıyor. Lütfen birkaç dakika sonra tekrar dene.',
            ],
        ],
        self::UNUSABLE => [
            [
                'en' => 'I could not create the document: the AI model did not return a usable file. Please try again.',
                'de' => 'Ich konnte das Dokument nicht erstellen: Das KI-Modell hat keine brauchbare Datei geliefert. Bitte versuche es noch einmal.',
                'es' => 'No pude crear el documento: el modelo de IA no devolvió un archivo utilizable. Inténtalo de nuevo.',
                'fr' => 'Je n’ai pas pu créer le document : le modèle d’IA n’a pas renvoyé de fichier utilisable. Veuillez réessayer.',
                'tr' => 'Belgeyi oluşturamadım: yapay zekâ modeli kullanılabilir bir dosya döndürmedi. Lütfen tekrar dene.',
            ],
            [
                'en' => 'I could not create the document: neither the AI model nor the other models I tried returned a usable file. Please try again.',
                'de' => 'Ich konnte das Dokument nicht erstellen: Weder das KI-Modell noch die anderen Modelle, die ich versucht habe, haben eine brauchbare Datei geliefert. Bitte versuche es noch einmal.',
                'es' => 'No pude crear el documento: ni el modelo de IA ni los otros modelos que probé devolvieron un archivo utilizable. Inténtalo de nuevo.',
                'fr' => 'Je n’ai pas pu créer le document : ni le modèle d’IA ni les autres modèles que j’ai essayés n’ont renvoyé de fichier utilisable. Veuillez réessayer.',
                'tr' => 'Belgeyi oluşturamadım: ne yapay zekâ modeli ne de denediğim diğer modeller kullanılabilir bir dosya döndürdü. Lütfen tekrar dene.',
            ],
        ],
        self::OWN_ERROR => [
            [
                'en' => 'I could not create the document: something went wrong on our side. Please try again.',
                'de' => 'Ich konnte das Dokument nicht erstellen: Bei uns ist etwas schiefgegangen. Bitte versuche es noch einmal.',
                'es' => 'No pude crear el documento: algo salió mal por nuestra parte. Inténtalo de nuevo.',
                'fr' => 'Je n’ai pas pu créer le document : un problème est survenu de notre côté. Veuillez réessayer.',
                'tr' => 'Belgeyi oluşturamadım: bizim tarafımızda bir sorun oluştu. Lütfen tekrar dene.',
            ],
        ],
    ];

    /** A message that names a timeout, for an error that carries no structured reason. */
    private const TIMEOUT_WORDING = '/time(?:d\s)?\s?out/i';

    public function __construct(
        private ChatFailureClassifier $classifier = new ChatFailureClassifier(),
    ) {
    }

    /**
     * The model call threw. Another model is worth a try when the provider
     * failed (a stall, an outage, a rate limit, a refusal). A missing key or
     * an empty account is the same for every call, and an error in our own
     * code is not the model's.
     *
     * @param int|null $forcedModelId the model this call was told to use; null on the first call
     */
    public function thrown(\Throwable $error, mixed $language, ?int $forcedModelId): NodeResult
    {
        $reason = $this->classifier->classify($error);
        $fromProvider = $error instanceof ProviderException || ChatFailureReason::Unknown !== $reason;

        return $this->result(self::kindOf($reason, $error->getMessage(), $fromProvider), $language, $forcedModelId, [
            'retryable' => $fromProvider && $reason->suggestsOtherModel(),
            'provider' => $error instanceof ProviderException ? $error->getProviderName() : null,
            'model_id' => $forcedModelId,
            'reason' => $reason->value,
        ]);
    }

    /**
     * The model answered, and its answer was not a file.
     *
     * @param int|null $usedModelId the model that answered, when the handler named it
     */
    public function noFile(mixed $language, ?int $forcedModelId, ?int $usedModelId): NodeResult
    {
        return $this->result(self::UNUSABLE, $language, $forcedModelId, [
            'retryable' => true,
            'provider' => null,
            'model_id' => $usedModelId ?? $forcedModelId,
            'reason' => 'no_file',
        ]);
    }

    /**
     * The file could not be written, and no model was asked for it.
     */
    public function notWritten(mixed $language): NodeResult
    {
        return $this->result(self::OWN_ERROR, $language, null, [
            'retryable' => false,
            'provider' => null,
            'model_id' => null,
            'reason' => 'not_written',
        ]);
    }

    /**
     * @param array<string, mixed> $failure
     */
    private function result(string $kind, mixed $language, ?int $forcedModelId, array $failure): NodeResult
    {
        $texts = self::TEXT[$kind][null === $forcedModelId ? 0 : 1] ?? self::TEXT[$kind][0];

        return NodeResult::explainedFailure(
            $texts[\is_string($language) ? $language : 'en'] ?? $texts['en'],
            [ModelFallbackRunner::META_FAILURE => $failure],
        );
    }

    private static function kindOf(ChatFailureReason $reason, string $message, bool $fromProvider): string
    {
        $unnamed = $fromProvider ? self::UNUSABLE : self::OWN_ERROR;

        return match ($reason) {
            ChatFailureReason::Timeout => self::TIMEOUT,
            ChatFailureReason::UpstreamUnavailable,
            ChatFailureReason::RateLimited,
            ChatFailureReason::ModelUnavailable,
            ChatFailureReason::AuthFailed,
            ChatFailureReason::QuotaExceeded => self::UNAVAILABLE,
            default => 1 === preg_match(self::TIMEOUT_WORDING, $message) ? self::TIMEOUT : $unnamed,
        };
    }
}
