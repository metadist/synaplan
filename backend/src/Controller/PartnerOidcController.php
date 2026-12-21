<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\Auth\OAuthLoginResponder;
use App\Service\Auth\OidcAuthorizeRedirect;
use App\Service\Auth\OidcLoginState;
use App\Service\Auth\OidcScopeResolver;
use App\Service\Auth\OidcSignIn;
use App\Service\Auth\Provider\OidcPartnerEnvironment;
use App\Service\Auth\Provider\OidcProvider;
use App\Service\Auth\Provider\OidcProviders;
use OpenApi\Attributes as OA;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Sign-in through a sign-in partner's OpenID Connect provider (key
 * `partner/<slug>`). The flow is the main provider's, with the partner's
 * client, and the partner's account rules.
 *
 * Public: a signed-out browser arrives here from the partner's portal or
 * from the partner's login page. An unknown partner and a partner that is
 * turned off get the same answer, `oidc_partner_unavailable`.
 */
#[Route('/api/v1/auth/partner/{slug}', requirements: ['slug' => OidcPartnerEnvironment::SLUG_PATTERN])]
final class PartnerOidcController extends AbstractController
{
    public const UNAVAILABLE_CODE = 'oidc_partner_unavailable';

    public function __construct(
        private readonly OidcProviders $providers,
        private readonly OidcAuthorizeRedirect $authorize,
        private readonly OidcSignIn $signIn,
        private readonly OidcLoginState $loginState,
        private readonly OAuthLoginResponder $responder,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[Route('/login', name: 'auth_partner_login', methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/auth/partner/{slug}/login',
        summary: 'Start a sign-in through a sign-in partner',
        description: 'Public. Redirects to the partner\'s authorization endpoint (authorization code flow with PKCE S256). A partner links its people here from its own portal; a listed partner is also a button on the login page. An unknown partner and one that is turned off both redirect to the frontend callback page with `error_code=oidc_partner_unavailable`.',
        tags: ['Authentication'],
        parameters: [
            new OA\Parameter(name: 'slug', in: 'path', required: true, description: 'The partner\'s slug', schema: new OA\Schema(type: 'string', pattern: '^'.OidcPartnerEnvironment::SLUG_PATTERN.'$', example: 'northwind')),
            new OA\Parameter(name: 'native', in: 'query', required: false, description: 'Started by the native app: the sign-in ends in the app handoff', schema: new OA\Schema(type: 'boolean', example: false)),
            new OA\Parameter(name: 'language', in: 'query', required: false, description: 'The interface language of a new account (two letters)', schema: new OA\Schema(type: 'string', example: 'de')),
        ],
        responses: [
            new OA\Response(response: 302, description: 'To the partner\'s login page, or to the frontend callback page with `error` and `error_code` when the partner is unavailable or the sign-in cannot start'),
        ],
    )]
    public function login(Request $request, string $slug): Response
    {
        $partner = $this->providers->get(OidcProvider::PARTNER_PREFIX.$slug);
        if (null === $partner) {
            return $this->unavailable($slug, $request->query->getBoolean('native'));
        }

        try {
            return $this->redirect($this->authorize->url($request, $partner));
        } catch (\Exception $e) {
            $this->logger->error('OIDC partner sign-in could not start', ['provider' => $partner->key, 'exception' => $e]);

            return $this->responder->error($partner->key, 'Failed to start the sign-in with the partner', $request->query->getBoolean('native'), [
                'error_code' => OidcScopeResolver::CODE_FAILED,
            ]);
        }
    }

    #[Route('/callback', name: 'auth_partner_callback', methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/auth/partner/{slug}/callback',
        summary: 'Finish a sign-in through a sign-in partner',
        description: 'Public; the partner\'s provider redirects the browser here. Spends the state the login issued for this partner in this browser, exchanges the code with the partner\'s client, validates the access token against the partner\'s keys, issuer and audience, and finds or makes the account by the partner\'s rules: the partner\'s issuer and the subject are the account, an email another account has is refused, a partner\'s roles never make an administrator. On success the browser carries the partner\'s tokens with `oidc_provider=partner/<slug>`; the native app gets its handoff.',
        tags: ['Authentication'],
        parameters: [
            new OA\Parameter(name: 'slug', in: 'path', required: true, description: 'The partner\'s slug', schema: new OA\Schema(type: 'string', pattern: '^'.OidcPartnerEnvironment::SLUG_PATTERN.'$', example: 'northwind')),
            new OA\Parameter(name: 'code', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'state', in: 'query', required: false, schema: new OA\Schema(type: 'string', example: '0123456789abcdef0123456789abcdef')),
            new OA\Parameter(name: 'error', in: 'query', required: false, description: 'The provider refused the authorization', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'error_description', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 302, description: 'To the frontend callback page (`success=true&provider=partner/<slug>`, or `error` with `error_code`), or to the native app\'s deep link'),
        ],
    )]
    public function callback(Request $request, string $slug): Response
    {
        $partner = $this->providers->get(OidcProvider::PARTNER_PREFIX.$slug);
        if (null === $partner) {
            // Turned off while the person was at the partner: the attempt is
            // spent, and the app that started it gets the answer.
            $state = $request->query->get('state');
            $attempt = is_string($state) && '' !== $state
                ? $this->loginState->consume($request, $state, OidcProvider::PARTNER_PREFIX.$slug)
                : null;

            return $this->unavailable($slug, $attempt['native'] ?? false);
        }

        return $this->signIn->callback($request, $partner);
    }

    private function unavailable(string $slug, bool $native): Response
    {
        $this->logger->info('OIDC partner sign-in refused: the partner is unknown or turned off', ['slug' => $slug]);

        return $this->responder->error(OidcProvider::PARTNER_PREFIX.$slug, 'This sign-in partner is not available.', $native, [
            'error_code' => self::UNAVAILABLE_CODE,
        ]);
    }
}
