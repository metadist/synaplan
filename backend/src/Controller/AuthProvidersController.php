<?php

namespace App\Controller;

use App\Service\Auth\Provider\OidcProviders;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/v1/auth')]
class AuthProvidersController extends AbstractController
{
    public function __construct(
        private ?string $googleClientId,
        private ?string $githubClientId,
        private OidcProviders $oidcProviders,
        private ?string $oidcAutoRedirect,
        private ?string $appleClientId = null,
        private ?string $oidcProviderLabel = null,
    ) {
    }

    #[Route('/providers', name: 'auth_providers', methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/auth/providers',
        summary: 'Get available authentication providers',
        tags: ['Authentication']
    )]
    #[OA\Response(
        response: 200,
        description: 'List of enabled authentication providers',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(
                    property: 'providers',
                    type: 'array',
                    items: new OA\Items(
                        properties: [
                            new OA\Property(property: 'id', type: 'string', example: 'google', description: 'The sign-in route is /api/v1/auth/{id}/login. A sign-in partner\'s id is partner/<slug>.'),
                            new OA\Property(property: 'name', type: 'string', example: 'Google'),
                            new OA\Property(property: 'enabled', type: 'boolean', example: true),
                            new OA\Property(property: 'icon', type: 'string', example: 'google', description: 'google, github, apple or key'),
                            new OA\Property(property: 'auto_redirect', type: 'boolean', example: false, description: 'Main OIDC provider only (OIDC_AUTO_REDIRECT)'),
                            new OA\Property(property: 'custom_label', type: 'boolean', example: false, description: 'True when the name is the one to show: OIDC_PROVIDER_LABEL for the main provider, or a sign-in partner\'s name. Absent or false on the main provider means the client should show its translated "Enterprise SSO" label.'),
                        ]
                    )
                ),
            ]
        )
    )]
    public function getProviders(): JsonResponse
    {
        $label = $this->enterpriseSsoLabel();
        $main = $this->oidcProviders->main();
        $mainClientId = $main?->client->id ?? '';

        $providers = [
            [
                'id' => 'google',
                'name' => 'Google',
                'enabled' => !empty($this->googleClientId)
                            && !in_array($this->googleClientId, ['your-google-client-id', 'change-me', ''], true),
                'icon' => 'google',
            ],
            [
                'id' => 'github',
                'name' => 'GitHub',
                'enabled' => !empty($this->githubClientId)
                            && !in_array($this->githubClientId, ['your-github-client-id', 'change-me', ''], true),
                'icon' => 'github',
            ],
            [
                'id' => 'apple',
                'name' => 'Apple',
                'enabled' => !empty($this->appleClientId)
                            && !in_array($this->appleClientId, ['your-apple-client-id', 'change-me', ''], true),
                'icon' => 'apple',
            ],
            [
                'id' => 'keycloak',
                'name' => $label['name'],
                'custom_label' => $label['custom'],
                'enabled' => null !== $main
                            && !in_array($mainClientId, ['your-oidc-client-id', 'change-me', ''], true),
                'icon' => 'key',
                'auto_redirect' => filter_var($this->oidcAutoRedirect ?? 'false', FILTER_VALIDATE_BOOLEAN),
            ],
        ];

        return $this->json([
            'providers' => [...array_values(array_filter($providers, fn ($p) => $p['enabled'])), ...$this->partnerButtons()],
        ]);
    }

    /**
     * Sign-in partners that are on and listed (`OIDC_PARTNER_ISSUERS`).
     *
     * @return list<array{id: string, name: string, custom_label: true, enabled: true, icon: string}>
     */
    private function partnerButtons(): array
    {
        $buttons = [];
        foreach ($this->oidcProviders->enabledPartners() as $partner) {
            if ($partner->listed) {
                $buttons[] = ['id' => $partner->key, 'name' => $partner->name, 'custom_label' => true, 'enabled' => true, 'icon' => 'key'];
            }
        }

        return $buttons;
    }

    /**
     * @return array{name: string, custom: bool}
     */
    private function enterpriseSsoLabel(): array
    {
        $custom = trim($this->oidcProviderLabel ?? '');
        $custom = preg_replace('/[\r\n\t]+/', ' ', $custom) ?? '';
        if ('' === $custom || mb_strlen($custom) > 80) {
            return ['name' => 'Enterprise SSO', 'custom' => false];
        }

        return ['name' => $custom, 'custom' => true];
    }
}
