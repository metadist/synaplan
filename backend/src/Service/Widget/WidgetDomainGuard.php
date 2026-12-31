<?php

declare(strict_types=1);

namespace App\Service\Widget;

use App\Entity\User;
use App\Entity\Widget;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The domain allowlist of a widget's public endpoints. An empty list lets
 * every site embed the widget; otherwise the requesting host (X-Widget-Host,
 * then Origin, then Referer) must match an entry, with `*.example.com`
 * wildcards and optional ports. The dashboard is no site on that list: a test
 * ({@see WidgetTestAccess}) and the signed-in owner's internal chat skip the
 * check.
 */
final readonly class WidgetDomainGuard
{
    public function __construct(
        private Security $security,
        private LoggerInterface $logger,
        private WidgetOriginValidator $origins,
        private WidgetTestAccess $testAccess,
    ) {
    }

    /**
     * @throws WidgetRequestRefused when the requesting host may not use the
     *                              widget, a test is asked for without the right to,
     *                              or the internal chat without a sign-in
     */
    public function check(Widget $widget, Request $request): void
    {
        // Asked first: a sign-in that ran out is renewed by the dashboard,
        // which must not hear that the domain is wrong.
        if ($this->testAccess->isGranted($request, $widget) || $this->isOwnersInternalChat($request, $widget)) {
            return;
        }

        $allowedDomains = $widget->getConfig()['allowedDomains'] ?? [];
        if (empty($allowedDomains)) {
            return;
        }

        $host = $this->origins->extractHostFromRequest($request);
        if (!$host) {
            throw WidgetRequestRefused::json(['error' => 'Domain not allowed', 'reason' => 'missing_host'], Response::HTTP_FORBIDDEN);
        }

        if (!$this->origins->isHostAllowed($host, $allowedDomains)) {
            $this->logger->warning('Widget request blocked by domain whitelist', [
                'host' => $host,
                'allowed_domains' => $allowedDomains,
            ]);

            throw WidgetRequestRefused::json(['error' => 'Domain not allowed', 'reason' => 'domain_not_whitelisted'], Response::HTTP_FORBIDDEN);
        }
    }

    /**
     * @throws WidgetRequestRefused when nobody is signed in
     */
    private function isOwnersInternalChat(Request $request, Widget $widget): bool
    {
        if (!WidgetInternalChat::isRequested($request)) {
            return false;
        }
        $user = $this->security->getUser();
        if (!$user instanceof User) {
            throw WidgetInternalChat::signInRequired();
        }

        return $user->getId() === $widget->getOwnerId();
    }
}
