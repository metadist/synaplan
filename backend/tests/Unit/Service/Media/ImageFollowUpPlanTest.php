<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Media;

use App\Entity\File;
use App\Entity\Message;
use App\Service\Media\ImageFollowUpPlan;
use Doctrine\Common\Collections\ArrayCollection;
use PHPUnit\Framework\TestCase;

final class ImageFollowUpPlanTest extends TestCase
{
    public function testGermanSceneFollowUpIsACreativeImageEdit(): void
    {
        self::assertTrue(ImageFollowUpPlan::isCreativeImageFollowUp(
            'schon super. lass es genau so aber mach den zweiten (alten, sitzenden) vogel auch fliegend. und dann "SYNAPLAN" in capital buchstaben oben rechts in die ecke. beide vögel fliegend wie der neu generierte und den hintergrund eher blass und verschwommen wie im rechten unteren teil des bilds.',
        ));
    }

    public function testPixelExactStampStaysFileWork(): void
    {
        self::assertFalse(ImageFollowUpPlan::isCreativeImageFollowUp(
            'Stempel unten rechts INTERNAL drauf. Das vorhandene Bild, keins neu malen.',
        ));
    }

    public function testAdjustPlanRewritesCodeRunToImageGeneration(): void
    {
        $out = ImageFollowUpPlan::adjustPlan(
            [
                'version' => 1,
                'language' => 'en',
                'reply_node' => 'n1',
                'tasks' => [[
                    'id' => 'n1',
                    'capability' => 'code_run',
                    'params' => ['script' => 'print("stamp")', 'image' => 'python'],
                ]],
            ],
            'lass es genau so aber mach den zweiten vogel auch fliegend und schreib SYNAPLAN oben rechts',
        );

        self::assertSame('image_generation', $out['tasks'][0]['capability']);
        self::assertSame('reference_images', $out['tasks'][0]['params']['input_mode']);
        self::assertArrayNotHasKey('script', $out['tasks'][0]['params']);
        self::assertStringContainsString('fliegend', $out['tasks'][0]['inputs']['prompt']);
    }

    public function testAdjustPlanLeavesAStampScriptAlone(): void
    {
        $payload = [
            'tasks' => [[
                'id' => 'n1',
                'capability' => 'code_run',
                'params' => ['script' => 'stamp()', 'image' => 'python'],
            ]],
        ];

        $out = ImageFollowUpPlan::adjustPlan(
            $payload,
            'Stempel unten rechts INTERNAL drauf. Das vorhandene Bild, keins neu malen.',
        );

        self::assertSame('code_run', $out['tasks'][0]['capability']);
    }

    public function testSwappingAnObjectOnThePosterIsAPictureEdit(): void
    {
        self::assertTrue(ImageFollowUpPlan::isCreativeImageFollowUp(
            'tausch das auto unten rechts mit diesem orangenen ranger aus. außerdem oben nur berlin, und die schrift ein bisschen anders. schau dir nochmal die aktuellen bond poster an. der text der jetzt drauf ist soll bleiben aber etwas anders verteilt',
        ));
        self::assertFalse(ImageFollowUpPlan::isCreativeImageFollowUp(
            'schau dir nochmal die aktuellen bond poster an',
        ));
    }

    public function testAChatPlanBecomesAnImageEditWhenTheThreadShowsThePicture(): void
    {
        $text = 'tausch das auto unten rechts mit diesem orangenen ranger aus. die schrift ein bisschen anders';
        $out = ImageFollowUpPlan::adjustPlan(
            [
                'reply_node' => 'n2',
                'tasks' => [
                    ['id' => 'n1', 'capability' => 'web_search'],
                    ['id' => 'n2', 'capability' => 'chat', 'depends_on' => ['n1']],
                ],
            ],
            $text,
            null,
            [$this->outgoingPicture('poster.png'), $this->outgoingText('Something went wrong')],
        );

        self::assertSame('n1', $out['reply_node']);
        self::assertCount(1, $out['tasks']);
        self::assertSame('image_generation', $out['tasks'][0]['capability']);
        self::assertSame('reference_images', $out['tasks'][0]['params']['input_mode']);
        self::assertSame($text, $out['tasks'][0]['inputs']['prompt']);
    }

    public function testAChatPlanStaysChatWhenThereIsNoPicture(): void
    {
        $payload = ['tasks' => [['id' => 'n1', 'capability' => 'chat']]];

        $out = ImageFollowUpPlan::adjustPlan(
            $payload,
            'tausch das auto unten rechts mit diesem orangenen ranger aus',
        );

        self::assertSame('chat', $out['tasks'][0]['capability']);
    }

    public function testAnAttachedPhotoTurnsTheSameChatPlanIntoAnImageEdit(): void
    {
        $out = ImageFollowUpPlan::adjustPlan(
            ['tasks' => [['id' => 'n1', 'capability' => 'chat']]],
            'tausch das auto unten rechts mit diesem orangenen ranger aus',
            $this->withImage('ranger.png'),
        );

        self::assertSame('image_generation', $out['tasks'][0]['capability']);
    }

    private function outgoingPicture(string $path): Message
    {
        $message = $this->createStub(Message::class);
        $message->method('getDirection')->willReturn('OUT');
        $message->method('getFilePath')->willReturn($path);
        $message->method('getText')->willReturn('');

        return $message;
    }

    private function outgoingText(string $text): Message
    {
        $message = $this->createStub(Message::class);
        $message->method('getDirection')->willReturn('OUT');
        $message->method('getFilePath')->willReturn('');
        $message->method('getText')->willReturn($text);

        return $message;
    }

    private function withImage(string $name): Message
    {
        $file = $this->createStub(File::class);
        $file->method('getFileName')->willReturn($name);
        $file->method('getFileType')->willReturn(pathinfo($name, PATHINFO_EXTENSION));
        $message = $this->createStub(Message::class);
        $message->method('getText')->willReturn('');
        $message->method('getFile')->willReturn(0);
        $message->method('getFilePath')->willReturn('');
        $message->method('getFiles')->willReturn(new ArrayCollection([$file]));

        return $message;
    }
}
