<?php

declare(strict_types=1);

namespace App\Tests\Unit\Security;

use App\Security\ApiKeyScope;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ApiKeyScopeTest extends TestCase
{
    public function testAnEmptyListIsRestrictedAndReachesNothing(): void
    {
        self::assertTrue(ApiKeyScope::isRestricted([]));
        self::assertFalse(ApiKeyScope::allows([], '/v1/chat/completions', 'POST'));
        self::assertFalse(ApiKeyScope::allows([], '/api/v1/admin/users'));
        self::assertTrue(ApiKeyScope::allows([], '/api/v1/auth/me'));
    }

    public function testALegacyKeyKeepsItsOldReachButNoToolGrants(): void
    {
        $legacy = [ApiKeyScope::LEGACY];

        self::assertFalse(ApiKeyScope::isRestricted($legacy));
        self::assertTrue(ApiKeyScope::isLegacy($legacy));
        self::assertTrue(ApiKeyScope::grantsMcpServer($legacy));
        self::assertNull(ApiKeyScope::hubGrant($legacy));
        self::assertFalse(ApiKeyScope::grantsComputeRun($legacy));
        self::assertFalse(ApiKeyScope::isPairedDesktop($legacy));
        self::assertTrue(ApiKeyScope::isSessionOnly('GET', '/api/v1/apikeys'));
        self::assertFalse(ApiKeyScope::isLegacy(['*']));
    }

    public function testWildcardIsNotRestricted(): void
    {
        self::assertFalse(ApiKeyScope::isRestricted(['*']));
        self::assertFalse(ApiKeyScope::isRestricted(['desktop:messages', '*']));
    }

    /**
     * @param list<string> $scopes
     */
    #[DataProvider('webhookLists')]
    public function testWebhookListsAreRestrictedToTheirWebhooks(array $scopes, bool $email, bool $generic): void
    {
        self::assertTrue(ApiKeyScope::isRestricted($scopes));
        self::assertSame($email, ApiKeyScope::allows($scopes, '/api/v1/webhooks/email', 'POST'));
        self::assertSame($generic, ApiKeyScope::allows($scopes, '/api/v1/webhooks/generic', 'POST'));
        self::assertFalse(ApiKeyScope::allows($scopes, '/api/v1/messages/send', 'POST'));
        self::assertFalse(ApiKeyScope::allows($scopes, '/api/v1/admin/users'));
        self::assertFalse(ApiKeyScope::allows($scopes, '/v1/chat/completions', 'POST'));
    }

    /**
     * @return iterable<string, array{0: list<string>, 1: bool, 2: bool}>
     */
    public static function webhookLists(): iterable
    {
        yield 'webhooks:*' => [['webhooks:*'], true, true];
        yield 'webhooks:email' => [['webhooks:email'], true, false];
        yield 'webhooks:whatsapp' => [['webhooks:whatsapp'], false, false];
        yield 'both webhook scopes' => [['webhooks:email', 'webhooks:whatsapp'], true, false];
    }

    public function testTheApiScopeReachesTheModelGatewayOnly(): void
    {
        foreach (ApiKeyScope::API_GATEWAY_PATHS as $path) {
            self::assertTrue(ApiKeyScope::allows(['api'], $path, 'POST'), $path);
        }
        self::assertTrue(ApiKeyScope::allows(['api'], '/v1/models', 'GET'));

        foreach (['/v1/research', '/v1/media/generate', '/v1/audio/speech', '/v1/audio/transcriptions', '/v1/assistants', '/v1/models/catalog', '/api/v1/messages/send', '/api/v1/admin/users', '/api/v1/files', '/mcp'] as $path) {
            self::assertFalse(ApiKeyScope::allows(['api'], $path, 'POST'), $path);
        }
        self::assertFalse(ApiKeyScope::grantsComputeRun(['api']));
        self::assertFalse(ApiKeyScope::grantsMcpServer(['api']));
    }

    public function testNoKeyManagesKeys(): void
    {
        foreach ([['*'], ['api'], ['webhooks:*'], [], ApiKeyScope::pairingScopes(), ApiKeyScope::addinScopes()] as $scopes) {
            foreach (['GET /api/v1/apikeys', 'POST /api/v1/apikeys', 'PATCH /api/v1/apikeys/12', 'DELETE /api/v1/apikeys/12', 'PATCH /api/v1/apikeys/%31%32'] as $call) {
                [$method, $path] = explode(' ', $call);
                self::assertTrue(ApiKeyScope::isSessionOnly($method, $path), $call);
                self::assertFalse(ApiKeyScope::allows($scopes, $path, $method), $call);
            }
        }
        self::assertFalse(ApiKeyScope::isSessionOnly('GET', '/api/v1/apikeysx'));
    }

    public function testDesktopScopesAreRestricted(): void
    {
        self::assertTrue(ApiKeyScope::isRestricted(['desktop:messages']));
        self::assertTrue(ApiKeyScope::isRestricted(ApiKeyScope::pairingScopes()));
    }

    public function testLegacyPlusDesktopIsRestricted(): void
    {
        self::assertTrue(ApiKeyScope::isRestricted(['webhooks:email', 'desktop:messages']));
    }

    public function testBlankStringsAreIgnored(): void
    {
        self::assertTrue(ApiKeyScope::isRestricted(['', '  ']));
        self::assertFalse(ApiKeyScope::isRestricted([' * ']));
    }

    public function testPairingScopesAreExactlyTheFourDesktopScopes(): void
    {
        self::assertSame([
            'desktop:messages',
            'desktop:mcp',
            'desktop:files',
            'desktop:jobs',
        ], ApiKeyScope::pairingScopes());
    }

    public function testComputeRunIsAToolGrantNotAPathScope(): void
    {
        self::assertFalse(ApiKeyScope::grantsComputeRun([]));
        self::assertFalse(ApiKeyScope::grantsComputeRun(['webhooks:*']));
        self::assertFalse(ApiKeyScope::grantsComputeRun(['webhooks:email']));
        self::assertFalse(ApiKeyScope::grantsComputeRun(ApiKeyScope::pairingScopes()));
        self::assertFalse(ApiKeyScope::grantsComputeRun(ApiKeyScope::addinScopes()));
        self::assertTrue(ApiKeyScope::grantsComputeRun(['compute:run']));
        self::assertTrue(ApiKeyScope::grantsComputeRun(['*']));
        self::assertTrue(ApiKeyScope::grantsComputeRun(['desktop:messages', 'compute:run']));
        self::assertSame(
            [ApiKeyScope::API, ApiKeyScope::DESKTOP_MESSAGES],
            ApiKeyScope::requiredScopesForPath('/v1/messages'),
        );
        self::assertFalse(\in_array(ApiKeyScope::COMPUTE_RUN, ApiKeyScope::pairingScopes(), true));
    }

    public function testTheHubIsAnExplicitGrant(): void
    {
        self::assertNull(ApiKeyScope::hubGrant([]));
        self::assertNull(ApiKeyScope::hubGrant(['webhooks:*']));
        self::assertNull(ApiKeyScope::hubGrant(ApiKeyScope::pairingScopes()));
        self::assertSame('read', ApiKeyScope::hubGrant(['hub:read']));
        self::assertSame('write', ApiKeyScope::hubGrant(['hub:write']));
        self::assertSame('write', ApiKeyScope::hubGrant(['hub:read', 'hub:write']));
        self::assertSame('write', ApiKeyScope::hubGrant(['*']));

        self::assertTrue(ApiKeyScope::isHubOnly(['hub:read']));
        self::assertTrue(ApiKeyScope::isHubOnly(['hub:read', 'hub:write']));
        self::assertFalse(ApiKeyScope::isHubOnly(['hub:read', 'desktop:mcp']));
        self::assertFalse(ApiKeyScope::isHubOnly(['*']));
        self::assertFalse(ApiKeyScope::isHubOnly([]));
    }

    public function testOnlyAnMcpGrantOpensSynaplansOwnToolsNextToTheHub(): void
    {
        self::assertFalse(ApiKeyScope::grantsMcpServer([]));
        self::assertTrue(ApiKeyScope::grantsMcpServer(['*']));
        self::assertTrue(ApiKeyScope::grantsMcpServer(['desktop:mcp', 'hub:read']));
        self::assertTrue(ApiKeyScope::grantsMcpServer(['desktop:*']));
        self::assertFalse(ApiKeyScope::grantsMcpServer(['hub:write']));

        foreach ([['hub:read', 'iam:read'], ['hub:write', 'compute:run', 'desktop:messages'], ['hub:read', 'messages:*']] as $scopes) {
            self::assertFalse(ApiKeyScope::grantsMcpServer($scopes), implode(' ', $scopes));
            self::assertTrue(ApiKeyScope::isHubOnly($scopes), 'another scope does not open the MCP server: '.implode(' ', $scopes));
        }
    }

    public function testAHubKeyReachesTheHubAndTheMcpServerButNeverTheSharingChoice(): void
    {
        foreach (['hub:read', 'hub:write'] as $scope) {
            self::assertTrue(ApiKeyScope::allows([$scope], '/api/v1/hub/tools', 'GET'));
            self::assertTrue(ApiKeyScope::allows([$scope], '/api/v1/hub/call', 'POST'));
            self::assertTrue(ApiKeyScope::allows([$scope], '/api/v1/hub/approvals/41', 'GET'));
            self::assertTrue(ApiKeyScope::allows([$scope], '/mcp', 'POST'));
            self::assertFalse(ApiKeyScope::allows([$scope], '/api/v1/hub/sharing', 'GET'));
            self::assertFalse(ApiKeyScope::allows([$scope], '/api/v1/hub/sharing/mcp/95', 'PUT'));
            self::assertFalse(ApiKeyScope::allows([$scope], '/api/v1/chats', 'GET'));
            self::assertFalse(ApiKeyScope::allows([$scope], '/v1/chat/completions', 'POST'));
        }
        self::assertTrue(ApiKeyScope::isSessionOnly('PUT', '/api/v1/hub/sharing/custom/3'));
        self::assertTrue(ApiKeyScope::isSessionOnly('GET', '/api/v1/hub/%73haring'), 'an encoded path is still the sharing choice');
        self::assertFalse(ApiKeyScope::allows(['*'], '/api/v1/hub/sharing', 'GET'), 'not even a full-access key chooses what is shared');
        self::assertFalse(ApiKeyScope::allows(['desktop:mcp'], '/api/v1/hub/tools', 'GET'));
    }

    public function testWildcardAllowsEverything(): void
    {
        self::assertTrue(ApiKeyScope::allows(['*'], '/api/v1/admin/config/values'));
        self::assertTrue(ApiKeyScope::allows(['*'], '/mcp'));
    }

    public function testDesktopMessagesReachesV1ButNotAdminOrMcp(): void
    {
        $scopes = ['desktop:messages'];

        self::assertTrue(ApiKeyScope::allows($scopes, '/v1/models'));
        self::assertTrue(ApiKeyScope::allows($scopes, '/v1/models/catalog'));
        self::assertTrue(ApiKeyScope::allows($scopes, '/v1/assistants'));
        self::assertTrue(ApiKeyScope::allows($scopes, '/v1/assistants/12'));
        self::assertTrue(ApiKeyScope::allows($scopes, '/v1/messages'));
        self::assertFalse(ApiKeyScope::allows($scopes, '/mcp'));
        self::assertFalse(ApiKeyScope::allows($scopes, '/api/v1/admin/config/values'));
    }

    public function testPairingKeyReachesItsFourSurfaces(): void
    {
        $scopes = ApiKeyScope::pairingScopes();

        self::assertTrue(ApiKeyScope::allows($scopes, '/v1/messages'));
        self::assertTrue(ApiKeyScope::allows($scopes, '/v1/models/catalog'));
        self::assertTrue(ApiKeyScope::allows($scopes, '/v1/assistants'));
        self::assertTrue(ApiKeyScope::allows($scopes, '/v1/media/generate'));
        self::assertTrue(ApiKeyScope::allows($scopes, '/v1/research'));
        self::assertTrue(ApiKeyScope::allows($scopes, '/v1/research/rr_0123456789abcdef'));
        self::assertTrue(ApiKeyScope::allows($scopes, '/v1/audio/speech'));
        self::assertTrue(ApiKeyScope::allows($scopes, '/mcp'));
        self::assertTrue(ApiKeyScope::allows($scopes, '/api/v1/desktop/jobs'));
        self::assertTrue(ApiKeyScope::allows($scopes, '/api/v1/files/123/download'));
        self::assertTrue(ApiKeyScope::allows($scopes, '/api/v1/files/upload'));
    }

    public function testPairingKeyCannotReachAdmin(): void
    {
        $scopes = ApiKeyScope::pairingScopes();

        self::assertFalse(ApiKeyScope::allows($scopes, '/api/v1/admin/config/values'));
        self::assertFalse(ApiKeyScope::allows($scopes, '/api/v1/users'));
        self::assertFalse(ApiKeyScope::allows($scopes, '/api/v1/webhooks/email'));
    }

    public function testDesktopUmbrellaCoversEveryDesktopSurface(): void
    {
        $scopes = ['desktop:*'];

        self::assertTrue(ApiKeyScope::allows($scopes, '/v1/messages'));
        self::assertTrue(ApiKeyScope::allows($scopes, '/mcp'));
        self::assertTrue(ApiKeyScope::allows($scopes, '/api/v1/desktop/jobs'));
        self::assertTrue(ApiKeyScope::allows($scopes, '/api/v1/files'));
        self::assertFalse(ApiKeyScope::allows($scopes, '/api/v1/admin/config/values'));
    }

    public function testAudioTranscribeReachesSpeechToTextAndMeetingNotesOnly(): void
    {
        $scopes = [ApiKeyScope::AUDIO_TRANSCRIBE];

        self::assertTrue(ApiKeyScope::isRestricted($scopes));
        self::assertTrue(ApiKeyScope::allows($scopes, '/v1/audio/transcriptions'));
        self::assertTrue(ApiKeyScope::allows($scopes, '/v1/audio/transcriptions/sessions/stt_sess_1/audio'));
        self::assertTrue(ApiKeyScope::allows($scopes, '/api/v1/opendesk/meeting-notes', 'POST'));
        self::assertFalse(ApiKeyScope::allows($scopes, '/api/v1/opendesk/meeting-notes', 'GET'));
        self::assertFalse(ApiKeyScope::allows($scopes, '/api/v1/opendesk/meeting-notes/note_abc', 'GET'));
        self::assertFalse(ApiKeyScope::allows($scopes, '/api/v1/opendesk/meeting-notes/connect', 'GET'));
        self::assertFalse(ApiKeyScope::allows($scopes, '/v1/messages'));
        self::assertFalse(ApiKeyScope::allows($scopes, '/v1/audio/speech'));
        self::assertFalse(ApiKeyScope::allows($scopes, '/api/v1/files'));
    }

    public function testJobsScopeDoesNotReachMessagesOrMcp(): void
    {
        $scopes = ['desktop:jobs'];

        self::assertTrue(ApiKeyScope::allows($scopes, '/api/v1/desktop/jobs'));
        self::assertFalse(ApiKeyScope::allows($scopes, '/v1/messages'));
        self::assertFalse(ApiKeyScope::allows($scopes, '/mcp'));
    }

    // -------------------------------------------------------------------------
    // Outlook add-in (Synamail) keys — minted with addinScopes() since before
    // enforcement existed; the whole surface the add-in uses must stay open.
    // -------------------------------------------------------------------------

    public function testAddinScopesAreExactlyTheFourAreaScopes(): void
    {
        self::assertSame([
            'messages:*',
            'chats:*',
            'files:*',
            'rag:*',
        ], ApiKeyScope::addinScopes());
    }

    public function testAddinScopesAreRestricted(): void
    {
        self::assertTrue(ApiKeyScope::isRestricted(ApiKeyScope::addinScopes()));
    }

    /**
     * Every endpoint the Synamail client calls (see its `synaplan-client.ts`).
     */
    #[DataProvider('addinSurfacePaths')]
    public function testAddinKeyReachesItsFullSurface(string $path): void
    {
        self::assertTrue(ApiKeyScope::allows(ApiKeyScope::addinScopes(), $path));
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function addinSurfacePaths(): iterable
    {
        yield 'who am I' => ['/api/v1/auth/me'];
        yield 'blocking send' => ['/api/v1/messages/send'];
        yield 'SSE stream' => ['/api/v1/messages/stream'];
        yield 'create chat' => ['/api/v1/chats'];
        yield 'chat history' => ['/api/v1/chats/42/messages'];
        yield 'file upload' => ['/api/v1/files/upload'];
        yield 'file groups' => ['/api/v1/files/groups'];
        yield 'rag search' => ['/api/v1/rag/search'];
        yield 'tts' => ['/api/v1/tts/stream'];
        yield 'model defaults' => ['/api/v1/config/models/defaults'];
        yield 'model catalog' => ['/api/v1/config/models'];
        yield 'synamail plugin profiling' => ['/api/v1/user/7/plugins/synamail/profiles/a%40b.c'];
    }

    public function testAddinKeyCannotReachAdminUsersWebhooksOrDesktop(): void
    {
        $scopes = ApiKeyScope::addinScopes();

        self::assertFalse(ApiKeyScope::allows($scopes, '/api/v1/admin/config/values'));
        self::assertFalse(ApiKeyScope::allows($scopes, '/api/v1/users'));
        self::assertFalse(ApiKeyScope::allows($scopes, '/api/v1/webhooks/email'));
        self::assertFalse(ApiKeyScope::allows($scopes, '/api/v1/desktop/jobs'));
        self::assertFalse(ApiKeyScope::allows($scopes, '/v1/messages'));
        self::assertFalse(ApiKeyScope::allows($scopes, '/mcp'));
        // `/api/v1/user/{id}` outside the plugin sub-tree stays closed.
        self::assertFalse(ApiKeyScope::allows($scopes, '/api/v1/user/7'));
        self::assertFalse(ApiKeyScope::allows($scopes, '/api/v1/user/7/settings'));
    }

    public function testDesktopKeyDoesNotGainTheAddinSurface(): void
    {
        $scopes = ApiKeyScope::pairingScopes();

        self::assertFalse(ApiKeyScope::allows($scopes, '/api/v1/messages/send'));
        self::assertFalse(ApiKeyScope::allows($scopes, '/api/v1/chats'));
        self::assertFalse(ApiKeyScope::allows($scopes, '/api/v1/rag/search'));
        self::assertFalse(ApiKeyScope::allows($scopes, '/api/v1/tts/stream'));
        self::assertFalse(ApiKeyScope::allows($scopes, '/api/v1/config/models'));
        self::assertFalse(ApiKeyScope::allows($scopes, '/api/v1/agents'));
        self::assertFalse(ApiKeyScope::allows($scopes, '/api/v1/agents/12'));
        self::assertFalse(ApiKeyScope::allows($scopes, '/api/v1/agents/12/versions'));
    }

    public function testFilesPathAcceptsEitherFilesScope(): void
    {
        self::assertTrue(ApiKeyScope::allows(['desktop:files'], '/api/v1/files/upload'));
        self::assertTrue(ApiKeyScope::allows(['files:*'], '/api/v1/files/upload'));
        self::assertFalse(ApiKeyScope::allows(['messages:*'], '/api/v1/files/upload'));
    }

    public function testAuthMeIsSelfServiceForAnyRestrictedKey(): void
    {
        self::assertTrue(ApiKeyScope::allows(['desktop:jobs'], '/api/v1/auth/me'));
        self::assertTrue(ApiKeyScope::allows(['rag:*'], '/api/v1/auth/me'));
        // …but not the rest of the auth surface.
        self::assertFalse(ApiKeyScope::allows(['rag:*'], '/api/v1/auth/logout'));
    }

    public function testHealthIsSelfServiceForAnyRestrictedKey(): void
    {
        self::assertTrue(ApiKeyScope::allows(['desktop:jobs'], '/api/health'));
        self::assertTrue(ApiKeyScope::allows(['chat', 'files', 'rag'], '/api/health'));
        self::assertTrue(ApiKeyScope::allows(['messages:*'], '/api/health'));
        // Sibling paths stay closed.
        self::assertFalse(ApiKeyScope::allows(['rag:*'], '/api/healthz'));
        self::assertFalse(ApiKeyScope::allows(['rag:*'], '/api/v1/health'));
    }

    public function testPrefixMatchingDoesNotBleedIntoSiblingPaths(): void
    {
        $scopes = ApiKeyScope::addinScopes();

        self::assertFalse(ApiKeyScope::allows($scopes, '/api/v1/messagesX'));
        self::assertFalse(ApiKeyScope::allows($scopes, '/api/v1/chatsX'));
        self::assertFalse(ApiKeyScope::allows($scopes, '/api/v1/filesX'));
    }

    public function testIamReadReachesGroupsButNotAdminGroups(): void
    {
        $scopes = [ApiKeyScope::IAM_READ];

        self::assertTrue(ApiKeyScope::isRestricted($scopes));
        self::assertTrue(ApiKeyScope::allows($scopes, '/api/v1/groups/mine'));
        self::assertTrue(ApiKeyScope::allows($scopes, '/api/v1/groups'));
        self::assertFalse(ApiKeyScope::allows($scopes, '/api/v1/admin/groups'));
        self::assertFalse(ApiKeyScope::allows($scopes, '/api/v1/admin/groups/1/members'));
        self::assertTrue(ApiKeyScope::allows($scopes, '/api/v1/me/shared'));
        self::assertTrue(ApiKeyScope::allows($scopes, '/api/v1/iam/subjects'));
        self::assertFalse(ApiKeyScope::allows($scopes, '/api/v1/shares'));
    }

    public function testIamManageImpliesIamReadAndReachesAdminGroups(): void
    {
        $scopes = [ApiKeyScope::IAM_MANAGE];

        self::assertTrue(ApiKeyScope::isRestricted($scopes));
        self::assertTrue(ApiKeyScope::allows($scopes, '/api/v1/admin/groups'));
        self::assertTrue(ApiKeyScope::allows($scopes, '/api/v1/admin/groups/1/members/4'));
        self::assertTrue(ApiKeyScope::allows($scopes, '/api/v1/groups/mine'));
        self::assertTrue(ApiKeyScope::allows($scopes, '/api/v1/shares'));
        self::assertFalse(ApiKeyScope::allows($scopes, '/api/v1/admin/users'));
    }

    public function testAgentsScopeReachesAgentsOnly(): void
    {
        $scopes = [ApiKeyScope::AGENTS_ALL];

        self::assertTrue(ApiKeyScope::isRestricted($scopes));
        self::assertTrue(ApiKeyScope::allows($scopes, '/api/v1/agents'));
        self::assertTrue(ApiKeyScope::allows($scopes, '/api/v1/agents/12'));
        self::assertFalse(ApiKeyScope::allows($scopes, '/api/v1/prompts'));
        self::assertFalse(ApiKeyScope::allows($scopes, '/api/v1/admin/users'));
    }

    public function testPlatformLinkScopesEqualProvisionedScopes(): void
    {
        self::assertSame(
            ApiKeyScope::provisionedPlatformScopes(),
            ApiKeyScope::platformLinkScopes(),
        );
        self::assertSame(['chat', 'files', 'rag', 'cloud:watch'], ApiKeyScope::platformLinkScopes());
        self::assertSame(['chat', 'files', 'rag', 'cloud:watch', 'memories'], ApiKeyScope::platformLinkScopes(true));
        self::assertTrue(ApiKeyScope::allows(ApiKeyScope::platformLinkScopes(), '/api/v1/cloud/watches', 'GET'));
        self::assertTrue(ApiKeyScope::allows(ApiKeyScope::platformLinkScopes(), '/api/v1/cloud/watches', 'POST'));
    }

    /**
     * @param list<string> $scopes
     */
    #[DataProvider('platformLinkProductPaths')]
    public function testPlatformLinkKeyReachesEachGrantedSurface(array $scopes, string $path): void
    {
        self::assertTrue(ApiKeyScope::allows($scopes, $path));
    }

    /**
     * @return iterable<string, array{0: list<string>, 1: string}>
     */
    public static function platformLinkProductPaths(): iterable
    {
        $scopes = ApiKeyScope::platformLinkScopes();
        yield 'files list' => [$scopes, '/api/v1/files'];
        yield 'file upload' => [$scopes, '/api/v1/files/upload'];
        yield 'chats' => [$scopes, '/api/v1/chats'];
        yield 'chat history' => [$scopes, '/api/v1/chats/42/messages'];
        yield 'messages send' => [$scopes, '/api/v1/messages/send'];
        yield 'tts' => [$scopes, '/api/v1/tts/stream'];
        yield 'model catalog' => [$scopes, '/api/v1/config/models'];
        yield 'rag search' => [$scopes, '/api/v1/rag/search'];
    }

    public function testPlatformLinkKeyCannotReachAdmin(): void
    {
        $scopes = ApiKeyScope::platformLinkScopes();

        self::assertFalse(ApiKeyScope::allows($scopes, '/api/v1/admin/users'));
        self::assertFalse(ApiKeyScope::allows($scopes, '/api/v1/admin/groups'));
        self::assertFalse(ApiKeyScope::allows($scopes, '/api/v1/admin/config/values'));
        self::assertFalse(ApiKeyScope::allows($scopes, '/api/v1/user/memories'));
        self::assertFalse(ApiKeyScope::allows($scopes, '/api/v1/agents'));
        self::assertFalse(ApiKeyScope::allows($scopes, '/mcp'));
        self::assertFalse(ApiKeyScope::allows($scopes, '/v1/messages'));
    }

    public function testPlatformLinkMemoriesScopeReachesUserMemoriesOnly(): void
    {
        $withMemories = ApiKeyScope::platformLinkScopes(true);

        self::assertTrue(ApiKeyScope::allows($withMemories, '/api/v1/user/memories'));
        self::assertFalse(ApiKeyScope::allows($withMemories, '/api/v1/user/7'));
        self::assertFalse(ApiKeyScope::allows(['memories'], '/api/v1/files'));
        self::assertFalse(ApiKeyScope::allows(['files'], '/api/v1/chats'));
        self::assertFalse(ApiKeyScope::allows(['chat'], '/api/v1/files'));
        self::assertFalse(ApiKeyScope::allows(['rag'], '/api/v1/chats'));
    }

    /**
     * @param list<string> $scopes
     */
    #[DataProvider('cloudAppRoutes')]
    public function testCloudAppRouteIsReachableWithEachOfItsScopes(string $method, string $path, array $scopes): void
    {
        foreach ($scopes as $scope) {
            self::assertTrue(ApiKeyScope::allows([$scope], $path, $method), sprintf('%s %s with %s', $method, $path, $scope));
        }
    }

    /**
     * @param list<string> $scopes
     */
    #[DataProvider('cloudAppRoutes')]
    public function testCloudAppRouteIsClosedToTheOtherPlatformScopes(string $method, string $path, array $scopes): void
    {
        $others = array_values(array_diff(ApiKeyScope::platformLinkScopes(true), $scopes));

        self::assertFalse(ApiKeyScope::allows($others, $path, $method));
    }

    #[DataProvider('cloudAppAnyKeyRoutes')]
    public function testCloudAppAnyKeyRouteIsOpenToAProvisionedKey(string $method, string $path): void
    {
        self::assertTrue(ApiKeyScope::allows(ApiKeyScope::provisionedPlatformScopes(), $path, $method));
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: list<string>}>
     */
    public static function cloudAppRoutes(): iterable
    {
        foreach (self::cloudAppsContract()['paths'] as $route) {
            $path = strtr($route['path'], ['{id}' => '42', '{path}' => '7/report.png']);
            yield $route['method'].' '.$route['path'] => [$route['method'], $path, $route['scopes']];
        }
    }

    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function cloudAppAnyKeyRoutes(): iterable
    {
        foreach (self::cloudAppsContract()['anyKey'] as $route) {
            yield $route['method'].' '.$route['path'] => [$route['method'], $route['path']];
        }
    }

    public function testPlatformRoutesMatchExactMethodAndPath(): void
    {
        $scopes = ApiKeyScope::platformLinkScopes(true);

        self::assertFalse(ApiKeyScope::allows($scopes, '/api/v1/summary/generate', 'GET'));
        self::assertFalse(ApiKeyScope::allows($scopes, '/api/v1/summary/generate'));
        self::assertFalse(ApiKeyScope::allows($scopes, '/api/v1/media/generate-from-images', 'POST'));
        self::assertFalse(ApiKeyScope::allows($scopes, '/api/v1/media/video/start', 'POST'));
        self::assertTrue(ApiKeyScope::allows(['chat'], '/api/v1/media/video/jobs/'.str_repeat('ab', 16), 'GET'));
        self::assertFalse(ApiKeyScope::allows(['chat'], '/api/v1/media/video/jobs/'.str_repeat('ab', 16), 'POST'));
        self::assertFalse(ApiKeyScope::allows($scopes, '/v1/messages', 'POST'));
        self::assertFalse(ApiKeyScope::allows($scopes, '/v1/models', 'GET'));
        self::assertFalse(ApiKeyScope::allows($scopes, '/v1/embeddings', 'POST'));
        self::assertFalse(ApiKeyScope::allows($scopes, '/v1/images/generations', 'POST'));
        self::assertFalse(ApiKeyScope::allows($scopes, '/api/v1/admin/users', 'GET'));
    }

    public function testNoKeyReadsOrChangesTheReloadSettings(): void
    {
        // Switching the automatic reload on is a consent to charges. A key
        // must not give one that outlives it.
        foreach (['GET', 'PUT'] as $method) {
            self::assertTrue(ApiKeyScope::isSessionOnly($method, '/api/v1/subscription/reload'));
            self::assertFalse(ApiKeyScope::allows([ApiKeyScope::WILDCARD], '/api/v1/subscription/reload', $method), 'not even a full-access key');
            self::assertFalse(ApiKeyScope::allows([ApiKeyScope::LEGACY], '/api/v1/subscription/reload', $method));
        }
        self::assertTrue(ApiKeyScope::isSessionOnly('PUT', '/api/v1/subscription/%72eload'), 'an encoded path is still the reload settings');
        self::assertFalse(ApiKeyScope::isSessionOnly('GET', '/api/v1/subscription/budget'), 'the rest of the subscription API is as it was');
        self::assertFalse(ApiKeyScope::isSessionOnly('GET', '/api/v1/subscription/reloads'));
    }

    public function testCloudWatchScopeIsExactAndFromMessageIsSessionOnly(): void
    {
        self::assertFalse(ApiKeyScope::allows(['files'], '/api/v1/cloud/watches', 'GET'));
        self::assertFalse(ApiKeyScope::allows(['files'], '/api/v1/cloud/watches', 'POST'));
        self::assertFalse(ApiKeyScope::allows(['files'], '/api/v1/cloud/trials', 'POST'));
        self::assertTrue(ApiKeyScope::allows(['cloud:watch'], '/api/v1/cloud/watches', 'GET'));
        self::assertTrue(ApiKeyScope::allows(['cloud:watch'], '/api/v1/cloud/watches/4/files', 'POST'));
        self::assertTrue(ApiKeyScope::allows(['cloud:watch'], '/api/v1/cloud/trials', 'POST'));
        self::assertFalse(ApiKeyScope::allows(['cloud:watch'], '/api/v1/cloud/trials', 'GET'));
        self::assertFalse(ApiKeyScope::allows(['cloud:watch'], '/api/v1/cloud/status', 'POST'));
        self::assertTrue(ApiKeyScope::allows(['files'], '/api/v1/cloud/status', 'POST'));
        self::assertFalse(ApiKeyScope::allows(['files'], '/api/v1/cloud/status', 'GET'));
        self::assertTrue(ApiKeyScope::allows(['files'], '/api/v1/cloud/files/9', 'GET'));
        self::assertFalse(ApiKeyScope::allows(['files'], '/api/v1/cloud/files/9', 'POST'));
        self::assertFalse(ApiKeyScope::allows(['chat'], '/api/v1/cloud/status', 'POST'));

        $fromMessage = '/api/v1/cloud/watches/from-message/12';
        foreach ([[], ['*'], ['files'], ['cloud:watch'], ['chat'], ['rag'], ApiKeyScope::platformLinkScopes(true)] as $scopes) {
            self::assertFalse(ApiKeyScope::allows($scopes, $fromMessage, 'POST'));
            self::assertTrue(ApiKeyScope::isSessionOnly('POST', $fromMessage));
        }
        self::assertFalse(ApiKeyScope::isSessionOnly('POST', '/api/v1/cloud/watches/12'));
        $encoded = '/api/v1/cloud/watches/%66rom-message/12';
        self::assertTrue(ApiKeyScope::isSessionOnly('POST', $encoded));
        self::assertFalse(ApiKeyScope::allows(['*'], $encoded, 'POST'));
        self::assertFalse(ApiKeyScope::allows(['cloud:watch'], $encoded, 'POST'));
        self::assertFalse(ApiKeyScope::allows([], '/api/v1/cloud/watches/%2566rom-message/12', 'POST'));
    }

    public function testPlatformRoutesKeepTheGatewayScopes(): void
    {
        self::assertTrue(ApiKeyScope::allows(['desktop:messages'], '/v1/chat/completions', 'POST'));
        self::assertTrue(ApiKeyScope::allows(['freeapi'], '/v1/chat/completions', 'POST'));
        self::assertSame(['api', 'freeapi', 'desktop:messages', 'chat', 'models', 'office:assistant'], ApiKeyScope::requiredScopesForPath('/v1/chat/completions', 'POST'));
        self::assertSame(['api', 'freeapi', 'desktop:messages', 'models', 'office:assistant'], ApiKeyScope::requiredScopesForPath('/v1/chat/completions', 'GET'));
        self::assertSame(['chat', 'memories'], ApiKeyScope::requiredScopesForPath('/api/v1/config/memory-service/check', 'GET'));
    }

    /**
     * @return array{paths: list<array{method: string, path: string, scopes: list<string>}>, anyKey: list<array{method: string, path: string}>}
     */
    private static function cloudAppsContract(): array
    {
        $json = file_get_contents(__DIR__.'/../../Fixtures/cloud-apps-contract/paths.json');
        if (false === $json) {
            throw new \RuntimeException('Fixtures/cloud-apps-contract/paths.json is missing.');
        }

        /** @var array{paths: list<array{method: string, path: string, scopes: list<string>}>, anyKey: list<array{method: string, path: string}>} $contract */
        $contract = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

        return $contract;
    }

    public function testGrandfatherUnchanged(): void
    {
        self::assertSame([
            'messages:*',
            'chats:*',
            'files:*',
            'rag:*',
        ], ApiKeyScope::addinScopes());
        self::assertSame([
            'desktop:messages',
            'desktop:mcp',
            'desktop:files',
            'desktop:jobs',
        ], ApiKeyScope::pairingScopes());
        self::assertFalse(ApiKeyScope::allows(ApiKeyScope::platformLinkScopes(), '/api/v1/admin/users'));
        self::assertTrue(ApiKeyScope::allows(ApiKeyScope::platformLinkScopes(), '/api/v1/auth/me'));
    }

    // -------------------------------------------------------------------------
    // Synaplan Demo keys (`freeapi`) — minted by the private server plugin.
    // -------------------------------------------------------------------------

    public function testFreeApiKeyIsRestrictedAndExact(): void
    {
        self::assertTrue(ApiKeyScope::isRestricted(['freeapi']));
        self::assertTrue(ApiKeyScope::isFreeApiKey(['freeapi']));
        self::assertTrue(ApiKeyScope::isFreeApiKey([' freeapi ', 'freeapi']));
        self::assertFalse(ApiKeyScope::isFreeApiKey([]));
        self::assertFalse(ApiKeyScope::isFreeApiKey(['freeapi', 'desktop:messages']));
        self::assertFalse(ApiKeyScope::isFreeApiKey(['*']));
    }

    public function testCarriesFreeApiCoversMixedListsButNotFullAccess(): void
    {
        self::assertTrue(ApiKeyScope::carriesFreeApi(['freeapi']));
        self::assertTrue(ApiKeyScope::carriesFreeApi(['freeapi', 'chat']));
        self::assertFalse(ApiKeyScope::carriesFreeApi(['freeapi', '*']));
        self::assertFalse(ApiKeyScope::carriesFreeApi(['desktop:messages']));
        self::assertFalse(ApiKeyScope::carriesFreeApi([]));
    }

    #[DataProvider('freeApiAllowedPaths')]
    public function testFreeApiKeyReachesTheGatewayAndItsOwnRoutes(string $path): void
    {
        self::assertTrue(ApiKeyScope::allows(['freeapi'], $path));
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function freeApiAllowedPaths(): iterable
    {
        yield 'chat' => ['/v1/chat/completions'];
        yield 'embeddings' => ['/v1/embeddings'];
        yield 'images' => ['/v1/images/generations'];
        yield 'models' => ['/v1/models'];
        yield 'issuance' => ['/v1/free/keys'];
        yield 'status' => ['/v1/free/status'];
        yield 'self revoke' => ['/v1/free/keys/self'];
    }

    #[DataProvider('freeApiDeniedPaths')]
    public function testFreeApiKeyIsDeniedEverywhereElse(string $path): void
    {
        self::assertFalse(ApiKeyScope::allows(['freeapi'], $path));
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function freeApiDeniedPaths(): iterable
    {
        yield 'anthropic messages' => ['/v1/messages'];
        yield 'count tokens' => ['/v1/messages/count_tokens'];
        yield 'media' => ['/v1/media/generate'];
        yield 'speech' => ['/v1/audio/speech'];
        yield 'transcriptions' => ['/v1/audio/transcriptions'];
        yield 'assistants' => ['/v1/assistants'];
        yield 'model catalog' => ['/v1/models/catalog'];
        yield 'mcp' => ['/mcp'];
        yield 'api messages' => ['/api/v1/messages'];
        yield 'files' => ['/api/v1/files'];
        yield 'admin' => ['/api/v1/admin/config/values'];
        yield 'plugins' => ['/api/v1/user/1/plugins/synafreeapi_server/overview'];
        yield 'who am i' => ['/api/v1/auth/me'];
        yield 'free prefix lookalike' => ['/v1/freebies'];
    }

    public function testDesktopKeyKeepsTheGatewayButNotTheDemoRoutes(): void
    {
        $scopes = ['desktop:messages'];

        self::assertTrue(ApiKeyScope::allows($scopes, '/v1/chat/completions'));
        self::assertTrue(ApiKeyScope::allows($scopes, '/v1/embeddings'));
        self::assertTrue(ApiKeyScope::allows($scopes, '/v1/images/generations'));
        self::assertTrue(ApiKeyScope::allows($scopes, '/v1/models'));
        self::assertFalse(ApiKeyScope::allows($scopes, '/v1/free/keys'));
        self::assertFalse(ApiKeyScope::allows($scopes, '/v1/free/status'));
        self::assertFalse(ApiKeyScope::allows(ApiKeyScope::pairingScopes(), '/v1/free/keys/self'));
    }

    public function testOtherScopesStillReachWhoAmI(): void
    {
        self::assertTrue(ApiKeyScope::allows(['desktop:messages'], '/api/v1/auth/me'));
        self::assertTrue(ApiKeyScope::allows(['audio:transcribe'], '/api/health'));
    }

    public function testSelfRevokeMatchesOnlyOwnKeyViaDelete(): void
    {
        self::assertTrue(ApiKeyScope::isSelfRevoke('DELETE', '/api/v1/apikeys/12', 12));
        self::assertTrue(ApiKeyScope::isSelfRevoke('delete', '/api/v1/apikeys/12', 12));

        self::assertFalse(ApiKeyScope::isSelfRevoke('DELETE', '/api/v1/apikeys/13', 12));
        self::assertFalse(ApiKeyScope::isSelfRevoke('GET', '/api/v1/apikeys/12', 12));
        self::assertFalse(ApiKeyScope::isSelfRevoke('PATCH', '/api/v1/apikeys/12', 12));
        self::assertFalse(ApiKeyScope::isSelfRevoke('DELETE', '/api/v1/apikeys/12/extra', 12));
    }

    public function testTheConfiguredCloudReportUsesTheFilesScope(): void
    {
        self::assertSame(['files'], ApiKeyScope::requiredScopesForPath('/api/v1/platform-links/oidc-cloud', 'PUT'));
        self::assertSame([], ApiKeyScope::requiredScopesForPath('/api/v1/platform-links/oidc-cloud', 'GET'));
        self::assertTrue(ApiKeyScope::allows(['files'], '/api/v1/platform-links/oidc-cloud', 'PUT'));
    }
}
