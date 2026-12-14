<?php

namespace App\Controller;

use App\AI\Exception\ModelNotConfiguredException;
use App\Entity\Prompt;
use App\Entity\User;
use App\Entity\Widget;
use App\Message\CrawlWidgetUrlMessage;
use App\Repository\PromptRepository;
use App\Repository\ShareRepository;
use App\Repository\WidgetRepository;
use App\Service\Agent\AgentAccess;
use App\Service\Agent\AgentConfig;
use App\Service\Agent\Exception\AgentNotAccessibleException;
use App\Service\Billing\BillingService;
use App\Service\File\UserUploadPathBuilder;
use App\Service\Iam\AccessGate;
use App\Service\Iam\IamConfig;
use App\Service\Iam\Permission;
use App\Service\Iam\ResourceKind\WidgetKind;
use App\Service\Memory\UserMemoryService;
use App\Service\Notification\SlackNotificationService;
use App\Service\Research\UrlContentService;
use App\Service\Widget\WidgetService;
use App\Service\Widget\WidgetSessionService;
use App\Service\Widget\WidgetSetupService;
use Doctrine\ORM\EntityManagerInterface;
use OpenApi\Attributes as OA;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Widget Management Controller.
 *
 * Authenticated endpoints for widget owners to manage their widgets
 */
#[Route('/api/v1/widgets', name: 'api_widgets_')]
#[OA\Tag(name: 'Widgets')]
class WidgetController extends AbstractController
{
    private const TEST_API_RATE_LIMIT = 5;
    private const TEST_API_RATE_WINDOW = 60;

    public function __construct(
        private WidgetService $widgetService,
        private WidgetSessionService $sessionService,
        private WidgetSetupService $setupService,
        private UserMemoryService $memoryService,
        private WidgetRepository $widgetRepository,
        private PromptRepository $promptRepository,
        private UserUploadPathBuilder $userUploadPathBuilder,
        private EntityManagerInterface $em,
        private MessageBusInterface $messageBus,
        private BillingService $billingService,
        private UrlContentService $urlContentService,
        private CacheItemPoolInterface $cache,
        private LoggerInterface $logger,
        private SlackNotificationService $slack,
        private string $uploadDir,
        private AccessGate $accessGate,
        private IamConfig $iamConfig,
        private ShareRepository $shareRepository,
        private ?AgentAccess $agentAccess = null,
        private ?AgentConfig $agentConfig = null,
    ) {
    }

    /**
     * List all widgets for current user.
     */
    #[Route('', name: 'list', methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/widgets',
        summary: 'List all widgets for current user',
        security: [['Bearer' => []]],
        tags: ['Widgets']
    )]
    #[OA\Response(
        response: 200,
        description: 'List of widgets',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'success', type: 'boolean'),
                new OA\Property(
                    property: 'widgets',
                    type: 'array',
                    items: new OA\Items(
                        properties: [
                            new OA\Property(property: 'id', type: 'integer'),
                            new OA\Property(property: 'widgetId', type: 'string', example: 'wdg_abc123...'),
                            new OA\Property(property: 'name', type: 'string'),
                            new OA\Property(property: 'taskPromptTopic', type: 'string'),
                            new OA\Property(property: 'agentId', type: 'integer', nullable: true, description: 'AI assistant bound to this chat widget, or null when the widget uses its task prompt'),
                            new OA\Property(property: 'status', type: 'string', enum: ['active', 'inactive']),
                            new OA\Property(property: 'config', type: 'object'),
                            new OA\Property(property: 'created', type: 'integer'),
                            new OA\Property(property: 'updated', type: 'integer'),
                        ]
                    )
                ),
            ]
        )
    )]
    public function list(#[CurrentUser] ?User $user): JsonResponse
    {
        if (!$user) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }

        $widgets = $this->widgetService->listWidgetsByOwner($user);

        $widgetsData = array_map(function (Widget $widget) {
            return [
                'id' => $widget->getId(),
                'widgetId' => $widget->getWidgetId(),
                'name' => $widget->getName(),
                'taskPromptTopic' => $widget->getTaskPromptTopic(),
                'agentId' => $widget->getAgentId(),
                'status' => $widget->getStatus(),
                'config' => $widget->getConfig(),
                'allowedDomains' => $widget->getAllowedDomains(),
                'isActive' => $this->widgetService->isWidgetActive($widget),
                'created' => $widget->getCreated(),
                'updated' => $widget->getUpdated(),
                'stats' => $this->sessionService->getWidgetStats($widget->getWidgetId()),
            ];
        }, $widgets);

        return $this->json([
            'success' => true,
            'widgets' => $widgetsData,
        ]);
    }

    /**
     * Create new widget.
     *
     * Supports two modes:
     * - Quick setup: Only name and websiteUrl required (uses default prompt)
     * - Full setup: name and taskPromptTopic for custom configuration
     */
    #[Route('', name: 'create', methods: ['POST'])]
    #[OA\Post(
        path: '/api/v1/widgets',
        summary: 'Create new widget',
        security: [['Bearer' => []]],
        tags: ['Widgets']
    )]
    #[OA\RequestBody(
        required: true,
        content: new OA\JsonContent(
            required: ['name'],
            properties: [
                new OA\Property(property: 'name', type: 'string', example: 'Support Chat'),
                new OA\Property(property: 'websiteUrl', type: 'string', example: 'https://example.com', description: 'Website URL - domain will be added to allowed domains'),
                new OA\Property(property: 'taskPromptTopic', type: 'string', example: 'customer-support', description: 'Optional - defaults to tools:widget-default'),
                new OA\Property(property: 'agentId', type: 'integer', nullable: true, description: 'AI assistant bound to this chat widget, or null when the widget uses its task prompt'),
                new OA\Property(property: 'config', type: 'object'),
            ]
        )
    )]
    #[OA\Response(
        response: 201,
        description: 'Widget created successfully',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: true),
                new OA\Property(property: 'message', type: 'string'),
                new OA\Property(
                    property: 'widget',
                    type: 'object',
                    properties: [
                        new OA\Property(property: 'id', type: 'integer'),
                        new OA\Property(property: 'widgetId', type: 'string', example: 'wdg_abc123...'),
                        new OA\Property(property: 'name', type: 'string'),
                        new OA\Property(property: 'taskPromptTopic', type: 'string'),
                        new OA\Property(property: 'agentId', type: 'integer', nullable: true, description: 'AI assistant bound to this chat widget, or null when the widget uses its task prompt'),
                        new OA\Property(property: 'status', type: 'string'),
                        new OA\Property(property: 'config', type: 'object'),
                        new OA\Property(property: 'allowedDomains', type: 'array', items: new OA\Items(type: 'string')),
                        new OA\Property(property: 'created', type: 'integer'),
                        new OA\Property(property: 'updated', type: 'integer'),
                    ]
                ),
            ]
        )
    )]
    public function create(Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        if (!$user) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }

        $data = json_decode($request->getContent(), true);

        if (empty($data['name'])) {
            return $this->json([
                'error' => 'Missing required field: name',
            ], Response::HTTP_BAD_REQUEST);
        }

        try {
            $widget = $this->widgetService->createWidget(
                $user,
                $data['name'],
                $data['taskPromptTopic'] ?? null,
                $data['config'] ?? [],
                $data['websiteUrl'] ?? null
            );

            if (array_key_exists('agentId', $data)) {
                $this->bindWidgetAgent($user, $widget, $data['agentId']);
            }

            $widget->syncAllowedDomainsFromConfig();

            return $this->json([
                'success' => true,
                'message' => 'Widget created successfully',
                'widget' => [
                    'id' => $widget->getId(),
                    'widgetId' => $widget->getWidgetId(),
                    'name' => $widget->getName(),
                    'taskPromptTopic' => $widget->getTaskPromptTopic(),
                    'agentId' => $widget->getAgentId(),
                    'status' => $widget->getStatus(),
                    'config' => $widget->getConfig(),
                    'allowedDomains' => $widget->getAllowedDomains(),
                    'created' => $widget->getCreated(),
                    'updated' => $widget->getUpdated(),
                ],
            ], Response::HTTP_CREATED);
        } catch (\InvalidArgumentException $e) {
            return $this->json([
                'error' => $e->getMessage(),
            ], Response::HTTP_BAD_REQUEST);
        } catch (\Exception $e) {
            $this->logger->error('Failed to create widget', [
                'error' => $e->getMessage(),
                'user_id' => $user->getId(),
            ]);

            return $this->json([
                'error' => 'Failed to create widget',
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Get widget details.
     */
    #[Route('/{widgetId}', name: 'get', methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/widgets/{widgetId}',
        summary: 'Get widget details',
        security: [['Bearer' => []]],
        tags: ['Widgets'],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Widget details; visitor stats only for the owner',
                content: new OA\JsonContent(
                    required: ['success', 'widget'],
                    properties: [
                        new OA\Property(property: 'success', type: 'boolean', example: true),
                        new OA\Property(
                            property: 'widget',
                            type: 'object',
                            required: ['id', 'widgetId', 'name', 'taskPromptTopic', 'status', 'config', 'allowedDomains', 'isActive'],
                            properties: [
                                new OA\Property(property: 'id', type: 'integer'),
                                new OA\Property(property: 'widgetId', type: 'string'),
                                new OA\Property(property: 'name', type: 'string'),
                                new OA\Property(property: 'taskPromptTopic', type: 'string'),
                                new OA\Property(property: 'agentId', type: 'integer', nullable: true, description: 'AI assistant bound to this chat widget, or null when the widget uses its task prompt'),
                                new OA\Property(property: 'status', type: 'string'),
                                new OA\Property(property: 'config', type: 'object'),
                                new OA\Property(property: 'allowedDomains', type: 'array', items: new OA\Items(type: 'string')),
                                new OA\Property(property: 'isActive', type: 'boolean'),
                                new OA\Property(property: 'created', type: 'integer', format: 'int64'),
                                new OA\Property(property: 'updated', type: 'integer', format: 'int64'),
                                new OA\Property(property: 'stats', type: 'object', nullable: true, description: 'Owner only'),
                                new OA\Property(property: 'access', type: 'string', enum: ['owner', 'read', 'edit', 'manage'], description: 'Present when sharing is enabled'),
                                new OA\Property(property: 'shared', type: 'boolean', description: 'True when this widget belongs to someone else'),
                                new OA\Property(property: 'ownerId', type: 'integer'),
                            ]
                        ),
                    ]
                )
            ),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 403, description: 'Widget does not reach this user'),
            new OA\Response(response: 404, description: 'Widget not found'),
        ]
    )]
    #[OA\Parameter(
        name: 'widgetId',
        in: 'path',
        required: true,
        schema: new OA\Schema(type: 'string')
    )]
    public function get(string $widgetId, #[CurrentUser] ?User $user): JsonResponse
    {
        if (!$user) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }

        $widget = $this->widgetRepository->findByWidgetId($widgetId);

        if (!$widget) {
            return $this->json(['error' => 'Widget not found'], Response::HTTP_NOT_FOUND);
        }

        if ($widget->getOwnerId() !== $user->getId()
            && !$this->accessGate->decide($user, WidgetKind::KEY, (string) $widget->getId(), Permission::Read)
        ) {
            return $this->json(['error' => 'Access denied'], Response::HTTP_FORBIDDEN);
        }

        // Visitor statistics belong to the owner (like the session list); a
        // read share shows the configuration only — minus the credentials
        // it carries (Slack webhook, external API token).
        $isOwner = $widget->getOwnerId() === (int) $user->getId();
        $widgetPayload = [
            'id' => $widget->getId(),
            'widgetId' => $widget->getWidgetId(),
            'name' => $widget->getName(),
            'taskPromptTopic' => $widget->getTaskPromptTopic(),
            'agentId' => $widget->getAgentId(),
            'status' => $widget->getStatus(),
            'config' => $isOwner ? $widget->getConfig() : self::withoutSecrets($widget->getConfig()),
            'allowedDomains' => $widget->getAllowedDomains(),
            'isActive' => $this->widgetService->isWidgetActive($widget),
            'created' => $widget->getCreated(),
            'updated' => $widget->getUpdated(),
            'stats' => $isOwner ? $this->sessionService->getWidgetStats($widgetId) : null,
        ];
        if ($this->iamConfig->isSharingEnabled((int) $user->getId())) {
            $widgetPayload['access'] = $this->widgetAccess($user, $widget);
            $widgetPayload['shared'] = $widget->getOwnerId() !== (int) $user->getId();
            $widgetPayload['ownerId'] = $widget->getOwnerId();
        }

        return $this->json([
            'success' => true,
            'widget' => $widgetPayload,
        ]);
    }

    /**
     * Update widget.
     */
    #[Route('/{widgetId}', name: 'update', methods: ['PUT'])]
    #[OA\Put(
        path: '/api/v1/widgets/{widgetId}',
        summary: 'Update widget',
        security: [['Bearer' => []]],
        tags: ['Widgets'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'name', type: 'string', example: 'Support Chat'),
                    new OA\Property(property: 'config', type: 'object'),
                    new OA\Property(property: 'status', type: 'string', enum: ['active', 'inactive']),
                    new OA\Property(property: 'agentId', type: 'integer', nullable: true, description: 'AI assistant bound to this chat widget, or null when the widget uses its task prompt'),
                ]
            )
        )
    )]
    public function update(string $widgetId, Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        if (!$user) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }

        $widget = $this->widgetRepository->findByWidgetId($widgetId);

        if (!$widget) {
            return $this->json(['error' => 'Widget not found'], Response::HTTP_NOT_FOUND);
        }

        if ($widget->getOwnerId() !== $user->getId()
            && !$this->accessGate->decide($user, WidgetKind::KEY, (string) $widget->getId(), Permission::Edit)
        ) {
            return $this->json(['error' => 'Access denied'], Response::HTTP_FORBIDDEN);
        }

        $data = json_decode($request->getContent(), true);

        try {
            if (isset($data['name'])) {
                $this->widgetService->updateWidgetName($widget, $data['name']);
            }

            if (isset($data['config']) && is_array($data['config'])) {
                // An editor only ever saw the masked credentials; a round-trip
                // of the mask must not overwrite the owner's real values.
                $this->widgetService->updateWidget($widget, self::withoutSecretMasks($data['config']));
            }

            if (isset($data['status']) && in_array($data['status'], ['active', 'inactive'])) {
                $widget->setStatus($data['status']);
            }

            if (array_key_exists('agentId', $data)) {
                $this->bindWidgetAgent($user, $widget, $data['agentId']);
            }

            $this->em->flush();

            return $this->json([
                'success' => true,
                'message' => 'Widget updated successfully',
            ]);
        } catch (\InvalidArgumentException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        } catch (\Exception $e) {
            $this->logger->error('Failed to update widget', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
                'widget_id' => $widgetId,
            ]);

            return $this->json([
                'error' => 'Failed to update widget',
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Delete widget.
     */
    #[Route('/{widgetId}', name: 'delete', methods: ['DELETE'])]
    #[OA\Delete(
        path: '/api/v1/widgets/{widgetId}',
        summary: 'Delete widget',
        security: [['Bearer' => []]],
        tags: ['Widgets']
    )]
    public function delete(string $widgetId, #[CurrentUser] ?User $user): JsonResponse
    {
        if (!$user) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }

        $widget = $this->widgetRepository->findByWidgetId($widgetId);

        if (!$widget) {
            return $this->json(['error' => 'Widget not found'], Response::HTTP_NOT_FOUND);
        }

        if ($widget->getOwnerId() !== $user->getId()
            && !$this->accessGate->decide($user, WidgetKind::KEY, (string) $widget->getId(), Permission::Manage)
        ) {
            return $this->json(['error' => 'Access denied'], Response::HTTP_FORBIDDEN);
        }

        try {
            $this->shareRepository->deleteByResource(WidgetKind::KEY, (string) $widget->getId());
            $this->widgetService->deleteWidget($widget);

            return $this->json([
                'success' => true,
                'message' => 'Widget deleted successfully',
            ]);
        } catch (\Exception $e) {
            $this->logger->error('Failed to delete widget', [
                'error' => $e->getMessage(),
                'widget_id' => $widgetId,
            ]);

            return $this->json([
                'error' => 'Failed to delete widget',
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Get embed code for widget.
     */
    #[Route('/{widgetId}/embed', name: 'embed', methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/widgets/{widgetId}/embed',
        summary: 'Get embed code for widget',
        security: [['Bearer' => []]],
        tags: ['Widgets']
    )]
    public function embedCode(string $widgetId, Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        if (!$user) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }

        $widget = $this->widgetRepository->findByWidgetId($widgetId);

        if (!$widget) {
            return $this->json(['error' => 'Widget not found'], Response::HTTP_NOT_FOUND);
        }

        if ($widget->getOwnerId() !== $user->getId()) {
            return $this->json(['error' => 'Access denied'], Response::HTTP_FORBIDDEN);
        }

        $baseUrl = $this->getParameter('synaplan_url');
        $embedCode = $this->widgetService->generateEmbedCode($widget, rtrim($baseUrl, '/'));
        $wordpressShortcode = $this->widgetService->generateWordPressShortcode($widget);

        return $this->json([
            'success' => true,
            'embedCode' => $embedCode,
            'wordpressShortcode' => $wordpressShortcode,
            'widgetUrl' => rtrim($baseUrl, '/').'/widget.js',
        ]);
    }

    /**
     * Get widget statistics.
     */
    #[Route('/{widgetId}/stats', name: 'stats', methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/widgets/{widgetId}/stats',
        summary: 'Get widget statistics',
        security: [['Bearer' => []]],
        tags: ['Widgets']
    )]
    public function stats(string $widgetId, #[CurrentUser] ?User $user): JsonResponse
    {
        if (!$user) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }

        $widget = $this->widgetRepository->findByWidgetId($widgetId);

        if (!$widget) {
            return $this->json(['error' => 'Widget not found'], Response::HTTP_NOT_FOUND);
        }

        if ($widget->getOwnerId() !== $user->getId()) {
            return $this->json(['error' => 'Access denied'], Response::HTTP_FORBIDDEN);
        }

        $stats = $this->sessionService->getWidgetStats($widgetId);

        return $this->json([
            'success' => true,
            'stats' => $stats,
        ]);
    }

    /**
     * Upload widget icon.
     */
    #[Route('/{widgetId}/upload-icon', name: 'upload_icon', methods: ['POST'])]
    #[OA\Post(
        path: '/api/v1/widgets/{widgetId}/upload-icon',
        summary: 'Upload widget button icon',
        security: [['Bearer' => []]],
        tags: ['Widgets']
    )]
    public function uploadIcon(string $widgetId, Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        if (!$user) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }

        $widget = $this->widgetRepository->findByWidgetId($widgetId);

        if (!$widget) {
            return $this->json(['error' => 'Widget not found'], Response::HTTP_NOT_FOUND);
        }

        if ($widget->getOwnerId() !== $user->getId()) {
            return $this->json(['error' => 'Access denied'], Response::HTTP_FORBIDDEN);
        }

        $uploadedFile = $request->files->get('icon');

        if (!$uploadedFile) {
            return $this->json(['error' => 'No file uploaded'], Response::HTTP_BAD_REQUEST);
        }

        // Validate file type
        $allowedMimes = ['image/svg+xml', 'image/png', 'image/jpeg', 'image/gif', 'image/webp'];
        if (!in_array($uploadedFile->getMimeType(), $allowedMimes)) {
            return $this->json(['error' => 'Invalid file type. Only SVG, PNG, JPG, GIF, and WebP are allowed.'], Response::HTTP_BAD_REQUEST);
        }

        // Validate file size (max 500KB)
        if ($uploadedFile->getSize() > 500 * 1024) {
            return $this->json(['error' => 'File too large. Maximum size is 500KB.'], Response::HTTP_BAD_REQUEST);
        }

        try {
            // Build per-user sharded path: widget-icons/{shard}/{year}/{month}/{filename}
            $userBase = $this->userUploadPathBuilder->buildUserBaseRelativePath($user->getId());
            $year = date('Y');
            $month = date('m');

            $extension = $uploadedFile->guessExtension() ?? 'png';
            $filename = 'wicon_'.bin2hex(random_bytes(8)).'_'.time().'.'.$extension;

            $relativePath = 'widget-icons/'.$userBase.'/'.$year.'/'.$month.'/'.$filename;
            $absoluteDir = $this->uploadDir.'/widget-icons/'.$userBase.'/'.$year.'/'.$month;

            if (!is_dir($absoluteDir)) {
                mkdir($absoluteDir, 0755, true);
            }

            $uploadedFile->move($absoluteDir, $filename);

            // Public URL via file-serving API (works cross-origin for embedded widgets)
            $baseUrl = $_ENV['SYNAPLAN_URL'] ?? $request->getSchemeAndHttpHost();
            $baseUrl = rtrim($baseUrl, '/');
            $iconUrl = $baseUrl.'/api/v1/files/uploads/'.$relativePath;

            $this->logger->info('Widget icon uploaded', [
                'widget_id' => $widgetId,
                'relative_path' => $relativePath,
                'url' => $iconUrl,
            ]);

            return $this->json([
                'success' => true,
                'iconUrl' => $iconUrl,
                'filename' => $filename,
            ]);
        } catch (\Exception $e) {
            $this->logger->error('Failed to upload widget icon', [
                'widget_id' => $widgetId,
                'error' => $e->getMessage(),
            ]);

            return $this->json([
                'error' => 'Failed to upload icon: '.$e->getMessage(),
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Send a message in the widget setup interview.
     *
     * This endpoint powers the AI-guided setup wizard that helps users
     * configure their widget through a conversational interface.
     */
    #[Route('/{widgetId}/setup-chat', name: 'setup_chat', methods: ['POST'])]
    #[OA\Post(
        path: '/api/v1/widgets/{widgetId}/setup-chat',
        summary: 'Send message in widget setup interview',
        security: [['Bearer' => []]],
        tags: ['Widgets']
    )]
    #[OA\Parameter(
        name: 'widgetId',
        in: 'path',
        required: true,
        schema: new OA\Schema(type: 'string')
    )]
    #[OA\RequestBody(
        required: true,
        content: new OA\JsonContent(
            required: ['text'],
            properties: [
                new OA\Property(property: 'text', type: 'string', description: 'User message or __START_INTERVIEW__ to begin'),
                new OA\Property(
                    property: 'history',
                    type: 'array',
                    description: 'Previous conversation history (kept in memory, not stored)',
                    items: new OA\Items(
                        properties: [
                            new OA\Property(property: 'role', type: 'string', enum: ['user', 'assistant']),
                            new OA\Property(property: 'content', type: 'string'),
                        ]
                    )
                ),
                new OA\Property(property: 'language', type: 'string', description: 'Language code (en, de, etc.)'),
                new OA\Property(property: 'mode', type: 'string', enum: ['interview', 'flow-builder'], description: 'Setup mode: interview (default) or flow-builder for Q&A generation'),
            ]
        )
    )]
    #[OA\Response(
        response: 200,
        description: 'Message processed',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'success', type: 'boolean'),
                new OA\Property(property: 'text', type: 'string', description: 'AI response'),
                new OA\Property(property: 'progress', type: 'integer', description: 'Interview progress (0-5)'),
            ]
        )
    )]
    public function setupChat(string $widgetId, Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        if (!$user) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }

        $widget = $this->widgetRepository->findByWidgetId($widgetId);

        if (!$widget) {
            return $this->json(['error' => 'Widget not found'], Response::HTTP_NOT_FOUND);
        }

        if ($widget->getOwnerId() !== $user->getId()) {
            return $this->json(['error' => 'Access denied'], Response::HTTP_FORBIDDEN);
        }

        $data = json_decode($request->getContent(), true);

        if (empty($data['text'])) {
            return $this->json(['error' => 'Missing required field: text'], Response::HTTP_BAD_REQUEST);
        }

        try {
            $result = $this->setupService->sendSetupMessage(
                $widget,
                $user,
                $data['text'],
                $data['history'] ?? [],
                $data['language'] ?? 'en',
                $data['mode'] ?? 'interview',
                $data['currentFlow'] ?? null
            );

            return $this->json([
                'success' => true,
                'text' => $result['text'],
                'progress' => $result['progress'],
            ]);
        } catch (ModelNotConfiguredException $e) {
            $this->logger->warning('Widget setup configuration error', [
                'widget_id' => $widgetId,
                'error' => $e->getMessage(),
            ]);

            return $this->json([
                'error' => 'model_not_configured',
            ], Response::HTTP_SERVICE_UNAVAILABLE);
        } catch (\Exception $e) {
            $this->logger->error('Widget setup chat failed', [
                'widget_id' => $widgetId,
                'error' => $e->getMessage(),
            ]);

            return $this->json([
                'error' => 'Failed to process message',
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Suggest user memories relevant for widget configuration.
     */
    #[Route('/{widgetId}/suggest-memories', name: 'suggest_memories', methods: ['POST'])]
    #[OA\Post(
        path: '/api/v1/widgets/{widgetId}/suggest-memories',
        summary: 'Suggest relevant user memories for widget Q&A setup',
        security: [['Bearer' => []]],
        tags: ['Widgets']
    )]
    #[OA\Parameter(
        name: 'widgetId',
        in: 'path',
        required: true,
        schema: new OA\Schema(type: 'string')
    )]
    #[OA\Response(
        response: 200,
        description: 'Suggested memories',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(
                    property: 'suggestions',
                    type: 'array',
                    items: new OA\Items(properties: [
                        new OA\Property(property: 'id', type: 'integer'),
                        new OA\Property(property: 'category', type: 'string'),
                        new OA\Property(property: 'key', type: 'string'),
                        new OA\Property(property: 'value', type: 'string'),
                        new OA\Property(property: 'widgetField', type: 'string'),
                        new OA\Property(property: 'responseType', type: 'string'),
                        new OA\Property(property: 'meta', type: 'object'),
                    ])
                ),
            ]
        )
    )]
    public function suggestMemories(
        string $widgetId,
        #[CurrentUser] User $user,
    ): JsonResponse {
        $widget = $this->widgetRepository->findOneBy(['widgetId' => $widgetId]);
        if (!$widget) {
            return $this->json(['error' => 'Widget not found'], Response::HTTP_NOT_FOUND);
        }

        if ($widget->getOwnerId() !== $user->getId()) {
            return $this->json(['error' => 'Access denied'], Response::HTTP_FORBIDDEN);
        }

        if (!$this->memoryService->isAvailable()) {
            return $this->json(['suggestions' => []]);
        }

        $memories = $this->memoryService->getUserMemories($user->getId());
        if ([] === $memories) {
            return $this->json(['suggestions' => []]);
        }

        $suggestions = $this->setupService->suggestMemoriesForWidget($user, $memories);

        return $this->json(['suggestions' => $suggestions]);
    }

    /**
     * Generate and save a custom prompt from the setup interview.
     *
     * Called after the AI-guided interview is complete to save
     * the generated task prompt and associate it with the widget.
     */
    #[Route('/{widgetId}/generate-prompt', name: 'generate_prompt', methods: ['POST'])]
    #[OA\Post(
        path: '/api/v1/widgets/{widgetId}/generate-prompt',
        summary: 'Generate custom prompt from setup interview',
        security: [['Bearer' => []]],
        tags: ['Widgets']
    )]
    #[OA\Parameter(
        name: 'widgetId',
        in: 'path',
        required: true,
        schema: new OA\Schema(type: 'string')
    )]
    #[OA\RequestBody(
        required: true,
        content: new OA\JsonContent(
            required: ['generatedPrompt'],
            properties: [
                new OA\Property(property: 'generatedPrompt', type: 'string', description: 'The AI-generated prompt text'),
                new OA\Property(
                    property: 'history',
                    type: 'array',
                    description: 'Conversation history for metadata extraction',
                    items: new OA\Items(
                        properties: [
                            new OA\Property(property: 'role', type: 'string', enum: ['user', 'assistant']),
                            new OA\Property(property: 'content', type: 'string'),
                        ]
                    )
                ),
            ]
        )
    )]
    #[OA\Response(
        response: 200,
        description: 'Prompt saved successfully',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'success', type: 'boolean'),
                new OA\Property(property: 'promptId', type: 'integer'),
                new OA\Property(property: 'promptTopic', type: 'string'),
            ]
        )
    )]
    public function generatePrompt(string $widgetId, Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        if (!$user) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }

        $widget = $this->widgetRepository->findByWidgetId($widgetId);

        if (!$widget) {
            return $this->json(['error' => 'Widget not found'], Response::HTTP_NOT_FOUND);
        }

        if ($widget->getOwnerId() !== $user->getId()) {
            return $this->json(['error' => 'Access denied'], Response::HTTP_FORBIDDEN);
        }

        $data = json_decode($request->getContent(), true);

        if (empty($data['generatedPrompt'])) {
            return $this->json(['error' => 'Missing required field: generatedPrompt'], Response::HTTP_BAD_REQUEST);
        }

        try {
            $result = $this->setupService->generatePrompt(
                $widget,
                $user,
                $data['generatedPrompt'],
                $data['history'] ?? []
            );

            return $this->json([
                'success' => true,
                'promptId' => $result['promptId'],
                'promptTopic' => $result['promptTopic'],
            ]);
        } catch (\Exception $e) {
            $this->logger->error('Widget prompt generation failed', [
                'widget_id' => $widgetId,
                'error' => $e->getMessage(),
            ]);

            return $this->json([
                'error' => 'Failed to generate prompt',
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Get the setup interview prompt for a widget.
     */
    #[Route('/{widgetId}/setup/prompt', name: 'get_setup_prompt', methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/widgets/{widgetId}/setup/prompt',
        summary: 'Get the AI setup interview prompt for a widget',
        description: 'Returns the custom prompt if one exists, otherwise returns the system default.',
        security: [['Bearer' => []]],
        tags: ['Widgets'],
        parameters: [
            new OA\Parameter(name: 'widgetId', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Setup prompt',
                content: new OA\JsonContent(
                    required: ['success', 'prompt', 'isDefault', 'modelId'],
                    properties: [
                        new OA\Property(property: 'success', type: 'boolean', example: true),
                        new OA\Property(property: 'prompt', type: 'string'),
                        new OA\Property(property: 'isDefault', type: 'boolean', example: true),
                        new OA\Property(property: 'modelId', type: 'integer', example: -1, description: '-1 = automated, positive = specific model ID'),
                    ]
                )
            ),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 404, description: 'Widget not found'),
        ]
    )]
    public function getSetupPrompt(
        string $widgetId,
        #[CurrentUser] ?User $user,
    ): JsonResponse {
        if (!$user) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }

        $widget = $this->widgetRepository->findByWidgetId($widgetId);
        if (!$widget || $widget->getOwnerId() !== $user->getId()) {
            return $this->json(['error' => 'Widget not found'], Response::HTTP_NOT_FOUND);
        }

        $customTopic = WidgetSetupService::getSetupTopicForWidget($widget);
        $customPrompt = $this->promptRepository->findOneBy([
            'topic' => $customTopic,
            'ownerId' => $user->getId(),
        ]);

        if ($customPrompt) {
            return $this->json([
                'success' => true,
                'prompt' => $customPrompt->getPrompt(),
                'isDefault' => false,
                'modelId' => WidgetSetupService::parseModelId($customPrompt),
            ]);
        }

        $defaultPrompt = $this->promptRepository->findOneBy([
            'topic' => WidgetSetupService::SETUP_INTERVIEW_TOPIC,
            'ownerId' => 0,
        ]);

        return $this->json([
            'success' => true,
            'prompt' => $defaultPrompt?->getPrompt() ?? WidgetSetupService::getDefaultPromptText(),
            'isDefault' => true,
            'modelId' => -1,
        ]);
    }

    /**
     * Create or update a custom setup interview prompt for a widget.
     */
    #[Route('/{widgetId}/setup/prompt', name: 'update_setup_prompt', methods: ['PUT'])]
    #[OA\Put(
        path: '/api/v1/widgets/{widgetId}/setup/prompt',
        summary: 'Set a custom AI setup interview prompt for a widget',
        security: [['Bearer' => []]],
        tags: ['Widgets'],
        parameters: [
            new OA\Parameter(name: 'widgetId', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['prompt'],
                properties: [
                    new OA\Property(property: 'prompt', type: 'string'),
                    new OA\Property(property: 'modelId', type: 'integer', example: -1),
                ]
            )
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'Prompt saved',
                content: new OA\JsonContent(
                    required: ['success'],
                    properties: [new OA\Property(property: 'success', type: 'boolean', example: true)]
                )
            ),
            new OA\Response(response: 400, description: 'Invalid request'),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 403, description: 'The plan of the account does not include the named model (code model_not_in_plan). Nothing is stored.'),
            new OA\Response(response: 404, description: 'Widget not found'),
        ]
    )]
    public function updateSetupPrompt(
        string $widgetId,
        Request $request,
        #[CurrentUser] ?User $user,
    ): JsonResponse {
        if (!$user) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }

        $widget = $this->widgetRepository->findByWidgetId($widgetId);
        if (!$widget || $widget->getOwnerId() !== $user->getId()) {
            return $this->json(['error' => 'Widget not found'], Response::HTTP_NOT_FOUND);
        }

        $data = json_decode($request->getContent(), true) ?? [];
        $promptText = $data['prompt'] ?? null;
        if (!$promptText || !is_string($promptText) || '' === trim($promptText)) {
            return $this->json(['error' => 'Prompt text is required'], Response::HTTP_BAD_REQUEST);
        }

        $modelId = $this->setupService->storableModelId($user, $data['modelId'] ?? null);
        $customTopic = WidgetSetupService::getSetupTopicForWidget($widget);
        $prompt = $this->promptRepository->findOneBy([
            'topic' => $customTopic,
            'ownerId' => $user->getId(),
        ]);

        if (!$prompt) {
            $prompt = new Prompt();
            $prompt->setOwnerId($user->getId());
            $prompt->setLanguage('en');
            $prompt->setTopic($customTopic);
        }

        $prompt->setPrompt($promptText);
        $prompt->setShortDescription($modelId > 0 ? (string) $modelId : '');
        $this->em->persist($prompt);
        $this->em->flush();

        return $this->json(['success' => true]);
    }

    /**
     * Reset setup interview prompt to system default.
     */
    #[Route('/{widgetId}/setup/prompt', name: 'delete_setup_prompt', methods: ['DELETE'])]
    #[OA\Delete(
        path: '/api/v1/widgets/{widgetId}/setup/prompt',
        summary: 'Reset setup interview prompt to default',
        security: [['Bearer' => []]],
        tags: ['Widgets'],
        parameters: [
            new OA\Parameter(name: 'widgetId', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Prompt reset to default',
                content: new OA\JsonContent(
                    required: ['success'],
                    properties: [new OA\Property(property: 'success', type: 'boolean', example: true)]
                )
            ),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 404, description: 'Widget not found'),
        ]
    )]
    public function deleteSetupPrompt(
        string $widgetId,
        #[CurrentUser] ?User $user,
    ): JsonResponse {
        if (!$user) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }

        $widget = $this->widgetRepository->findByWidgetId($widgetId);
        if (!$widget || $widget->getOwnerId() !== $user->getId()) {
            return $this->json(['error' => 'Widget not found'], Response::HTTP_NOT_FOUND);
        }

        $customTopic = WidgetSetupService::getSetupTopicForWidget($widget);
        $prompt = $this->promptRepository->findOneBy([
            'topic' => $customTopic,
            'ownerId' => $user->getId(),
        ]);

        if ($prompt) {
            $this->em->remove($prompt);
            $this->em->flush();
        }

        return $this->json(['success' => true]);
    }

    /**
     * Trigger crawling for all link-type responses that have a URL configured.
     * Reads URLs from the widget's prompt metadata (widgetFlowRules) and dispatches
     * async crawl jobs that fetch, chunk and vectorize the page content.
     *
     * Requires a paid plan when billing is enabled.
     */
    #[Route('/{widgetId}/crawl', name: 'crawl', methods: ['POST'])]
    #[OA\Post(
        path: '/api/v1/widgets/{widgetId}/crawl',
        summary: 'Crawl link-type response URLs and vectorize content for RAG',
        security: [['Bearer' => []]],
        tags: ['Widgets'],
        parameters: [
            new OA\Parameter(name: 'widgetId', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Crawl jobs dispatched',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'success', type: 'boolean'),
                        new OA\Property(property: 'urls_queued', type: 'integer'),
                    ]
                )
            ),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 403, description: 'Upgrade required'),
            new OA\Response(response: 404, description: 'Widget not found'),
        ]
    )]
    public function crawl(
        string $widgetId,
        #[CurrentUser] ?User $user,
    ): JsonResponse {
        if (!$user) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }

        $widget = $this->widgetRepository->findByWidgetId($widgetId);
        if (!$widget || $widget->getOwnerId() !== $user->getId()) {
            return $this->json(['error' => 'Widget not found'], Response::HTTP_NOT_FOUND);
        }

        if ($this->billingService->isEnabled() && \in_array($user->getUserLevel(), ['NEW', 'ANONYMOUS'], true)) {
            return $this->json([
                'error' => 'upgrade_required',
                'message' => 'External sources require a paid plan',
            ], Response::HTTP_FORBIDDEN);
        }

        $crawlData = $this->extractCrawlableUrls($widget);
        $urls = $crawlData['urls'];
        $promptId = $crawlData['promptId'];

        foreach ($urls as $entry) {
            $this->messageBus->dispatch(new CrawlWidgetUrlMessage(
                $widgetId,
                $entry['url'],
                $user->getId(),
                $entry['nodeId'],
                $promptId,
            ));
        }

        $this->logger->info('Widget crawl dispatched', [
            'widget_id' => $widgetId,
            'urls_queued' => \count($urls),
        ]);

        return $this->json([
            'success' => true,
            'urls_queued' => \count($urls),
        ]);
    }

    /**
     * Test external API connection for User Data Integration.
     *
     * Accepts apiUrl/apiToken directly so the user can test before saving.
     * Rate limited to 5 requests per 60 seconds per user.
     */
    #[Route('/{widgetId}/test-api', name: 'test_api', methods: ['POST'])]
    #[OA\Post(
        path: '/api/v1/widgets/{widgetId}/test-api',
        summary: 'Test external API connection for User Data Integration (rate limited: 5/min)',
        security: [['Bearer' => []]],
        tags: ['Widgets']
    )]
    #[OA\Parameter(
        name: 'widgetId',
        in: 'path',
        required: true,
        schema: new OA\Schema(type: 'string')
    )]
    #[OA\RequestBody(
        required: false,
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'testUserId', type: 'string', example: 'user-123', description: 'A sample externalUserId to test the API with'),
                new OA\Property(property: 'apiUrl', type: 'string', example: 'https://api.example.com/users/{externalUserId}', description: 'Override: test this URL instead of the saved config'),
                new OA\Property(property: 'apiToken', type: 'string', example: 'sk-...', description: 'Override: use this Bearer token instead of the saved config'),
            ]
        )
    )]
    #[OA\Response(
        response: 200,
        description: 'API test result',
        content: new OA\JsonContent(
            required: ['success', 'reachable'],
            properties: [
                new OA\Property(property: 'success', type: 'boolean'),
                new OA\Property(property: 'reachable', type: 'boolean'),
                new OA\Property(property: 'resolvedUrl', type: 'string'),
                new OA\Property(property: 'responsePreview', type: 'string'),
                new OA\Property(property: 'error', type: 'string', nullable: true),
            ]
        )
    )]
    #[OA\Response(response: 429, description: 'Rate limit exceeded')]
    public function testApi(string $widgetId, Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        if (!$user) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }

        $widget = $this->widgetRepository->findByWidgetId($widgetId);

        if (!$widget) {
            return $this->json(['error' => 'Widget not found'], Response::HTTP_NOT_FOUND);
        }

        if ($widget->getOwnerId() !== $user->getId()) {
            return $this->json(['error' => 'Access denied'], Response::HTTP_FORBIDDEN);
        }

        $rateLimitResult = $this->checkTestApiRateLimit($user->getId());
        if (!$rateLimitResult['allowed']) {
            return $this->json([
                'success' => false,
                'reachable' => false,
                'error' => 'Rate limit exceeded. Please wait before testing again.',
                'retryAfter' => $rateLimitResult['retry_after'],
            ], Response::HTTP_TOO_MANY_REQUESTS);
        }

        $data = json_decode($request->getContent(), true) ?? [];

        $config = $widget->getConfig();
        $apiUrl = isset($data['apiUrl']) && \is_string($data['apiUrl']) && '' !== trim($data['apiUrl'])
            ? trim($data['apiUrl'])
            : (\is_string($config['externalApiUrl'] ?? null) ? trim($config['externalApiUrl']) : '');
        $apiToken = isset($data['apiToken']) && \is_string($data['apiToken'])
            ? $data['apiToken']
            : (\is_string($config['externalApiToken'] ?? null) ? $config['externalApiToken'] : '');

        if ('' === $apiUrl) {
            return $this->json([
                'success' => false,
                'reachable' => false,
                'error' => 'No API URL provided',
            ], Response::HTTP_BAD_REQUEST);
        }

        if (!str_starts_with($apiUrl, 'http://') && !str_starts_with($apiUrl, 'https://')) {
            $apiUrl = 'https://'.$apiUrl;
        }

        $testUserId = isset($data['testUserId']) && \is_string($data['testUserId']) ? trim($data['testUserId']) : '';

        $resolvedUrl = $apiUrl;
        if (str_contains($apiUrl, '{externalUserId}')) {
            if ('' === $testUserId) {
                return $this->json([
                    'success' => false,
                    'reachable' => false,
                    'error' => 'API URL contains {externalUserId} placeholder but no test user ID was provided',
                ], Response::HTTP_BAD_REQUEST);
            }
            $resolvedUrl = str_replace('{externalUserId}', rawurlencode($testUserId), $apiUrl);
        }

        $this->incrementTestApiRateLimit($user->getId());

        $headers = [];
        if ('' !== $apiToken) {
            $headers['Authorization'] = 'Bearer '.$apiToken;
        }

        $result = $this->urlContentService->fetchApi($resolvedUrl, 'GET', $headers);

        if (!$result->success) {
            return $this->json([
                'success' => true,
                'reachable' => false,
                'resolvedUrl' => $resolvedUrl,
                'error' => $result->error ?? 'API returned an error',
            ]);
        }

        $preview = mb_substr($result->extractedText, 0, 2000);

        return $this->json([
            'success' => true,
            'reachable' => true,
            'resolvedUrl' => $resolvedUrl,
            'responsePreview' => $preview,
        ]);
    }

    /**
     * @return array{allowed: bool, retry_after: int}
     */
    private function checkTestApiRateLimit(int $userId): array
    {
        $key = 'widget_test_api.'.$userId;
        $item = $this->cache->getItem($key);

        if (!$item->isHit()) {
            return ['allowed' => true, 'retry_after' => 0];
        }

        /** @var array{count: int, reset_at: int} $data */
        $data = $item->get();

        if ($data['reset_at'] <= time()) {
            return ['allowed' => true, 'retry_after' => 0];
        }

        return [
            'allowed' => $data['count'] < self::TEST_API_RATE_LIMIT,
            'retry_after' => max(0, $data['reset_at'] - time()),
        ];
    }

    private function incrementTestApiRateLimit(int $userId): void
    {
        $key = 'widget_test_api.'.$userId;
        $item = $this->cache->getItem($key);

        if (!$item->isHit() || $item->get()['reset_at'] <= time()) {
            $data = ['count' => 1, 'reset_at' => time() + self::TEST_API_RATE_WINDOW];
        } else {
            $data = $item->get();
            ++$data['count'];
        }

        $item->set($data);
        $item->expiresAfter(self::TEST_API_RATE_WINDOW);
        $this->cache->save($item);
    }

    /**
     * Send a one-off Slack test message to verify the widget's handoff webhook
     * before the operator relies on it for live customer escalations.
     *
     * Runs server-side so the webhook URL never has to be exposed to the
     * dashboard origin (CORS) or sit in browser network logs. Rate-limit
     * sharing with `testApi` is fine — both are infrequent admin actions.
     */
    #[Route('/{widgetId}/handoff/test', name: 'handoff_test', methods: ['POST'])]
    #[OA\Post(
        path: '/api/v1/widgets/{widgetId}/handoff/test',
        summary: 'Send a test message to the widget Slack handoff webhook (rate limited: 5/min)',
        security: [['Bearer' => []]],
        tags: ['Widgets']
    )]
    #[OA\Parameter(name: 'widgetId', in: 'path', required: true, schema: new OA\Schema(type: 'string'))]
    #[OA\RequestBody(
        required: false,
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'webhookUrl', type: 'string', example: 'https://hooks.slack.com/services/T.../B.../...', description: 'Override the saved webhook URL (lets the operator validate before saving)'),
            ]
        )
    )]
    #[OA\Response(
        response: 200,
        description: 'Test result',
        content: new OA\JsonContent(properties: [
            new OA\Property(property: 'success', type: 'boolean'),
        ])
    )]
    #[OA\Response(response: 400, description: 'Invalid or missing webhook URL')]
    #[OA\Response(response: 403, description: 'Access denied')]
    #[OA\Response(response: 404, description: 'Widget not found')]
    #[OA\Response(response: 429, description: 'Rate limit exceeded')]
    public function testHandoffWebhook(string $widgetId, Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        if (!$user) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }

        $widget = $this->widgetRepository->findByWidgetId($widgetId);
        if (!$widget) {
            return $this->json(['error' => 'Widget not found'], Response::HTTP_NOT_FOUND);
        }
        if ($widget->getOwnerId() !== $user->getId()) {
            return $this->json(['error' => 'Access denied'], Response::HTTP_FORBIDDEN);
        }

        $rateLimitResult = $this->checkTestApiRateLimit($user->getId());
        if (!$rateLimitResult['allowed']) {
            return $this->json([
                'success' => false,
                'error' => 'Rate limit exceeded. Please wait before testing again.',
                'retryAfter' => $rateLimitResult['retry_after'],
            ], Response::HTTP_TOO_MANY_REQUESTS);
        }

        $data = json_decode($request->getContent(), true) ?? [];
        $config = $widget->getConfig();
        $webhookUrl = isset($data['webhookUrl']) && \is_string($data['webhookUrl']) && '' !== trim($data['webhookUrl'])
            ? trim($data['webhookUrl'])
            : (\is_string($config['slackWebhookUrl'] ?? null) ? trim($config['slackWebhookUrl']) : '');

        if ('' === $webhookUrl || !$this->slack->isWebhookUrlValid($webhookUrl)) {
            return $this->json([
                'success' => false,
                'error' => 'Invalid or missing Slack webhook URL (expected https://hooks.slack.com/services/...).',
            ], Response::HTTP_BAD_REQUEST);
        }

        $this->incrementTestApiRateLimit($user->getId());
        $widgetName = $widget->getName();
        $delivered = $this->slack->sendTestMessage($webhookUrl, '' !== $widgetName ? $widgetName : '(unnamed widget)');

        return $this->json([
            'success' => $delivered,
        ]);
    }

    /**
     * @return array{urls: array<array{nodeId: string, url: string}>, promptId: int}
     */
    private function extractCrawlableUrls(Widget $widget): array
    {
        $empty = ['urls' => [], 'promptId' => 0];

        $topic = $widget->getTaskPromptTopic();
        if (!$topic) {
            return $empty;
        }

        $prompt = $this->promptRepository->findByTopicAndUser($topic, $widget->getOwnerId());
        if (!$prompt) {
            return $empty;
        }

        $metadata = $this->em->getRepository(\App\Entity\PromptMeta::class)
            ->findBy(['promptId' => $prompt->getId()]);

        $flowRulesRaw = null;
        foreach ($metadata as $meta) {
            if ('widgetFlowRules' === $meta->getMetaKey()) {
                $flowRulesRaw = $meta->getMetaValue();
                break;
            }
        }

        if (!$flowRulesRaw) {
            return $empty;
        }

        try {
            $flow = json_decode($flowRulesRaw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return $empty;
        }

        $urls = [];
        foreach ($flow['responses'] ?? [] as $response) {
            $type = $response['type'] ?? null;
            $url = $response['meta']['url'] ?? null;
            if ('link' === $type && \is_string($url) && '' !== trim($url)) {
                $urls[] = [
                    'nodeId' => $response['id'] ?? 'unknown',
                    'url' => trim($url),
                ];
            }
        }

        return ['urls' => $urls, 'promptId' => $prompt->getId()];
    }

    /**
     * Config keys that are credentials. They are the owner's alone; a sharee
     * sees that the integration is configured, never the secret itself.
     */
    private const SECRET_CONFIG_KEYS = ['slackWebhookUrl', 'externalApiToken'];
    private const SECRET_MASK = '***';

    /**
     * @param array<string, mixed> $config
     *
     * @return array<string, mixed>
     */
    private static function withoutSecrets(array $config): array
    {
        foreach (self::SECRET_CONFIG_KEYS as $key) {
            if (isset($config[$key]) && is_string($config[$key]) && '' !== $config[$key]) {
                $config[$key] = self::SECRET_MASK;
            }
        }

        return $config;
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return array<string, mixed>
     */
    private static function withoutSecretMasks(array $config): array
    {
        foreach (self::SECRET_CONFIG_KEYS as $key) {
            if (self::SECRET_MASK === ($config[$key] ?? null)) {
                unset($config[$key]);
            }
        }

        return $config;
    }

    private function widgetAccess(User $user, Widget $widget): string
    {
        if ($widget->getOwnerId() === (int) $user->getId()) {
            return 'owner';
        }
        $granted = $this->accessGate->highestGranted($user, WidgetKind::KEY, (string) $widget->getId());
        if (null === $granted) {
            return 'read';
        }

        return $granted->value;
    }

    private function bindWidgetAgent(User $user, Widget $widget, mixed $agentId): void
    {
        if (null === $agentId || '' === $agentId || 0 === $agentId) {
            $this->widgetService->bindAgent($widget, null);

            return;
        }
        $id = (int) $agentId;
        if ($id < 1) {
            throw new \InvalidArgumentException('agentId is invalid');
        }
        if (null === $this->agentConfig || !$this->agentConfig->isEnabled((int) $user->getId())) {
            throw new \InvalidArgumentException('Agents are not enabled');
        }
        if (null === $this->agentAccess) {
            throw new \InvalidArgumentException('Agents are not enabled');
        }
        try {
            $this->agentAccess->require($user, $id, Permission::Use);
        } catch (AgentNotAccessibleException) {
            throw new \InvalidArgumentException('You cannot use this assistant');
        }
        $this->widgetService->bindAgent($widget, $id);
    }
}
