<?php

declare(strict_types=1);

namespace App\Controller;

use App\DTO\AdminConfigUpdateRequest;
use App\Entity\User;
use App\Service\Admin\SystemConfig\EnvSettings;
use App\Service\Admin\SystemConfigService;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Admin System Configuration Controller.
 *
 * SECURITY: All endpoints require ROLE_ADMIN (enforced by class-level IsGranted).
 * Sensitive values are NEVER exposed.
 */
#[Route('/api/v1/admin/config')]
#[IsGranted('ROLE_ADMIN', message: 'Admin access required')]
#[OA\Tag(name: 'Admin System Config')]
final class AdminSystemConfigController extends AbstractController
{
    public function __construct(
        private readonly SystemConfigService $configService,
    ) {
    }

    /**
     * Get configuration schema.
     */
    #[Route('/schema', name: 'admin_config_schema', methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/admin/config/schema',
        summary: 'Get configuration schema',
        description: 'Returns field definitions, types, sections, and validation rules (admin only)',
        security: [['Bearer' => []]],
        tags: ['Admin System Config']
    )]
    #[OA\Response(
        response: 200,
        description: 'Configuration schema',
        content: new OA\JsonContent(
            required: ['success', 'schema'],
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: true),
                new OA\Property(
                    property: 'schema',
                    type: 'object',
                    required: ['tabs', 'fields'],
                    properties: [
                        new OA\Property(property: 'tabs', type: 'object', additionalProperties: new OA\AdditionalProperties(type: 'object')),
                        new OA\Property(
                            property: 'fields',
                            type: 'object',
                            description: 'Field key => definition. A definition may carry "managedBy" (enum: ai-infrastructure): the field then has another editor (AI infrastructure › Providers & keys), is reported read-only here and PUT /values answers 422 for it.',
                            additionalProperties: new OA\AdditionalProperties(
                                type: 'object',
                                properties: [
                                    new OA\Property(property: 'tab', type: 'string', example: 'ai'),
                                    new OA\Property(property: 'section', type: 'string', example: 'cloud'),
                                    new OA\Property(property: 'type', type: 'string', enum: ['text', 'password', 'url', 'email', 'number', 'boolean', 'select'], example: 'password'),
                                    new OA\Property(property: 'sensitive', type: 'boolean', example: true),
                                    new OA\Property(property: 'description', type: 'string'),
                                    new OA\Property(property: 'default', type: 'string'),
                                    new OA\Property(property: 'source', type: 'string', enum: ['env', 'database'], nullable: true),
                                    new OA\Property(property: 'options', type: 'array', items: new OA\Items(type: 'string'), nullable: true),
                                    new OA\Property(property: 'placeholder', type: 'string', nullable: true),
                                    new OA\Property(property: 'managedBy', type: 'string', enum: ['ai-infrastructure'], nullable: true, description: 'Set for instance provider keys: edit them under AI infrastructure › Providers & keys'),
                                ],
                            ),
                        ),
                    ]
                ),
            ]
        )
    )]
    #[OA\Response(response: 401, description: 'Authentication required')]
    #[OA\Response(response: 403, description: 'Admin access required')]
    public function getSchema(): JsonResponse
    {
        return $this->json([
            'success' => true,
            'schema' => $this->configService->getSchema(),
        ]);
    }

    /**
     * Get current configuration values.
     */
    #[Route('/values', name: 'admin_config_values', methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/admin/config/values',
        summary: 'Get configuration values',
        description: 'Returns current values with sensitive fields masked (admin only)',
        security: [['Bearer' => []]],
        tags: ['Admin System Config']
    )]
    #[OA\Response(
        response: 200,
        description: 'Configuration values',
        content: new OA\JsonContent(
            required: ['success', 'values'],
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: true),
                new OA\Property(
                    property: 'values',
                    type: 'object',
                    additionalProperties: new OA\AdditionalProperties(
                        type: 'object',
                        required: ['value', 'isSet', 'isMasked'],
                        properties: [
                            new OA\Property(property: 'value', type: 'string'),
                            new OA\Property(property: 'isSet', type: 'boolean'),
                            new OA\Property(property: 'isMasked', type: 'boolean'),
                            new OA\Property(
                                property: 'effectiveForMe',
                                type: 'string',
                                nullable: true,
                                description: 'Effective value for the acting admin when a personal override exists (MULTITASK_ROUTING_ENABLED)'
                            ),
                            new OA\Property(
                                property: 'hasPersonalOverride',
                                type: 'boolean',
                                nullable: true,
                                description: 'True when the acting admin has a per-user BCONFIG override'
                            ),
                            new OA\Property(
                                property: 'envOverride',
                                type: 'boolean',
                                nullable: true,
                                description: 'True when an explicit environment variable pins this setting, so the stored value has no effect until the operator removes it (REGISTRATION_ENABLED, GUEST_CHAT_ENABLED, FEATURE_*, CONFIG_*)'
                            ),
                            new OA\Property(
                                property: 'effectiveValue',
                                type: 'string',
                                nullable: true,
                                description: 'The value actually in force when envOverride is true'
                            ),
                            new OA\Property(
                                property: 'envVar',
                                type: 'string',
                                nullable: true,
                                description: 'Name of the environment variable that pins this setting when envOverride is true',
                                example: 'CONFIG_IAM_DIRECTORY_GROUPS_CLAIM'
                            ),
                            new OA\Property(
                                property: 'keySource',
                                type: 'string',
                                enum: ['db', 'env', 'none'],
                                nullable: true,
                                description: 'For managedBy provider keys: where the key in force comes from (db = saved under Providers & keys, env = environment / Helm, none = not set)'
                            ),
                        ]
                    )
                ),
            ]
        )
    )]
    #[OA\Response(response: 401, description: 'Authentication required')]
    #[OA\Response(response: 403, description: 'Admin access required')]
    public function getValues(#[CurrentUser] ?User $user = null): JsonResponse
    {
        return $this->json([
            'success' => true,
            'values' => $this->configService->getValues($user?->getId()),
        ]);
    }

    /**
     * Update a configuration value.
     */
    #[Route('/values', name: 'admin_config_update', methods: ['PUT'])]
    #[OA\Put(
        path: '/api/v1/admin/config/values',
        summary: 'Update configuration value',
        description: 'Update a single configuration key (admin only). Creates backup before writing.',
        security: [['Bearer' => []]],
        tags: ['Admin System Config']
    )]
    #[OA\RequestBody(
        required: true,
        content: new OA\JsonContent(
            required: ['key', 'value'],
            properties: [
                new OA\Property(property: 'key', type: 'string', example: 'OLLAMA_BASE_URL'),
                new OA\Property(property: 'value', type: 'string', example: 'http://localhost:11434'),
            ]
        )
    )]
    #[OA\Response(
        response: 200,
        description: 'Value updated',
        content: new OA\JsonContent(
            required: ['success', 'requiresRestart'],
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: true),
                new OA\Property(property: 'requiresRestart', type: 'boolean', example: true),
            ]
        )
    )]
    #[OA\Response(response: 400, description: 'Invalid request')]
    #[OA\Response(response: 401, description: 'Authentication required')]
    #[OA\Response(response: 403, description: 'Admin access required')]
    #[OA\Response(
        response: 422,
        description: 'Validation error, or the field is managed elsewhere (managedBy names the editor: AI infrastructure › Providers & keys)',
        content: new OA\JsonContent(
            required: ['success', 'error'],
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: false),
                new OA\Property(property: 'error', type: 'string', example: 'OPENAI_API_KEY is managed under AI infrastructure › Providers & keys (/admin/setup). Save, test or remove the key there.'),
                new OA\Property(property: 'managedBy', type: 'string', enum: ['ai-infrastructure'], nullable: true),
            ]
        )
    )]
    public function updateValue(
        #[MapRequestPayload] AdminConfigUpdateRequest $dto,
        #[CurrentUser] ?User $user,
    ): JsonResponse {
        $result = $this->configService->setValue($dto->key, $dto->value, $user?->getId());

        if (!$result['success']) {
            if (isset($result['managedBy'])) {
                return $this->json([
                    'success' => false,
                    'error' => $result['message'] ?? 'This field is managed elsewhere',
                    'managedBy' => $result['managedBy'],
                ], Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            return $this->json([
                'success' => false,
                'error' => $result['message'] ?? 'Failed to update value',
            ], Response::HTTP_BAD_REQUEST);
        }

        return $this->json([
            'success' => true,
            'requiresRestart' => $result['requiresRestart'],
        ]);
    }

    /**
     * Reset the branding style (colors + fonts) to the defaults.
     */
    #[Route('/branding/reset', name: 'admin_config_branding_reset', methods: ['POST'])]
    #[OA\Post(
        path: '/api/v1/admin/config/branding/reset',
        summary: 'Reset branding style to defaults',
        description: 'Clears every brand color and font override (light + dark) so the defaults apply again. Name, logos, legal links, navigation and attribution are kept. Takes effect immediately, no restart required (admin only).',
        security: [['Bearer' => []]],
        tags: ['Admin System Config']
    )]
    #[OA\Response(
        response: 200,
        description: 'Reset result; partial when some keys failed',
        content: new OA\JsonContent(
            required: ['success', 'reset', 'failed', 'requiresRestart'],
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: true),
                new OA\Property(
                    property: 'reset',
                    type: 'array',
                    items: new OA\Items(type: 'string'),
                    example: ['BRAND_PRIMARY_COLOR', 'BRAND_FONT_FAMILY']
                ),
                new OA\Property(
                    property: 'failed',
                    type: 'array',
                    items: new OA\Items(type: 'string'),
                    example: []
                ),
                new OA\Property(property: 'requiresRestart', type: 'boolean', example: false),
            ]
        )
    )]
    #[OA\Response(response: 401, description: 'Authentication required')]
    #[OA\Response(response: 403, description: 'Admin access required')]
    public function resetBrandingStyle(#[CurrentUser] ?User $user): JsonResponse
    {
        return $this->json($this->configService->resetBrandingStyle($user?->getId()));
    }

    /**
     * Test service connection.
     */
    #[Route('/test/{service}', name: 'admin_config_test', methods: ['POST'])]
    #[OA\Post(
        path: '/api/v1/admin/config/test/{service}',
        summary: 'Test service connection',
        description: 'Test connection to a configured service (admin only)',
        security: [['Bearer' => []]],
        tags: ['Admin System Config']
    )]
    #[OA\Parameter(
        name: 'service',
        description: 'Service to test (ollama, tika, docling, qdrant, mailer)',
        in: 'path',
        required: true,
        schema: new OA\Schema(type: 'string', enum: ['ollama', 'tika', 'docling', 'qdrant', 'mailer'])
    )]
    #[OA\Response(
        response: 200,
        description: 'Test result',
        content: new OA\JsonContent(
            required: ['success', 'message'],
            properties: [
                new OA\Property(property: 'success', type: 'boolean'),
                new OA\Property(property: 'message', type: 'string'),
                new OA\Property(property: 'details', type: 'object', nullable: true),
            ]
        )
    )]
    #[OA\Response(response: 401, description: 'Authentication required')]
    #[OA\Response(response: 403, description: 'Admin access required')]
    public function testConnection(string $service): JsonResponse
    {
        $result = $this->configService->testConnection($service);

        return $this->json($result);
    }

    /**
     * Get available backups.
     */
    #[Route('/backups', name: 'admin_config_backups', methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/admin/config/backups',
        summary: 'List configuration backups',
        description: 'Get list of available .env backups (admin only)',
        security: [['Bearer' => []]],
        tags: ['Admin System Config']
    )]
    #[OA\Response(
        response: 200,
        description: 'List of backups',
        content: new OA\JsonContent(
            required: ['success', 'backups'],
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: true),
                new OA\Property(
                    property: 'backups',
                    type: 'array',
                    items: new OA\Items(
                        required: ['id', 'timestamp', 'size'],
                        properties: [
                            new OA\Property(property: 'id', type: 'string', example: '20260129_143022_508113'),
                            new OA\Property(property: 'timestamp', type: 'string', example: '2026-01-29 14:30:22'),
                            new OA\Property(property: 'size', type: 'integer', example: 2048),
                        ]
                    )
                ),
            ]
        )
    )]
    #[OA\Response(response: 401, description: 'Authentication required')]
    #[OA\Response(response: 403, description: 'Admin access required')]
    public function getBackups(): JsonResponse
    {
        return $this->json([
            'success' => true,
            'backups' => $this->configService->getBackups(),
        ]);
    }

    /**
     * Restore a backup.
     */
    #[Route('/restore/{backupId}', name: 'admin_config_restore', methods: ['POST'])]
    #[OA\Post(
        path: '/api/v1/admin/config/restore/{backupId}',
        summary: 'Restore configuration backup',
        description: 'Restore .env from a backup file (admin only)',
        security: [['Bearer' => []]],
        tags: ['Admin System Config']
    )]
    #[OA\Parameter(
        name: 'backupId',
        description: 'Backup ID: the backup time as YYYYMMDD_HHMMSS_microseconds; older backups have no microseconds',
        in: 'path',
        required: true,
        schema: new OA\Schema(type: 'string', example: '20260129_143022_508113')
    )]
    #[OA\Response(
        response: 200,
        description: 'Restore result',
        content: new OA\JsonContent(
            required: ['success', 'message'],
            properties: [
                new OA\Property(property: 'success', type: 'boolean'),
                new OA\Property(property: 'message', type: 'string'),
            ]
        )
    )]
    #[OA\Response(response: 401, description: 'Authentication required')]
    #[OA\Response(response: 403, description: 'Admin access required')]
    #[OA\Response(response: 404, description: 'Backup not found')]
    public function restoreBackup(string $backupId): JsonResponse
    {
        if (!preg_match('/^'.EnvSettings::BACKUP_ID_PATTERN.'$/', $backupId)) {
            return $this->json(['error' => 'Invalid backup ID format'], Response::HTTP_BAD_REQUEST);
        }

        $result = $this->configService->restoreBackup($backupId);

        if (!$result['success']) {
            return $this->json($result, Response::HTTP_NOT_FOUND);
        }

        return $this->json($result);
    }
}
