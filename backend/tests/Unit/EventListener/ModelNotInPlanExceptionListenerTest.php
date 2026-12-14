<?php

declare(strict_types=1);

namespace App\Tests\Unit\EventListener;

use App\EventListener\ModelNotInPlanExceptionListener;
use App\Service\Iam\Policy\ModelNotAllowedException;
use App\Service\Iam\Policy\ModelNotInPlanException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * A route that saves a model throws the refusal of the seat and does not
 * catch it. The listener answers it with 403 and the fixed words.
 */
final class ModelNotInPlanExceptionListenerTest extends TestCase
{
    public function testTheRefusalOfTheSeatIsAnswered403WithItsCodeAndItsWords(): void
    {
        $event = $this->event(new ModelNotInPlanException('frontier-one', 'PRO'));

        (new ModelNotInPlanExceptionListener())($event);

        $response = $event->getResponse();
        self::assertNotNull($response);
        self::assertSame(403, $response->getStatusCode());
        self::assertSame(
            ['error' => 'The model `frontier-one` is not included in your plan. It is available on PRO.', 'code' => 'model_not_in_plan'],
            json_decode((string) $response->getContent(), true),
        );
    }

    public function testAnyOtherFailureIsLeftToWhoeverAnswersIt(): void
    {
        foreach ([new ModelNotAllowedException('frontier-one'), new \RuntimeException('boom')] as $failure) {
            $event = $this->event($failure);

            (new ModelNotInPlanExceptionListener())($event);

            self::assertNull($event->getResponse(), $failure::class);
        }
    }

    private function event(\Throwable $failure): ExceptionEvent
    {
        return new ExceptionEvent($this->createStub(HttpKernelInterface::class), new Request(), HttpKernelInterface::MAIN_REQUEST, $failure);
    }
}
