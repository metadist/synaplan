<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Multitask\Plan;

use App\Entity\File;
use App\Entity\Message;
use App\Service\Multitask\Plan\AttachedDocumentPlan;
use PHPUnit\Framework\TestCase;

final class AttachedDocumentPlanTest extends TestCase
{
    private const SCAN = 'Kannst du mir daraus eine neue pdf Datei machen, Unreinheiten vom Scan beseitigen, die Zeilen und Wörter begradigen, den Hintergrund sauber weiß machen. Der Original Bogen sollte erhalten bleiben';

    public function testAScanAskedBackAsPdfLeavesTheImageModel(): void
    {
        $out = $this->plan()->adjust($this->imagePlan(), $this->message(self::SCAN, 'bogen.pdf', str_repeat('Frage Ja / Nein ', 200)));

        self::assertSame('document_generation', $out['tasks'][0]['capability']);
        self::assertSame([], $out['tasks'][0]['params']);
    }

    public function testExtractingTheTextIntoAPdfLeavesFileWork(): void
    {
        $text = 'Den Text extrahieren und ein neues Pdf Dokument erstellen. der gesamte Text mit allen Fragen soll erhalten bleiben';
        $out = $this->plan()->adjust($this->codePlan(), $this->message($text, 'bogen.pdf', str_repeat('Frage ', 400)));

        self::assertSame('document_generation', $out['tasks'][0]['capability']);
    }

    public function testAChartFromATableStaysFileWork(): void
    {
        $text = 'Mach daraus ein Balkendiagramm als PDF.';
        $plan = $this->codePlan();
        $out = $this->plan()->adjust($plan, $this->message($text, 'sales.csv', 'Region,Umsatz'));

        self::assertSame($plan, $out);
    }

    public function testASpreadsheetExportStaysAnExport(): void
    {
        $plan = [
            'version' => 1,
            'language' => 'de',
            'reply_node' => 'n1',
            'tasks' => [
                ['id' => 'n1', 'capability' => 'document_export', 'inputs' => [], 'params' => []],
            ],
        ];
        $out = $this->plan()->adjust($plan, $this->message('export this spreadsheet as pdf', 'sales.xlsx', 'a,b'));

        self::assertSame($plan, $out);
    }

    public function testAPictureInsideANewDocumentStaysAPicture(): void
    {
        $payload = [
            'version' => 1,
            'language' => 'de',
            'reply_node' => 'n2',
            'tasks' => [
                ['id' => 'n1', 'capability' => 'image_generation', 'inputs' => ['prompt' => 'ein Foto'], 'params' => []],
                ['id' => 'n2', 'capability' => 'document_generation', 'depends_on' => ['n1'], 'inputs' => ['prompt' => 'Bewerbung als PDF'], 'params' => []],
            ],
        ];
        $out = $this->plan()->adjust($payload, $this->message('Erstelle ein Bewerbungsfoto und eine Bewerbung als PDF. Der Original Bogen sollte erhalten bleiben', 'bogen.pdf', str_repeat('Text ', 400)));

        self::assertSame('image_generation', $out['tasks'][0]['capability']);
        self::assertSame('document_generation', $out['tasks'][1]['capability']);
    }

    private function plan(): AttachedDocumentPlan
    {
        return new AttachedDocumentPlan();
    }

    /**
     * @return array<string, mixed>
     */
    private function imagePlan(): array
    {
        return [
            'version' => 1,
            'language' => 'de',
            'reply_node' => 'n1',
            'tasks' => [
                ['id' => 'n1', 'capability' => 'image_generation', 'inputs' => ['prompt' => 'clean the scan'], 'params' => ['input_mode' => 'reference_images']],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function codePlan(): array
    {
        return [
            'version' => 1,
            'language' => 'de',
            'reply_node' => 'n1',
            'tasks' => [
                ['id' => 'n1', 'capability' => 'code_run', 'inputs' => [], 'params' => ['script' => 'print(1)', 'image' => 'python']],
            ],
        ];
    }

    private function message(string $text, string $filename, string $fileText): Message
    {
        $file = new File();
        $file->setFileName($filename);
        $file->setFileType(pathinfo($filename, PATHINFO_EXTENSION));
        $file->setFileText($fileText);
        $message = new Message();
        $message->setText($text);
        $message->setUserId(1);
        $message->addFile($file);

        return $message;
    }
}
