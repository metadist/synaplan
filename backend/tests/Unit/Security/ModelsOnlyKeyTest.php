<?php

declare(strict_types=1);

namespace App\Tests\Unit\Security;

use App\Entity\ApiKey;
use App\Security\ApiKeyScope;
use App\Security\ApiKeyScopeVocabulary;
use App\Security\ModelsOnlyKey;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class ModelsOnlyKeyTest extends TestCase
{
    public function testItReachesTheChatModelsAndNoOtherRoute(): void
    {
        $scopes = [ApiKeyScope::MODELS];

        self::assertTrue(ApiKeyScopeVocabulary::isKnown(ApiKeyScope::MODELS));
        self::assertTrue(ApiKeyScope::isRestricted($scopes));
        self::assertTrue(ApiKeyScope::allows($scopes, '/v1/chat/completions', 'POST'));
        self::assertTrue(ApiKeyScope::allows($scopes, '/v1/models', 'GET'));
        self::assertTrue(ApiKeyScope::allows($scopes, '/v1/coding/config', 'GET'));
        foreach (['/v1/messages', '/v1/messages/count_tokens', '/v1/embeddings', '/v1/images/generations', '/v1/audio/transcriptions', '/v1/chat/completions/other', '/v1/free/keys', '/mcp', '/api/v1/hub', '/api/v1/files', '/api/v1/chats', '/api/v1/apikeys', '/api/v1/coding-client/login', '/api/v1/admin/users', '/api/v1/auth/me'] as $path) {
            self::assertFalse(ApiKeyScope::allows($scopes, $path, 'POST'), $path);
            self::assertFalse(ApiKeyScope::allows($scopes, $path, 'GET'), $path);
        }
        self::assertFalse(ApiKeyScope::allows([' models ', 'models'], '/api/v1/auth/me', 'GET'));
        self::assertTrue(ApiKeyScope::allows(['models', 'files'], '/api/v1/auth/me', 'GET'), 'another scope brings its own rights');
        self::assertTrue(ApiKeyScope::allows($scopes, '/api/health', 'GET'), 'open without a key too');
        self::assertFalse(ApiKeyScope::grantsComputeRun($scopes));
        self::assertFalse(ApiKeyScope::grantsMcpServer($scopes));
    }

    public function testTheKeyOfTheEditorReachesChatAndPicturesAndNoOtherRoute(): void
    {
        $scopes = [ApiKeyScope::OFFICE_ASSISTANT];

        self::assertTrue(ApiKeyScope::isRestricted($scopes));
        self::assertTrue(ApiKeyScope::allows($scopes, '/v1/chat/completions', 'POST'));
        self::assertTrue(ApiKeyScope::allows($scopes, '/v1/images/generations', 'POST'));
        self::assertTrue(ApiKeyScope::allows($scopes, '/v1/models', 'GET'));
        foreach (['/v1/messages', '/v1/embeddings', '/v1/coding/config', '/v1/audio/transcriptions', '/mcp', '/api/v1/hub', '/api/v1/files', '/api/v1/files/9/edit-session', '/api/v1/chats', '/api/v1/apikeys', '/api/v1/auth/me'] as $path) {
            self::assertFalse(ApiKeyScope::allows($scopes, $path, 'POST'), $path);
            self::assertFalse(ApiKeyScope::allows($scopes, $path, 'GET'), $path);
        }
    }

    /** The administrator can keep Claude from coding clients. The editor runs on the default model of the person, like a chat. */
    public function testTheKeyOfTheEditorIsNotOneOfACodingClient(): void
    {
        $with = static fn (string ...$scopes): Request => new Request(attributes: ['api_key' => (new ApiKey())->setScopes(array_values($scopes))]);

        self::assertSame([true, false, true], [ModelsOnlyKey::sent($with('office:assistant')), ModelsOnlyKey::sentByCodingClient($with('office:assistant')), ModelsOnlyKey::sentByEditor($with('office:assistant'))]);
        self::assertSame([true, true, false], [ModelsOnlyKey::sent($with('models')), ModelsOnlyKey::sentByCodingClient($with('models')), ModelsOnlyKey::sentByEditor($with('models'))]);
        self::assertSame([true, true, false], [ModelsOnlyKey::sent($with('office:assistant', 'models')), ModelsOnlyKey::sentByCodingClient($with('office:assistant', 'models')), ModelsOnlyKey::sentByEditor($with('office:assistant', 'models'))]);
        self::assertSame([false, false, false], [ModelsOnlyKey::sent($with('api')), ModelsOnlyKey::sentByCodingClient($with('api')), ModelsOnlyKey::sentByEditor($with('api'))]);
    }

    /** Each scope alone hides the owner, so both together do as well. */
    public function testBothModelScopesTogetherStillHideTheOwner(): void
    {
        $both = [ApiKeyScope::MODELS, ApiKeyScope::OFFICE_ASSISTANT];

        self::assertTrue(ModelsOnlyKey::isOne($both));
        self::assertFalse(ApiKeyScope::allows($both, '/api/v1/auth/me', 'GET'));
        self::assertFalse(ApiKeyScope::allows([' office:assistant ', 'models', 'models'], '/api/v1/auth/me', 'GET'));
        self::assertTrue(ApiKeyScope::allows($both, '/api/health', 'GET'));
        self::assertTrue(ApiKeyScope::allows([...$both, 'files'], '/api/v1/auth/me', 'GET'), 'another scope brings its own rights');
        self::assertTrue(ApiKeyScope::allows([], '/api/v1/auth/me', 'GET'), 'a key from before the scopes is not one of these');
    }

    /** The editor's scope is what the switch of the assistant and the open document stand in front of. */
    public function testARequestIsTheEditorsWhenOnlyItsScopeReachesThePath(): void
    {
        $asks = static fn (string $path, string ...$scopes): Request => Request::create($path, 'POST')->duplicate(attributes: ['api_key' => (new ApiKey())->setScopes(array_values($scopes))]);

        self::assertTrue(ModelsOnlyKey::reachedAsEditor($asks('/v1/chat/completions', 'office:assistant')));
        self::assertTrue(ModelsOnlyKey::reachedAsEditor($asks('/v1/images/generations', 'office:assistant')));
        self::assertTrue(ModelsOnlyKey::reachedAsEditor($asks('/v1/chat/completions', 'office:assistant', 'files')));
        self::assertTrue(ModelsOnlyKey::reachedAsEditor($asks('/v1/images/generations', 'office:assistant', 'models')), 'the coding scope draws no pictures');
        self::assertFalse(ModelsOnlyKey::reachedAsEditor($asks('/v1/chat/completions', 'office:assistant', 'models')));
        self::assertFalse(ModelsOnlyKey::reachedAsEditor($asks('/v1/chat/completions', 'office:assistant', '*')));
        self::assertFalse(ModelsOnlyKey::reachedAsEditor($asks('/v1/chat/completions', 'models')));
        self::assertFalse(ModelsOnlyKey::reachedAsEditor(Request::create('/v1/chat/completions', 'POST')), 'a browser session is no key');
    }

    /** @param list<string> $scopes */
    #[DataProvider('lists')]
    public function testAnotherScopeThatOpensChatLiftsTheLimit(array $scopes, bool $expected): void
    {
        self::assertSame($expected, ModelsOnlyKey::isOne($scopes));
    }

    /** @return iterable<string, array{list<string>, bool}> */
    public static function lists(): iterable
    {
        yield 'models' => [['models'], true];
        yield 'written with spaces' => [[' models '], true];
        yield 'models and a scope for something else' => [['models', 'iam:read'], true];
        yield 'models and the gateway' => [['models', 'api'], false];
        yield 'models and full access' => [['models', '*'], false];
        yield 'models on a key from before' => [['models', 'legacy'], false];
        yield 'models and a paired computer' => [['models', 'desktop:messages'], false];
        yield 'the editor' => [['office:assistant'], true];
        yield 'the editor and the models' => [['office:assistant', 'models'], true];
        yield 'the editor and the gateway' => [['office:assistant', 'api'], false];
        yield 'the gateway' => [['api'], false];
        yield 'nothing' => [[], false];
    }

    public function testABrowserSessionIsNoKey(): void
    {
        self::assertFalse(ModelsOnlyKey::sent(new Request()));
        self::assertTrue(ModelsOnlyKey::sent(new Request(attributes: ['api_key' => (new ApiKey())->setScopes(['models'])])));
        self::assertFalse(ModelsOnlyKey::sent(new Request(attributes: ['api_key' => (new ApiKey())->setScopes(['api'])])));
    }
}
