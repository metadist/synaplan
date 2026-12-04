<?php

declare(strict_types=1);

namespace Plugin\SynaScriber\Service;

use App\Repository\ConfigRepository;

/**
 * When each meeting app's subtitles service last reported in. The service
 * asks Synaplan's check route when it starts and every few minutes after,
 * so the plugin page can show Synaplan's administrator that the install on
 * the Jitsi or OpenTalk side reaches Synaplan.
 */
final readonly class ServiceContacts
{
    public const APPS = ['jitsi', 'opentalk'];

    private const GLOBAL_OWNER = 0;
    private const KEY_PREFIX = 'contact_';

    public function __construct(private ConfigRepository $config)
    {
    }

    /**
     * Unknown apps are ignored: the name comes from an unauthenticated query.
     */
    public function note(string $app, \DateTimeImmutable $at): void
    {
        if (!in_array($app, self::APPS, true)) {
            return;
        }
        // One statement: two first checks at once must not race to insert the row.
        $this->config->upsertValue(self::GLOBAL_OWNER, Settings::GROUP, self::KEY_PREFIX.$app, $at->format(\DateTimeInterface::ATOM));
    }

    /**
     * @return array{jitsi: ?string, opentalk: ?string} ISO 8601 times; null before the first contact
     */
    public function all(): array
    {
        return [
            'jitsi' => $this->last('jitsi'),
            'opentalk' => $this->last('opentalk'),
        ];
    }

    private function last(string $app): ?string
    {
        $value = $this->config->getValue(self::GLOBAL_OWNER, Settings::GROUP, self::KEY_PREFIX.$app);

        return null === $value || '' === $value ? null : $value;
    }
}
