<?php

declare(strict_types=1);

namespace App\Service\Model;

use App\Entity\Config;
use App\Model\InstanceModelSlots;
use App\Repository\ConfigRepository;
use App\Repository\ModelRepository;
use App\Service\Model\Exception\InvalidModelSelectionException;
use App\Service\ModelConfigService;
use App\Service\Research\Run\ResearchConfig;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The routing and research model slots.
 *
 * - Planner (DEFAULTMODEL.PLAN) breaks complex requests into a task graph.
 * - Research reading (DEFAULTMODEL.READ) and checking (DEFAULTMODEL.VERIFY)
 *   pick the models that read sources and verify statements during a
 *   research run. When unset, research falls back to the Sorting / Text
 *   Analytics models automatically.
 *
 *   All three are instance settings ({@see InstanceModelSlots}, §0 #20): a
 *   member's own row from before is not read.
 * - Summary (DEFAULTMODEL.SUMMARIZE) condenses older turns of long chats and
 *   backs widget titles and document summaries. Instance-wide only: it runs
 *   server-side for every chat, so it wants one small, fast model.
 */
final readonly class RoutingModelsService
{
    private const PLANNER = InstanceModelSlots::PLAN;
    private const SUMMARY = 'SUMMARIZE';
    private const READING = InstanceModelSlots::READ;
    private const CHECKING = InstanceModelSlots::VERIFY;

    public function __construct(
        private EntityManagerInterface $em,
        private ConfigRepository $configRepository,
        private ModelRepository $modelRepository,
        private ModelConfigService $modelConfigService,
        private ?ResearchConfig $researchConfig = null,
    ) {
    }

    /**
     * What the instance runs for the planner, the reader and the checker:
     * null where none is configured, so the caller names the fallback.
     *
     * @return array{
     *     modelId: ?int,
     *     fallbackModelId: ?int,
     *     researchEnabled: bool,
     *     readingModelId: ?int,
     *     checkingModelId: ?int
     * }
     */
    public function plannerSelection(int $userId): array
    {
        return [
            'modelId' => $this->instanceModelId(self::PLANNER, $userId),
            'fallbackModelId' => $this->modelConfigService->getDefaultModel('SORT', $userId),
            'researchEnabled' => $this->researchConfig?->isEnabled() ?? false,
            'readingModelId' => $this->instanceModelId(self::READING, $userId),
            'checkingModelId' => $this->instanceModelId(self::CHECKING, $userId),
        ];
    }

    /**
     * @return array{modelId: ?int, fallbackModelId: ?int}
     */
    public function summarySelection(): array
    {
        return [
            'modelId' => $this->activeModelId($this->storedRow(0, self::SUMMARY)),
            'fallbackModelId' => $this->modelConfigService->getDefaultModel('SORT', 0),
        ];
    }

    /**
     * Store the instance summary model; null removes it.
     *
     * @throws InvalidModelSelectionException
     */
    public function saveSummary(mixed $modelId): ?int
    {
        return $this->store(0, self::SUMMARY, $modelId);
    }

    /**
     * @throws InvalidModelSelectionException
     */
    private function store(int $ownerId, string $setting, mixed $raw): ?int
    {
        $modelId = $this->validateModelId($raw);
        $this->writeSlot($ownerId, $setting, $modelId);

        return $modelId;
    }

    /**
     * @throws InvalidModelSelectionException
     */
    private function validateModelId(mixed $raw): ?int
    {
        if (null === $raw) {
            return null;
        }
        if (!is_int($raw) && !(is_string($raw) && ctype_digit($raw))) {
            throw InvalidModelSelectionException::notAnId();
        }
        $modelId = (int) $raw;
        $model = $this->modelRepository->find($modelId);
        if (!$model || 1 !== $model->getActive()) {
            throw InvalidModelSelectionException::unavailable();
        }

        return $modelId;
    }

    /**
     * The model a run of this person takes for an instance slot: the stored
     * instance model, or its successor when it was retired. Null when the
     * slot is unset or the group of the person does not allow the model.
     */
    private function instanceModelId(string $setting, int $userId): ?int
    {
        return $this->modelConfigService->getConfiguredDefaultModel($setting, $userId);
    }

    private function writeSlot(int $ownerId, string $setting, ?int $modelId): void
    {
        $existing = $this->storedRow($ownerId, $setting);
        if (null === $modelId) {
            if ($existing) {
                $this->em->remove($existing);
                $this->em->flush();
            }

            return;
        }
        $config = $existing;
        if (!$config) {
            $config = new Config();
            $config->setOwnerId($ownerId);
            $config->setGroup('DEFAULTMODEL');
            $config->setSetting($setting);
        }
        $config->setValue((string) $modelId);
        $this->em->persist($config);
        $this->em->flush();
    }

    private function activeModelId(?Config $config): ?int
    {
        if (!$config) {
            return null;
        }

        $candidate = (int) $config->getValue();
        $model = $this->modelRepository->find($candidate);

        return ($model && 1 === $model->getActive()) ? $candidate : null;
    }

    private function storedRow(int $ownerId, string $setting): ?Config
    {
        return $this->configRepository->findOneBy([
            'ownerId' => $ownerId,
            'group' => 'DEFAULTMODEL',
            'setting' => $setting,
        ]);
    }
}
