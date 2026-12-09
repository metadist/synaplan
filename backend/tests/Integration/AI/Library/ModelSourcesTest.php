<?php

declare(strict_types=1);

namespace App\Tests\Integration\AI\Library;

use App\AI\Library\ListedModel;
use App\AI\Library\ModelSources;
use App\AI\Library\Source\TestModelSource;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DependencyInjection\Attribute\When;

final class ModelSourcesTest extends KernelTestCase
{
    public function testEverySourceIsRegistered(): void
    {
        self::bootKernel();
        $sources = self::getContainer()->get(ModelSources::class);
        $this->assertInstanceOf(ModelSources::class, $sources);

        $this->assertSame(['huggingface', 'openrouter', 'tensorx', 'test'], $sources->ids());
        foreach ($sources->all() as $source) {
            $this->assertSame($source->id(), $source->service(), 'a source lists the rows of its own provider');
        }
    }

    public function testTheTestSourceListsWithoutANetwork(): void
    {
        self::bootKernel();
        $source = self::getContainer()->get(ModelSources::class)->find('test');
        $this->assertNotNull($source);

        $listing = $source->listing();

        $this->assertTrue($source->isUsable());
        $this->assertTrue($listing->ok);
        $this->assertSame(
            ['test/library-chat', 'test/library-vision', 'test/library-pricey'],
            array_map(static fn (ListedModel $model): string => $model->providerId, $listing->models),
        );
        $this->assertSame(['chat', 'pic2text'], $listing->find('test/library-vision')?->capabilities->tasks);
        $this->assertCount(1, $source->hosts('test/library-chat') ?? []);
        $this->assertNull($source->hosts('test/unknown'));
    }

    public function testTheTestSourceExistsOnlyInTheTestEnvironment(): void
    {
        $environments = array_map(
            static fn (\ReflectionAttribute $attribute): string => $attribute->newInstance()->env,
            (new \ReflectionClass(TestModelSource::class))->getAttributes(When::class),
        );

        $this->assertSame(['test'], $environments);
    }
}
