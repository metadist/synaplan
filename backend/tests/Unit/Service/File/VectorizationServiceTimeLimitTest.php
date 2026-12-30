<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\File;

use App\AI\Service\AiFacade;
use App\Entity\Model;
use App\Service\File\TextChunker;
use App\Service\File\VectorizationService;
use App\Service\ModelConfigService;
use App\Service\RAG\VectorStorage\VectorStorageFacade;
use App\Service\RateLimitService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Indexing sets PHP's time limit to 120 seconds for every window. Left behind,
 * it ended the worker 120 seconds later, in the next job or while it waited.
 */
final class VectorizationServiceTimeLimitTest extends TestCase
{
    protected function tearDown(): void
    {
        set_time_limit(0);
    }

    /** @return iterable<string, array{int, int}> */
    public static function limits(): iterable
    {
        yield 'a web request gets its own limit back' => [300, 300];
        yield 'a worker without a limit gets a day' => [0, 86400];
    }

    #[DataProvider('limits')]
    public function testIndexingPutsTheTimeLimitBack(int $before, int $after): void
    {
        $during = null;
        $service = $this->service(static function () use (&$during): void {
            $during = (int) ini_get('max_execution_time');
        });
        set_time_limit($before);

        self::assertTrue($service->vectorizeAndStore('some text', 1, 46)['success']);

        self::assertSame(120, $during, 'a window still has its own limit');
        self::assertSame($after, (int) ini_get('max_execution_time'));
    }

    public function testAFailedIndexingPutsTheTimeLimitBackToo(): void
    {
        $service = $this->service(static fn () => throw new \RuntimeException('storage is down'));
        set_time_limit(300);

        self::assertSame('storage is down', $service->vectorizeAndStore('some text', 1, 46)['error']);

        self::assertSame(300, (int) ini_get('max_execution_time'));
    }

    private function service(\Closure $onStore): VectorizationService
    {
        $model = $this->createStub(Model::class);
        $model->method('getProviderId')->willReturn('bge-m3');
        $model->method('getService')->willReturn('ollama');
        $models = $this->createStub(EntityRepository::class);
        $models->method('find')->willReturn($model);
        $users = $this->createStub(EntityRepository::class);
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturnCallback(
            static fn (string $class): EntityRepository => str_ends_with($class, 'Model') ? $models : $users,
        );

        $modelConfig = $this->createStub(ModelConfigService::class);
        $modelConfig->method('getDefaultModel')->willReturn(99);
        $chunker = $this->createStub(TextChunker::class);
        $chunker->method('eachChunk')->willReturnCallback(static fn (): \Generator => yield from [['content' => 'chunk one', 'start_line' => 1, 'end_line' => 1]]);
        $ai = $this->createStub(AiFacade::class);
        $ai->method('embedBatch')->willReturn([
            'embeddings' => [array_fill(0, 1024, 0.1)],
            'usage' => ['prompt_tokens' => 1, 'total_tokens' => 1],
        ]);
        $storage = $this->createStub(VectorStorageFacade::class);
        $storage->method('storeChunkBatch')->willReturnCallback(static function (array $chunks) use ($onStore): int {
            $onStore();

            return \count($chunks);
        });
        $storage->method('getProviderName')->willReturn('mariadb');

        return new VectorizationService(
            $ai,
            $chunker,
            $modelConfig,
            $storage,
            $this->createStub(RateLimitService::class),
            $em,
            new NullLogger(),
        );
    }
}
