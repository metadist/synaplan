<?php

declare(strict_types=1);

namespace App\Tests\Unit\Controller;

use App\AI\Service\AiFacade;
use App\AI\Service\SpeechStreamUsage;
use App\Controller\TtsController;
use App\Entity\User;
use App\Service\Billing\PremiumFeatureGate;
use App\Service\Media\ReadAloud;
use App\Service\RateLimitService;
use App\Service\Usage\RecordedUsage;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Request;

/**
 * Read-aloud stream requires the message language (#2283).
 */
final class TtsControllerLanguageTest extends TestCase
{
    /**
     * @param array<string, mixed> $limit what the check of the read-aloud limit answers
     */
    private function controller(AiFacade $aiFacade, array $limit = ['allowed' => true], bool $budgetLeft = true): TtsController
    {
        $limits = $this->createStub(RateLimitService::class);
        $limits->method('checkLimit')->willReturn($limit);
        $limits->method('checkCostBudget')->willReturn(['allowed' => $budgetLeft]);
        $limits->method('recordUsage')->willReturn(new RecordedUsage('0.000000', '0.000000', 0, 0, 0));
        $budgetGate = $this->createStub(PremiumFeatureGate::class);
        $budgetGate->method('isCostBudgetEnforced')->willReturn(true);
        $controller = new TtsController(new ReadAloud($aiFacade, $limits, $budgetGate, new NullLogger()), new NullLogger());
        // AbstractController::json() reaches into the container.
        $controller->setContainer(new Container());

        return $controller;
    }

    public function testStreamRequiresLanguage(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(1);

        $aiFacade = $this->createMock(AiFacade::class);
        $aiFacade->expects(self::never())->method('synthesizeStream');

        $controller = $this->controller($aiFacade);
        $request = Request::create('/api/v1/tts/stream', 'GET', ['text' => 'Hello']);

        $response = $controller->streamAudio($request, $user);

        self::assertSame(400, $response->getStatusCode());
        $data = json_decode((string) $response->getContent(), true);
        self::assertSame('Language is required', $data['error'] ?? null);
    }

    public function testStreamPassesLanguageToFacade(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(3);

        $aiFacade = $this->createMock(AiFacade::class);
        $aiFacade->expects(self::once())
            ->method('synthesizeStream')
            ->with('Guten Tag', 'de', 3, self::anything())
            ->willReturn([
                'generator' => (static function (): \Generator {
                    yield 'audio';
                })(),
                'usage' => new SpeechStreamUsage('piper', 'piper', null, 9),
                'contentType' => 'audio/webm',
                'provider' => 'piper',
                'supportsStreaming' => true,
            ]);

        $controller = $this->controller($aiFacade);
        $request = Request::create('/api/v1/tts/stream', 'GET', [
            'text' => 'Guten Tag',
            'language' => 'de',
        ]);

        $response = $controller->streamAudio($request, $user);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('audio/webm', $response->headers->get('Content-Type'));
        self::assertSame('piper', $response->headers->get('X-TTS-Provider'));
    }

    /**
     * Speech is made on the operator's key: a request over the limit an
     * operator set, or without budget, is answered before a provider is
     * called (#4138).
     */
    public function testARequestOverTheLimitIsAnsweredWith429AndNoProviderCall(): void
    {
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(3);
        $aiFacade = $this->createMock(AiFacade::class);
        $aiFacade->expects(self::never())->method('synthesizeStream');
        $resetAt = time() + 600;

        $response = $this->controller($aiFacade, ['allowed' => false, 'used' => 200, 'limit' => 200, 'reset_at' => $resetAt])
            ->streamAudio(Request::create('/api/v1/tts/stream', 'GET', ['text' => 'Guten Tag', 'language' => 'de']), $user);

        self::assertSame(429, $response->getStatusCode());
        self::assertSame('Rate limit exceeded for READ_ALOUD. Used: 200/200', json_decode((string) $response->getContent(), true)['error'] ?? null);
        self::assertSame('200', $response->headers->get('x-ratelimit-limit-requests'));
        self::assertNotNull($response->headers->get('Retry-After'));
    }

    public function testARequestWithoutBudgetIsAnsweredWith429AndNoProviderCall(): void
    {
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(3);
        $aiFacade = $this->createMock(AiFacade::class);
        $aiFacade->expects(self::never())->method('synthesizeStream');

        $response = $this->controller($aiFacade, budgetLeft: false)
            ->streamAudio(Request::create('/api/v1/tts/stream', 'GET', ['text' => 'Guten Tag', 'language' => 'de']), $user);

        self::assertSame(429, $response->getStatusCode());
    }
}
