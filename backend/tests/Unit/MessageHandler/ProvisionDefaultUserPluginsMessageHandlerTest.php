<?php

declare(strict_types=1);

namespace App\Tests\Unit\MessageHandler;

use App\Entity\User;
use App\Message\ProvisionDefaultUserPluginsMessage;
use App\MessageHandler\ProvisionDefaultUserPluginsMessageHandler;
use App\Service\Plugin\DefaultUserPluginProvisioner;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class ProvisionDefaultUserPluginsMessageHandlerTest extends TestCase
{
    public function testAVerifiedAppleSignupGetsTheDefaultPlugins(): void
    {
        $user = (new User())->setProviderId('apple')->setEmailVerified(true);
        $provisioner = $this->createMock(DefaultUserPluginProvisioner::class);
        $provisioner->expects($this->once())->method('provisionNewUser')->with($user);

        $this->handler($user, $provisioner)(new ProvisionDefaultUserPluginsMessage(7, ProvisionDefaultUserPluginsMessage::REASON_SOCIAL_SIGNUP));
    }

    public function testAnUnverifiedAppleSignupWaits(): void
    {
        $user = (new User())->setProviderId('apple')->setEmailVerified(false);
        $provisioner = $this->createMock(DefaultUserPluginProvisioner::class);
        $provisioner->expects($this->never())->method('provisionNewUser');

        $this->handler($user, $provisioner)(new ProvisionDefaultUserPluginsMessage(7, ProvisionDefaultUserPluginsMessage::REASON_SOCIAL_SIGNUP));
    }

    private function handler(User $user, DefaultUserPluginProvisioner $provisioner): ProvisionDefaultUserPluginsMessageHandler
    {
        $repository = $this->createStub(EntityRepository::class);
        $repository->method('find')->willReturn($user);
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getRepository')->willReturn($repository);

        return new ProvisionDefaultUserPluginsMessageHandler($entityManager, $provisioner, new NullLogger());
    }
}
