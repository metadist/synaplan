<?php

declare(strict_types=1);

namespace App\Service\Iam\Partner;

use App\Entity\Partner;
use App\Entity\User;
use App\Repository\PartnerCustomerRepository;
use App\Repository\PartnerRepository;
use App\Repository\UserRepository;
use App\Service\Iam\IamConfig;
use Psr\Log\LoggerInterface;

/**
 * What the three audiences read of the partner registry: the operator sees
 * everything, a distributor sees numbers per partner and no account, and a
 * partner's manager sees the partner's own customers.
 */
final readonly class PartnerDirectory
{
    public const PER_PAGE_DEFAULT = 50;
    public const PER_PAGE_MAX = 200;

    private const SECONDS_PER_DAY = 86_400;

    public function __construct(
        private PartnerRepository $partners,
        private PartnerCustomerRepository $links,
        private PartnerRegistry $registry,
        private UserRepository $users,
        private IamConfig $iam,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Every partner with its numbers, for an administrator. The partners
     * of the environment are written first, so the list shows them without
     * a command.
     *
     * @return list<array<string, mixed>>
     */
    public function all(): array
    {
        try {
            $this->registry->sync();
        } catch (\Throwable $e) {
            $this->logger->error('Partners of the environment could not be written before listing them', ['exception' => $e]);
        }

        $partners = $this->partners->ordered();
        $numbers = $this->counts($partners);
        $distributors = $this->distributors($partners);

        return array_map(
            fn (Partner $partner): array => $this->row($partner, $numbers, $distributors),
            $partners,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function one(Partner $partner): array
    {
        return $this->row($partner, $this->counts([$partner]), $this->distributors([$partner]));
    }

    /**
     * The numbers a distributor sees: one row per partner and a totals row.
     * No account, no address and no id is in the answer.
     *
     * @param list<Partner> $partners
     *
     * @return array{partners: list<array{slug: string, name: string, status: string, customers: int, activeCustomers: int}>, totals: array{partners: int, customers: int, activeCustomers: int}, activeDays: int}
     */
    public function numbers(array $partners): array
    {
        $counts = $this->counts($partners);
        $rows = [];
        $totals = ['partners' => count($partners), 'customers' => 0, 'activeCustomers' => 0];
        foreach ($partners as $partner) {
            $count = $counts[(int) $partner->getId()] ?? ['customers' => 0, 'activeCustomers' => 0];
            $rows[] = [
                'slug' => $partner->getSlug(),
                'name' => $partner->getName(),
                'status' => $partner->getStatus(),
                'customers' => $count['customers'],
                'activeCustomers' => $count['activeCustomers'],
            ];
            $totals['customers'] += $count['customers'];
            $totals['activeCustomers'] += $count['activeCustomers'];
        }

        return ['partners' => $rows, 'totals' => $totals, 'activeDays' => $this->iam->partnersActiveDays()];
    }

    /**
     * One page of a partner's customers, ordered by address.
     *
     * @param bool $withIds an administrator gets the account id and who gave a manager role; a partner's manager does not
     *
     * @return array{users: list<array<string, mixed>>, total: int, page: int, perPage: int}
     */
    public function people(Partner $partner, int $page, int $perPage, bool $withIds): array
    {
        $page = max(1, $page);
        $perPage = $perPage < 1 ? self::PER_PAGE_DEFAULT : min($perPage, self::PER_PAGE_MAX);
        $partnerId = (int) $partner->getId();

        $users = [];
        foreach ($this->links->people($partnerId, $perPage, ($page - 1) * $perPage) as $row) {
            $user = [
                'email' => $row['email'],
                'name' => self::nameFrom($row['details']),
                'status' => $row['status'],
                'via' => $row['via'],
                'role' => $row['role'],
                'joined' => $row['linked'],
                'lastActive' => $row['lastActive'] > 0 ? $row['lastActive'] : null,
            ];
            if ($withIds) {
                $user = ['id' => $row['id']] + $user + ['roleVia' => $row['roleVia']];
            }
            $users[] = $user;
        }

        return ['users' => $users, 'total' => $this->links->countOf($partnerId), 'page' => $page, 'perPage' => $perPage];
    }

    /**
     * @param list<Partner> $partners
     *
     * @return array<int, array{customers: int, activeCustomers: int, managers: int, doors: array<string, int>}>
     */
    private function counts(array $partners): array
    {
        $ids = array_map(static fn (Partner $partner): int => (int) $partner->getId(), $partners);

        return $this->links->numbers($ids, time() - $this->iam->partnersActiveDays() * self::SECONDS_PER_DAY);
    }

    /**
     * @param list<Partner> $partners
     *
     * @return array<int, User> the distributors' accounts by id
     */
    private function distributors(array $partners): array
    {
        $ids = array_values(array_unique(array_filter(array_map(
            static fn (Partner $partner): ?int => $partner->getDistributorId(),
            $partners,
        ))));
        $accounts = [];
        foreach ([] === $ids ? [] : $this->users->findBy(['id' => $ids]) as $user) {
            $accounts[(int) $user->getId()] = $user;
        }

        return $accounts;
    }

    /**
     * @param array<int, array{customers: int, activeCustomers: int, managers: int, doors: array<string, int>}> $numbers
     * @param array<int, User>                                                                                  $distributors
     *
     * @return array<string, mixed>
     */
    private function row(Partner $partner, array $numbers, array $distributors): array
    {
        $count = $numbers[(int) $partner->getId()] ?? ['customers' => 0, 'activeCustomers' => 0, 'managers' => 0, 'doors' => []];
        $distributor = $distributors[(int) $partner->getDistributorId()] ?? null;
        $signIn = $this->registry->signInOf($partner);

        return [
            'id' => (int) $partner->getId(),
            'slug' => $partner->getSlug(),
            'name' => $partner->getName(),
            'status' => $partner->getStatus(),
            'affiliateRef' => $partner->getAffiliateRef(),
            'locked' => $this->registry->isLocked($partner),
            'distributor' => null === $distributor ? null : [
                'id' => (int) $distributor->getId(),
                'email' => (string) $distributor->getMail(),
                'signsInThrough' => $distributor->getOidcPartner(),
            ],
            'signIn' => null === $signIn ? null : [
                'enabled' => $signIn->enabled,
                'listed' => $signIn->listed,
                'managerRole' => $signIn->manager->role,
            ],
            'customers' => $count['customers'],
            'activeCustomers' => $count['activeCustomers'],
            'managers' => $count['managers'],
            'doors' => (object) $count['doors'],
            'created' => $partner->getCreated(),
            'updated' => $partner->getUpdated(),
        ];
    }

    /** The name a profile or a directory sign-in stored, or an empty string. */
    private static function nameFrom(string $details): string
    {
        $data = json_decode($details, true);
        if (!is_array($data)) {
            return '';
        }
        $read = static function (array $keys) use ($data): string {
            foreach ($keys as $key) {
                if (is_string($data[$key] ?? null) && '' !== trim($data[$key])) {
                    return trim($data[$key]);
                }
            }

            return '';
        };
        $full = $read(['full_name', 'fullName', 'display_name']);

        return '' !== $full ? $full : trim($read(['first_name', 'firstName']).' '.$read(['last_name', 'lastName']));
    }
}
