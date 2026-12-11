<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * `x-fixture` picks a recorded transcript on the dev smoke-harness upstream.
 * In production it is a client-controlled header that would otherwise be
 * passed on to the model provider, so it is dropped before anything reads it.
 */
#[AsEventListener(event: KernelEvents::REQUEST, method: 'onRequest', priority: 4096)]
final readonly class DevOnlyHeaderStripper
{
    public const HEADERS = ['x-fixture'];

    private const KEEP_IN = ['dev', 'test'];

    public function __construct(
        #[Autowire('%kernel.environment%')]
        private string $environment,
    ) {
    }

    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest() || \in_array($this->environment, self::KEEP_IN, true)) {
            return;
        }

        foreach (self::HEADERS as $header) {
            $event->getRequest()->headers->remove($header);
        }
    }
}
