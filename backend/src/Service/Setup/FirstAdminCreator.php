<?php

declare(strict_types=1);

namespace App\Service\Setup;

use App\Entity\User;
use App\Model\AccountOrigin;
use App\Service\Iam\UserLifecycleService;
use App\Service\Plugin\DefaultUserPluginProvisioner;

/**
 * Creates the first administrator of an empty installation and gives the
 * installation its closed defaults ({@see FreshInstallDefaults}).
 *
 * Both first-admin paths use it: the setup wizard and the BOOTSTRAP_ADMIN_*
 * start. The caller holds the first-admin lock and has checked that no
 * administrator exists yet. Those paths run after `app:seed`, and the new
 * account is already verified, so the signup subscriber does not install
 * plugins. This creator does, or the first administrator would wait for
 * the next container start.
 */
final readonly class FirstAdminCreator
{
    /** The setup wizard at /setup. */
    public const VIA_WIZARD = 'wizard';

    /** BOOTSTRAP_ADMIN_* at container start, or `app:bootstrap-admin`. */
    public const VIA_BOOTSTRAP = 'bootstrap';

    public function __construct(
        private UserLifecycleService $userLifecycleService,
        private FreshInstallDefaults $freshInstallDefaults,
        private DefaultUserPluginProvisioner $plugins,
    ) {
    }

    /**
     * @param self::VIA_* $via which first-admin path, kept as the account's origin
     */
    public function create(
        string $email,
        #[\SensitiveParameter]
        string $plainPassword,
        string $via,
    ): User {
        $user = $this->userLifecycleService->createUser(
            email: $email,
            plainPassword: $plainPassword,
            userLevel: 'ADMIN',
            // No mailbox round trip is possible yet — the mailer may well be
            // one of the things this administrator is about to configure —
            // and there is no other account this could grant access to.
            emailVerified: true,
            origin: AccountOrigin::Setup,
            originRef: $via,
        );

        $this->freshInstallDefaults->apply();
        $this->plugins->provisionNewUser($user);

        return $user;
    }
}
