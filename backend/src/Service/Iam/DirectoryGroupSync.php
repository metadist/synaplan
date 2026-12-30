<?php

declare(strict_types=1);

namespace App\Service\Iam;

use App\Entity\Group;
use App\Entity\GroupMember;
use App\Entity\User;
use App\Repository\GroupMemberRepository;
use App\Repository\GroupRepository;
use App\Service\Auth\OidcClaimResolver;
use App\Service\Auth\Provider\OidcProvider;
use App\Service\Auth\Provider\OidcProviders;
use App\Service\Project\Sharing\ProjectDepartures;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Upserts directory groups from an OIDC claim and reconciles this user's
 * directory memberships. Manual memberships are never touched.
 */
final readonly class DirectoryGroupSync
{
    public const BEARER_THROTTLE_SECONDS = 300;

    public function __construct(
        private IamConfig $iamConfig,
        private OidcClaimResolver $claimResolver,
        private GroupRepository $groupRepository,
        private GroupMemberRepository $groupMemberRepository,
        private AuditLogWriter $auditLogWriter,
        private LoggerInterface $logger,
        private OidcProviders $providers,
        #[Autowire(lazy: true)] private ProjectDepartures $departures,
    ) {
    }

    /**
     * Browser login (a refresh token is present) always syncs. The bearer
     * path runs on every request, so it is skipped when lastSeen is younger
     * than {@see self::BEARER_THROTTLE_SECONDS}.
     */
    public function shouldRun(User $user, ?string $refreshToken, int $lastSeenAt): bool
    {
        if (!$this->iamConfig->isDirectorySyncEnabled((int) $user->getId())) {
            return false;
        }
        if (null !== $refreshToken && '' !== $refreshToken) {
            return true;
        }

        return $lastSeenAt <= time() - self::BEARER_THROTTLE_SECONDS;
    }

    /**
     * @param array<string, mixed> $claims
     */
    public function sync(User $user, array $claims, string $ip = ''): void
    {
        $userId = (int) $user->getId();
        if (!$this->iamConfig->isDirectorySyncEnabled($userId)) {
            return;
        }

        $main = $this->providers->main();
        $issuer = $this->claimResolver->issuer($claims, $main?->client->discoveryUrl ?? '');
        $paths = $this->claimResolver->paths($this->iamConfig->directoryGroupsClaim($userId), $main?->client->id ?? '');
        $this->reconcile($userId, 'oidc:'.$issuer, $this->claimResolver->values($claims, $paths), $ip);
    }

    /**
     * A sign-in partner's groups: only from the partner's own claim, and
     * under the partner's issuer, so a group of the same name from the main
     * provider or from another partner stays another group. Without a claim
     * the partner brings no groups, and the ones an earlier claim brought
     * are taken away at the next sign-in. A claim value matches a group only
     * when its id and its issuer are the same byte for byte: the group key
     * ignores case and accents, and `admins` must not open the partner's
     * `Admins`, nor `…/cafe` another partner's `…/café`.
     *
     * @param array<string, mixed> $claims
     */
    public function syncPartner(User $user, array $claims, OidcProvider $partner, string $ip = ''): void
    {
        $userId = (int) $user->getId();
        $issuer = $partner->client->issuer;
        if (null === $issuer || !$this->iamConfig->isDirectorySyncEnabled($userId)) {
            return;
        }

        $values = [];
        if ('' !== $partner->groupsClaim) {
            $values = $this->claimResolver->values($claims, $this->claimResolver->paths($partner->groupsClaim, $this->claimResolver->literal($partner->client->id)));
        }
        $this->reconcile($userId, 'oidc:'.$issuer, $values, $ip, exactIds: true);
    }

    /**
     * @param list<string> $externalIds
     */
    private function reconcile(int $userId, string $source, array $externalIds, string $ip, bool $exactIds = false): void
    {
        $names = $this->iamConfig->directoryGroupNames($userId);

        $desiredGroupIds = [];
        foreach ($externalIds as $externalId) {
            // A claim value that does not fit the identity column cannot be
            // matched reliably on the next login, so it is skipped rather than
            // truncated into a collision with another group.
            if ('' === trim($externalId) || mb_strlen($externalId) > Group::EXTERNAL_ID_MAX_LENGTH) {
                $this->logger->warning('Directory group claim skipped: value empty or too long', [
                    'source' => $source,
                    'length' => mb_strlen($externalId),
                ]);
                continue;
            }
            $group = $this->upsertDirectoryGroup($source, $externalId, $names[$externalId] ?? $externalId, $exactIds);
            if (null !== $group) {
                $desiredGroupIds[(int) $group->getId()] = $group;
            }
        }

        $left = [];
        $existing = $this->groupMemberRepository->findDirectoryByUserId($userId);
        foreach ($existing as $member) {
            $groupId = $member->getGroupId();
            if (isset($desiredGroupIds[$groupId])) {
                unset($desiredGroupIds[$groupId]);
                continue;
            }
            $this->groupMemberRepository->remove($member);
            $left[] = $groupId;
            $this->auditLogWriter->record(
                $userId,
                'directory.sync',
                'group',
                (string) $groupId,
                ['change' => 'remove', 'targetUserId' => $userId],
                $ip,
            );
        }

        foreach ($desiredGroupIds as $groupId => $group) {
            if (null !== $this->groupMemberRepository->findMembership($groupId, $userId)) {
                continue;
            }
            $member = new GroupMember($groupId, $userId);
            $member->setSource(GroupMember::SOURCE_DIRECTORY);
            $member->setRole(GroupMember::ROLE_MEMBER);
            $this->groupMemberRepository->save($member);
            $this->auditLogWriter->record(
                $userId,
                'directory.sync',
                'group',
                (string) $groupId,
                ['change' => 'add', 'targetUserId' => $userId, 'name' => $group->getName()],
                $ip,
            );
        }
        // After the new groups are in: one of them may lead into the same project.
        foreach ($left as $groupId) {
            $this->departures->settleAll($this->departures->projectsOfGroup($groupId));
        }
    }

    private function upsertDirectoryGroup(string $source, string $externalId, string $displayName, bool $exactIds): ?Group
    {
        $displayName = trim($displayName);
        if ('' === $displayName) {
            $displayName = $externalId;
        }
        if (mb_strlen($displayName) > Group::NAME_MAX_LENGTH) {
            $displayName = rtrim(mb_substr($displayName, 0, Group::NAME_MAX_LENGTH - 1)).'…';
        }

        $existing = $this->groupRepository->findOneByExternal($source, $externalId);
        if ($existing instanceof Group && !self::sameKey($existing, $source, $externalId, $exactIds)) {
            $this->logger->warning('Directory group claim skipped: it differs from a known group only in case or accents', [
                'source' => $source,
                'group' => $existing->getId(),
            ]);

            return null;
        }
        if ($existing instanceof Group) {
            if ($existing->getName() !== $displayName) {
                $existing->setName($displayName);
                $this->groupRepository->save($existing);
            }

            return $existing;
        }

        $group = new Group();
        $group->setName($displayName);
        $group->setSlug($this->uniqueDirectorySlug($displayName));
        $group->setKind(Group::KIND_DIRECTORY);
        $group->setExternalSource($source);
        $group->setExternalId($externalId);
        $this->groupRepository->save($group);

        return $group;
    }

    /**
     * The group key ignores case and accents, so the row found may belong to
     * another issuer. A partner's group must match byte for byte. The main
     * provider's may differ in case, as it always could, but not in accents:
     * a group of `/café` is never one of `/cafe`.
     */
    private static function sameKey(Group $existing, string $source, string $externalId, bool $exactIds): bool
    {
        if ($exactIds) {
            return $existing->getExternalId() === $externalId && $existing->getExternalSource() === $source;
        }

        return mb_strtolower((string) $existing->getExternalSource()) === mb_strtolower($source);
    }

    private function uniqueDirectorySlug(string $name): string
    {
        $base = 'dir-'.$this->slugify($name);
        $slug = $base;
        $n = 2;
        while (null !== $this->groupRepository->findOneBySlug($slug)) {
            $slug = $base.'-'.$n;
            ++$n;
        }

        return $slug;
    }

    private function slugify(string $name): string
    {
        $slug = strtolower(trim($name));
        $slug = preg_replace('/[^a-z0-9]+/', '-', $slug) ?? '';
        $slug = trim($slug, '-');
        if ('' === $slug) {
            $slug = 'group';
        }
        if (strlen($slug) > 110) {
            $slug = rtrim(substr($slug, 0, 110), '-');
        }

        return $slug;
    }
}
