<?php

declare(strict_types=1);

namespace App\Service\MessagesGateway;

use App\Model\ConfigEnvOverride;
use App\Repository\ConfigRepository;
use App\Service\Feature\FeatureFlagEnv;
use Psr\Log\LoggerInterface;

/**
 * What the environment decides for the coding gateway (BCONFIG group
 * `MESSAGES_GATEWAY`), so a deployment sets it up without a click.
 *
 * `FEATURE_MESSAGES_GATEWAY_<SETTING>` pins one of
 * {@see MessagesGatewayConfig::SWITCHES}. `CONFIG_MESSAGES_GATEWAY_<SETTING>`
 * pins one of {@see MessagesGatewayConfig::VALUES}. A pin wins over the
 * installation's row and over a person's row. A variable whose value cannot
 * be used pins nothing: the stored value applies and one line is logged.
 */
final readonly class MessagesGatewayPins
{
    /** Answer to a write of a pinned setting: the setting in lower case, then the variable. */
    public const REFUSAL = '%s is set by the environment variable %s, so this change was not saved. Change or remove that variable in your deployment to manage the setting here.';

    public function __construct(
        private ConfigRepository $configRepository,
        private LoggerInterface $logger,
        private ?FeatureFlagEnv $featureFlagEnv = null,
    ) {
    }

    /** The pinned state of a switch, or null when no variable pins it. */
    public function forcedSwitch(string $setting): ?bool
    {
        return $this->featureFlagEnv?->forced(MessagesGatewayConfig::CONFIG_GROUP, $setting);
    }

    /**
     * The alias map of CONFIG_MESSAGES_GATEWAY_MODEL_ALIASES, or null when
     * the variable is unset or is not a JSON object.
     *
     * @return array<string, string>|null
     */
    public function aliases(): ?array
    {
        $raw = $this->configRepository->pinned(MessagesGatewayConfig::CONFIG_GROUP, MessagesGatewayConfig::KEY_MODEL_ALIASES);
        if (null === $raw) {
            return null;
        }

        $aliases = self::decodeAliases($raw);
        if (null === $aliases) {
            $this->logUnusable(MessagesGatewayConfig::KEY_MODEL_ALIASES, 'it is not a JSON object');
        }

        return $aliases;
    }

    /**
     * The address of CONFIG_MESSAGES_GATEWAY_UPSTREAM_URL without a trailing
     * slash, or null when the variable is unset or cannot be used.
     *
     * The deployment may point at any host, a private one included: the
     * admin form's rule against private hosts guards a value typed into a
     * page, not one the operator writes into the environment. Credentials
     * are still refused, because every signed-in person sees the address.
     */
    public function upstreamUrl(): ?string
    {
        $raw = $this->configRepository->pinned(MessagesGatewayConfig::CONFIG_GROUP, MessagesGatewayConfig::KEY_UPSTREAM_URL);
        if (null === $raw) {
            return null;
        }

        $parsed = parse_url($raw);
        if (!\is_array($parsed) || !isset($parsed['host']) || !\in_array(strtolower($parsed['scheme'] ?? ''), ['http', 'https'], true)) {
            $this->logUnusable(MessagesGatewayConfig::KEY_UPSTREAM_URL, 'it is not an absolute http or https address');

            return null;
        }
        if (isset($parsed['user']) || isset($parsed['pass'])) {
            $this->logUnusable(MessagesGatewayConfig::KEY_UPSTREAM_URL, 'it carries credentials');

            return null;
        }

        return rtrim($raw, '/');
    }

    /**
     * The variable that decides this setting right now, or null when the
     * stored value does.
     */
    public function variableFor(string $setting): ?string
    {
        if (\in_array($setting, MessagesGatewayConfig::SWITCHES, true)) {
            return null === $this->forcedSwitch($setting)
                ? null
                : FeatureFlagEnv::envVarFor(MessagesGatewayConfig::CONFIG_GROUP, $setting);
        }

        $pinned = match ($setting) {
            MessagesGatewayConfig::KEY_MODEL_ALIASES => null !== $this->aliases(),
            MessagesGatewayConfig::KEY_UPSTREAM_URL => null !== $this->upstreamUrl(),
            default => null !== $this->configRepository->pinned(MessagesGatewayConfig::CONFIG_GROUP, $setting),
        };

        return $pinned ? ConfigEnvOverride::envVarFor(MessagesGatewayConfig::CONFIG_GROUP, $setting) : null;
    }

    /**
     * @return array<string, string> setting in lower case → the variable that pins it
     */
    public function all(): array
    {
        $pinned = [];
        foreach ([...MessagesGatewayConfig::SWITCHES, ...MessagesGatewayConfig::VALUES] as $setting) {
            $variable = $this->variableFor($setting);
            if (null !== $variable) {
                $pinned[strtolower($setting)] = $variable;
            }
        }

        return $pinned;
    }

    /**
     * Why a write to this setting is refused, or null when the stored value
     * decides. Saving a pinned setting would look successful and change
     * nothing the gateway reads.
     */
    public function refusal(string $setting): ?string
    {
        $variable = $this->variableFor($setting);

        return null === $variable ? null : sprintf(self::REFUSAL, strtolower($setting), $variable);
    }

    /**
     * The installation's stored row. While a variable that cannot be used
     * pins the setting, the row is read past the pin.
     */
    public function storedGlobal(string $setting): ?string
    {
        if (null === $this->configRepository->pinned(MessagesGatewayConfig::CONFIG_GROUP, $setting)) {
            return $this->configRepository->getValue(0, MessagesGatewayConfig::CONFIG_GROUP, $setting);
        }

        return $this->configRepository
            ->findByOwnerGroupAndSetting(0, MessagesGatewayConfig::CONFIG_GROUP, $setting)
            ?->getValue();
    }

    /**
     * @return array<string, string>|null null when the text is not a JSON object or list
     */
    public static function decodeAliases(string $raw): ?array
    {
        try {
            $decoded = json_decode($raw, true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (!\is_array($decoded)) {
            return null;
        }

        $aliases = [];
        foreach ($decoded as $from => $to) {
            if (\is_string($from) && '' !== $from && \is_string($to) && '' !== $to) {
                $aliases[$from] = $to;
            }
        }

        return $aliases;
    }

    /** The value is left out of the log line: it came from the deployment's environment. */
    private function logUnusable(string $setting, string $why): void
    {
        $this->logger->warning('MessagesGateway: an environment variable is ignored and the stored value applies', [
            'variable' => ConfigEnvOverride::envVarFor(MessagesGatewayConfig::CONFIG_GROUP, $setting),
            'reason' => $why,
        ]);
    }
}
