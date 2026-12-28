<?php

declare(strict_types=1);

namespace App\Service\File;

use App\Entity\User;
use App\Service\RateLimitService;

/**
 * What a request is told when the account's limit for reading files is used
 * up: the same answer for the Files page, the chat and the projects, with the
 * code the app says in the person's language.
 */
final class FileReadingLimit
{
    public const ACTION = 'FILE_ANALYSIS';

    /**
     * @return array{error: string, rate_limit_exceeded: true, action: string, used: int, limit: int, code?: string, resetAt?: int}|null null while files may be read
     */
    public static function refusal(RateLimitService $rates, User $user): ?array
    {
        $check = $rates->checkLimit($user, self::ACTION);
        if ($check['allowed'] ?? false) {
            return null;
        }
        $answer = self::answer(self::ACTION, $check);

        return ['error' => $answer['error'].". Used: {$answer['used']}/{$answer['limit']}"] + $answer;
    }

    /**
     * The answer for a used-up limit of any action. Only the one for reading
     * files has a code: the app has no sentence for the others.
     *
     * @param array<string, mixed> $check what {@see RateLimitService::checkLimit()} said
     *
     * @return array{error: string, rate_limit_exceeded: true, action: string, used: int, limit: int, code?: string, resetAt?: int}
     */
    public static function answer(string $action, array $check): array
    {
        $answer = [
            'error' => 'Rate limit exceeded for '.$action,
            'rate_limit_exceeded' => true,
            'action' => $action,
            'used' => (int) ($check['used'] ?? 0),
            'limit' => (int) ($check['limit'] ?? 0),
        ];
        if (self::ACTION !== $action) {
            return $answer;
        }
        $answer['code'] = UploadRefusal::RATE;
        // Missing for a limit that never frees by itself.
        if (\is_int($check['reset_at'] ?? null)) {
            $answer['resetAt'] = $check['reset_at'];
        }

        return $answer;
    }
}
