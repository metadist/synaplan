<?php

declare(strict_types=1);

namespace App\Service\File;

use App\Repository\AgentRepository;
use App\Repository\PromptRepository;
use App\Repository\WidgetRepository;
use App\Service\Agent\AgentKnowledgeFolders;

/**
 * The name a knowledge folder shows instead of its key.
 *
 * A folder a person named is its own label. A machine key takes its owner's
 * name: `TASKPROMPT:agent:{slug}` the agent's, `TASKPROMPT:{topic}` the
 * widget's when one of the owner's widgets answers with that topic and the
 * topic's short description otherwise, `WIDGET:{widgetId}` the widget's. A
 * machine key whose owner is gone has no label, so the key itself never
 * reaches the screen. Each kind is resolved with one query for the whole page.
 */
final readonly class KnowledgeFolderLabels
{
    private const TOPIC_PREFIX = 'TASKPROMPT:';
    private const WIDGET_PREFIX = 'WIDGET:';

    public function __construct(
        private AgentRepository $agentRepository,
        private WidgetRepository $widgetRepository,
        private PromptRepository $promptRepository,
    ) {
    }

    /**
     * @param iterable<string> $groupKeys
     *
     * @return array<array-key, ?string> group key => label; PHP keys a folder named "0" as int 0
     */
    public function forOwner(int $ownerId, iterable $groupKeys): array
    {
        $labels = [];
        $agentSlugs = [];
        $topics = [];
        $widgetIds = [];
        foreach ($groupKeys as $groupKey) {
            if (str_starts_with($groupKey, AgentKnowledgeFolders::OWN_FOLDER_PREFIX)) {
                $agentSlugs[$groupKey] = substr($groupKey, strlen(AgentKnowledgeFolders::OWN_FOLDER_PREFIX));
            } elseif (str_starts_with($groupKey, self::TOPIC_PREFIX)) {
                $topics[$groupKey] = substr($groupKey, strlen(self::TOPIC_PREFIX));
            } elseif (str_starts_with($groupKey, self::WIDGET_PREFIX)) {
                $widgetIds[$groupKey] = substr($groupKey, strlen(self::WIDGET_PREFIX));
            } else {
                $labels[$groupKey] = $groupKey;
            }
        }

        $agentNames = $this->agentRepository->findNamesBySlugs($ownerId, array_values(array_unique($agentSlugs)));
        $topicList = array_values(array_unique($topics));
        $widgetNamesByTopic = $this->widgetRepository->findNamesByTaskPromptTopics($ownerId, $topicList);
        $topicNames = $this->promptRepository->findShortDescriptionsByTopics($ownerId, $topicList);
        $widgetNames = $this->widgetRepository->findNamesByWidgetIds($ownerId, array_values(array_unique($widgetIds)));

        foreach ($agentSlugs as $groupKey => $slug) {
            $labels[$groupKey] = $agentNames[$slug] ?? null;
        }
        foreach ($topics as $groupKey => $topic) {
            $labels[$groupKey] = $widgetNamesByTopic[$topic] ?? $topicNames[$topic] ?? null;
        }
        foreach ($widgetIds as $groupKey => $widgetId) {
            $labels[$groupKey] = $widgetNames[$widgetId] ?? null;
        }

        return $labels;
    }
}
