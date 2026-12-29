<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Service\Security\EncryptionService;
use App\Service\Tool\ApprovalArgs;
use Psr\Log\NullLogger;

/** The real encryption of approved arguments, under a key that exists only in tests. */
final class ApprovalArgsFactory
{
    public static function create(string $appSecret = 'test-app-secret'): ApprovalArgs
    {
        return new ApprovalArgs(new EncryptionService($appSecret, new NullLogger()));
    }
}
