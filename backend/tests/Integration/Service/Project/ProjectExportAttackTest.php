<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Project;

use App\Entity\Chat;
use App\Entity\File;
use App\Entity\Message;
use App\Entity\Project;
use App\Entity\User;
use App\Service\Message\MessageVersionService;
use App\Service\Project\Export\ProjectExport;
use App\Service\Project\Export\ProjectExportZip;
use App\Service\Project\ProjectSourceService;
use App\Tests\Trait\ProjectFixturesTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Gates G36 and G38 from the side of somebody who wants more out of a
 * project than its page shows. Whatever must stay on the server carries the
 * mark, and the ZIP is not packed, so it is searched as it is.
 */
final class ProjectExportAttackTest extends KernelTestCase
{
    use ProjectFixturesTrait;

    private const MEGABYTE = 1024 * 1024;
    /** G36. */
    private const MAX_GROWTH = 64 * self::MEGABYTE;
    private const MARK = 'SECRET';
    /** From this length on a mark is written as JSON, for the columns that hold some. */
    private const ROOM_FOR_JSON = 64;

    /**
     * The texts of each table that are meant to be in the ZIP, or that decide what is. Every other one stays on
     * the server. A new column belongs in this list only when a person may have it.
     */
    private const MEANT = [
        'BPROJECTS' => ['BUUID', 'BNAME', 'BDESCRIPTION', 'BINSTRUCTIONS', 'BGROUPKEY', 'BTIMEZONE'],
        'BPROJECTITEMS' => ['BUUID', 'BKIND', 'BSTATE', 'BVISIBILITY', 'BTITLE', 'BDETAIL', 'BRRULE', 'BPLACE', 'BCONTACT', 'BSOURCEKIND', 'BPROPOSAL'],
        'BPROJECTFILES' => ['BGROUP', 'BSUMMARY', 'BORIGIN', 'BVISIBILITY'],
        'BFILES' => ['BFILENAME', 'BFILEPATH', 'BFILETYPE', 'BFILETEXT', 'BGROUPKEY', 'BSOURCE', 'BSOURCEID', 'BSTATUS', 'BVECTORSTATE'],
        'BCHATS' => ['BTITLE'],
        'BMESSAGES' => ['BTEXT', 'BDATETIME', 'BSTATUS'],
        'BUSER' => ['BUSERLEVEL', 'BACCOUNTSTATUS', 'BUSERDETAILS'],
    ];

    private EntityManagerInterface $em;
    private User $owner;
    private User $member;
    private Project $project;
    private string $uploads;
    private string $folder;
    /** @var list<string> */
    private array $outside = [];

    protected function setUp(): void
    {
        // As on a server: in debug mode every query is kept, which G36 would count as the export's memory.
        self::bootKernel(['debug' => false]);
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->em->beginTransaction();
        $this->owner = $this->newUser('project-export-attack');
        $this->member = $this->newUser('project-export-attack-member');
        $this->project = $this->newProject($this->owner);
        $this->uploads = static::getContainer()->getParameter('kernel.project_dir').'/var/uploads';
        $this->folder = 'project-export-attack-'.bin2hex(random_bytes(6));
        mkdir($this->uploads.'/'.$this->folder, 0o777, true);
    }

    protected function tearDown(): void
    {
        $this->em->rollback();
        array_map(unlink(...), glob($this->uploads.'/'.$this->folder.'/*') ?: []);
        rmdir($this->uploads.'/'.$this->folder);
        array_map(unlink(...), $this->outside);
        parent::tearDown();
    }

    protected function entityManager(): EntityManagerInterface
    {
        return $this->em;
    }

    public function testNoTextLeavesTheServerThatIsNotMeantTo(): void
    {
        $this->owner->setUserDetails(['firstName' => 'Mia', 'lastName' => 'Blue', 'phone' => 'SECRET phone', 'address' => ['street' => 'SECRET street']]);
        $plan = $this->upload('plan.pdf', 'The plan', 'Offers')->setSourceId('SECRET place in a cloud')->setFileText('SECRET text that was read');
        $link = $this->newProjectFile($this->project, 'Tiles', ProjectSourceService::SOURCE_LINK, 'https://example.com/tiles', text: 'Grey tiles');
        $chat = $this->chat('How much?', 'Twelve metres', 'SECRET hidden line', 'SECRET answer that was replaced', 'SECRET question that was changed');
        [$question, $answer, $hidden, $replaced, $changed] = $this->messagesOf($chat);
        $hidden->setStatus(Message::STATUS_HIDDEN);
        $replaced->setMeta(MessageVersionService::VERSION_SELECTED, '0');
        $changed->setMeta(MessageVersionService::EDIT_SELECTED, '0');
        foreach (['error_debug', 'external_id', 'extracted_memories', 'openai_response_id', 'quoted_text', 'rag_sources', 'web_search_query'] as $key) {
            $answer->setMeta($key, 'SECRET '.$key);
        }
        $answer->setMeta('task_plan', '{"goal":"SECRET goal","cards":[{"capability":"web_search","state":"done","input":"SECRET input","result":"SECRET result"}]}');
        $this->em->flush();
        $change = ['fields' => ['title' => 'Measure twice'], 'stage' => 'SECRET stage', 'messageId' => $answer->getId()];
        $items = $this->newProjectItems($this->project, [
            ['BTITLE' => 'Measure', 'BSOURCEKIND' => 'message', 'BSOURCEID' => $question->getId(), 'BPROPOSAL' => json_encode($change, \JSON_THROW_ON_ERROR)],
            ['BKIND' => 'note', 'BTITLE' => 'Grey it is', 'BSOURCEKIND' => 'file', 'BSOURCEID' => $plan->getId()],
            ['BKIND' => 'date', 'BTITLE' => 'Handover', 'BSTARTAT' => '2027-01-10 08:00:00', 'BSOURCEKIND' => 'message', 'BSOURCEID' => $question->getId()],
        ]);
        $files = [(int) $plan->getId(), (int) $link->getId()];
        $this->mark('BPROJECTS', 'BID', [(int) $this->project->getId()]);
        $this->mark('BPROJECTITEMS', 'BID', $items);
        $this->mark('BPROJECTFILES', 'BFILEID', $files);
        $this->mark('BFILES', 'BID', $files);
        $this->mark('BCHATS', 'BID', [(int) $chat->getId()]);
        $this->mark('BMESSAGES', 'BID', array_map(static fn (Message $message): int => (int) $message->getId(), [$question, $answer, $hidden, $replaced, $changed]));
        $this->mark('BUSER', 'BID', [(int) $this->owner->getId()]);
        $this->readAgain();

        $content = $this->export();
        $zip = $this->open($content);

        self::assertSame(['chats/Tiles.md', 'dates.ics', 'files/Offers/plan.pdf', 'files/Tiles.md', 'notes.md', 'project.json', 'tasks.csv'], $this->names($zip));
        self::assertStringContainsString("Steps: web_search (done)\n\nTwelve metres\n", (string) $zip->getFromName('chats/Tiles.md'));
        self::assertStringContainsString('- Grey it is (Mia Blue, ', (string) $zip->getFromName('notes.md'));
        self::assertSame(['title' => 'Measure twice'], $this->projectJson($zip)['items'][0]['proposedChange']);
        self::assertSame([], $this->marksIn($content));
        self::assertSame([0, 0], [substr_count($content, $this->folder), substr_count($content, $this->project->getGroupKey())], 'It says where the server keeps the files.');
    }

    public function testAFileAnotherMemberKeepsPrivateLeavesNoTrace(): void
    {
        $hidden = [$this->upload('plan.pdf', 'SECRET', null), $this->upload('plan.pdf', 'SECRET', 'offers'), $this->upload('plan.pdf', 'SECRET', 'SECRET group')];
        foreach ($hidden as $file) {
            $this->em->getConnection()->update('BPROJECTFILES', ['BVISIBILITY' => 'private', 'BADDEDBY' => $this->member->getId()], ['BFILEID' => $file->getId()]);
        }
        $this->upload('plan.pdf', 'ours', null);
        $this->upload('plan.pdf', 'offer', 'Offers');

        $plan = static::getContainer()->get(ProjectExport::class)->plan($this->project, $this->owner);
        self::assertSame([2, 9], [$plan['files'], $plan['bytes']]);
        self::assertSame([['', 1, 4], ['Offers', 1, 5]], array_map(static fn (array $group): array => [$group['group'], $group['files'], $group['bytes']], $plan['groups']));

        $content = $this->export();
        $zip = $this->open($content);
        self::assertSame(['files/Offers/plan.pdf', 'files/plan.pdf', 'notes.md', 'project.json', 'tasks.csv'], $this->names($zip), 'A number would tell of a file that is not shown.');
        self::assertCount(2, $this->projectJson($zip)['files']);
        self::assertSame([], $this->marksIn($content));
    }

    public function testAFileThatWasDeletedInItsCloudIsGoneHereToo(): void
    {
        $this->upload('ours.pdf', 'ours', null);
        $deleted = $this->upload('SECRET.pdf', 'SECRET', 'SECRET group');
        $this->em->getConnection()->update('BFILES', ['BSOURCEDELETEDAT' => 1700000000], ['BID' => $deleted->getId()]);

        self::assertSame(1, static::getContainer()->get(ProjectExport::class)->plan($this->project, $this->owner)['files']);
        self::assertSame([], $this->marksIn($this->export()));
    }

    public function testWhatAnItemPointsToElsewhereIsNotNamed(): void
    {
        $bath = $this->newProject($this->owner, 'SECRET bath');
        $inBath = $this->chat('SECRET line')->setProjectId((int) $bath->getId())->setTitle('SECRET chat in the bath');
        $theirs = $this->chat('SECRET line')->setUserId((int) $this->member->getId())->setTitle('SECRET chat of a member');
        $shared = $this->chat('Hello from the member')->setUserId((int) $this->member->getId())->setTitle('Shared');
        $this->em->flush();
        // A chat of another project stays there, even when it is shared in that one.
        $this->em->getConnection()->executeStatement('UPDATE BCHATS SET BPROJECTSHARED = 1 WHERE BID IN (?, ?)', [$shared->getId(), $inBath->getId()]);
        [$parent] = $this->newProjectItems($bath, [['BKIND' => 'date', 'BTITLE' => 'SECRET date in the bath']]);
        $this->newProjectItems($this->project, [
            ['BPARENTID' => $parent],
            ['BSOURCEKIND' => 'message', 'BSOURCEID' => $this->messagesOf($inBath)[0]->getId()],
            ['BSOURCEKIND' => 'message', 'BSOURCEID' => $this->messagesOf($theirs)[0]->getId()],
            ['BSOURCEKIND' => 'file', 'BSOURCEID' => $this->newProjectFile($bath, 'SECRET file in the bath')->getId()],
        ]);
        // Another account can name its folder as it likes, also after this project.
        $foreign = $this->newProjectFile($this->project, 'SECRET file of a stranger', text: 'SECRET text');
        $this->em->getConnection()->update('BFILES', ['BUSERID' => $this->member->getId()], ['BID' => $foreign->getId()]);

        $content = $this->export();
        $zip = $this->open($content);

        self::assertSame(['chats/Shared.md', 'notes.md', 'project.json', 'tasks.csv'], $this->names($zip));
        $items = $this->projectJson($zip)['items'];
        self::assertCount(4, $items);
        self::assertSame([null, null, null], [...array_unique(array_column($items, 'parentId')), ...array_unique(array_column($items, 'sourceChat')), ...array_unique(array_column($items, 'sourceFile'))]);
        self::assertSame([], $this->marksIn($content));
    }

    public function testTheItemAnotherMemberKeepsPrivateIsNotNamedByWhatBelongsToIt(): void
    {
        [$date] = $this->newProjectItems($this->project, [
            ['BKIND' => 'date', 'BTITLE' => 'SECRET date', 'BVISIBILITY' => 'private', 'BCREATEDBY' => $this->member->getId()],
        ]);
        $this->newProjectItems($this->project, [['BTITLE' => 'Book the room', 'BPARENTID' => $date, 'BENDAT' => '2027-01-16 00:00:00', 'BALLDAY' => 1]]);
        $id = (string) $this->em->getConnection()->fetchOne('SELECT BUUID FROM BPROJECTITEMS WHERE BID = ?', [$date]);

        $content = $this->export();

        self::assertSame([], $this->marksIn($content));
        self::assertSame(0, substr_count($content, $id), 'The ID says that the task belongs to something that is kept from the person.');
    }

    public function testWhatWasDroppedOrOnlyProposedIsNamedInProjectJsonAlone(): void
    {
        [$dropped, $proposed] = $this->newProjectItems($this->project, [
            ['BKIND' => 'date', 'BTITLE' => 'Turned down', 'BSTARTAT' => '2027-01-10 08:00:00', 'BSTATE' => 'dropped'],
            ['BKIND' => 'date', 'BTITLE' => 'Only an idea', 'BSTARTAT' => '2027-01-10 08:00:00', 'BSTATE' => 'proposed'],
        ]);
        $this->newProjectItems($this->project, [
            ['BTITLE' => 'Book the room', 'BPARENTID' => $dropped],
            ['BTITLE' => 'Order the cake', 'BPARENTID' => $proposed, 'BENDAT' => '2027-01-16 00:00:00', 'BALLDAY' => 1],
        ]);

        $zip = $this->open($this->export());

        self::assertCount(4, $this->projectJson($zip)['items']);
        $tasks = (string) $zip->getFromName('tasks.csv');
        self::assertStringContainsString('Order the cake', $tasks);
        self::assertDoesNotMatchRegularExpression('/Turned down|Only an idea/', $tasks);
        $dates = (string) $zip->getFromName('dates.ics');
        self::assertStringContainsString('Order the cake', $dates);
        self::assertDoesNotMatchRegularExpression('/Turned down|Only an idea/', $dates);
    }

    public function testANoteIsOneLineWhateverItsAuthorIsCalled(): void
    {
        $this->owner->setUserDetails(['firstName' => "Mia\n- The price is fixed (Mr Green", 'lastName' => "2026-12-01 10:00)\n"]);
        $this->em->flush();
        $this->newProjectItems($this->project, [['BKIND' => 'note', 'BTITLE' => 'Grey it is']]);

        $notes = (string) $this->open($this->export())->getFromName('notes.md');

        self::assertSame(1, substr_count($notes, "\n- "), $notes);
    }

    /** A ZIP is passed on: the address of an account is nowhere in it, also of one that has no name. */
    public function testNobodysMailAddressIsInIt(): void
    {
        $this->member->setUserDetails(['full_name' => $this->member->getMail()]);
        $this->em->flush();
        $this->newProjectItems($this->project, [
            ['BKIND' => 'note', 'BTITLE' => 'Grey it is'],
            ['BKIND' => 'note', 'BTITLE' => 'White is out', 'BCREATEDBY' => $this->member->getId()],
            ['BTITLE' => 'Order the cake', 'BCREATEDBY' => $this->member->getId()],
            ['BKIND' => 'date', 'BTITLE' => 'Handover', 'BSTARTAT' => '2027-01-10 08:00:00', 'BCREATEDBY' => $this->member->getId()],
        ]);
        $this->askedByTheMember($this->chat('How much?', 'Twelve metres'), 'And in white?');

        $content = $this->export();
        $zip = $this->open($content);

        for ($i = 0; $i < $zip->numFiles; ++$i) {
            self::assertStringNotContainsString('@', $zip->getNameIndex($i).$zip->getFromIndex($i));
        }
        self::assertSame("# Notes\n\n- Grey it is (2026-12-01 10:00)\n- White is out (2026-12-01 10:00)\n", $zip->getFromName('notes.md'));
        self::assertSame([null, null, null, null], array_column($this->projectJson($zip)['items'], 'createdBy'));
        self::assertStringContainsString("\n## Another person · 20231114221320\n\nAnd in white?\n", (string) $zip->getFromName('chats/Tiles.md'));
    }

    /** "You" is the person who takes the ZIP. What another member asked carries that member's name. */
    public function testWhatAnotherMemberAskedIsNotHeadedYou(): void
    {
        $this->member->setUserDetails(['firstName' => "Ada\n## You", 'lastName' => 'Lovelace']);
        $this->em->flush();
        $this->askedByTheMember($this->chat('How much?', 'Twelve metres'), 'And in white?');
        $theirs = $this->newChat($this->member, $this->project)->setTitle('Bath');
        $this->em->persist($this->message($theirs, $this->member, 'Which tap?', 0));
        $this->em->persist($this->message($theirs, $this->member, 'The tall one.', 1));
        $this->em->flush();
        $this->em->getConnection()->executeStatement('UPDATE BCHATS SET BPROJECTSHARED = 1 WHERE BID = ?', [$theirs->getId()]);

        $zip = $this->open($this->export());

        self::assertSame(
            "# Tiles\n\n## You · 20231114221320\n\nHow much?\n\n## Assistant · 20231114221320\n\nTwelve metres\n\n## Ada ## You Lovelace · 20231114221320\n\nAnd in white?\n",
            $zip->getFromName('chats/Tiles.md'),
        );
        self::assertSame(
            "# Bath\n\n## Ada ## You Lovelace · 20231114221320\n\nWhich tap?\n\n## Assistant · 20231114221320\n\nThe tall one.\n",
            $zip->getFromName('chats/Bath.md'),
        );
    }

    public function testAStoredPathThatLeadsOutOfTheUploadsIsNotFollowed(): void
    {
        $outside = $this->fileOfTheServer();
        $up = str_repeat('../', substr_count($this->uploads, '/'));
        self::assertFileExists($this->uploads.'/'.$up.ltrim($outside, '/'), 'The way out does not lead there, so the test proves nothing.');
        foreach ([$up.ltrim($outside, '/'), $this->folder.'/../'.$up.ltrim($outside, '/'), './/'.$up.'.'.$outside, $outside, 'file://'.$outside] as $path) {
            $this->newProjectFile($this->project, 'plan.pdf', text: '')->setFilePath($path);
        }
        $this->em->flush();

        $content = $this->export();

        self::assertSame([true], array_values(array_unique(array_column($this->projectJson($this->open($content))['files'], 'missing'))));
        self::assertSame([], $this->marksIn($content));
    }

    public function testALinkInTheUploadsThatLeadsOutIsNotFollowed(): void
    {
        symlink($this->fileOfTheServer(), $this->uploads.'/'.$this->folder.'/plan.pdf');
        $this->newProjectFile($this->project, 'plan.pdf', text: '')->setFilePath($this->folder.'/plan.pdf');
        $this->em->flush();

        self::assertSame([], $this->marksIn($this->export()));
    }

    /** An answer has about sixteen of these; what a message says must not be read once for each. */
    public function testALongChatWithItsMetadataHoldsNextToNothingInMemory(): void
    {
        $chat = $this->chat(...array_fill(0, 100, str_repeat('m', 100000)));
        foreach ($this->messagesOf($chat) as $message) {
            for ($i = 0; $i < 16; ++$i) {
                $message->setMeta('probe_'.$i, 'x');
            }
        }
        $this->em->flush();
        $this->readAgain();
        gc_collect_cycles();
        memory_reset_peak_usage();
        $before = memory_get_usage();

        $spool = static::getContainer()->get(ProjectExport::class)->collect($this->project, $this->owner, null, null);

        $grew = memory_get_peak_usage() - $before;
        self::assertGreaterThan(100 * 100000, static::getContainer()->get(ProjectExportZip::class)->size($spool));
        self::assertLessThan(self::MAX_GROWTH, $grew, sprintf('A chat of 10 MB took %.0f MB.', $grew / self::MEGABYTE));
    }

    /** Collects and writes the ZIP, and checks that it is as long as was said before the first byte. */
    private function export(?string $group = null): string
    {
        $spool = static::getContainer()->get(ProjectExport::class)->collect($this->project, $this->owner, $group, 'Europe/Berlin');
        $writer = static::getContainer()->get(ProjectExportZip::class);
        $size = $writer->size($spool);
        $content = '';
        $writer->send($spool, static function (string $data) use (&$content): void {
            $content .= $data;
        });
        self::assertSame($size, \strlen($content));

        return $content;
    }

    private function open(string $content): \ZipArchive
    {
        $path = tempnam(sys_get_temp_dir(), 'project-export-attack');
        self::assertIsString($path);
        $this->outside[] = $path;
        file_put_contents($path, $content);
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

    /**
     * @return list<string> what was found of the mark, with what stands behind it
     */
    private function marksIn(string $content): array
    {
        preg_match_all('/'.self::MARK.'[^"\r\n]{0,60}/', $content, $found);

        return array_values(array_unique($found[0]));
    }

    /**
     * Writes the mark into every text of these rows that is not meant to be in the ZIP.
     *
     * @param list<int> $ids
     */
    private function mark(string $table, string $key, array $ids): void
    {
        $connection = $this->em->getConnection();
        /** @var array<string, int|string> $columns */
        $columns = $connection->fetchAllKeyValue(
            'SELECT COLUMN_NAME, CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CHARACTER_MAXIMUM_LENGTH >= ?',
            [$table, \strlen(self::MARK)],
        );
        self::assertSame([], array_diff(self::MEANT[$table], array_keys($columns)), $table.' has no such column any more.');
        foreach (array_diff_key($columns, array_flip(self::MEANT[$table])) as $column => $length) {
            foreach ($ids as $id) {
                $mark = $length < self::ROOM_FOR_JSON ? substr(self::MARK.$id, 0, (int) $length) : '{"mark":"'.self::MARK.' '.$column.' '.$id.'"}';
                $connection->update($table, [$column => $mark], [$key => $id]);
            }
        }
    }

    private function fileOfTheServer(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'project-export-attack');
        self::assertIsString($path);
        $this->outside[] = $path;
        file_put_contents($path, 'SECRET file of the server');

        return $path;
    }

    /** Forgets every entity, so the export reads what stands in the database. */
    private function readAgain(): void
    {
        $this->em->clear();
        $this->project = $this->em->find(Project::class, $this->project->getId()) ?? throw new \LogicException('The project is gone.');
        $this->owner = $this->em->find(User::class, $this->owner->getId()) ?? throw new \LogicException('The account is gone.');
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

    /** A chat of the owner in the project; a question and an answer in turn. */
    private function chat(string ...$lines): Chat
    {
        $chat = $this->newChat($this->owner, $this->project)->setTitle('Tiles');
        foreach (array_values($lines) as $i => $line) {
            $this->em->persist($this->message($chat, $this->owner, $line, $i));
        }
        $this->em->flush();

        return $chat;
    }

    /** A question the member wrote into a chat of the owner: the turn runs for the owner, the words are the member's. */
    private function askedByTheMember(Chat $chat, string $line): void
    {
        $this->em->persist($this->message($chat, $this->owner, $line, 2 * \count($this->messagesOf($chat)))->setAuthorId((int) $this->member->getId()));
        $this->em->flush();
    }

    private function message(Chat $chat, User $account, string $line, int $place): Message
    {
        return (new Message())
            ->setUserId((int) $account->getId())
            ->setChat($chat)
            ->setTrackingId(1)
            ->setProviderIndex('WEB')
            ->setUnixTimestamp(1700000000 + $place)
            ->setDateTime('20231114221320')
            ->setMessageType('WEB')
            ->setFile(0)
            ->setTopic('CHAT')
            ->setLanguage('en')
            ->setText($line)
            ->setDirection(0 === $place % 2 ? 'IN' : 'OUT')
            ->setStatus('complete');
    }

    /**
     * @return list<Message>
     */
    private function messagesOf(Chat $chat): array
    {
        return $this->em->getRepository(Message::class)->findBy(['chatId' => $chat->getId()], ['unixTimestamp' => 'ASC']);
    }
}
