<?php

declare(strict_types=1);

namespace App\Tests\Integration\Repository;

use App\Entity\Model;
use App\Entity\ModelPriceHistory;
use App\Repository\ModelPriceHistoryRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/** A list of models asks for its prices at once and must read the ones a single model does. */
final class ModelPriceHistoryRepositoryTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private ModelPriceHistoryRepository $prices;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->prices = static::getContainer()->get(ModelPriceHistoryRepository::class);
    }

    public function testAListReadsThePriceEachModelHasAtThatTime(): void
    {
        $changed = $this->model('changed');
        $this->price($changed, '1.00000000', '2026-01-01', '2026-06-01');
        $this->price($changed, '2.00000000', '2026-06-01', null);
        $this->price($changed, '9.00000000', '2027-06-01', null);
        $overlapping = $this->model('overlapping');
        $this->price($overlapping, '4.00000000', '2026-03-01', null);
        $this->price($overlapping, '3.00000000', '2026-02-01', null);
        $ended = $this->model('ended');
        $this->price($ended, '5.00000000', '2026-01-01', '2026-02-01');
        $without = $this->model('without');
        $notAsked = $this->model('not-asked');
        $this->price($notAsked, '6.00000000', '2026-01-01', null);
        $this->em->flush();
        $models = [$changed, $overlapping, $ended, $without];

        foreach (['2026-12-31' => [2.0, 4.0], '2026-05-31' => [1.0, 4.0], '2026-02-15' => [1.0, 3.0]] as $day => $expected) {
            $at = new \DateTimeImmutable($day.' 12:00:00');
            $found = $this->prices->findPricesAtTimestamp($models, $at);

            self::assertEqualsCanonicalizing([$changed->getId(), $overlapping->getId()], array_keys($found), $day);
            self::assertSame($expected, [(float) $found[(int) $changed->getId()]->getPriceIn(), (float) $found[(int) $overlapping->getId()]->getPriceIn()], $day);
            foreach ($models as $model) {
                self::assertSame($this->prices->findPriceAtTimestamp($model, $at), $found[(int) $model->getId()] ?? null, $day.' '.$model->getName());
            }
        }

        self::assertSame([], $this->prices->findPricesAtTimestamp([], new \DateTimeImmutable()));
    }

    private function model(string $name): Model
    {
        $model = (new Model())->setService('TensorX')->setName($name)->setTag('chat')->setProviderId('test/'.$name.'-'.bin2hex(random_bytes(4)));
        $this->em->persist($model);

        return $model;
    }

    private function price(Model $model, string $priceIn, string $from, ?string $to): void
    {
        $this->em->persist((new ModelPriceHistory())
            ->setModel($model)
            ->setPriceIn($priceIn)
            ->setPriceOut($priceIn)
            ->setValidFrom(new \DateTime($from))
            ->setValidTo(null === $to ? null : new \DateTime($to)));
    }
}
