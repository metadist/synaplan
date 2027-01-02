<?php

declare(strict_types=1);

namespace App\Tests\Unit\Security;

use App\Entity\ApiKey;
use App\Security\EditorKeyGate;
use App\Service\Document\DocumentToolsConfig;
use App\Service\Office\Assistant\EditorAssistantSession;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class EditorKeyGateTest extends TestCase
{
    private const OWNER = 31;

    private bool $switchedOn = true;
    private EditorAssistantSession $session;

    protected function setUp(): void
    {
        $this->session = new EditorAssistantSession(new ArrayAdapter());
        $this->session->keepOpen(self::OWNER);
    }

    public function testTheEditorsKeyIsAnsweredWhileTheAssistantIsOnAndADocumentIsOpen(): void
    {
        self::assertNull($this->answerTo('/v1/chat/completions', ['office:assistant']));
        self::assertNull($this->answerTo('/v1/images/generations', ['office:assistant']));
        self::assertNull($this->answerTo('/v1/models', ['office:assistant'], 'GET'));
    }

    /**
     * The key is in an editor that is open already. Switching the assistant
     * off has to stop it there, on every route it reaches.
     */
    public function testSwitchingTheAssistantOffStopsAKeyThatIsAlreadyOut(): void
    {
        $this->switchedOn = false;

        $this->assertRefusedEverywhere();
    }

    /** Whoever copied the key out of an editor has nothing once that editor is closed. */
    public function testTheKeyStopsWhenNoDocumentIsOpenAnyMore(): void
    {
        $this->session = new EditorAssistantSession(new ArrayAdapter());

        $this->assertRefusedEverywhere();

        $this->session->keepOpen(self::OWNER + 1);
        $this->assertRefusedEverywhere();
    }

    /** Pictures are reached through the editor's scope alone, also on a key that names the coding scope too. */
    public function testOnlyWhatTheEditorsScopeReachesIsHeld(): void
    {
        $this->switchedOn = false;

        self::assertNull($this->answerTo('/v1/chat/completions', ['models']), 'the key of a coding client');
        self::assertNull($this->answerTo('/v1/chat/completions', ['models', 'office:assistant']), 'the coding scope reaches chat by itself');
        self::assertSame(403, $this->answerTo('/v1/images/generations', ['models', 'office:assistant'])['status'] ?? null);
        self::assertNull($this->answerTo('/v1/chat/completions', ['*']));
        self::assertNull($this->answerTo('/v1/chat/completions', null), 'a signed-in browser');
        self::assertNull($this->answerTo('/api/health', ['office:assistant'], 'GET'), 'not a route of the gateway');
    }

    public function testItRunsAfterTheScopesOfTheKeyWereChecked(): void
    {
        $priority = EditorKeyGate::getSubscribedEvents()['kernel.request'][1];

        self::assertLessThan(6, $priority, 'a path the key does not cover is answered by the scope check');
        self::assertGreaterThan(0, $priority, 'and before the controller is resolved');
    }

    private function assertRefusedEverywhere(): void
    {
        foreach ([['/v1/chat/completions', 'POST'], ['/v1/images/generations', 'POST'], ['/v1/models', 'GET']] as [$path, $method]) {
            $answer = $this->answerTo($path, ['office:assistant'], $method);

            self::assertSame(403, $answer['status'] ?? null, $path);
            self::assertSame(EditorKeyGate::CODE, $answer['body']['error']['code'] ?? null, $path);
            self::assertSame('invalid_request_error', $answer['body']['error']['type'] ?? null, $path);
        }
    }

    /**
     * @param list<string>|null $scopes null sends no key
     *
     * @return array{status: int, body: array<string, mixed>}|null null when the request goes on
     */
    private function answerTo(string $path, ?array $scopes, string $method = 'POST'): ?array
    {
        $switches = $this->createStub(DocumentToolsConfig::class);
        $switches->method('isEditorAssistantEnabled')->willReturnCallback(fn (?int $userId): bool => self::OWNER === $userId && $this->switchedOn);
        $request = Request::create($path, $method);
        if (null !== $scopes) {
            $request->attributes->set('api_key', (new ApiKey())->setOwnerId(self::OWNER)->setScopes($scopes));
        }
        $event = new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);
        (new EditorKeyGate($switches, $this->session, new NullLogger()))->onKernelRequest($event);
        $response = $event->getResponse();

        return null === $response ? null : ['status' => $response->getStatusCode(), 'body' => (array) json_decode((string) $response->getContent(), true)];
    }
}
