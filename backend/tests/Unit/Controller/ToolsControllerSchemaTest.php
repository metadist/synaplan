<?php

declare(strict_types=1);

namespace App\Tests\Unit\Controller;

use App\Controller\ToolsController;
use App\Service\Tool\SideEffect;
use App\Service\Tool\ToolDescriptor;
use App\Service\Tool\ToolSource;
use OpenApi\Generator;
use PHPUnit\Framework\TestCase;

/**
 * The frontend checks the tool list against the published schema and drops
 * the whole list when one tool does not fit it.
 */
final class ToolsControllerSchemaTest extends TestCase
{
    public function testThePublishedSchemaKnowsEveryToolSource(): void
    {
        $file = (new \ReflectionClass(ToolsController::class))->getFileName();
        self::assertIsString($file);

        $spec = (new Generator())->generate([$file], validate: false);
        self::assertNotNull($spec);

        $spec = json_decode($spec->toJson(), true, flags: \JSON_THROW_ON_ERROR);
        $response = $spec['paths']['/api/v1/tools']['get']['responses']['200']['content']['application/json']['schema'];

        self::assertSame(
            array_column(ToolSource::cases(), 'value'),
            $response['properties']['tools']['items']['properties']['source']['enum'],
        );
    }

    public function testAToolWithoutAnInputSchemaIsListedWithAnObject(): void
    {
        $tool = new ToolDescriptor('mcp:1:ping', 'Ping', '', [], SideEffect::Read, ToolSource::Mcp, 7);

        self::assertSame('{"type":"object"}', json_encode($tool->toListItem()['inputSchema']));
    }
}
