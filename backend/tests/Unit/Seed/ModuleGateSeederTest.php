<?php

declare(strict_types=1);

namespace App\Tests\Unit\Seed;

use App\Module\Gate\ModuleGateConfig;
use App\Seed\ModuleGateSeeder;
use App\Tests\Unit\Module\Fixture\BuildsAllModules;
use PHPUnit\Framework\TestCase;

/**
 * C5: one `MODULES.GATE_<ID>` row per declared module.
 * FM21 turns gates on for new installs one id at a time; existing rows stay.
 */
final class ModuleGateSeederTest extends TestCase
{
    use BuildsAllModules;

    public function testOneGlobalRowPerModuleWithShippedDefaults(): void
    {
        $ids = array_keys($this->allModules());
        sort($ids);

        $rows = ModuleGateSeeder::defaultRows($ids);

        $this->assertCount(26, $rows);
        $bySetting = [];
        foreach ($rows as $row) {
            $this->assertSame(0, $row['ownerId']);
            $this->assertSame(ModuleGateConfig::GROUP, $row['group']);
            $bySetting[$row['setting']] = $row['value'];
        }

        $this->assertSame([
            'GATE_C2PA_SIGNER',
            'GATE_CAPACITY',
            'GATE_CHAT_ARTIFACTS',
            'GATE_CLOUD_FILES',
            'GATE_COMPUTE',
            'GATE_DOCLING',
            'GATE_FEDERATION',
            'GATE_FREEAPI',
            'GATE_GOOGLE_AI',
            'GATE_HIGGSFIELD',
            'GATE_LIVE_VOICE',
            'GATE_LOCAL_AI',
            'GATE_MOBILE_IAP',
            'GATE_OFFICE_CONVERT',
            'GATE_OFFICE_EDITOR',
            'GATE_OPENDESK_STT',
            'GATE_PIPER_TTS',
            'GATE_PROJECTS',
            'GATE_REFERRAL_ATTRIBUTION',
            'GATE_RESEARCH',
            'GATE_SEARXNG',
            'GATE_STRIPE_BILLING',
            'GATE_TELEGRAM',
            'GATE_THEHIVE',
            'GATE_TIKA',
            'GATE_WHATSAPP',
        ], array_keys($bySetting));

        $on = ['GATE_TIKA', 'GATE_DOCLING', 'GATE_OFFICE_CONVERT', 'GATE_OFFICE_EDITOR', 'GATE_SEARXNG', 'GATE_PIPER_TTS', 'GATE_LOCAL_AI', 'GATE_HIGGSFIELD', 'GATE_GOOGLE_AI', 'GATE_THEHIVE', 'GATE_STRIPE_BILLING', 'GATE_MOBILE_IAP', 'GATE_WHATSAPP', 'GATE_TELEGRAM', 'GATE_COMPUTE', 'GATE_OPENDESK_STT', 'GATE_FEDERATION', 'GATE_CHAT_ARTIFACTS', 'GATE_LIVE_VOICE', 'GATE_FREEAPI', 'GATE_CAPACITY', 'GATE_PROJECTS'];
        foreach ($bySetting as $setting => $value) {
            $this->assertSame(in_array($setting, $on, true) ? '1' : '0', $value, $setting);
        }
    }

    public function testRowsFollowTheModuleIdList(): void
    {
        $this->assertSame([], ModuleGateSeeder::defaultRows([]));
        $this->assertSame(
            [['ownerId' => 0, 'group' => 'MODULES', 'setting' => 'GATE_TIKA', 'value' => '1']],
            ModuleGateSeeder::defaultRows(['tika']),
        );
        $this->assertSame(
            [['ownerId' => 0, 'group' => 'MODULES', 'setting' => 'GATE_DOCLING', 'value' => '1']],
            ModuleGateSeeder::defaultRows(['docling']),
        );
        $this->assertSame(
            [['ownerId' => 0, 'group' => 'MODULES', 'setting' => 'GATE_OFFICE_CONVERT', 'value' => '1']],
            ModuleGateSeeder::defaultRows(['office_convert']),
        );
        $this->assertSame(
            [['ownerId' => 0, 'group' => 'MODULES', 'setting' => 'GATE_SEARXNG', 'value' => '1']],
            ModuleGateSeeder::defaultRows(['searxng']),
        );
        $this->assertSame(
            [['ownerId' => 0, 'group' => 'MODULES', 'setting' => 'GATE_WHATSAPP', 'value' => '1']],
            ModuleGateSeeder::defaultRows(['whatsapp']),
        );
    }
}
