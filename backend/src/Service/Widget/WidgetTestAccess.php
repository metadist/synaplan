<?php

declare(strict_types=1);

namespace App\Service\Widget;

use App\Entity\User;
use App\Entity\Widget;
use App\Service\Iam\AccessGate;
use App\Service\Iam\Permission;
use App\Service\Iam\ResourceKind\WidgetKind;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Who may test a widget: its owner and the people it is shared with. The
 * test tab promises that a test is deleted, so a request that asks for test
 * mode is either a test or refused. It never turns into a visitor's session,
 * which would be kept.
 */
final readonly class WidgetTestAccess
{
    private const HEADER = 'X-Widget-Test-Mode';

    public function __construct(
        private Security $security,
        private AccessGate $accessGate,
    ) {
    }

    public static function isRequested(Request $request): bool
    {
        return 'true' === $request->headers->get(self::HEADER);
    }

    public static function signInRequired(): WidgetRequestRefused
    {
        return WidgetRequestRefused::json(['error' => 'Not authenticated', 'reason' => 'test_mode_sign_in'], Response::HTTP_UNAUTHORIZED);
    }

    /**
     * @return bool whether this request opens a test session
     *
     * @throws WidgetRequestRefused when it asks for one without the right to
     */
    public function isGranted(Request $request, Widget $widget): bool
    {
        if (!self::isRequested($request)) {
            return false;
        }

        $user = $this->security->getUser();
        if (!$user instanceof User) {
            throw self::signInRequired();
        }
        if (!$this->mayTest($user, $widget)) {
            throw WidgetRequestRefused::json(['error' => 'Access denied'], Response::HTTP_FORBIDDEN);
        }

        return true;
    }

    public function mayTest(User $user, Widget $widget): bool
    {
        return $user->getId() === $widget->getOwnerId()
            || $this->accessGate->decide($user, WidgetKind::KEY, (string) $widget->getId(), Permission::Read);
    }
}
