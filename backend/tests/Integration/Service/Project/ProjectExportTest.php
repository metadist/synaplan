<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Project;

use App\Entity\Chat;
use App\Entity\File;
use App\Entity\Message;
use App\Entity\Project;
use App\Entity\User;
use App\Repository\ConfigRepository;
use App\Service\File\Mail\MailFileIntake;
use App\Service\Project\Export\ProjectExport;
use App\Service\Project\Export\ProjectExportZip;
use App\Service\Project\ProjectException;
use App\Service\Project\ProjectsConfig;
use App\Service\Project\ProjectSourceService;
use App\Tests\Trait\ProjectFixturesTrait;
use Doctrine\ORM\EntityManagerInterface;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Gate G36: what is in the ZIP is what the person sees, whole and byte for
 * byte, and writing it holds next to nothing in memory, however large the
 * project is.
 */
final class ProjectExportTest extends KernelTestCase
{
    use ProjectFixturesTrait;

    private const SCHEMA = __DIR__.'/../../../Fixtures/schemas/project-export.schema.json';
    private const MEGABYTE = 1024 * 1024;
    /** G36. */
    private const MAX_GROWTH = 64 * self::MEGABYTE;

    private EntityManagerInterface $em;
    private User $owner;
    private Project $project;
    private string $uploads;
    private string $folder;
    /** @var list<string> */
    private array $zips = [];

    protected function setUp(): void
    {
        // As on a server: in debug mode every query is kept, which G36 would count as the export's memory.
        self::bootKernel(['debug' => false]);
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->em->beginTransaction();
        $this->owner = $this->newUser('project-export');
        $this->project = $this->newProject($this->owner, 'Küche / Bad');
        $this->uploads = static::getContainer()->getParameter('kernel.project_dir').'/var/uploads';
        $this->folder = 'project-export-'.bin2hex(random_bytes(6));
        mkdir($this->uploads.'/'.$this->folder, 0o777, true);
    }

    protected function tearDown(): void
    {
        $this->em->rollback();
        array_map(unlink(...), glob($this->uploads.'/'.$this->folder.'/*') ?: []);
        rmdir($this->uploads.'/'.$this->folder);
        array_map(unlink(...), $this->zips);
        parent::tearDown();
    }

    protected function entityManager(): EntityManagerInterface
    {
        return $this->em;
    }

    public function testEverythingIsInTheZipAndProjectJsonKeepsToItsSchema(): void
    {
        $offer = $this->upload('Angebot Müller 1/2.pdf', random_bytes(3000), 'Offers');
        $this->upload('angebot müller 1-2.pdf', 'second', 'Offers');
        $this->upload('plan.pdf', 'plan', 'offers');
        $this->upload('empty.txt', '', null);
        $this->newProjectFile($this->project, 'Tiles', ProjectSourceService::SOURCE_LINK, 'https://example.com/tiles', text: 'Grey tiles');
        $this->newProjectFile($this->project, 'Note', ProjectSourceService::SOURCE_TEXT, text: 'The niche is 560 mm');
        $lost = $this->newProjectFile($this->project, 'lost.pdf', text: '');
        [$parent] = $this->newProjectItems($this->project, [['BTITLE' => 'Order the "big" oven, soon', 'BENDAT' => '2026-12-30 00:00:00', 'BALLDAY' => 1, 'BCONTACT' => 'Ms Yılmaz']]);
        $this->newProjectItems($this->project, [
            ['BTITLE' => '=HYPERLINK("https://example.com")', 'BPARENTID' => $parent, 'BENDAT' => '2026-12-30 09:30:00', 'BSTATE' => 'done'],
            ['BTITLE' => 'Only an idea', 'BSTATE' => 'proposed'],
            ['BTITLE' => 'Turned down', 'BSTATE' => 'dropped'],
            ['BKIND' => 'cost', 'BTITLE' => 'Oven', 'BAMOUNT' => '1249.90', 'BESTIMATED' => 1, 'BSOURCEKIND' => 'file', 'BSOURCEID' => $offer->getId()],
            ['BKIND' => 'decision', 'BTITLE' => 'Grey tiles', 'BDETAIL' => "Cheaper\nand here"],
            ['BKIND' => 'note', 'BTITLE' => "Two\nlines", 'BDETAIL' => 'and more'],
            ['BKIND' => 'date', 'BTITLE' => 'Handover', 'BSTARTAT' => '2027-01-10 08:00:00', 'BENDAT' => '2027-01-10 09:00:00'],
        ]);
        $this->chat($this->owner, 'Tiles', ['How much?', '12 square metres']);
        $this->chat($this->owner, 'tiles', ['Again?']);
        $this->chat($this->owner, 'Never written in', []);

        $zip = $this->open($this->export());

        self::assertSame([
            'chats/Tiles.md', 'chats/tiles (2).md', 'costs.csv', 'dates.ics', 'decisions.csv',
            'files/Note.md', 'files/Offers/Angebot Müller 1-2.pdf', 'files/Offers/angebot müller 1-2 (2).pdf', 'files/Tiles.md',
            'files/empty.txt', 'files/offers (2)/plan.pdf', 'notes.md', 'project.json', 'tasks.csv',
        ], $this->names($zip));
        self::assertSame(
            file_get_contents($this->uploads.'/'.$offer->getFilePath()),
            $zip->getFromName('files/Offers/Angebot Müller 1-2.pdf'),
        );
        self::assertSame("<https://example.com/tiles>\n\nGrey tiles\n", $zip->getFromName('files/Tiles.md'));
        self::assertSame('The niche is 560 mm', $zip->getFromName('files/Note.md'));

        self::assertSame(
            "\u{FEFF}title,state,due,person,\"belongs to\",source,created,changed\r\n"
            ."\"Order the \"\"big\"\" oven, soon\",open,2026-12-30,\"Ms Yılmaz\",,\"by hand\",\"2026-12-01 10:00\",\"2026-12-01 10:00\"\r\n"
            ."\"'=HYPERLINK(\"\"https://example.com\"\")\",done,\"2026-12-30 10:30\",,\"Order the \"\"big\"\" oven, soon\",\"by hand\",\"2026-12-01 10:00\",\"2026-12-01 10:00\"\r\n",
            $zip->getFromName('tasks.csv'),
        );
        self::assertStringContainsString('Oven,1249.90,EUR,', (string) $zip->getFromName('costs.csv'), 'the currency the costs read in, also before the project has its own');
        self::assertStringContainsString('"file: Angebot Müller 1/2.pdf"', (string) $zip->getFromName('costs.csv'));
        self::assertStringContainsString("\"Grey tiles\",\"Cheaper\nand here\",\"by hand\"", (string) $zip->getFromName('decisions.csv'));
        self::assertStringContainsString('- Two lines and more (', (string) $zip->getFromName('notes.md'));
        self::assertStringContainsString('12 square metres', (string) $zip->getFromName('chats/Tiles.md'));

        $json = $this->projectJson($zip);
        $this->assertKeepsToTheSchema((string) $zip->getFromName('project.json'));
        self::assertSame(2, $json['version'], 'since a cost may be in another currency than the project\'s');
        // A field the app's shape gains is looked at here first: it may name what the person does not see.
        self::assertSame([], array_diff(array_keys($json['items'][0]), $this->itemFieldsOfTheSchema()));
        self::assertSame(['open', 'done', 'proposed', 'dropped', 'open', 'open', 'open', 'open'], array_column($json['items'], 'state'));
        self::assertCount(7, $json['files']);
        self::assertSame([], $json['leftOut']);
        $files = array_column($json['files'], null, 'id');
        self::assertSame([null, true], [$files[$lost->getId()]['path'], $files[$lost->getId()]['missing']]);
        foreach ($json['files'] as $file) {
            if (null !== $file['path']) {
                self::assertSame($file['size'], $zip->statName($file['path'])['size'] ?? null, $file['name']);
            }
        }
    }

    public function testNothingAnotherPersonKeepsPrivateIsInIt(): void
    {
        $member = $this->newUser('project-export-member');
        $this->newProjectItems($this->project, [
            ['BTITLE' => 'SECRET task', 'BVISIBILITY' => 'private', 'BCREATEDBY' => $member->getId()],
            ['BTITLE' => 'My own private task', 'BVISIBILITY' => 'private'],
        ]);
        $chat = $this->chat($member, 'SECRET chat', ['SECRET line']);
        $chat->setProjectId((int) $this->project->getId());
        $this->em->flush();
        $hidden = $this->upload('SECRET.pdf', 'SECRET bytes', 'SECRET group');
        $mail = $this->newProjectFile($this->project, 'SECRET mail.eml', MailFileIntake::SOURCE);
        $invitation = $this->newProjectFile($this->project, 'invite.ics', MailFileIntake::SOURCE, (string) $mail->getId(), 'ics', '');
        $this->newProjectItems($this->project, [
            ['BKIND' => 'cost', 'BTITLE' => 'Oven', 'BSOURCEKIND' => 'file', 'BSOURCEID' => $hidden->getId()],
            // A newer version of an invitation asks for a change: the file that asks is named like a source.
            ['BKIND' => 'date', 'BTITLE' => 'Handover', 'BSTARTAT' => '2027-01-10 08:00:00', 'BPROPOSAL' => self::changeAskedBy($hidden)],
            ['BTITLE' => 'Bring the keys', 'BSOURCEKIND' => 'file', 'BSOURCEID' => $invitation->getId(), 'BPROPOSAL' => self::changeAskedBy($invitation)],
        ]);
        $this->em->getConnection()->update('BPROJECTFILES', ['BVISIBILITY' => 'private', 'BADDEDBY' => $member->getId()], ['BPROJECTID' => $this->project->getId()]);
        // The invitation itself is shared, the mail it came in is not: the mail's name stays out.
        $this->em->getConnection()->update('BPROJECTFILES', ['BVISIBILITY' => 'project'], ['BFILEID' => $invitation->getId()]);
        $other = $this->newProject($member, 'SECRET project');
        $this->newProjectFile($other, 'SECRET other.txt', text: 'SECRET other');
        $this->newProjectItems($other, [['BTITLE' => 'SECRET other task']]);

        $path = $this->export();
        $zip = $this->open($path);

        self::assertStringNotContainsString('SECRET', (string) file_get_contents($path));
        self::assertSame(['costs.csv', 'dates.ics', 'notes.md', 'project.json', 'tasks.csv'], $this->names($zip));
        // The invitation is the one file this person sees; it has no bytes here, so it is only listed.
        self::assertSame([$invitation->getId()], array_column($this->projectJson($zip)['files'], 'id'));
        $items = array_column($this->projectJson($zip)['items'], null, 'title');
        self::assertSame(['My own private task', 'Oven', 'Handover', 'Bring the keys'], array_keys($items));
        foreach (['Oven', 'Handover'] as $title) {
            self::assertSame([null, null], [$items[$title]['sourceFile'], $items[$title]['proposedChangeFile']], $title);
        }
        // The mail is private, the invitation is not: it is named itself.
        self::assertSame(['invite.ics', 'invite.ics'], [$items['Bring the keys']['sourceFile']['name'], $items['Bring the keys']['proposedChangeFile']['name']]);
        self::assertSame(['title' => 'Later'], $items['Handover']['proposedChange']);
        self::assertStringContainsString('"Bring the keys",open,,,,"file: invite.ics",', (string) $zip->getFromName('tasks.csv'));
    }

    public function testACalendarFileOutOfAMailGoesByItsMail(): void
    {
        $first = $this->newProjectFile($this->project, 'Invitation to the handover.eml', MailFileIntake::SOURCE);
        $second = $this->newProjectFile($this->project, 'Updated invitation.eml', MailFileIntake::SOURCE);
        $invitation = $this->newProjectFile($this->project, 'invite.ics', MailFileIntake::SOURCE, (string) $first->getId(), 'ics', '');
        $newer = $this->newProjectFile($this->project, 'invite.ics', MailFileIntake::SOURCE, (string) $second->getId(), 'ics', '');
        $own = $this->newProjectFile($this->project, 'dates.ics', type: 'ics', text: '');
        $this->newProjectItems($this->project, [
            ['BTITLE' => 'Bring the keys', 'BSOURCEKIND' => 'file', 'BSOURCEID' => $invitation->getId(), 'BPROPOSAL' => self::changeAskedBy($newer)],
            ['BTITLE' => 'Read the meter', 'BSOURCEKIND' => 'file', 'BSOURCEID' => $own->getId(), 'BPROPOSAL' => self::changeAskedBy($own)],
        ]);

        $zip = $this->open($this->export());

        $json = $this->projectJson($zip);
        $this->assertKeepsToTheSchema((string) $zip->getFromName('project.json'));
        $items = array_column($json['items'], null, 'title');
        self::assertSame(
            [['id' => $first->getId(), 'name' => 'Invitation to the handover.eml'], ['id' => $second->getId(), 'name' => 'Updated invitation.eml'], false],
            [$items['Bring the keys']['sourceFile'], $items['Bring the keys']['proposedChangeFile'], $items['Bring the keys']['proposedChangeFileGone']],
        );
        self::assertSame(
            [['id' => $own->getId(), 'name' => 'dates.ics'], ['id' => $own->getId(), 'name' => 'dates.ics']],
            [$items['Read the meter']['sourceFile'], $items['Read the meter']['proposedChangeFile']],
        );
        // Every file an item names is an entry in files, so a reader can follow the id.
        $listed = array_column($json['files'], 'id');
        foreach ([$first, $second, $own] as $named) {
            self::assertContains($named->getId(), $listed);
        }
        $tasks = (string) $zip->getFromName('tasks.csv');
        self::assertStringContainsString('"Bring the keys",open,,,,"file: Invitation to the handover.eml",', $tasks);
        self::assertStringContainsString('"Read the meter",open,,,,"file: dates.ics",', $tasks);
    }

    public function testAPathThatLeavesTheUploadsIsNotFollowed(): void
    {
        $file = $this->newProjectFile($this->project, 'passwd', text: '');
        $file->setFilePath('../../composer.json');
        $this->em->flush();

        $zip = $this->open($this->export());

        self::assertSame(['notes.md', 'project.json', 'tasks.csv'], $this->names($zip));
        self::assertTrue($this->projectJson($zip)['files'][0]['missing']);
    }

    public function testOneGroupComesWithItsFilesAndEveryOtherPart(): void
    {
        $this->upload('a.pdf', 'a', 'Offers');
        $this->upload('b.pdf', 'b', 'offers');
        $this->upload('c.pdf', 'c', null);
        $this->chat($this->owner, 'Tiles', ['How much?']);

        $zip = $this->open($this->export('offers'));
        self::assertSame(['chats/Tiles.md', 'files/offers (2)/b.pdf', 'notes.md', 'project.json', 'tasks.csv'], $this->names($zip));
        self::assertSame('offers', $this->projectJson($zip)['onlyGroup']);
        self::assertContains('files/c.pdf', $this->names($this->open($this->export(''))));
        self::assertNotContains('files/Offers/a.pdf', $this->names($this->open($this->export(''))));

        $this->expectException(ProjectException::class);
        $this->export('OFFERS');
    }

    public function testAnOperatorsLimitIsForOneExport(): void
    {
        $this->switch(ProjectsConfig::EXPORT_MAX_MB, '1');
        $this->upload('a.pdf', str_repeat('a', 700 * 1024), 'A');
        $this->upload('b.pdf', str_repeat('b', 700 * 1024), 'B');

        $plan = static::getContainer()->get(ProjectExport::class)->plan($this->project, $this->owner);
        self::assertTrue($plan['tooLarge']);
        self::assertSame([false, false], array_column($plan['groups'], 'tooLarge'));
        self::assertContains('files/A/a.pdf', $this->names($this->open($this->export('A'))));

        try {
            $this->export();
            self::fail('The whole project is over the limit.');
        } catch (ProjectException $e) {
            self::assertSame([413, ProjectException::EXPORT_TOO_LARGE], [$e->getCode(), $e->reason]);
        }
    }

    public function testWhatThePersonMayNotUseIsLeftOutAndNamed(): void
    {
        $config = static::getContainer()->get(ConfigRepository::class);
        static::getContainer()->set(ProjectsConfig::class, new ProjectsConfig($config, '1', '0', exportEnvValue: '1'));
        $config->setValue(0, 'CHAT', 'EXPORT_ENABLED', '0');
        $this->newProjectItems($this->project, [['BTITLE' => 'A task']]);
        $this->chat($this->owner, 'Tiles', ['How much?']);

        $zip = $this->open($this->export());

        self::assertSame(['project.json'], $this->names($zip));
        self::assertSame(['board', 'chats'], $this->projectJson($zip)['leftOut']);
        self::assertSame([], $this->projectJson($zip)['chats']);
        $this->assertKeepsToTheSchema((string) $zip->getFromName('project.json'));
    }

    public function testALargeProjectIsCompleteAndHoldsNextToNothingInMemory(): void
    {
        for ($i = 0; $i < 10; ++$i) {
            $this->uploadLarge('film-'.$i.'.mp4', 25 * self::MEGABYTE);
        }
        $this->newProjectFiles($this->project, 3000);
        $this->newProjectItems($this->project, [
            ...array_fill(0, 5000, ['BDETAIL' => str_repeat('d', 500), 'BENDAT' => '2027-01-16 00:00:00', 'BALLDAY' => 1]),
            ...array_fill(0, 5000, ['BKIND' => 'date', 'BDETAIL' => str_repeat('d', 500), 'BSTARTAT' => '2027-01-10 08:00:00', 'BRRULE' => 'FREQ=WEEKLY']),
        ]);
        $this->chat($this->owner, 'Long', array_fill(0, 400, str_repeat('m', 50000)));

        $this->em->clear();
        $this->project = $this->em->find(Project::class, $this->project->getId()) ?? throw new \LogicException('The project is gone.');
        $this->owner = $this->em->find(User::class, $this->owner->getId()) ?? throw new \LogicException('The account is gone.');
        gc_collect_cycles();
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $path = $this->export();
        $grew = memory_get_peak_usage() - $before;
        fwrite(\STDERR, sprintf("\nG36: ZIP of %.0f MB, memory grew by %.1f MB\n", filesize($path) / self::MEGABYTE, $grew / self::MEGABYTE));

        $zip = $this->open($path);
        $json = $this->projectJson($zip);
        self::assertLessThan(self::MAX_GROWTH, $grew);
        self::assertGreaterThan(250 * self::MEGABYTE, filesize($path));
        self::assertCount(3010, $json['files']);
        self::assertCount(10000, $json['items']);
        self::assertSame(10000, substr_count((string) $zip->getFromName('dates.ics'), "BEGIN:VEVENT\r\n"));
        self::assertCount(5001, explode("\r\n", trim((string) $zip->getFromName('tasks.csv'))));
        self::assertSame(400, substr_count((string) $zip->getFromName('chats/Long.md'), str_repeat('m', 50000)));
        self::assertSame(3010 + 1 + 4, $zip->numFiles);
        for ($i = 0; $i < 10; ++$i) {
            $stream = $zip->getStream('files/film-'.$i.'.mp4');
            self::assertIsResource($stream);
            $hash = hash_init('xxh128');
            hash_update_stream($hash, $stream);
            self::assertSame(hash_file('xxh128', $this->uploads.'/'.$this->folder.'/film-'.$i.'.mp4'), hash_final($hash));
        }
    }

    /** Writes the ZIP to disk and checks that it is as long as was said before the first byte. */
    private function export(?string $group = null): string
    {
        $export = static::getContainer()->get(ProjectExport::class);
        $writer = static::getContainer()->get(ProjectExportZip::class);
        $path = tempnam(sys_get_temp_dir(), 'project-export');
        self::assertIsString($path);
        $this->zips[] = $path;

        $spool = $export->collect($this->project, $this->owner, $group, 'Europe/Berlin');
        $size = $writer->size($spool);
        $target = fopen($path, 'w');
        self::assertIsResource($target);
        $writer->send($spool, static function (string $data) use ($target): void {
            fwrite($target, $data);
        });
        fclose($target);
        clearstatcache();
        self::assertSame($size, filesize($path));

        return $path;
    }

    private function open(string $path): \ZipArchive
    {
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path, \ZipArchive::CHECKCONS));

        return $zip;
    }

    /**
     * @return list<string>
     */
    private function names(\ZipArchive $zip): array
    {
        $names = [];
        for ($i = 0; $i < $zip->numFiles; ++$i) {
            $names[] = (string) $zip->getNameIndex($i);
        }
        sort($names);

        return $names;
    }

    /**
     * @return array<string, mixed>
     */
    private function projectJson(\ZipArchive $zip): array
    {
        return json_decode((string) $zip->getFromName('project.json'), true, flags: \JSON_THROW_ON_ERROR);
    }

    /** A change that waits for a yes or no, asked by a calendar file. */
    private static function changeAskedBy(File $file): string
    {
        return json_encode(['fields' => ['title' => 'Later'], 'stage' => 0, 'messageId' => 0, 'fileId' => $file->getId()], \JSON_THROW_ON_ERROR);
    }

    /**
     * @return list<string>
     */
    private function itemFieldsOfTheSchema(): array
    {
        $schema = json_decode((string) file_get_contents(self::SCHEMA), true, flags: \JSON_THROW_ON_ERROR);

        return array_keys($schema['$defs']['item']['properties']);
    }

    private function assertKeepsToTheSchema(string $json): void
    {
        $result = (new Validator())->validate(
            json_decode($json, flags: \JSON_THROW_ON_ERROR),
            (string) file_get_contents(self::SCHEMA),
        );
        $error = $result->error();

        self::assertTrue($result->isValid(), null === $error ? '' : (string) json_encode((new ErrorFormatter())->format($error)));
    }

    private function upload(string $name, string $bytes, ?string $group): File
    {
        $file = $this->newProjectFile($this->project, $name, text: 'read');
        $onDisk = $this->folder.'/'.$file->getId();
        file_put_contents($this->uploads.'/'.$onDisk, $bytes);
        $file->setFilePath($onDisk)->setFileSize(\strlen($bytes));
        $this->em->flush();
        $this->em->getConnection()->update('BPROJECTFILES', ['BGROUP' => $group], ['BFILEID' => $file->getId()]);

        return $file;
    }

    private function uploadLarge(string $name, int $bytes): void
    {
        $file = $this->newProjectFile($this->project, $name, type: 'mp4', text: '');
        $target = fopen($this->uploads.'/'.$this->folder.'/'.$name, 'w');
        self::assertIsResource($target);
        for ($at = 0; $at < $bytes; $at += self::MEGABYTE) {
            fwrite($target, str_repeat(random_bytes(1024), 1024));
        }
        fclose($target);
        $file->setFilePath($this->folder.'/'.$name)->setFileSize($bytes);
        $this->em->flush();
    }

    /**
     * @param list<string> $lines a question and an answer in turn
     */
    private function chat(User $owner, string $title, array $lines): Chat
    {
        $chat = $this->newChat($owner, $this->project);
        $chat->setTitle($title);
        foreach ($lines as $i => $line) {
            $message = (new Message())
                ->setUserId((int) $owner->getId())
                ->setChat($chat)
                ->setTrackingId(1)
                ->setProviderIndex('WEB')
                ->setUnixTimestamp(1700000000 + intdiv($i, 3))
                ->setDateTime('20231114221320')
                ->setMessageType('WEB')
                ->setFile(0)
                ->setTopic('CHAT')
                ->setLanguage('en')
                ->setText($line)
                ->setDirection(0 === $i % 2 ? 'IN' : 'OUT')
                ->setStatus('complete');
            $this->em->persist($message);
        }
        $this->em->flush();

        return $chat;
    }

    private function switch(string $setting, string $value): void
    {
        static::getContainer()->get(ConfigRepository::class)->setValue(0, ProjectsConfig::GROUP, $setting, $value);
    }
}
