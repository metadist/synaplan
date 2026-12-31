<?php

declare(strict_types=1);

namespace App\Model;

/**
 * Environment pin for any administrator setting stored in BCONFIG.
 *
 * {@see \App\Service\Feature\FeatureFlagEnv} pins booleans. This pins every
 * other value an administrator edits under Operate → System configuration —
 * text, numbers, selects — so an automated deployment (Helm chart, compose
 * stack) sets the whole instance without a click:
 *
 *   CONFIG_<GROUP>_<SETTING>=<value>   → the setting has that value, whatever BCONFIG says
 *   (unset or empty)                   → BCONFIG decides
 *
 * The name is derived from the BCONFIG key like the feature pins:
 * `IAM.DIRECTORY_GROUPS_CLAIM` becomes `CONFIG_IAM_DIRECTORY_GROUPS_CLAIM`,
 * `TOOLS.POLICY.write` becomes `CONFIG_TOOLS_POLICY_WRITE`. A pin wins over
 * per-user, group and global rows — the same precedence as `FEATURE_*` — and
 * the admin UI shows the field as locked and names the variable.
 *
 * Only groups the System configuration page manages can be pinned. The names
 * are the BCONFIG groups of those fields. Values stored encrypted and the
 * digest cursor are excluded: an environment value there would be decrypted
 * as ciphertext or would freeze a cursor.
 *
 * `BILLING` is the one group here without a field on that page. Its settings
 * are the cases of the `BillingSetting` enum in `Service/Billing`. They can be
 * pinned because a partner who installs with the Helm chart configures billing
 * from env files and has no other way to set them.
 *
 * `PROJECTS` has no field on that page either. Its limits are pinned the
 * same way. `PROJECTS.ENABLED`, `PROJECTS.BOARD_ENABLED`,
 * `PROJECTS.CALENDAR_FEED_ENABLED`, `PROJECTS.EXPORT_ENABLED` and
 * `PROJECTS.SHARING_ENABLED` are left out: `PROJECTS_ENABLED`,
 * `PROJECTS_BOARD_ENABLED`, `PROJECTS_CALENDAR_FEED_ENABLED`,
 * `PROJECTS_EXPORT_ENABLED` and `PROJECTS_SHARING_ENABLED` pin them,
 * and one switch has one name. For the same reason `FILES` is not listed:
 * its one setting is the switch `FILES.MAIL_ENABLED`, which
 * `FEATURE_FILES_MAIL_ENABLED` pins.
 *
 * `CLOUD_FILES` has no field on that page. Its two limits, how many folders
 * and files a person and a cloud may watch, are pinned here.
 * `CLOUD_FILES.ENABLED` is left out: `CLOUD_FILES_ENABLED` pins it.
 *
 * `MESSAGES_GATEWAY` is managed on the Coding clients page, not on System
 * configuration. Its values are pinned here so a partner can set up coding
 * clients from env files. Its seven switches are left out:
 * `FEATURE_MESSAGES_GATEWAY_<SETTING>` pins each, and one switch has one
 * name. The group holds no secret; a provider key is stored elsewhere.
 *
 * The group list lives here, not on the services that own the groups, so the
 * repository that reads BCONFIG can apply the pin without depending on them.
 * A new database-backed field in a group that is missing fails
 * SystemConfigServiceTest.
 */
final readonly class ConfigEnvOverride
{
    public const ENV_PREFIX = 'CONFIG_';

    private const OVERRIDABLE_GROUPS = [
        'IAM',
        'TOOLS',
        'MCP',
        'BRANDING',
        'COMPUTE',
        'DIGEST',
        'CONVERSATION_SUMMARY',
        'MEDIA',
        'USAGE_TAXIMETER',
        'PROGRESS_NARRATION',
        'MARKETING_NEWS',
        'MOBILE',
        'QDRANT_SEARCH',
        'MULTITASK',
        'SAVEDTASKS',
        'AGENTS',
        'BUNDLE',
        'WORKFLOWS',
        'DOCUMENT_TOOLS',
        'DESKTOP_AGENT',
        'PLATFORM_LINKS',
        'ACCESS',
        'M365',
        'DROPBOX',
        'CHAT_WELCOME',
        'CHAT',
        'CHAT_ARTIFACTS',
        'SEARCH',
        'MODULES',
        'EGRESS',
        'SIGNUP',
        'SYSTEM_FLAGS',
        'BILLING',
        'PROJECTS',
        'CLOUD_FILES',
        'MESSAGES_GATEWAY',
    ];

    private const EXCLUDED_KEYS = [
        'M365.CLIENT_SECRET',
        'DROPBOX.APP_SECRET',
        'DIGEST.CURSOR',
        'PROJECTS.ENABLED',
        'PROJECTS.BOARD_ENABLED',
        'PROJECTS.CALENDAR_FEED_ENABLED',
        'PROJECTS.EXPORT_ENABLED',
        'PROJECTS.SHARING_ENABLED',
        'CLOUD_FILES.ENABLED',
        'MESSAGES_GATEWAY.ENABLED',
        'MESSAGES_GATEWAY.ALLOW_OPERATOR_KEY',
        'MESSAGES_GATEWAY.MCP_TOOLS_ENABLED',
        'MESSAGES_GATEWAY.MCP_TOOLS_WITH_CLIENT_TOOLS',
        'MESSAGES_GATEWAY.CONTEXT_INJECTION_ENABLED',
        'MESSAGES_GATEWAY.BUDGET_NOTICE_ENABLED',
        'MESSAGES_GATEWAY.SESSION_SUMMARY_ENABLED',
    ];

    /**
     * @param array<string, string>|null $env fixed environment for tests; null reads the process environment
     */
    public function __construct(
        private ?array $env = null,
    ) {
    }

    /** `IAM` + `DIRECTORY_GROUPS_CLAIM` → `CONFIG_IAM_DIRECTORY_GROUPS_CLAIM`; `TOOLS` + `POLICY.write` → `CONFIG_TOOLS_POLICY_WRITE`. */
    public static function envVarFor(string $group, string $setting): string
    {
        $normalized = preg_replace('/[^A-Za-z0-9]+/', '_', $group.'_'.$setting) ?? '';

        return self::ENV_PREFIX.strtoupper(trim($normalized, '_'));
    }

    public static function isOverridable(string $group, string $setting): bool
    {
        return in_array($group, self::OVERRIDABLE_GROUPS, true)
            && !in_array($group.'.'.$setting, self::EXCLUDED_KEYS, true);
    }

    /**
     * The pinned value (trimmed), or null when the environment does not pin this setting.
     */
    public function forced(string $group, string $setting): ?string
    {
        if (!self::isOverridable($group, $setting)) {
            return null;
        }

        $raw = $this->read(self::envVarFor($group, $setting));
        if (null === $raw) {
            return null;
        }

        $raw = trim($raw);

        return '' === $raw ? null : $raw;
    }

    public function isPinned(string $group, string $setting): bool
    {
        return null !== $this->forced($group, $setting);
    }

    private function read(string $name): ?string
    {
        if (null !== $this->env) {
            return $this->env[$name] ?? null;
        }

        $value = $_ENV[$name] ?? $_SERVER[$name] ?? getenv($name);

        return is_string($value) ? $value : null;
    }
}
