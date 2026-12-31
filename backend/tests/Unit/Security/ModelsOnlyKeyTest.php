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
