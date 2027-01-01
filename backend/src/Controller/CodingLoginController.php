<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\CodingClient\ClientNetwork;
use App\Service\CodingClient\CodingClientConfig;
use App\Service\CodingClient\CodingLogin;
use App\Service\CodingClient\CodingLoginHolder;
use App\Service\CodingClient\CodingLoginKeys;
use App\Service\CodingClient\CodingLoginStatus;
use App\Service\CodingClient\CodingLoginTickets;
use OpenApi\Attributes as OA;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * What `kilo auth login <address>` and `opencode auth login <address>` talk
 * to. Both read the discovery document, run the command it names, and keep
 * what the command prints as the key. The command is a curl call that waits
 * until the person allowed the login in the browser ({@see CodingLogin}).
 *
 * Public: a terminal that signs in has no credential yet. The person decides
 * through {@see CodingClientController}, signed in.
 */
#[OA\Tag(name: 'Coding clients')]
final readonly class CodingLoginController
{
    /**
     * The clients print the command without quotes, so none of its parts holds
     * a space. `-b` names a file with cookies; without one, curl keeps those it
     * gets in its memory and sends them back when it asks again.
     */
    private const COMMAND = ['curl', '-sf', '--retry', '300', '-b', 'in-memory', '-d'];
    /** The form field in which the command sends the secret of its login. */
    private const SECRET_FIELD = 'wait';
    /** What the command holds in its memory ({@see CodingLoginHolder}). */
    private const PROOF_COOKIE = 'coding_login';

    public function __construct(
        private CodingClientConfig $config,
        private CodingLoginKeys $keys,
        private CodingLoginTickets $tickets,
        private CodingLoginHolder $holder,
        #[Autowire('%env(FRONTEND_URL)%')]
        private string $frontendUrl,
    ) {
    }

    #[Route('/.well-known/opencode', name: 'coding_login_discovery', methods: ['GET'])]
    #[OA\Get(
        path: '/.well-known/opencode',
        operationId: 'codingLoginDiscovery',
        summary: 'How Kilo Code and OpenCode sign in to Synaplan and load their configuration',
        tags: ['Coding clients'],
        responses: [new OA\Response(response: 200, description: 'Discovery document', content: new OA\JsonContent(
            required: ['auth', 'remote_config'],
            properties: [
                new OA\Property(property: 'auth', type: 'object', required: ['command', 'env'], properties: [
                    new OA\Property(property: 'command', type: 'array', items: new OA\Items(type: 'string'), description: 'Prints the API key once the person allowed the sign-in in the browser.', example: ['curl', '-sf', '--retry', '300', '-b', 'in-memory', '-d', 'wait=1798718400.5f0c7d1e9a3b4c62', 'https://web.synaplan.com/oauth/cli/7K3MPQ9XWR2T']),
                    new OA\Property(property: 'env', type: 'string', example: 'SYNAPLAN_API_KEY', description: 'The name under which the client keeps the key.'),
                ]),
                new OA\Property(property: 'remote_config', type: 'object', required: ['url', 'headers'], properties: [
                    new OA\Property(property: 'url', type: 'string', example: 'https://web.synaplan.com/v1/coding/config'),
                    new OA\Property(property: 'headers', type: 'object', additionalProperties: new OA\AdditionalProperties(type: 'string')),
                ]),
            ],
        ))],
    )]
    public function discovery(): JsonResponse
    {
        $address = $this->config->address();
        ['code' => $code, 'secret' => $secret] = $this->tickets->issue();

        return $this->noStore(new JsonResponse([
            'auth' => [
                'command' => [...self::COMMAND, self::SECRET_FIELD.'='.$secret, $address.'/oauth/cli/'.$code],
                'env' => CodingClientConfig::KEY_VARIABLE,
            ],
            'remote_config' => [
                'url' => $address.'/v1/coding/config',
                'headers' => ['Authorization' => 'Bearer {env:'.CodingClientConfig::KEY_VARIABLE.'}'],
            ],
        ]));
    }

    /**
     * The client prints the address in backticks, and some terminals take the
     * closing one into the link.
     */
    #[Route('/oauth/cli/{code}{tail}', name: 'coding_login_open', methods: ['GET'], requirements: ['code' => CodingLogin::CODE_PATTERN, 'tail' => '`?'], defaults: ['tail' => ''])]
    #[OA\Get(
        path: '/oauth/cli/{code}',
        operationId: 'codingLoginOpen',
        summary: 'Send the browser to the page where the person allows the sign-in',
        tags: ['Coding clients'],
        parameters: [new OA\Parameter(name: 'code', in: 'path', required: true, schema: new OA\Schema(type: 'string'), example: '7K3MPQ9XWR2T')],
        responses: [new OA\Response(response: 302, description: 'To the page')],
    )]
    public function open(string $code): RedirectResponse
    {
        return $this->noStore(new RedirectResponse(rtrim($this->frontendUrl, '/').'/connect/coding?code='.$code));
    }

    /**
     * "Not yet" is a 429 with Retry-After: curl then waits and asks again by
     * itself, and no worker is held while the person decides.
     *
     * Only the login command may ask. Another website could otherwise ask
     * from the person's own browser and look like a terminal next to them.
     */
    #[Route('/oauth/cli/{code}', name: 'coding_login_wait', methods: ['POST'], requirements: ['code' => CodingLogin::CODE_PATTERN])]
    #[OA\Post(
        path: '/oauth/cli/{code}',
        operationId: 'codingLoginWait',
        summary: 'Ask for the API key of a sign-in',
        description: 'Answers the key as plain text, once, after the person allowed the sign-in in the browser. Takes the secret of the login command as the form field `wait`. The first answer sets the cookie `coding_login`, and every later request has to bring it. A request without it ends the sign-in. Refuses every request a browser sends.',
        tags: ['Coding clients'],
        parameters: [new OA\Parameter(name: 'code', in: 'path', required: true, schema: new OA\Schema(type: 'string'), example: '7K3MPQ9XWR2T')],
        responses: [
            new OA\Response(response: 200, description: 'The API key', content: new OA\MediaType(mediaType: 'text/plain', schema: new OA\Schema(type: 'string', example: 'sk_...'))),
            new OA\Response(response: 403, description: 'Denied, not sent by the login command, asked for by a second program, or too many sign-ins were started from this address'),
            new OA\Response(response: 410, description: 'The code is used up, or the decision took too long'),
            new OA\Response(response: 429, description: 'Not decided yet; ask again after Retry-After seconds'),
        ],
    )]
    public function wait(string $code, Request $request): Response
    {
        $expiresAt = $this->tickets->expiryOf($code, $request->request->getString(self::SECRET_FIELD));
        if (null === $expiresAt || self::sentByABrowser($request)) {
            return $this->noStore(self::text("Only the login command can fetch this key.\n", Response::HTTP_FORBIDDEN));
        }
        $proof = $this->holder->hold($code, $expiresAt, $request->cookies->getString(self::PROOF_COOKIE));
        if (null === $proof) {
            return $this->noStore(self::text("Another program asked for this sign-in too, so it ended. Run the login command again.\n", Response::HTTP_FORBIDDEN));
        }
        ['status' => $status, 'key' => $key] = $this->keys->collect($code, $expiresAt, ClientNetwork::ofRequest($request));

        $answer = match ($status) {
            CodingLoginStatus::Waiting => self::text("Waiting until you allow the sign-in in the browser.\n", Response::HTTP_TOO_MANY_REQUESTS, ['Retry-After' => (string) CodingLogin::POLL_SECONDS]),
            CodingLoginStatus::Connected => self::text($key."\n", Response::HTTP_OK),
            CodingLoginStatus::Denied => self::text("The sign-in was not allowed.\n", Response::HTTP_FORBIDDEN),
            CodingLoginStatus::Approved, CodingLoginStatus::Expired => self::text("The sign-in took too long. Run the login command again.\n", Response::HTTP_GONE),
        };
        // Without an end of its own: the clock of the terminal may be wrong.
        $answer->headers->setCookie(Cookie::create(self::PROOF_COOKIE, $proof, 0, '/oauth/cli/'.$code, null, $request->isSecure(), true, false, Cookie::SAMESITE_STRICT));

        return $this->noStore($answer);
    }

    /** Browsers name the origin of every POST; curl never does. */
    private static function sentByABrowser(Request $request): bool
    {
        return $request->headers->has('Origin') || $request->headers->has('Sec-Fetch-Site');
    }

    /** @param array<string, string> $headers */
    private static function text(string $body, int $status, array $headers = []): Response
    {
        return new Response($body, $status, ['Content-Type' => 'text/plain; charset=UTF-8', ...$headers]);
    }

    /**
     * @template T of Response
     *
     * @param T $response
     *
     * @return T
     */
    private function noStore(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
