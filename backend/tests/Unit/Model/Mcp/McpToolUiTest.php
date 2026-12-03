<?php

declare(strict_types=1);

namespace App\Tests\Unit\Model\Mcp;

use App\Model\Mcp\McpToolUi;
use PHPUnit\Framework\TestCase;

final class McpToolUiTest extends TestCase
{
    public function testAToolWithoutUiSaysNothing(): void
    {
        self::assertNull(McpToolUi::fromToolMeta(null));
        self::assertNull(McpToolUi::fromToolMeta(['grafana.com/requiredPermissions' => ['datasources:read']]));
    }

    public function testVisibilityDefaultsToBoth(): void
    {
        $ui = McpToolUi::fromToolMeta(['ui' => ['resourceUri' => 'ui://opencloud/browser']]);

        self::assertSame(['resourceUri' => 'ui://opencloud/browser', 'visibility' => ['model', 'app']], $ui?->toArray());
        self::assertTrue($ui->forModel());
    }

    public function testAnAppOnlyToolIsNotForTheModel(): void
    {
        $ui = McpToolUi::fromToolMeta(['ui' => ['resourceUri' => 'ui://grafana/viz-renderer.js', 'visibility' => ['app']]]);

        self::assertFalse($ui?->forModel());
        self::assertFalse(McpToolUi::fromToolMeta(['ui' => ['visibility' => []]])?->forModel());
        self::assertSame(['model'], McpToolUi::fromToolMeta(['ui' => ['visibility' => ['model', 'unknown']]])?->visibility);
    }

    public function testAnAddressThatIsNotAUiResourceIsIgnored(): void
    {
        self::assertNull(McpToolUi::fromToolMeta(['ui' => ['resourceUri' => 'https://example.org/view']]));
        self::assertNull(McpToolUi::fromToolMeta(['ui' => ['resourceUri' => 'ui://'.str_repeat('a', 508)]]));
        self::assertSame('ui://'.str_repeat('a', 507), McpToolUi::fromToolMeta(['ui' => ['resourceUri' => 'ui://'.str_repeat('a', 507)]])?->resourceUri);
    }

    public function testTheNewKeyWinsOverTheDeprecatedOne(): void
    {
        $ui = McpToolUi::fromToolMeta(['ui' => ['resourceUri' => 'ui://new/view'], 'ui/resourceUri' => 'ui://old/view']);

        self::assertSame('ui://new/view', $ui?->resourceUri);
        self::assertSame('ui://old/view', McpToolUi::fromToolMeta(['ui/resourceUri' => 'ui://old/view'])?->resourceUri);
    }

    public function testTheCachedShapeRoundTrips(): void
    {
        $ui = new McpToolUi('ui://a/b', ['app']);

        self::assertEquals($ui, McpToolUi::fromArray($ui->toArray()));
        self::assertNull(McpToolUi::fromArray('ui://a/b'));
    }
}
