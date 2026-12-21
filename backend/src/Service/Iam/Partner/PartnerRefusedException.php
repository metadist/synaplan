<?php

declare(strict_types=1);

namespace App\Service\Iam\Partner;

final class PartnerRefusedException extends \DomainException
{
    public function __construct(
        public readonly PartnerRefusal $reason,
        string $message = '',
    ) {
        parent::__construct('' !== $message ? $message : $reason->value);
    }
}
