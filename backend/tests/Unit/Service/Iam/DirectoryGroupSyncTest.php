<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Iam;

use App\Entity\Group;
use App\Entity\GroupMember;
use App\Entity\User;
use App\Repository\GroupMemberRepository;
use App\Repository\GroupRepository;
use App\Service\Auth\OidcClaimResolver;
use App\Service\Auth\Provider\OidcProvider;
use App\Service\Iam\AuditLogWriter;
use App\Service\Iam\DirectoryGroupSync;
use App\Service\Iam\IamConfig;
use App\Service\Project\Sharing\ProjectDepartures;
use App\Tests\Support\OidcProvidersFixture;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class DirectoryGroupSyncTest extends TestCase
{
    private IamConfig&MockObject $iamConfig;
    private GroupRepository&MockObject $groups;
    private GroupMemberRepository&MockObject $members;
    private AuditLogWriter&MockObject $audit;
    private DirectoryGroupSync $sync;
    private ProjectDepartures&MockObject $departures;

    protected function setUp(): void
    {
        $this->iamConfig = $this->createMock(IamConfig::class);
        $this->groups = $this->createMock(GroupRepository::class);
        $this->members = $this->createMock(GroupMemberRepository::class);
        $this->audit = $this->createMock(AuditLogWriter::class);
        $this->departures = $this->createMock(ProjectDepartures::class);
        $this->sync = new DirectoryGroupSync(
            $this->iamConfig,
            new OidcClaimResolver(),
            $this->groups,
            $this->members,
            $this->audit,
            new NullLogger(),
            OidcProvidersFixture::main('https://idp.example/realms/synaplan/.well-known/openid-configuration', 'synaplan'),
            $this->departures,
        );
    }

    public function testNoopWhenSyncOff(): void
    {
        $this->iamConfig->method('isDirectorySyncEnabled')->willReturn(false);
        $this->groups->expects(self::never())->method('findOneByExternal');
        $this->groups->expects(self::never())->method('save');
        $this->members->expects(self::never())->method('save');
        $this->audit->expects(self::never())->method('record');

        $this->sync->sync($this->userWithId(4), [
            'sub' => 's1',
            'iss' => 'https://idp.example/realms/synaplan',
            'groups' => ['sales'],
        ]);
        self::assertFalse($this->sync->shouldRun($this->userWithId(4), 'refresh', 0));
    }

    public function testShouldRunAlwaysOnBrowserLogin(): void
    {
        $this->iamConfig->method('isDirectorySyncEnabled')->willReturn(true);

        self::assertTrue($this->sync->shouldRun($this->userWithId(4), 'refresh-token', time()));
    }

    public function testBearerThrottleSkipsRecentLastSeen(): void
    {
        $this->iamConfig->method('isDirectorySyncEnabled')->willReturn(true);

        self::assertFalse($this->sync->shouldRun($this->userWithId(4), null, time() - 10));
        self::assertTrue($this->sync->shouldRun($this->userWithId(4), null, time() - 400));
    }

    public function testUpsertBySourceAndExternalIdAndLeavesManualRows(): void
    {
        $this->iamConfig->method('isDirectorySyncEnabled')->willReturn(true);
        $this->iamConfig->method('directoryGroupsClaim')->willReturn('groups');
        $this->iamConfig->method('directoryGroupNames')->willReturn(['sales' => 'Sales']);

        $group = new Group();
        $group->setName('Sales');
        $ref = new \ReflectionProperty(Group::class, 'id');
        $ref->setValue($group, 11);

        $this->groups->expects(self::once())
            ->method('findOneByExternal')
            ->with('oidc:https://idp.example/realms/synaplan', 'sales')
            ->willReturn($group);

        $manual = new GroupMember(99, 4);
        $manual->setSource(GroupMember::SOURCE_MANUAL);
        $staleDirectory = new GroupMember(12, 4);
        $staleDirectory->setSource(GroupMember::SOURCE_DIRECTORY);

        $this->members->method('findDirectoryByUserId')->willReturn([$staleDirectory]);
        $this->members->method('findMembership')->willReturn($manual);
        $this->members->expects(self::once())->method('remove')->with($staleDirectory);
        // The projects of the group they are no longer in are cleared up.
        $this->departures->expects(self::once())->method('projectsOfGroup')->with(12)->willReturn(['project-uuid']);
        $this->departures->expects(self::once())->method('settleAll')->with(['project-uuid']);
        $this->members->expects(self::never())->method('save');
        $this->audit->expects(self::once())
            ->method('record')
            ->with(4, 'directory.sync', 'group', '12', self::callback(static function (array $subject): bool {
                return 'remove' === ($subject['change'] ?? null);
            }), '');

        $this->sync->sync($this->userWithId(4), [
            'sub' => 's1',
            'iss' => 'https://idp.example/realms/synaplan',
            'groups' => ['sales'],
        ]);
    }

    public function testRolesUnchangedWhenSyncOn(): void
    {
        $this->iamConfig->method('isDirectorySyncEnabled')->willReturn(true);
        $this->iamConfig->method('directoryGroupsClaim')->willReturn('groups');
        $this->iamConfig->method('directoryGroupNames')->willReturn([]);
        $this->groups->method('findOneByExternal')->willReturn(null);
        $this->groups->method('findOneBySlug')->willReturn(null);
        $this->groups->method('save')->willReturnCallback(static function (Group $group): void {
            $ref = new \ReflectionProperty(Group::class, 'id');
            $ref->setValue($group, 21);
        });
        $this->members->method('findDirectoryByUserId')->willReturn([]);
        $this->members->method('findMembership')->willReturn(null);
        $this->members->expects(self::once())->method('save');

        $user = $this->userWithId(4);
        $user->setUserLevel('ADMIN');
        $this->sync->sync($user, [
            'sub' => 's1',
            'iss' => 'https://idp.example/realms/synaplan',
            'groups' => ['sales'],
            'realm_access' => ['roles' => ['admin']],
        ]);

        self::assertSame('ADMIN', $user->getUserLevel());
    }

    public function testOversizedClaimIsSkippedAndLongNameIsTruncated(): void
    {
        $this->iamConfig->method('isDirectorySyncEnabled')->willReturn(true);
        $this->iamConfig->method('directoryGroupsClaim')->willReturn('groups');
        $longName = str_repeat('Vertrieb ', 30);
        $this->iamConfig->method('directoryGroupNames')->willReturn(['sales' => $longName]);
        $this->groups->method('findOneByExternal')->willReturn(null);
        $this->groups->method('findOneBySlug')->willReturn(null);

        $saved = [];
        $this->groups->method('save')->willReturnCallback(static function (Group $group) use (&$saved): void {
            $ref = new \ReflectionProperty(Group::class, 'id');
            $ref->setValue($group, 31);
            $saved[] = $group;
        });
        $this->members->method('findDirectoryByUserId')->willReturn([]);
        $this->members->method('findMembership')->willReturn(null);

        $this->sync->sync($this->userWithId(4), [
            'sub' => 's1',
            'iss' => 'https://idp.example/realms/synaplan',
            'groups' => ['sales', str_repeat('x', Group::EXTERNAL_ID_MAX_LENGTH + 1), ''],
        ]);

        self::assertCount(1, $saved, 'only the well-formed claim creates a group');
        self::assertSame('sales', $saved[0]->getExternalId());
        self::assertLessThanOrEqual(Group::NAME_MAX_LENGTH, mb_strlen($saved[0]->getName()));
    }

    public function testAPartnersGroupsComeFromItsClaimUnderItsIssuer(): void
    {
        $this->iamConfig->method('isDirectorySyncEnabled')->willReturn(true);
        $this->iamConfig->expects(self::never())->method('directoryGroupsClaim');
        $this->iamConfig->method('directoryGroupNames')->willReturn([]);
        $this->groups->expects(self::once())
            ->method('findOneByExternal')
            ->with('oidc:https://login.acme.example/realms/main', 'sales')
            ->willReturn(null);
        $this->groups->method('findOneBySlug')->willReturn(null);
        $this->members->method('findDirectoryByUserId')->willReturn([]);
        $this->members->method('findMembership')->willReturn(null);

        $this->sync->syncPartner($this->userWithId(4), [
            'sub' => 's1',
            'iss' => 'https://login.acme.example/realms/main',
            'groups' => ['sales'],
            'team' => ['ignored'],
        ], OidcProvider::partner('acme', 'ACME', 'https://login.acme.example/realms/main', 'synaplan', 'test-partner-secret', groupsClaim: 'groups'));
    }

    public function testAPartnerWithoutAGroupsClaimBringsNoGroupsAndTakesBackEarlierOnes(): void
    {
        $this->iamConfig->method('isDirectorySyncEnabled')->willReturn(true);
        $this->iamConfig->method('directoryGroupNames')->willReturn([]);
        $this->groups->expects(self::never())->method('findOneByExternal');
        $earlier = new GroupMember(12, 4);
        $earlier->setSource(GroupMember::SOURCE_DIRECTORY);
        $this->members->expects(self::once())->method('findDirectoryByUserId')->with(4)->willReturn([$earlier]);
        $this->members->expects(self::once())->method('remove')->with($earlier);
        $this->members->expects(self::never())->method('save');

        // The partner had a groups claim before; it was cleared since.
        $this->sync->syncPartner($this->userWithId(4), [
            'sub' => 's1',
            'groups' => ['sales'],
        ], OidcProvider::partner('acme', 'ACME', 'https://login.acme.example/realms/main', 'synaplan', 'test-partner-secret'));
    }

    public function testAPartnerClaimMatchesAGroupOnlyByteForByte(): void
    {
        $this->iamConfig->method('isDirectorySyncEnabled')->willReturn(true);
        $this->iamConfig->method('directoryGroupNames')->willReturn([]);
        $admins = new Group();
        $admins->setName('Admins');
        $admins->setKind(Group::KIND_DIRECTORY);
        $admins->setExternalSource('oidc:https://login.acme.example/realms/main');
        $admins->setExternalId('Admins');
        (new \ReflectionProperty(Group::class, 'id'))->setValue($admins, 31);
        // The database key ignores case, so the lookup finds `Admins` for `admins`.
        $this->groups->method('findOneByExternal')->willReturn($admins);
        $this->members->method('findDirectoryByUserId')->willReturn([]);
        $this->members->expects(self::never())->method('save');
        $this->groups->expects(self::never())->method('save');

        $this->sync->syncPartner($this->userWithId(4), [
            'sub' => 's1',
            'groups' => ['admins'],
        ], OidcProvider::partner('acme', 'ACME', 'https://login.acme.example/realms/main', 'synaplan', 'test-partner-secret', groupsClaim: 'groups'));
    }

    public function testAPartnerNeverJoinsAGroupOfAnIssuerThatDiffersOnlyInAccents(): void
    {
        $this->iamConfig->method('isDirectorySyncEnabled')->willReturn(true);
        $this->iamConfig->method('directoryGroupNames')->willReturn([]);
        $other = new Group();
        $other->setName('sales');
        $other->setKind(Group::KIND_DIRECTORY);
        $other->setExternalSource('oidc:https://login.example/realms/café');
        $other->setExternalId('sales');
        (new \ReflectionProperty(Group::class, 'id'))->setValue($other, 33);
        // The key ignores accents too, so the lookup for `…/cafe` finds `…/café`.
        $this->groups->method('findOneByExternal')->willReturn($other);
        $this->members->method('findDirectoryByUserId')->willReturn([]);
        $this->members->expects(self::never())->method('save');

        $this->sync->syncPartner($this->userWithId(4), [
            'sub' => 's1',
            'groups' => ['sales'],
        ], OidcProvider::partner('cafe', 'Cafe', 'https://login.example/realms/cafe', 'synaplan', 'test-partner-secret', groupsClaim: 'groups'));
    }

    public function testTheMainProviderStillReusesAGroupWhoseIdChangedCase(): void
    {
        $this->iamConfig->method('isDirectorySyncEnabled')->willReturn(true);
        $this->iamConfig->method('directoryGroupsClaim')->willReturn('groups');
        $this->iamConfig->method('directoryGroupNames')->willReturn([]);
        $sales = new Group();
        $sales->setName('Sales');
        $sales->setKind(Group::KIND_DIRECTORY);
        $sales->setExternalSource('oidc:https://idp.example/realms/synaplan');
        $sales->setExternalId('Sales');
        (new \ReflectionProperty(Group::class, 'id'))->setValue($sales, 32);
        $this->groups->method('findOneByExternal')->willReturn($sales);
        $this->members->method('findDirectoryByUserId')->willReturn([]);
        $this->members->method('findMembership')->willReturn(null);
        $this->members->expects(self::once())->method('save')->with(self::callback(
            static fn (GroupMember $member): bool => 32 === $member->getGroupId(),
        ));

        $this->sync->sync($this->userWithId(4), [
            'sub' => 's1',
            'iss' => 'https://idp.example/realms/synaplan',
            'groups' => ['sales'],
        ]);
    }

    public function testTheMainProviderNeverJoinsAGroupOfAnIssuerThatDiffersInAccents(): void
    {
        $this->iamConfig->method('isDirectorySyncEnabled')->willReturn(true);
        $this->iamConfig->method('directoryGroupsClaim')->willReturn('groups');
        $this->iamConfig->method('directoryGroupNames')->willReturn([]);
        $partnerGroup = new Group();
        $partnerGroup->setName('sales');
        $partnerGroup->setKind(Group::KIND_DIRECTORY);
        $partnerGroup->setExternalSource('oidc:https://idp.example/realms/synaplán');
        $partnerGroup->setExternalId('sales');
        (new \ReflectionProperty(Group::class, 'id'))->setValue($partnerGroup, 34);
        // A partner's group under `…/synaplán`; the key finds it for `…/synaplan`.
        $this->groups->method('findOneByExternal')->willReturn($partnerGroup);
        $this->members->method('findDirectoryByUserId')->willReturn([]);
        $this->members->expects(self::never())->method('save');
        $this->groups->expects(self::never())->method('save');

        $this->sync->sync($this->userWithId(4), [
            'sub' => 's1',
            'iss' => 'https://idp.example/realms/synaplan',
            'groups' => ['sales'],
        ]);
    }

    public function testTheMainProviderStillReusesAGroupWhoseIssuerChangedCase(): void
    {
        $this->iamConfig->method('isDirectorySyncEnabled')->willReturn(true);
        $this->iamConfig->method('directoryGroupsClaim')->willReturn('groups');
        $this->iamConfig->method('directoryGroupNames')->willReturn([]);
        $sales = new Group();
        $sales->setName('sales');
        $sales->setKind(Group::KIND_DIRECTORY);
        $sales->setExternalSource('oidc:https://IdP.example/realms/synaplan');
        $sales->setExternalId('sales');
        (new \ReflectionProperty(Group::class, 'id'))->setValue($sales, 35);
        $this->groups->method('findOneByExternal')->willReturn($sales);
        $this->members->method('findDirectoryByUserId')->willReturn([]);
        $this->members->method('findMembership')->willReturn(null);
        $this->members->expects(self::once())->method('save')->with(self::callback(
            static fn (GroupMember $member): bool => 35 === $member->getGroupId(),
        ));

        $this->sync->sync($this->userWithId(4), [
            'sub' => 's1',
            'iss' => 'https://idp.example/realms/synaplan',
            'groups' => ['sales'],
        ]);
    }

    private function userWithId(int $id): User
    {
        $user = new User();
        $ref = new \ReflectionProperty(User::class, 'id');
        $ref->setValue($user, $id);

        return $user;
    }
}
