<?php

declare(strict_types=1);

namespace App\Attribute\OpenApi\Iam;

use OpenApi\Attributes as OA;

/**
 * The shapes the partner routes answer with, written once for the
 * operator's, the distributor's and the partner manager's controllers.
 *
 * The lists repeat values of the entities and of PartnerRefusal as plain
 * text, because an attribute may not depend on those layers.
 * PartnerSchemasTest fails when one of them drifts.
 */
final class PartnerSchemas
{
    public const STATUSES = ['active', 'paused'];
    public const DOORS = ['oidc', 'affiliate', 'import', 'admin', 'main_group'];
    public const ROLES = ['customer', 'manager'];
    public const ROLE_SOURCES = ['admin', 'environment', 'claim'];
    public const REFUSALS = [
        'PARTNER_SET_BY_SIGN_IN',
        'PARTNER_PAUSED',
        'PARTNER_FROM_ENVIRONMENT',
        'PARTNER_IN_USE',
        'PARTNER_OTHER_PARTNER',
        'PARTNER_ACCOUNT_NOT_FOUND',
        'PARTNER_NOT_FOUND',
        'PARTNER_TAKEN',
        'PARTNER_INVALID',
    ];

    public const PARTNER_REQUIRED = ['id', 'slug', 'name', 'status', 'affiliateRef', 'locked', 'distributor', 'signIn', 'customers', 'activeCustomers', 'managers', 'doors', 'created', 'updated'];

    /**
     * A partner as an administrator sees it.
     *
     * @return list<OA\Property>
     */
    public static function partnerProperties(): array
    {
        return [
            new OA\Property(property: 'id', type: 'integer', example: 3),
            new OA\Property(property: 'slug', type: 'string', example: 'northwind'),
            new OA\Property(property: 'name', type: 'string', example: 'Northwind Schools'),
            new OA\Property(property: 'status', type: 'string', enum: self::STATUSES, example: 'active'),
            new OA\Property(property: 'affiliateRef', type: 'string', nullable: true, example: null),
            new OA\Property(property: 'locked', type: 'boolean', example: false, description: 'True when the PARTNERS variable names the partner: it is changed there.'),
            new OA\Property(
                property: 'distributor',
                type: 'object',
                nullable: true,
                required: ['id', 'email', 'signsInThrough'],
                properties: [
                    new OA\Property(property: 'id', type: 'integer', example: 12),
                    new OA\Property(property: 'email', type: 'string', example: 'sales@reseller.example'),
                    new OA\Property(property: 'signsInThrough', type: 'string', nullable: true, example: null, description: 'The slug of the partner whose sign-in made the account, if one did.'),
                ],
            ),
            new OA\Property(
                property: 'signIn',
                type: 'object',
                nullable: true,
                description: 'The partner\'s own sign-in from OIDC_PARTNER_ISSUERS, if it has one.',
                required: ['enabled', 'listed', 'managerRole'],
                properties: [
                    new OA\Property(property: 'enabled', type: 'boolean', example: true),
                    new OA\Property(property: 'listed', type: 'boolean', example: true),
                    new OA\Property(property: 'managerRole', type: 'string', example: 'synaplan-partner-admin', description: 'Empty when no role at the partner makes a manager.'),
                ],
            ),
            new OA\Property(property: 'customers', type: 'integer', example: 42, description: 'Accounts that are not closed.'),
            new OA\Property(property: 'activeCustomers', type: 'integer', example: 30),
            new OA\Property(property: 'managers', type: 'integer', example: 2),
            new OA\Property(property: 'doors', type: 'object', description: 'Customers by the door they came through.', additionalProperties: new OA\AdditionalProperties(type: 'integer'), example: ['oidc' => 40, 'admin' => 2]),
            new OA\Property(property: 'created', type: 'integer', format: 'int64', example: 1797000000),
            new OA\Property(property: 'updated', type: 'integer', format: 'int64', example: 1797000000),
        ];
    }

    /**
     * A customer of a partner. An administrator also gets the account id
     * and who gave a manager role.
     *
     * @return list<OA\Property>
     */
    public static function customerProperties(bool $forAdmin): array
    {
        $properties = [
            new OA\Property(property: 'email', type: 'string', example: 'ada@northwind.example'),
            new OA\Property(property: 'name', type: 'string', example: 'Ada Lovelace', description: 'Empty when the account stored no name.'),
            new OA\Property(property: 'status', type: 'string', example: 'active'),
            new OA\Property(property: 'via', type: 'string', enum: self::DOORS, example: 'oidc'),
            new OA\Property(property: 'role', type: 'string', enum: self::ROLES, example: 'customer'),
            new OA\Property(property: 'joined', type: 'integer', format: 'int64', example: 1797000000),
            new OA\Property(property: 'lastActive', type: 'integer', format: 'int64', nullable: true, example: 1797100000),
        ];
        if (!$forAdmin) {
            return $properties;
        }

        return [
            new OA\Property(property: 'id', type: 'integer', example: 57),
            ...$properties,
            new OA\Property(property: 'roleVia', type: 'string', enum: self::ROLE_SOURCES, nullable: true, example: null),
        ];
    }

    /**
     * @return list<string>
     */
    public static function customerRequired(bool $forAdmin): array
    {
        $required = ['email', 'name', 'status', 'via', 'role', 'joined', 'lastActive'];

        return $forAdmin ? ['id', ...$required, 'roleVia'] : $required;
    }

    /**
     * One page of a partner's customers.
     *
     * @param array<string, OA\Property> $more properties beside the page, by name
     */
    public static function customerPage(bool $forAdmin, array $more = []): OA\JsonContent
    {
        return new OA\JsonContent(
            required: [...array_keys($more), 'users', 'total', 'page', 'perPage'],
            properties: [
                ...array_values($more),
                new OA\Property(property: 'users', type: 'array', items: new OA\Items(
                    required: self::customerRequired($forAdmin),
                    properties: self::customerProperties($forAdmin),
                )),
                new OA\Property(property: 'total', type: 'integer', example: 42),
                new OA\Property(property: 'page', type: 'integer', example: 1),
                new OA\Property(property: 'perPage', type: 'integer', example: 50),
            ],
        );
    }

    /** The body of a refused change: the code says why. */
    public static function refusal(): OA\JsonContent
    {
        return new OA\JsonContent(
            required: ['error', 'code'],
            properties: [
                new OA\Property(property: 'error', type: 'string', example: 'The PARTNERS variable names this partner. Change it there.'),
                new OA\Property(property: 'code', type: 'string', enum: self::REFUSALS, example: 'PARTNER_FROM_ENVIRONMENT'),
            ],
        );
    }
}
