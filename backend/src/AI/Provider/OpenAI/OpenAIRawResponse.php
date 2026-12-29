<?php

declare(strict_types=1);

namespace App\AI\Provider\OpenAI;

use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * The HTTP client the OpenAI SDK sends with. It keeps the last answer of the
 * Responses API, so a field the SDK's typed answer leaves out can still be
 * read from what OpenAI sent ({@see OpenAIResponses}).
 */
final class OpenAIRawResponse implements ClientInterface
{
    private ?ResponseInterface $last = null;

    public function __construct(
        private readonly ClientInterface $http,
    ) {
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $response = $this->http->sendRequest($request);
        $this->last = $response->getStatusCode() < 400 && str_ends_with($request->getUri()->getPath(), '/responses') ? $response : null;

        return $response;
    }

    /** The last answer, handed out once: a streamed one is read to its end by whoever takes it. */
    public function take(): ResponseInterface
    {
        $last = $this->last ?? throw new \LogicException('No answer of the Responses API was received.');
        $this->last = null;

        return $last;
    }
}
