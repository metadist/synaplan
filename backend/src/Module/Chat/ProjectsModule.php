<?php

declare(strict_types=1);

namespace App\Module\Chat;

use App\Module\Contract\ConfiguredBy;
use App\Module\Contract\FeatureModuleInterface;
use App\Module\Contract\MobileClass;
use App\Module\Contract\ModuleStatus;
use App\Module\Http\ModuleGateListener;
use App\Repository\ProjectExportQuery;
use App\Service\Project\Calendar\ProjectCalendarFiles;
use App\Service\Project\Calendar\ProjectCalendarWriter;
use App\Service\Project\Export\ProjectExport;
use App\Service\Project\Item\ProjectItemChanger;
use App\Service\Project\Item\ProjectItemInput;
use App\Service\Project\Item\ProjectItemList;
use App\Service\Project\Item\ProjectItemPresenter;
use App\Service\Project\Item\ProjectItemService;
use App\Service\Project\Item\ProjectItemSources;
use App\Service\Project\Item\ProjectZone;
use App\Service\Project\ProjectChatMembership;
use App\Service\Project\ProjectChatScope;
use App\Service\Project\ProjectsAccess;
use App\Service\Project\ProjectsConfig;
use App\Service\Project\ProjectService;
use App\Service\Project\ProjectSourceIndexer;
use App\Service\Project\ProjectSourceService;
use App\Service\Project\ProjectTableCounts;
use App\Service\Project\ProjectWholeFiles;

/**
 * Projects: a name, instructions and sources, and the chats that work with
 * them. Off means the project routes answer 404 and a chat in a project is a
 * plain chat.
 */
final class ProjectsModule implements FeatureModuleInterface
{
    public const ID = 'projects';
    public const DOCS = 'modules/projects';

    public function __construct(private readonly ProjectsConfig $config)
    {
    }

    /**
     * The module gate's 404 body, for a project route that refuses on its
     * own: the app hides projects on exactly this shape.
     *
     * @return array{error: string, module: string, docs: string}
     */
    public static function notConfigured(): array
    {
        return ['error' => ModuleGateListener::ERROR_CODE, 'module' => self::ID, 'docs' => self::DOCS];
    }

    public function id(): string
    {
        return self::ID;
    }

    public function labelKey(): string
    {
        return 'modules.projects.label';
    }

    public function configuredBy(): ConfiguredBy
    {
        return new ConfiguredBy(
            envKeys: ['PROJECTS_ENABLED', 'PROJECTS_BOARD_ENABLED', 'PROJECTS_CALENDAR_FEED_ENABLED', 'PROJECTS_CALENDAR_FEED_LIMIT', 'PROJECTS_TALK_LIMIT', 'PROJECTS_EXPORT_ENABLED', 'PROJECTS_SHARING_ENABLED'],
            bconfigKeys: [
                ProjectsConfig::GROUP.'.'.ProjectsConfig::ENABLED,
                ProjectsConfig::GROUP.'.'.ProjectsConfig::BOARD_ENABLED,
                ProjectsConfig::GROUP.'.'.ProjectsConfig::CALENDAR_FEED_ENABLED,
                ProjectsConfig::GROUP.'.'.ProjectsConfig::CALENDAR_FILE_MAX_EVENTS,
                ProjectsConfig::GROUP.'.'.ProjectsConfig::SHARING_ENABLED,
                ProjectsConfig::GROUP.'.'.ProjectsConfig::MAX_ITEMS,
                ProjectsConfig::GROUP.'.'.ProjectsConfig::BOARD_ITEMS_IN_PROMPT,
                ProjectsConfig::GROUP.'.'.ProjectsConfig::BOARD_PROMPT_MAX_TOKENS,
                ProjectsConfig::GROUP.'.'.ProjectsConfig::NOTES_PROMPT_MAX_TOKENS,
                ProjectsConfig::GROUP.'.'.ProjectsConfig::EXPORT_ENABLED,
                ProjectsConfig::GROUP.'.'.ProjectsConfig::EXPORT_MAX_MB,
            ],
        );
    }

    public function isConfigured(): bool
    {
        return $this->config->isEnabled();
    }

    public function status(): ModuleStatus
    {
        if (!$this->isConfigured()) {
            return ModuleStatus::absent('Projects are turned off');
        }

        return new ModuleStatus(configured: true, healthy: true, message: 'Projects are on');
    }

    public function capabilityIds(): array
    {
        return [];
    }

    public function routeNames(): array
    {
        return [
            'api_projects_list',
            'api_projects_create',
            'api_projects_get',
            'api_projects_update',
            'api_projects_delete',
            'api_projects_sources_list',
            'api_projects_sources_add',
            'api_projects_sources_refresh',
            'api_projects_sources_remove',
            'api_projects_chats_list',
            'api_projects_chats_create',
            'api_projects_chats_join',
            'api_projects_chats_leave',
            'api_projects_items_list',
            'api_projects_items_create',
            'api_projects_items_get',
            'api_projects_items_update',
            'api_projects_calendar_date',
            'api_projects_calendar_feed_get',
            'api_projects_calendar_feed_create',
            'api_projects_calendar_feed_renew',
            'api_projects_calendar_feed_remove',
            'api_projects_export_plan',
            'api_projects_export_download',
            'api_projects_sharing_members',
            'api_projects_sharing_leave',
            'api_projects_sharing_chat',
            'api_projects_sharing_chats',
            'api_projects_sharing_item',
        ];
    }

    public function serviceIds(): array
    {
        return [
            ProjectsConfig::class,
            ProjectsAccess::class,
            ProjectService::class,
            ProjectSourceService::class,
            ProjectSourceIndexer::class,
            ProjectChatScope::class,
            ProjectChatMembership::class,
            ProjectWholeFiles::class,
            ProjectTableCounts::class,
            ProjectItemService::class,
            ProjectItemList::class,
            ProjectItemInput::class,
            ProjectItemChanger::class,
            ProjectItemPresenter::class,
            ProjectItemSources::class,
            ProjectZone::class,
            ProjectCalendarFiles::class,
            ProjectCalendarWriter::class,
            ProjectExport::class,
            ProjectExportQuery::class,
        ];
    }

    public function docsAnchor(): string
    {
        return self::DOCS;
    }

    public function mobileClass(): MobileClass
    {
        return MobileClass::BackendOnly;
    }
}
