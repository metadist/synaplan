<?php

declare(strict_types=1);

namespace App\Service\Guard;

use App\Entity\Message;
use App\Entity\User;
use App\Service\Prompt\UserUtteranceLanguage;
use Psr\Log\LoggerInterface;

/**
 * Asks the guard about one message and, when it is held back, picks the
 * reply. Null means "answer as usual": the channel is off, the guard could
 * not decide, or it is not sure enough.
 *
 * The log carries the verdict and a short hash of the text, never the text
 * or the sender.
 */
final readonly class InjectionScreen
{
    public function __construct(
        private GuardConfig $config,
        private PromptInjectionGuard $guard,
        private InjectionStrikes $strikes,
        private InjectionReplyCatalog $replies,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * What the guard reads of a stored inbound message: its text and any text
     * already extracted from its attachments (a WhatsApp document). Email
     * attachments are extracted later in the pipeline and are not part of it.
     */
    public static function textOf(Message $message): string
    {
        $files = trim($message->getAllFilesText());

        return '' === $files ? $message->getText() : $message->getText()."\n\n".$files;
    }

    public function screen(GuardChannel $channel, string $sender, string $text, ?User $user): ?InjectionReply
    {
        if ('' === trim($text) || !$this->config->isEnabled($channel)) {
            return null;
        }

        $started = microtime(true);
        $verdict = $this->guard->check($channel, $text, $user);
        $minConfidence = $this->config->minConfidence();
        $heldBack = $verdict->holdsBack($minConfidence);

        $context = [
            'channel' => $channel->value,
            'decided' => $verdict->decided,
            'injection' => $verdict->injection,
            'confidence' => $verdict->confidence,
            'category' => $verdict->category,
            'held_back' => $heldBack,
            'latency_ms' => (int) round((microtime(true) - $started) * 1000),
            'text_hash' => substr(hash('sha256', $text), 0, 12),
        ];
        if (!$verdict->decided) {
            $this->logger->warning('Injection guard could not decide; message passed unchecked', $context + ['failure' => $verdict->failure]);

            return null;
        }
        if (!$heldBack) {
            $this->logger->info('Injection guard passed a message', $context);

            return null;
        }

        $strikes = $this->strikes->record($channel, $sender);
        $language = UserUtteranceLanguage::detect($text, 'en');
        $pick = $this->replies->pick($strikes, $language);
        if (null !== $pick['number']) {
            $this->strikes->rememberVariant($channel, $sender, $strikes, $pick['number']);
        }
        $this->logger->notice('Injection guard held a message back', $context + [
            'strikes' => $strikes->count,
            'variant' => $pick['variant'],
        ]);

        return new InjectionReply($pick['text'], $pick['image'], $language, $pick['variant'], $pick['silent'], $verdict);
    }
}
