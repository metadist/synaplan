<?php

declare(strict_types=1);

namespace App\Tests\Support;

/** Word and PowerPoint files as the programs write them, with what our own model does not know. */
final class OfficeFileFixture
{
    private const W = 'xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" xmlns:mc="http://schemas.openxmlformats.org/markup-compatibility/2006" xmlns:wps="http://schemas.microsoft.com/office/word/2010/wordprocessingShape" xmlns:v="urn:schemas-microsoft-com:vml"';
    private const P = 'xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main"';
    private const HEAD = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'."\n";

    /** @param string|null $body paragraphs instead of the usual ones */
    public static function word(string $dir, ?string $body = null, string $prolog = ''): string
    {
        $cell = static fn (string $text): string => '<w:tc><w:tcPr><w:shd w:val="clear" w:fill="DDE8F0"/></w:tcPr><w:p><w:r><w:t>'.$text.'</w:t></w:r></w:p></w:tc>';
        $body ??= '<w:p><w:pPr><w:pStyle w:val="Heading1"/></w:pPr><w:r><w:t>Offer</w:t></w:r></w:p>'
            .'<w:p><w:r><w:t xml:space="preserve">The price is </w:t></w:r><w:r><w:rPr><w:b/><w:color w:val="C00000"/></w:rPr><w:t>1200</w:t></w:r><w:r><w:t xml:space="preserve"> EUR, paid in May.</w:t></w:r><w:r><w:footnoteReference w:id="2"/></w:r></w:p>'
            .'<w:tbl><w:tr>'.$cell('Boat').$cell('1200 EUR').'</w:tr><w:tr>'.$cell('Oars').$cell('40 EUR').'</w:tr></w:tbl>'
            .'<w:p><w:r><mc:AlternateContent><mc:Choice Requires="wps"><w:drawing><wps:txbx><w:txbxContent><w:p><w:r><w:t>Box: 1200 EUR</w:t></w:r></w:p></w:txbxContent></wps:txbx></w:drawing></mc:Choice><mc:Fallback><w:pict><v:textbox><w:txbxContent><w:p><w:r><w:t>Box: 1200 EUR</w:t></w:r></w:p></w:txbxContent></v:textbox></w:pict></mc:Fallback></mc:AlternateContent></w:r></w:p>'
            .'<w:sdt><w:sdtContent><w:p><w:pPr><w:pStyle w:val="ListParagraph"/></w:pPr><w:r><w:t>First</w:t></w:r><w:r><w:tab/></w:r><w:r><w:t>point</w:t></w:r></w:p></w:sdtContent></w:sdt>'
            .'<w:sectPr><w:pgSz w:w="11906" w:h="16838"/></w:sectPr>';
        $type = static fn (string $part, string $type): string => sprintf('<Override PartName="/%s" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.%s+xml"/>', $part, $type);

        return self::archive($dir.'/fixture-'.bin2hex(random_bytes(4)).'.docx', [
            '[Content_Types].xml' => self::HEAD.'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="png" ContentType="image/png"/>'
                .$type('word/header1.xml', 'header').$type('word/document.xml', 'document.main').$type('word/styles.xml', 'styles').$type('word/footnotes.xml', 'footnotes').'</Types>',
            'word/document.xml' => self::HEAD.$prolog.'<w:document '.self::W.'><w:body>'.$body.'</w:body></w:document>',
            'word/header1.xml' => self::HEAD.'<w:hdr '.self::W.'><w:p><w:pPr><w:pStyle w:val="Header"/></w:pPr><w:r><w:t>Marlene Boats, 1200 EUR</w:t></w:r></w:p></w:hdr>',
            'word/footnotes.xml' => self::HEAD.'<w:footnotes '.self::W.'><w:footnote w:id="0" w:type="separator"><w:p><w:r><w:separator/></w:r></w:p></w:footnote><w:footnote w:id="2"><w:p><w:r><w:t>Without delivery.</w:t></w:r></w:p></w:footnote></w:footnotes>',
            'word/styles.xml' => self::HEAD.'<w:styles '.self::W.'><w:style w:styleId="Heading1"/></w:styles>',
            'word/media/image1.png' => "\x89PNG\r\n\x1a\nnot really",
        ]);
    }

    /**
     * Two slides; the one in slide2.xml is shown first.
     *
     * @param string|null $last   shapes of the last slide instead of the usual one
     * @param string      $folder how the list of the slides calls their folder
     */
    public static function slides(string $dir, ?string $last = null, string $folder = 'slides/'): string
    {
        $shape = static fn (string $type, string $paragraphs): string => '<p:sp><p:nvSpPr><p:cNvPr id="2" name="x"/><p:cNvSpPr/><p:nvPr><p:ph type="'.$type.'"/></p:nvPr></p:nvSpPr><p:txBody><a:bodyPr/><a:lstStyle/>'.$paragraphs.'</p:txBody></p:sp>';
        $slide = static fn (string $shapes): string => self::HEAD.'<p:sld '.self::P.'><p:cSld><p:spTree>'.$shapes.'</p:spTree></p:cSld></p:sld>';
        $type = static fn (string $part, string $type): string => sprintf('<Override PartName="/%s" ContentType="application/vnd.openxmlformats-officedocument.presentationml.%s+xml"/>', $part, $type);

        return self::archive($dir.'/fixture-'.bin2hex(random_bytes(4)).'.pptx', [
            '[Content_Types].xml' => self::HEAD.'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                .$type('ppt/presentation.xml', 'presentation.main').$type('ppt/slides/slide1.xml', 'slide').$type('ppt/slides/slide2.xml', 'slide').$type('ppt/slideMasters/slideMaster1.xml', 'slideMaster').'</Types>',
            'ppt/presentation.xml' => self::HEAD.'<p:presentation '.self::P.'><p:sldMasterIdLst><p:sldMasterId id="2147483648" r:id="rId9"/></p:sldMasterIdLst><p:sldIdLst><p:sldId id="257" r:id="rId3"/><p:sldId id="256" r:id="rId2"/></p:sldIdLst></p:presentation>',
            'ppt/_rels/presentation.xml.rels' => self::HEAD.'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId2" Target="'.$folder.'slide1.xml"/><Relationship Id="rId3" Target="'.$folder.'slide2.xml"/><Relationship Id="rId9" Target="slideMasters/slideMaster1.xml"/></Relationships>',
            'ppt/slides/slide1.xml' => $slide($last ?? $shape('title', '<a:p><a:r><a:rPr lang="en-US" sz="3200"/><a:t>Prices</a:t></a:r></a:p>')),
            'ppt/slides/slide2.xml' => $slide($shape('title', '<a:p><a:r><a:rPr lang="en-US" sz="3200" b="1"/><a:t>Spring boats</a:t></a:r></a:p>').$shape('body', '<a:p><a:pPr lvl="1"/><a:r><a:rPr lang="en-US" sz="1800"/><a:t>Three new models</a:t></a:r></a:p>')),
            'ppt/slideMasters/slideMaster1.xml' => self::HEAD.'<p:sldMaster '.self::P.'/>',
        ]);
    }

    /** @param array<string, string> $parts */
    public static function archive(string $path, array $parts): string
    {
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        foreach ($parts as $name => $bytes) {
            $zip->addFromString($name, $bytes);
        }
        $zip->close();

        return $path;
    }
}
