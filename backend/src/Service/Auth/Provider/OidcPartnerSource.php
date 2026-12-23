<?php

declare(strict_types=1);

namespace App\Service\Auth\Provider;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Where sign-in partners come from: the environment first
 * ({@see OidcPartnerEnvironment}), later the admin's table.
 * {@see OidcProviders} asks each source in priority order; per slug, the
 * first source that names it wins.
 */
#[AutoconfigureTag(OidcPartnerSource::TAG)]
interface OidcPartnerSource
{
    public const TAG = 'app.oidc_partner_source';

    /**
     * Every partner this source names, turned on or off, each with a unique slug.
     *
     * @return list<OidcProvider>
     */
    public function partners(): array;
}
