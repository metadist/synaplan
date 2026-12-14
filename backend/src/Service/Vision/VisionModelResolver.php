<?php

declare(strict_types=1);

namespace App\Service\Vision;

use App\Entity\Model;
use App\Repository\ModelRepository;
use App\Service\Iam\Policy\GroupPolicyService;
use App\Service\ModelConfigService;

/**
 * Resolves the vision-capable model to use when a turn carries images but the
 * active chat model cannot see them — shared by ChatHandler and the Messages
 * gateway so both honour the same PIC2TEXT → catalog fallback order.
 */
final readonly class VisionModelResolver
{
    private const CAPABILITY = 'PIC2TEXT';

    public function __construct(
        private ModelConfigService $modelConfigService,
        private ModelRepository $modelRepository,
        private ?GroupPolicyService $groupPolicy = null,
    ) {
    }

    /**
     * Order of preference:
     *   1. The account's configured image-recognition model
     *      (DEFAULTMODEL.PIC2TEXT), when it exists and is vision-capable.
     *      A `pic2text`-tagged model accepts image input by definition, so the
     *      tag counts even when the row's JSON lacks the `vision` feature —
     *      long-lived installs carry admin-edited catalog rows the seeder
     *      preserves, and those never receive newly-shipped feature flags.
     *   2. The global catalog fallback (highest-quality selectable vision chat
     *      model) — used only when the account has no usable configured model.
     *      For an account on a seat with model classes it is the first such
     *      model the seat reaches, and none when it reaches none.
     */
    public function resolve(?int $userId): ?Model
    {
        $configuredId = $this->modelConfigService->getDefaultModel(self::CAPABILITY, $userId);
        if ($configuredId) {
            $configured = $this->modelRepository->find($configuredId);
            if ($configured instanceof Model && ($configured->hasFeature('vision') || 'pic2text' === $configured->getTag())) {
                return $configured;
            }
        }

        $best = $this->modelRepository->findByFeature('vision', 'chat', true);
        if (null === $best || null === $this->groupPolicy || $this->groupPolicy->seatReaches($userId, (int) $best->getId(), self::CAPABILITY)) {
            return $best;
        }
        // The seat does not reach the best one: the next it reaches, in the same order.
        foreach ($this->modelRepository->findAllByFeature('vision', 'chat', true) as $model) {
            if ($this->groupPolicy->seatReaches($userId, (int) $model->getId(), self::CAPABILITY)) {
                return $model;
            }
        }

        return null;
    }

    /**
     * True when Synaplan has at least one vision-capable model the account
     * (or the install-wide catalog) can use.
     */
    public function isAvailable(?int $userId): bool
    {
        return null !== $this->resolve($userId);
    }
}
