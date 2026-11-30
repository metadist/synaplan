<?php

declare(strict_types=1);

namespace App\Service\Message\Classification;

/**
 * Whether the text may ask for something to be made: a picture, a video,
 * audio, or a file. A caller that asks to skip the sorter (a live voice
 * turn) keeps it for such a message, so a request to make something takes
 * the same route as a typed one and does not depend on the answering model
 * choosing to hand off.
 *
 * A wrong "yes" only costs the sorting call. A question about the user's own
 * documents is not one of these: it names no file type and no verb of making.
 */
final class MadeThingRequest
{
    private const MEDIA_OR_FILE = '/(?<![\p{L}\p{N}])(?:'
        .'bild(?:er|chen)?|foto|fotos|grafik|zeichnung|logo|illustration|poster|image|images|picture|pictures|photo|photos|drawing'
        .'|imagen|dibujo|dessin|resi?m\p{L}*|görsel\p{L}*|fotoğraf\p{L}*|çizim\p{L}*'
        .'|video|videos|vidéo|vídeo|clip|film|movie|animation'
        .'|audio|audiodatei|lied|song|musik|music|música|musique|müzik|şarkı|chanson|canción|podcast|hörbuch|jingle'
        .'|datei|file|fichier|archivo|dosya|pdf|docx|xlsx|pptx|csv|excel|powerpoint|word[- ]?(?:datei|file|dokument|document|doc)'
        .'|präsentation|presentation|présentation|presentación|sunum|folien|slides|tabelle|spreadsheet'
        .')(?![\p{L}\p{N}])/iu';

    private const MAKES_A_TEXT_FILE = '/(?<![\p{L}\p{N}])(?:'
        .'erstell\p{L}*|erzeug\p{L}*|generier\p{L}*|schreib\p{L}*|verfass\p{L}*|mach\p{L}*|bau\p{L}*|entwirf|entwerf\p{L}*'
        .'|create|generate|write|make|draft|produce|build'
        .'|crea\p{L}*|genera\p{L}*|escrib\p{L}*|redacta\p{L}*|haz'
        .'|crée\p{L}*|génère\p{L}*|écri\p{L}*|rédige\p{L}*|fais'
        .'|oluştur\p{L}*|yaz\p{L}*|hazırla\p{L}*|üret\p{L}*'
        .')(?![\p{L}\p{N}]).{0,60}?(?<![\p{L}\p{N}])(?:'
        .'dokument|document|documento|belge|bericht|report|rapport|informe|rapor|brief|letter|lettre|carta|mektup'
        .')(?![\p{L}\p{N}])/isu';

    public static function matches(?string $text): bool
    {
        $text = trim((string) $text);
        if ('' === $text) {
            return false;
        }

        return 1 === preg_match(self::MEDIA_OR_FILE, $text) || 1 === preg_match(self::MAKES_A_TEXT_FILE, $text);
    }
}
