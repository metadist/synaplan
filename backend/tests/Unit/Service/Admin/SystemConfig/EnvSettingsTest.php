<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Admin\SystemConfig;

use App\Service\Admin\SystemConfig\EnvSettings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Dotenv\Dotenv;

final class EnvSettingsTest extends TestCase
{
    private string $projectDir;

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir().'/env-settings-'.bin2hex(random_bytes(4));
        mkdir($this->projectDir);
        file_put_contents($this->projectDir.'/.env', "APP_ENV=prod\nOLLAMA_BASE_URL=http://ollama:11434\n");
    }

    protected function tearDown(): void
    {
        foreach ([...glob($this->projectDir.'/var/env-backups/{,.}*', \GLOB_BRACE) ?: [], ...glob($this->projectDir.'/{,.}*', \GLOB_BRACE) ?: []] as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        @rmdir($this->projectDir.'/var/env-backups');
        @rmdir($this->projectDir.'/var');
        @rmdir($this->projectDir);
    }

    public function testAWriteReplacesTheLineOrAppendsOneAndNeedsARestart(): void
    {
        $env = $this->settings();

        self::assertSame(['success' => true, 'requiresRestart' => true], $env->write('OLLAMA_BASE_URL', 'http://gpu:11434'));
        self::assertSame(['success' => true, 'requiresRestart' => true], $env->write('APP_SENDER_NAME', 'Acme Support'));
        self::assertSame("APP_ENV=prod\nOLLAMA_BASE_URL=http://gpu:11434\nAPP_SENDER_NAME=\"Acme Support\"\n", $this->envFile());
        self::assertNotSame([], $env->backups(), 'Every write backs the file up first.');
    }

    /**
     * Production mounts .env as a single-file bind mount, where the atomic
     * rename over it fails with "Device or resource busy" (seen live on
     * web100, 2026-10-26: every captcha toggle ended in the generic save
     * toast). Blocking the temp path makes the rename route unavailable
     * the same way; the write must then land in place, in the same file.
     */
    public function testAWriteLandsInPlaceWhenTheRenameRouteIsUnavailable(): void
    {
        $inode = fileinode($this->projectDir.'/.env');
        $mount = $this->mount();
        mkdir($this->projectDir.'/.env.tmp');

        try {
            self::assertSame(['success' => true, 'requiresRestart' => true], $this->settings()->write('APP_ENV', 'dev'));
        } finally {
            rmdir($this->projectDir.'/.env.tmp');
        }

        self::assertSame("APP_ENV=dev\nOLLAMA_BASE_URL=http://ollama:11434\n", $this->envFile());
        self::assertSame($this->envFile(), (string) file_get_contents($mount), 'The mount still shows the edit.');
        clearstatcache(true, $this->projectDir.'/.env');
        self::assertSame($inode, fileinode($this->projectDir.'/.env'), 'The mounted file keeps its identity.');
    }

    public function testRemovingALineNeedsARestartAndAnAbsentKeyIsAlreadyClear(): void
    {
        $env = $this->settings();

        self::assertSame(['success' => true, 'requiresRestart' => false], $env->remove('MAILER_DSN'));
        self::assertSame([], $env->backups(), 'Nothing changed, nothing backed up.');
        self::assertSame(['success' => true, 'requiresRestart' => true], $env->remove('OLLAMA_BASE_URL'));
        self::assertSame("APP_ENV=prod\n", $this->envFile());
    }

    public function testWithoutAnEnvFileNothingIsWritten(): void
    {
        unlink($this->projectDir.'/.env');

        self::assertSame(['success' => false, 'requiresRestart' => false, 'message' => '.env file not found'], $this->settings()->write('APP_ENV', 'dev'));
        self::assertSame(['success' => false, 'requiresRestart' => false, 'message' => '.env file not found'], $this->settings()->remove('APP_ENV'));
    }

    public function testTheFiveNewestBackupsStayAndABackupRestoresTheFile(): void
    {
        mkdir($this->projectDir.'/var/env-backups', 0o755, true);
        foreach (range(1, 6) as $day) {
            file_put_contents(sprintf('%s/var/env-backups/.env.backup.2020010%d_120000', $this->projectDir, $day), "APP_ENV=day{$day}\n");
        }
        $env = $this->settings();

        $env->write('APP_ENV', 'dev');
        $kept = array_column($env->backups(), 'id');

        self::assertCount(5, $kept);
        self::assertSame(['20200106_120000', '20200105_120000', '20200104_120000', '20200103_120000'], \array_slice($kept, 1));
        self::assertSame(['success' => true, 'message' => 'Backup restored successfully'], $env->restore('20200104_120000'));
        self::assertSame("APP_ENV=day4\n", $this->envFile());
        self::assertSame(['success' => false, 'message' => 'Backup not found'], $env->restore('20190101_000000'));
    }

    /**
     * Saving two settings in a row (the web search key and its result count)
     * takes two backups within the same second; the first one holds the file
     * as it was before the save and must survive the second.
     */
    public function testTwoEditsInTheSameSecondKeepTwoBackups(): void
    {
        $env = $this->settings();
        $env->write('OLLAMA_BASE_URL', 'http://gpu:11434');
        $env->write('APP_ENV', 'dev');

        $backups = $env->backups();
        self::assertCount(2, $backups);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $backups[0]['timestamp']);
        self::assertSame(['success' => true, 'message' => 'Backup restored successfully'], $env->restore($backups[1]['id']));
        self::assertSame("APP_ENV=prod\nOLLAMA_BASE_URL=http://ollama:11434\n", $this->envFile());
    }

    public function testRestoringTheOldestKeptBackupRestoresIt(): void
    {
        mkdir($this->projectDir.'/var/env-backups', 0o755, true);
        foreach (range(1, 5) as $day) {
            file_put_contents(sprintf('%s/var/env-backups/.env.backup.2020010%d_120000', $this->projectDir, $day), "APP_ENV=day{$day}\n");
        }

        self::assertSame(['success' => true, 'message' => 'Backup restored successfully'], $this->settings()->restore('20200101_120000'));
        self::assertSame("APP_ENV=day1\n", $this->envFile());
    }

    public function testABackupRestoresAMissingEnvFile(): void
    {
        mkdir($this->projectDir.'/var/env-backups', 0o755, true);
        file_put_contents($this->projectDir.'/var/env-backups/.env.backup.20200101_120000', "APP_ENV=prod\n");
        unlink($this->projectDir.'/.env');

        self::assertSame(['success' => true, 'message' => 'Backup restored successfully'], $this->settings()->restore('20200101_120000'));
        self::assertSame("APP_ENV=prod\n", $this->envFile());
    }

    public function testNothingIsRestoredWhenTheCurrentFileCannotBeBackedUp(): void
    {
        mkdir($this->projectDir.'/var/env-backups', 0o755, true);
        file_put_contents($this->projectDir.'/var/env-backups/.env.backup.20200101_120000', "APP_ENV=old\n");
        unlink($this->projectDir.'/.env');
        mkdir($this->projectDir.'/.env');

        try {
            self::assertSame(
                ['success' => false, 'message' => 'Failed to back up the current .env, nothing was restored'],
                $this->settings()->restore('20200101_120000'),
            );
            self::assertDirectoryExists($this->projectDir.'/.env');
        } finally {
            rmdir($this->projectDir.'/.env');
        }
    }

    /**
     * The backup is the safety net of every edit: without one, nothing changes.
     */
    public function testAnEditChangesNothingWhenTheBackupCannotBeTaken(): void
    {
        mkdir($this->projectDir.'/var');
        file_put_contents($this->projectDir.'/var/env-backups', 'not a directory');
        $before = $this->envFile();

        try {
            $refused = ['success' => false, 'requiresRestart' => false, 'message' => 'Failed to create backup'];
            self::assertSame($refused, $this->quietly(fn (): array => $this->settings()->write('APP_ENV', 'dev')));
            self::assertSame($refused, $this->quietly(fn (): array => $this->settings()->remove('OLLAMA_BASE_URL')));
            self::assertSame($before, $this->envFile());
        } finally {
            unlink($this->projectDir.'/var/env-backups');
        }
    }

    public function testRemovingALineBacksTheFileUpFirst(): void
    {
        $before = $this->envFile();

        $this->settings()->remove('OLLAMA_BASE_URL');

        self::assertSame([$before], $this->backupContents());
    }

    public function testARestoreBacksTheCurrentFileUpFirst(): void
    {
        mkdir($this->projectDir.'/var/env-backups', 0o755, true);
        file_put_contents($this->projectDir.'/var/env-backups/.env.backup.20200101_120000', "APP_ENV=old\n");
        $current = $this->envFile();

        self::assertTrue($this->settings()->restore('20200101_120000')['success']);

        self::assertSame("APP_ENV=old\n", $this->envFile());
        self::assertContains($current, $this->backupContents(), 'The file the restore replaced can be restored again.');
    }

    /**
     * Same route as testAWriteLandsInPlaceWhenTheRenameRouteIsUnavailable,
     * for the other two edits: production's single-file mount keeps its identity.
     */
    public function testRemovingAndRestoringLandInPlaceWhenTheRenameRouteIsUnavailable(): void
    {
        mkdir($this->projectDir.'/var/env-backups', 0o755, true);
        file_put_contents($this->projectDir.'/var/env-backups/.env.backup.20200101_120000', "APP_ENV=old\n");
        $mount = $this->mount();
        mkdir($this->projectDir.'/.env.tmp');

        try {
            self::assertTrue($this->settings()->remove('OLLAMA_BASE_URL')['success']);
            self::assertSame("APP_ENV=prod\n", (string) file_get_contents($mount), 'The mount still shows the removal.');
            self::assertTrue($this->settings()->restore('20200101_120000')['success']);
            self::assertSame("APP_ENV=old\n", (string) file_get_contents($mount), 'The mount still shows the restore.');
        } finally {
            rmdir($this->projectDir.'/.env.tmp');
        }
    }

    public function testTheRunningValueComesFromTheProcessEnvironment(): void
    {
        $_ENV['ENV_SETTINGS_TEST_KEY'] = 'from-env-array';
        putenv('ENV_SETTINGS_TEST_OTHER=from-getenv');

        try {
            self::assertSame(['from-env-array', 'from-getenv', null], [
                $this->settings()->value('ENV_SETTINGS_TEST_KEY'),
                $this->settings()->value('ENV_SETTINGS_TEST_OTHER'),
                $this->settings()->value('ENV_SETTINGS_TEST_ABSENT'),
            ]);
        } finally {
            unset($_ENV['ENV_SETTINGS_TEST_KEY']);
            putenv('ENV_SETTINGS_TEST_OTHER');
        }
    }

    /**
     * Pins a carried finding: the new line is a preg_replace() replacement,
     * so a "$1" in a value that replaces an existing line is dropped.
     */
    /**
     * @return iterable<string, array{string}>
     */
    public static function valuesThatMustSurviveTheFile(): iterable
    {
        yield 'a regex group reference' => ['pa$1word'];
        yield 'a backslash group reference' => ['pa\1word'];
        yield 'a variable reference' => ['pa$word'];
        yield 'a braced variable reference' => ['pa${HOME}word'];
        yield 'a dollar at the end' => ['secret$'];
        yield 'a backslash' => ['C:\new'];
        yield 'two backslashes' => ['\\\\server\share'];
        yield 'a backslash with a space' => ['C:\new folder'];
        yield 'quotes and a hash' => ['say "hi" # not a comment'];
        yield 'an apostrophe' => ["it's"];
        yield 'an apostrophe and a dollar' => ["it's \$5"];
        yield 'an apostrophe and a backslash' => ["it's C:\\temp"];
        yield 'an equals sign' => ['a=b'];
    }

    /**
     * Docker Compose reads the same file through `env_file` and agrees with
     * Symfony Dotenv on plain and double-quoted escaped values.
     */
    #[DataProvider('valuesThatMustSurviveTheFile')]
    public function testAValueReadsBackAsItWasSaved(string $value): void
    {
        $env = $this->settings();
        $env->write('OLLAMA_BASE_URL', $value);
        $env->write('NEW_KEY', $value);

        $parsed = (new Dotenv())->parse($this->envFile());
        self::assertSame($value, $parsed['OLLAMA_BASE_URL']);
        self::assertSame($value, $parsed['NEW_KEY']);
        self::assertSame('prod', $parsed['APP_ENV']);
    }

    /**
     * @return list<string> the content of every backup, the newest first
     */
    private function backupContents(): array
    {
        return array_map(
            fn (array $backup): string => (string) file_get_contents($this->projectDir.'/var/env-backups/.env.backup.'.$backup['id']),
            $this->settings()->backups(),
        );
    }

    /**
     * Runs an edit whose failing mkdir() warns, without the warning reaching the report.
     *
     * @param callable(): array<string, mixed> $edit
     *
     * @return array<string, mixed>
     */
    private function quietly(callable $edit): array
    {
        set_error_handler(static fn (): bool => true);
        try {
            return $edit();
        } finally {
            restore_error_handler();
        }
    }

    /**
     * A second name for the .env file, standing in for the bind mount: it
     * shows an edit only while the edit lands in the same file.
     */
    private function mount(): string
    {
        $mount = $this->projectDir.'/mounted.env';
        link($this->projectDir.'/.env', $mount);

        return $mount;
    }

    private function settings(): EnvSettings
    {
        return new EnvSettings($this->projectDir, new NullLogger());
    }

    private function envFile(): string
    {
        return (string) file_get_contents($this->projectDir.'/.env');
    }
}
