<?php

declare(strict_types=1);

namespace App\Tests\Unit\Attribute;

use App\Attribute\OpenApi\Iam\PartnerSchemas;
use App\Entity\Partner;
use App\Entity\PartnerCustomer;
use App\Service\Iam\Partner\PartnerRefusal;
use PHPUnit\Framework\TestCase;

/**
 * The partner routes document their values as plain text, because an
 * attribute may not import an entity or a service. These lists have to
 * stay what the code answers with.
 */
final class PartnerSchemasTest extends TestCase
{
    public function testTheDocumentedValuesAreTheOnesTheCodeUses(): void
    {
        self::assertSame(Partner::STATUSES, PartnerSchemas::STATUSES);
        self::assertSame(PartnerCustomer::ROLES, PartnerSchemas::ROLES);
        self::assertSame([
            PartnerCustomer::VIA_OIDC,
            PartnerCustomer::VIA_AFFILIATE,
            PartnerCustomer::VIA_IMPORT,
            PartnerCustomer::VIA_ADMIN,
            PartnerCustomer::VIA_MAIN_GROUP,
        ], PartnerSchemas::DOORS);
        self::assertSame([
            PartnerCustomer::ROLE_VIA_ADMIN,
            PartnerCustomer::ROLE_VIA_ENVIRONMENT,
            PartnerCustomer::ROLE_VIA_CLAIM,
        ], PartnerSchemas::ROLE_SOURCES);
        self::assertEqualsCanonicalizing(
            array_map(static fn (PartnerRefusal $refusal): string => $refusal->value, PartnerRefusal::cases()),
            PartnerSchemas::REFUSALS,
        );
    }
}
