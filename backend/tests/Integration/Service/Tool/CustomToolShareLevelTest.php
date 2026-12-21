<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Tool;

use App\Entity\CustomTool;
use App\Entity\Group;
use App\Entity\GroupMember;
use App\Entity\Share;
use App\Entity\User;
use App\Repository\ConfigRepository;
use App\Service\Iam\IamConfig;
use App\Service\Iam\Permission;
use App\Service\Iam\ResourceKind\ToolResourceKind;
use App\Service\Tool\Custom\HttpToolExecutor;
use App\Service\Tool\Custom\InvalidToolTemplateException;
use App\Service\Tool\Source\CustomToolSource;
use App\Service\Tool\ToolDescriptor;
use App\Service\Tool\ToolsConfig;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A shared custom tool is a tool of the other account only from `use` on,
 * like every other shared thing that can be run. A `read` share shows it.
 */
final class CustomToolShareLevelTest extends KernelTestCase
{
    private EntityManagerInterface $em;

    private User $owner;

    private User $other;

    private CustomTool $tool;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->owner = $this->account('owner');
        $this->other = $this->account('other');

        $config = self::getContainer()->get(ConfigRepository::class);
        $config->setValue(0, IamConfig::CONFIG_GROUP, IamConfig::KEY_GROUPS_ENABLED, '1');
        $config->setValue(0, IamConfig::CONFIG_GROUP, IamConfig::KEY_SHARING_ENABLED, '1');
        $config->setValue(0, IamConfig::CONFIG_GROUP, IamConfig::KEY_EVERYONE_SHARES, IamConfig::EVERYONE_SHARES_ANY_OWNER);
        $config->setValue(0, ToolsConfig::CONFIG_GROUP, ToolsConfig::KEY_CUSTOM_HTTP_ENABLED, '1');

        $this->tool = new CustomTool((int) $this->owner->getId(), 'order_status_'.bin2hex(random_bytes(3)), 'Order status');
        $this->tool->setSpec(['method' => 'GET', 'url' => 'https://example.com/orders/{{input.id}}']);
        $this->tool->setEnabled(true);
        $this->em->persist($this->tool);
        $this->em->flush();
    }

    /**
     * @return iterable<string, array{string, Permission, bool}>
     */
    public static function shares(): iterable
    {
        foreach ([Share::SUBJECT_USER, Share::SUBJECT_GROUP, Share::SUBJECT_EVERYONE] as $subject) {
            yield $subject.', read' => [$subject, Permission::Read, false];
            yield $subject.', use' => [$subject, Permission::Use, true];
            yield $subject.', edit' => [$subject, Permission::Edit, true];
        }
    }

    #[DataProvider('shares')]
    public function testASharedToolIsTheOthersToolFromUseOn(string $subject, Permission $permission, bool $offered): void
    {
        $this->share($subject, $permission);

        self::assertSame($offered, in_array($this->tool->registryName(), $this->toolsOf($this->other), true));
        self::assertContains($this->tool->registryName(), $this->toolsOf($this->owner), 'The owner keeps the tool either way.');
    }

    public function testWithoutAShareTheToolIsNobodyElses(): void
    {
        self::assertNotContains($this->tool->registryName(), $this->toolsOf($this->other));
    }

    public function testWhileSharingIsOffAShareBringsNoTool(): void
    {
        $this->share(Share::SUBJECT_USER, Permission::Use);
        self::getContainer()->get(ConfigRepository::class)->setValue(0, IamConfig::CONFIG_GROUP, IamConfig::KEY_SHARING_ENABLED, '0');

        self::assertNotContains($this->tool->registryName(), $this->toolsOf($this->other));
    }

    #[DataProvider('refusedCallers')]
    public function testACallIsRefusedBeforeAnythingIsSent(?Permission $shared): void
    {
        if (null !== $shared) {
            $this->share(Share::SUBJECT_USER, $shared);
        }

        try {
            self::getContainer()->get(HttpToolExecutor::class)->execute($this->tool, ['id' => '7'], (int) $this->other->getId());
            self::fail('The call was not refused.');
        } catch (InvalidToolTemplateException $e) {
            self::assertSame('This tool is not available', $e->getMessage());
        }
    }

    /**
     * @return iterable<string, array{Permission|null}>
     */
    public static function refusedCallers(): iterable
    {
        yield 'no share' => [null];
        yield 'a read share' => [Permission::Read];
    }

    public function testACallWithoutAnActorIsRefused(): void
    {
        $this->expectException(InvalidToolTemplateException::class);
        $this->expectExceptionMessage('This tool is not available');

        self::getContainer()->get(HttpToolExecutor::class)->execute($this->tool, ['id' => '7'], 0);
    }

    /**
     * @return list<string> the registry names of the account's custom tools
     */
    private function toolsOf(User $user): array
    {
        return array_map(
            static fn (ToolDescriptor $tool): string => $tool->name,
            self::getContainer()->get(CustomToolSource::class)->describe((int) $user->getId()),
        );
    }

    private function share(string $subject, Permission $permission): void
    {
        $subjectId = match ($subject) {
            Share::SUBJECT_USER => (int) $this->other->getId(),
            Share::SUBJECT_GROUP => $this->groupOfTheOther(),
            default => 0,
        };
        $share = (new Share())
            ->setResourceKind(ToolResourceKind::KEY)
            ->setResourceId((string) $this->tool->getId())
            ->setSubjectType($subject)
            ->setSubjectId($subjectId)
            ->setPermission($permission->value)
            ->setGrantedBy((int) $this->owner->getId());
        $this->em->persist($share);
        $this->em->flush();
    }

    private function groupOfTheOther(): int
    {
        $group = new Group();
        $group->setName('Tool users');
        $group->setSlug('tool-users-'.bin2hex(random_bytes(4)));
        $this->em->persist($group);
        $this->em->flush();
        $member = new GroupMember((int) $group->getId(), (int) $this->other->getId());
        $member->setRole(GroupMember::ROLE_MEMBER);
        $this->em->persist($member);
        $this->em->flush();

        return (int) $group->getId();
    }

    private function account(string $label): User
    {
        $user = new User();
        $user->setMail($label.'-'.bin2hex(random_bytes(5)).'@example.test');
        $user->setType('WEB');
        $user->setProviderId('local');
        $user->setPw('dummy_hash');
        $user->setUserLevel('NEW');
        $user->setEmailVerified(true);
        $user->setCreated(date('Y-m-d H:i:s'));
        $user->setUserDetails([]);
        $user->setPaymentDetails([]);
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }
}
