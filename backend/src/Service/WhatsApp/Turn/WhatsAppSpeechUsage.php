<?php

declare(strict_types=1);

namespace App\Service\WhatsApp\Turn;

use App\Entity\User;
use App\Model\SpeechTokenUsage;
use App\Service\RateLimitService;
use App\Service\Usage\LegacyUsageWriter;
use Psr\Log\LoggerInterface;

/**
 * The allowance and the usage row of a spoken WhatsApp reply.
 *
 * A voice note is answered by speech made on the operator's key. It is a
 * stored audio like the voice reply of a chat or a mail: it needs room in
 * the `AUDIOS` allowance, and it leaves one `AUDIOS` row with its model and
 * what it spoke (#4138). With the usage hook on, the hook wrote that row and
 * the writer returns it; no second row is written.
 *
 * The allowance and the row are the sender's, as for every other medium of a
 * WhatsApp turn. The speech of an anonymous sender is made under the shared
 * WhatsApp account: with the usage hook on, the hook's row is that account's,
 * and no row is added for the sender.
 */
final class WhatsAppSpeechUsage
{
    private const ACTION = 'AUDIOS';

    private function __construct()
    {
    }

    public static function admitted(RateLimitService $rateLimits, User $user): bool
    {
        return true === ($rateLimits->checkLimit($user, self::ACTION)['allowed'] ?? false);
    }

    /**
     * @param int                  $calledAs the account the speech was made under
     * @param array<string, mixed> $speech   what `AiFacade::synthesize()` returned
     */
    public static function record(RateLimitService $rateLimits, User $user, int $calledAs, array $speech, LoggerInterface $logger): void
    {
        if ($calledAs !== $user->getId() && true === LegacyUsageWriter::meter()?->config()->isOn()) {
            return;
        }

        try {
            LegacyUsageWriter::record($rateLimits, $user, self::ACTION, [
                'provider' => $speech['provider'] ?? 'unknown',
                'model' => $speech['model'] ?? 'unknown',
                'model_id' => $speech['model_id'] ?? null,
                'source' => 'WHATSAPP',
                'media_usage' => ['characters' => $speech['text_length'] ?? 0] + SpeechTokenUsage::reportedIn($speech),
            ]);
        } catch (\Throwable $e) {
            // The reply is made: a row that cannot be written must not stop it.
            $logger->error('WhatsApp: speech usage was not recorded', ['user_id' => $user->getId(), 'error' => $e->getMessage()]);
        }
    }
}
