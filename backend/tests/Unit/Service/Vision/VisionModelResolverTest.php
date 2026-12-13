<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Vision;

use App\Entity\Model;
use App\Repository\ModelRepository;
use App\Service\Iam\Policy\GroupPolicyService;
use App\Service\ModelConfigService;
use App\Service\Vision\VisionModelResolver;
use PHPUnit\Framework\TestCase;

final class VisionModelResolverTest extends TestCase
{
    public function testPrefersConfiguredPic2TextWhenVisionCapable(): void
    {
        $configured = $this->createMock(Model::class);
        $configured->expects($this->any())->method('hasFeature')->with('vision')->willReturn(true);

        $modelConfig = $this->createMock(ModelConfigService::class);
        $modelConfig->expects($this->any())->method('getDefaultModel')->with('PIC2TEXT', 7)->willReturn(11);

        $models = $this->createMock(ModelRepository::class);
        $models->expects($this->any())->method('find')->with(11)->willReturn($configured);
        $models->expects($this->never())->method('findByFeature');

        $resolver = new VisionModelResolver($modelConfig, $models);

        self::assertSame($configured, $resolver->resolve(7));
        self::assertTrue($resolver->isAvailable(7));
    }

    /**
     * A `pic2text`-tagged model accepts images by definition, so the configured
     * default must be used even when its catalog row (e.g. an admin-edited row
     * on a long-lived install) never received the `vision` feature flag.
     */
    public function testAcceptsConfiguredPic2TextTaggedModelWithoutVisionFeature(): void
    {
        $configured = $this->createMock(Model::class);
        $configured->expects($this->any())->method('hasFeature')->with('vision')->willReturn(false);
        $configured->expects($this->any())->method('getTag')->willReturn('pic2text');

        $modelConfig = $this->createMock(ModelConfigService::class);
        $modelConfig->expects($this->any())->method('getDefaultModel')->with('PIC2TEXT', 7)->willReturn(11);

        $models = $this->createMock(ModelRepository::class);
        $models->expects($this->any())->method('find')->with(11)->willReturn($configured);
        $models->expects($this->never())->method('findByFeature');

        $resolver = new VisionModelResolver($modelConfig, $models);

        self::assertSame($configured, $resolver->resolve(7));
    }

    public function testFallsBackToCatalogWhenPic2TextMissingOrNotVision(): void
    {
        $catalog = $this->createMock(Model::class);

        $modelConfig = $this->createMock(ModelConfigService::class);
        $modelConfig->method('getDefaultModel')->willReturn(null);

        $models = $this->createMock(ModelRepository::class);
        $models->expects($this->any())->method('findByFeature')->with('vision', 'chat', true)->willReturn($catalog);

        $resolver = new VisionModelResolver($modelConfig, $models);

        self::assertSame($catalog, $resolver->resolve(3));
    }

    public function testUnavailableWhenNothingResolves(): void
    {
        $modelConfig = $this->createMock(ModelConfigService::class);
        $modelConfig->method('getDefaultModel')->willReturn(null);

        $models = $this->createMock(ModelRepository::class);
        $models->method('findByFeature')->willReturn(null);

        $resolver = new VisionModelResolver($modelConfig, $models);

        self::assertNull($resolver->resolve(1));
        self::assertFalse($resolver->isAvailable(1));
    }

    public function testTheLastResortIsTheFirstVisionModelTheSeatReaches(): void
    {
        [$best, $second, $third] = [$this->visionRow(31), $this->visionRow(32), $this->visionRow(33)];
        $modelConfig = $this->createStub(ModelConfigService::class);
        $modelConfig->method('getDefaultModel')->willReturn(null);
        $models = $this->createStub(ModelRepository::class);
        $models->method('findByFeature')->willReturn($best);
        $models->method('findAllByFeature')->willReturn([$best, $second, $third]);
        $asked = [];
        $seat = $this->createStub(GroupPolicyService::class);
        $seat->method('seatReaches')->willReturnCallback(static function (?int $userId, int $modelId, ?string $capability = null) use (&$asked): bool {
            $asked[] = [$userId, $modelId, $capability];

            return 7 !== $userId || $modelId >= 33;
        });
        $resolver = new VisionModelResolver($modelConfig, $models, $seat);

        self::assertSame($third, $resolver->resolve(7), 'the seat of account 7 reaches the third row only');
        self::assertSame([[7, 31, 'PIC2TEXT'], [7, 31, 'PIC2TEXT'], [7, 32, 'PIC2TEXT'], [7, 33, 'PIC2TEXT']], $asked);
        self::assertSame($best, $resolver->resolve(8), 'another account keeps the best row');
    }

    public function testTheLastResortIsNoneWhenTheSeatReachesNoVisionModel(): void
    {
        $best = $this->visionRow(31);
        $modelConfig = $this->createStub(ModelConfigService::class);
        $modelConfig->method('getDefaultModel')->willReturn(null);
        $models = $this->createStub(ModelRepository::class);
        $models->method('findByFeature')->willReturn($best);
        $models->method('findAllByFeature')->willReturn([$best]);
        $seat = $this->createStub(GroupPolicyService::class);
        $seat->method('seatReaches')->willReturn(false);
        $resolver = new VisionModelResolver($modelConfig, $models, $seat);

        self::assertNull($resolver->resolve(7));
        self::assertFalse($resolver->isAvailable(7));
    }

    public function testWhileTheSeatReachesTheBestRowTheCatalogIsNotWalked(): void
    {
        $best = $this->visionRow(31);
        $modelConfig = $this->createStub(ModelConfigService::class);
        $modelConfig->method('getDefaultModel')->willReturn(null);
        $models = $this->createMock(ModelRepository::class);
        $models->method('findByFeature')->willReturn($best);
        $models->expects(self::never())->method('findAllByFeature');
        $seat = $this->createStub(GroupPolicyService::class);
        $seat->method('seatReaches')->willReturn(true);

        self::assertSame($best, (new VisionModelResolver($modelConfig, $models, $seat))->resolve(7));
    }

    private function visionRow(int $id): Model
    {
        $row = $this->createStub(Model::class);
        $row->method('getId')->willReturn($id);

        return $row;
    }
}
