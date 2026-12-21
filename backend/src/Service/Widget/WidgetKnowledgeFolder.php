<?php

declare(strict_types=1);

namespace App\Service\Widget;

/**
 * The knowledge folder of a chat widget: the pages crawled for it and the
 * files its owner filed there. A widget's turn searches this folder and no
 * other, on every path a visitor can reach.
 */
final class WidgetKnowledgeFolder
{
    private const PREFIX = 'WIDGET:';

    public static function key(string $widgetId): string
    {
        return self::PREFIX.$widgetId;
    }
}
