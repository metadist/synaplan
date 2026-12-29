<?php

declare(strict_types=1);

namespace App\Service\Tool;

use App\Entity\Approval;
use App\Service\Security\EncryptionService;

/**
 * The arguments an approved call runs with.
 *
 * What a person sees of an approval is masked ({@see ApprovalArgsRedactor}).
 * What runs is what was asked for, so the row also keeps those arguments
 * encrypted, for as long as the call can still run.
 */
final readonly class ApprovalArgs
{
    public function __construct(
        private EncryptionService $encryption,
    ) {
    }

    /**
     * @param array<string, mixed> $args
     */
    public function seal(Approval $approval, array $args): void
    {
        $plain = json_encode($args, \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION);
        $approval->sealArgs($this->encryption->encrypt($plain, Approval::argsPlace($approval->getOwnerId())));
    }

    /**
     * The arguments as they were asked for, or null when the row no longer
     * holds them: another APP_SECRET encrypted them, or an earlier release
     * stored the masked copy only and something in it is masked.
     *
     * @return array<string, mixed>|null
     */
    public function open(Approval $approval): ?array
    {
        $sealed = $approval->getSealedArgs();
        if (null === $sealed) {
            return $this->ofAnEarlierRelease($approval);
        }

        try {
            $args = json_decode($this->encryption->decrypt($sealed, Approval::argsPlace($approval->getOwnerId())), true, flags: \JSON_THROW_ON_ERROR);
        } catch (\RuntimeException|\JsonException) {
            return null;
        }

        return \is_array($args) ? $args : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function ofAnEarlierRelease(Approval $approval): ?array
    {
        $args = $approval->getArgs() ?? [];
        unset($args[Approval::ARGS_RESOLVED_REQUEST]);

        return self::holdsMask($args) ? null : $args;
    }

    /**
     * @param array<array-key, mixed> $args
     */
    private static function holdsMask(array $args): bool
    {
        foreach ($args as $value) {
            if (ApprovalArgsRedactor::MASK === $value || (\is_array($value) && self::holdsMask($value))) {
                return true;
            }
        }

        return false;
    }
}
