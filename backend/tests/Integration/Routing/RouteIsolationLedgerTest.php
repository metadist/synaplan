<?php

declare(strict_types=1);

namespace App\Tests\Integration\Routing;

use App\Tests\Controller\AdminRoutesRequireAdminTest;
use App\Tests\Controller\ChatPassageAccessTest;
use App\Tests\Controller\ChatRunAccessTest;
use App\Tests\Controller\CrossAccountAccessTest;
use App\Tests\Controller\GuestRunAccessTest;
use App\Tests\Controller\IncognitoAccessTest;
use App\Tests\Controller\InternalVoiceCallbackSignatureTest;
use App\Tests\Controller\OwnedRecordsAccessTest;
use App\Tests\Controller\ProjectAccessMatrixTest;
use App\Tests\Controller\SharedChatLiveTest;
use App\Tests\Controller\SharedChatWritingTest;
use App\Tests\Controller\WidgetOwnerAccessTest;
use App\Tests\Controller\WidgetTestSessionControllerTest;
use App\Tests\Integration\Controller\Research\ResearchRunAccessTest;
use App\Tests\Support\RouteAccessProbe;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Routing\RouteCollection;

/**
 * A path variable names a record, and a record belongs to someone. Every
 * route with one is called as a second account by a RouteAccessProbe, exempt
 * for a stated reason, or still listed in routeIsolationPendingBaseline.json.
 * The pending list only shrinks: a new route ships with a probe row or an
 * exemption, and a probed route leaves the list.
 *
 * Pending does not mean unguarded. It means no test calls the route as
 * someone else yet, so nothing stops a later change from dropping the check.
 */
final class RouteIsolationLedgerTest extends KernelTestCase
{
    private const PENDING = __DIR__.'/routeIsolationPendingBaseline.json';

    /** How many routes the pending list may hold. Lower it when the list shrinks; never raise it. */
    private const PENDING_CEILING = 176;

    /** @var list<class-string<RouteAccessProbe>> */
    private const PROBES = [
        AdminRoutesRequireAdminTest::class,
        ChatPassageAccessTest::class,
        ChatRunAccessTest::class,
        CrossAccountAccessTest::class,
        GuestRunAccessTest::class,
        IncognitoAccessTest::class,
        InternalVoiceCallbackSignatureTest::class,
        OwnedRecordsAccessTest::class,
        ProjectAccessMatrixTest::class,
        ResearchRunAccessTest::class,
        SharedChatLiveTest::class,
        SharedChatWritingTest::class,
        WidgetOwnerAccessTest::class,
        WidgetTestSessionControllerTest::class,
    ];

    /** Route name => why no account owns what its path variable names. */
    private const EXEMPT = [
        'api_doc' => 'API Platform documentation; the variable is the output format.',
        'api_entrypoint' => 'API Platform entry point; the variables are the index name and format.',
        'api_jsonld_context' => 'API Platform JSON-LD context of a resource class, the same for everyone.',
        'api_genid' => 'API Platform placeholder that always answers 404.',
        'api_validation_errors' => 'API Platform placeholder that always answers 404.',
        'shared_chat_page' => 'Public by design: whoever holds the share token reads the shared chat.',
        'api_public_file' => 'Public by design: whoever holds the 64-character link token downloads that one file (FilePublicLinks).',
        'shared_chat_page_lang' => 'Public by design: whoever holds the share token reads the shared chat.',
        'api_chats_shared' => 'Public by design: whoever holds the share token reads the shared chat.',
        'api_chats_shared_report' => 'Public by design: whoever holds the share token may report the shared chat; it reads only that public chat.',
        'api_widget_export_formats' => 'Answers the fixed list of export formats and never reads the widget.',
        'api_widget_sessions_typing' => 'Retired no-op kept for old dashboard bundles; reads and writes nothing.',
        'api_agent_templates_diff' => "The id names a catalog template, the same for everyone; the action finds only the caller's own install.",
        'api_agent_templates_install' => "The id names a catalog template, the same for everyone; the action finds only the caller's own install.",
        'api_agent_templates_update' => "The id names a catalog template, the same for everyone; the action finds only the caller's own install.",
        'api_agent_templates_withdraw_review' => "The id names a catalog template, the same for everyone; the action finds only the caller's own install.",
        'api_prompts_link_file' => 'The topic only names a folder; the action links only a file the caller owns.',
        'coding_login_open' => 'Public by design: the code is made up by the program that signs in and names no record; the route only redirects to the consent page.',
        'coding_login_wait' => 'Public by design: whoever holds the 12-character code of one login attempt collects the key a signed-in person allowed for it, once (CodingLoginTest, CodingClientLoginTest).',
        'auth_partner_login' => "The slug names a sign-in partner of the install, the same for everyone; the route starts a sign-in and reads no one's record.",
        'auth_partner_callback' => "The slug names a sign-in partner of the install, the same for everyone; the route signs a person in and reads no one's record.",
    ];

    public function testEveryRouteWithAPathVariableIsProbedExemptOrPending(): void
    {
        $covered = array_merge($this->probed(), array_keys(self::EXEMPT), $this->pending());

        $unclassified = array_values(array_diff($this->routesWithPathVariables(), $covered));

        self::assertSame([], $unclassified, 'Routes with a path variable that no test calls as another account. Add a row to one of the RouteAccessProbe tests ('.self::probeNames().'; the owner succeeds, a stranger is refused), or an exemption with its reason in RouteIsolationLedgerTest::EXEMPT:'."\n  ".implode("\n  ", $unclassified));
    }

    public function testThePendingListOnlyShrinks(): void
    {
        $pending = $this->pending();
        $stale = array_values(array_diff($pending, $this->routesWithPathVariables()));
        $settled = array_values(array_intersect($pending, array_merge($this->probed(), array_keys(self::EXEMPT))));

        self::assertSame([], $stale, "These routes no longer exist or lost their path variable. Delete them from routeIsolationPendingBaseline.json:\n  ".implode("\n  ", $stale));
        self::assertSame([], $settled, "These routes are probed or exempt now. Delete them from routeIsolationPendingBaseline.json:\n  ".implode("\n  ", $settled));
        self::assertSame(array_values(array_unique($pending)), $pending, 'routeIsolationPendingBaseline.json lists a route twice.');
        self::assertLessThanOrEqual(self::PENDING_CEILING, \count($pending), 'routeIsolationPendingBaseline.json only shrinks. Probe the new route in one of the RouteAccessProbe tests ('.self::probeNames().') or exempt it with a reason in RouteIsolationLedgerTest::EXEMPT.');
        self::assertSame(self::PENDING_CEILING, \count($pending), 'The pending list shrank. Lower RouteIsolationLedgerTest::PENDING_CEILING to '.\count($pending).'.');
    }

    public function testEveryProbeAndExemptionNamesARealRoute(): void
    {
        $names = array_keys($this->routes()->all());

        self::assertSame([], array_values(array_diff($this->probed(), $names)), 'A RouteAccessProbe names a route that does not exist.');
        self::assertSame([], array_values(array_diff(array_keys(self::EXEMPT), $names)), 'An exemption names a route that does not exist.');
        self::assertSame([], array_values(array_intersect($this->probed(), array_keys(self::EXEMPT))), 'A probed route is also exempt; drop the exemption.');
    }

    /**
     * @return list<string>
     */
    private function routesWithPathVariables(): array
    {
        $names = [];
        foreach ($this->routes()->all() as $name => $route) {
            if (!str_starts_with($name, '_') && [] !== $route->compile()->getPathVariables()) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * @return list<string>
     */
    private function probed(): array
    {
        $routes = $this->routes();
        $names = [];
        foreach (self::PROBES as $probe) {
            $names = array_merge($names, $probe::probedRoutes($routes));
        }

        return array_values(array_unique($names));
    }

    /**
     * @return list<string>
     */
    private function pending(): array
    {
        $decoded = json_decode((string) file_get_contents(self::PENDING), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        /* @var list<string> $decoded */
        return $decoded;
    }

    private function routes(): RouteCollection
    {
        self::bootKernel();

        return static::getContainer()->get('router')->getRouteCollection();
    }

    private static function probeNames(): string
    {
        return implode(', ', array_map(static fn (string $probe): string => substr(strrchr($probe, '\\') ?: $probe, 1), self::PROBES));
    }
}
