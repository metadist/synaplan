<?php

declare(strict_types=1);

namespace App\Service\Media;

use App\Entity\Model;
use App\Service\Exception\NoModelAvailableException;
use App\Service\Iam\Policy\ModelAllowListGuard;
use App\Service\Iam\Policy\ModelNotAllowedException;

/**
 * Refuses a media model that cannot run: switched off by an admin, made for
 * another kind of media, or (when the caller named it) outside the group
 * allow-list. A model id from the request must not reach a provider on any
 * of those, the same rule the OpenAI-compatible routes follow.
 */
final readonly class MediaModelGate
{
    public function __construct(private ModelAllowListGuard $allowList)
    {
    }

    /**
     * @param string   $type          `image`, `pic2pic` or `video`
     * @param int|null $namedByUserId the caller, when the request named the model; null for a default
     *
     * @throws NoModelAvailableException when the row is inactive or has the wrong tag
     * @throws ModelNotAllowedException  when the caller named a model the allow-list does not contain
     */
    public function assertUsable(Model $model, string $type, ?int $namedByUserId): void
    {
        $tag = 'video' === $type ? 'text2vid' : 'text2pic';
        if (1 !== $model->getActive() || $tag !== strtolower($model->getTag())) {
            throw new NoModelAvailableException(sprintf('The model %s is not available for %s generation.', $model->getName(), $type));
        }
        if (null !== $namedByUserId) {
            $capability = match ($type) {
                'pic2pic' => 'PIC2PIC',
                'video' => 'TEXT2VID',
                default => 'TEXT2PIC',
            };
            $this->allowList->assertAllowed($namedByUserId, $model, $model->getProviderId() ?: $model->getName(), $capability);
        }
    }
}
