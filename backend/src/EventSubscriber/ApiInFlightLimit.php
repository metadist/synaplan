<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Entity\User;
use App\Service\Api\ApiInFlightSlots;
use App\Service\Api\OpenAiGatewayException;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Lock\Exception\ExceptionInterface as LockException;
use Symfony\Component\Lock\LockInterface;

/**
 * Holds one of the account's in-flight slots for the whole of a paid API
 * request, streaming included, and answers 429 when none is free.
 *
 * The slot is taken after the firewall, the key-scope check and the Demo
 * gate, and given back on terminate, which runs after a streamed body has
 * been sent.
 */
final readonly class ApiInFlightLimit implements EventSubscriberInterface
{
    /**
     * Routes that call a paid provider while the request is open.
     */
    public const ROUTES = [
        'openai_chat_completions',
        'anthropic_messages',
        'openai_embeddings',
        'openai_images_generations',
        'openai_audio_transcriptions',
        'openai_audio_sessions_commit',
        'desktop_audio_speech',
        'desktop_media_generate',
    ];

    public const MESSAGE = 'Too many requests of this account are running at once. Wait for one to finish, then retry.';

    private const SLOT = '_api_in_flight_slot';

    public function __construct(
        private ApiInFlightSlots $slots,
        private Security $security,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            // After the firewall (8), the key-scope check (6) and the Demo gate (4).
            KernelEvents::REQUEST => ['onKernelRequest', 2],
            KernelEvents::TERMINATE => 'onKernelTerminate',
        ];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        $route = $request->attributes->get('_route');
        if (!$event->isMainRequest() || !\in_array($route, self::ROUTES, true)) {
            return;
        }
        $user = $this->security->getUser();
        if (!$user instanceof User || null === $user->getId()) {
            return;
        }

        $slot = $this->slots->acquire($user->getId());
        if (null === $slot) {
            $event->setResponse(self::refusal((string) $route));

            return;
        }
        $request->attributes->set(self::SLOT, $slot);
    }

    public function onKernelTerminate(TerminateEvent $event): void
    {
        $slot = $event->getRequest()->attributes->get(self::SLOT);
        if (!$slot instanceof LockInterface) {
            return;
        }
        try {
            $slot->release();
        } catch (LockException) {
            // The slot expires on its own after ApiInFlightSlots::TTL_SECONDS.
        }
    }

    private static function refusal(string $route): JsonResponse
    {
        $headers = ['Retry-After' => '1'];
        if ('anthropic_messages' === $route) {
            return new JsonResponse(
                ['type' => 'error', 'error' => ['type' => 'rate_limit_error', 'message' => self::MESSAGE]],
                429,
                $headers,
            );
        }

        return (new OpenAiGatewayException(self::MESSAGE, 'rate_limit_error', 'too_many_concurrent_requests', 429, null, $headers))->toResponse();
    }
}
