<?php

declare(strict_types=1);

namespace App\Tests\Unit\Controller;

use App\Controller\WopiController;
use App\Service\Hub\HubAccessResolver;
use App\Service\Office\Wopi\WopiDocumentService;
use App\Service\Office\Wopi\WopiHttpResult;
use App\Service\Office\Wopi\WopiTokenService;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class WopiControllerTest extends TestCase
{
    /**
     * The answer about a file carries the key of the assistant, and the
     * address it was asked at carries the access token. No cache keeps either.
     */
    public function testTheAnswerAboutAFileIsNotKept(): void
    {
        $tokens = new WopiTokenService(new NullLogger(), 'a-secret-of-the-test-that-is-long-enough');
        $documents = $this->createStub(WopiDocumentService::class);
        $documents->method('checkFileInfo')->willReturn(new WopiHttpResult(Response::HTTP_OK, ['BaseFileName' => 'notes.docx', 'UserPrivateInfo' => ['AIProviderAPIKey' => 'sk_editor']]));
        $controller = new WopiController($documents, $tokens, $this->createStub(HubAccessResolver::class));

        $response = $controller->checkFileInfo(9, Request::create('/api/v1/wopi/files/9', 'GET', ['access_token' => $tokens->issue(9, 4)]));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        self::assertTrue($response->headers->hasCacheControlDirective('private'));
        self::assertFalse($response->headers->hasCacheControlDirective('public'));
    }
}
