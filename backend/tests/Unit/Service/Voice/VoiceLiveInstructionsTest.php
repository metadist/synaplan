<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Voice;

use App\Entity\User;
use App\Service\Voice\VoiceLiveInstructions;
use PHPUnit\Framework\TestCase;

final class VoiceLiveInstructionsTest extends TestCase
{
    public function testOnlyAFullDuplexVoiceIsAskedForListeningSounds(): void
    {
        $instructions = new VoiceLiveInstructions();
        $user = new User();

        $duplex = $instructions->build($user, '', 'de', true);
        self::assertStringContainsString('Backchannel policy: Use moderate backchannels', $duplex);
        self::assertStringNotContainsString('Make no listening sounds', $duplex);

        $turns = $instructions->build($user, '', 'de');
        self::assertStringContainsString('Backchannel policy: Stay silent while the person is speaking.', $turns);
        self::assertStringContainsString('Interruption policy:', $turns);
    }
}
