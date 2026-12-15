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
 *   It is an instance setting ({@see InstanceModelSlots}, §0 #20): a
 *   member's own row from before is not read.
 * - Reading and checking have no slot: research and the loop use the model
 *   under "Choosing a topic" (§0 #212), so both answer null.
 * - Summary (DEFAULTMODEL.SUMMARIZE) condenses older turns of long chats and
 *   backs widget titles and document summaries. Instance-wide only: it runs
 *   server-side for every chat, so it wants one small, fast model.
 */
final readonly class RoutingModelsService
{
    private const PLANNER = InstanceModelSlots::PLAN;
    private const SUMMARY = 'SUMMARIZE';

    public function __construct(
        private EntityManagerInterface $em,
        private ConfigRepository $configRepository,
        private ModelRepository $modelRepository,
        private ModelConfigService $modelConfigService,
        private ?ResearchConfig $researchConfig = null,
    ) {
    }

    /**
     * What the instance runs for the planner: null where none is configured,
     * so the caller names the fallback. Reading and checking are always null.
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
            // Research reads and checks with the topic model (§0 #212); there is no slot to name.
            'readingModelId' => null,
            'checkingModelId' => null,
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
