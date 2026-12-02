<?php

declare(strict_types=1);

namespace App\Service\File\Mail;

use App\Service\Config\Runtime\RuntimeConfigContext;
use App\Service\Config\Runtime\RuntimeConfigContributorInterface;

/**
 * `features.mailFilesEnabled`: the file pickers offer `.eml` and `.msg`.
 */
final readonly class MailFilesRuntimeConfig implements RuntimeConfigContributorInterface
{
    public function __construct(private MailFilesConfig $config)
    {
    }

    public function contribute(RuntimeConfigContext $context): array
    {
        return ['features' => ['mailFilesEnabled' => $this->config->isEnabled()]];
    }
}
