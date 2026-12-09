<?php

declare(strict_types=1);

namespace App\Service\Setup;

use App\Service\Update\UpdatePlatformGuide;

/**
 * The name of the variable whose value the operator copies into the setup
 * wizard when the deployment supplies the token.
 *
 * The backend always reads SETUP_TOKEN. A hosting panel that generates the
 * secret may keep the value under a name of its own and fill SETUP_TOKEN with
 * a reference to it: Coolify shows `${SERVICE_PASSWORD_SETUPTOKEN}` there, and
 * the generated value under SERVICE_PASSWORD_SETUPTOKEN. The wizard has to
 * name the variable that shows the value, or the operator copies the reference.
 */
final readonly class SetupTokenVariable
{
    public const DEFAULT_NAME = 'SETUP_TOKEN';
    public const COOLIFY_NAME = 'SERVICE_PASSWORD_SETUPTOKEN';

    public function __construct(
        private UpdatePlatformGuide $platformGuide,
    ) {
    }

    public function name(): string
    {
        return UpdatePlatformGuide::PLATFORM_COOLIFY === $this->platformGuide->platform()
            ? self::COOLIFY_NAME
            : self::DEFAULT_NAME;
    }
}
