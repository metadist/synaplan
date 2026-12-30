<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Project;

use App\Service\Project\ProjectChatAddressing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Gate G39: 60 messages of a chat several people write in, twelve in each
 * language of the app, and whether each is for the AI. All of them hold.
 */
final class ProjectChatAddressingTest extends TestCase
{
    /** @var array<string, list<array{0: bool, 1: string}>> */
    private const CORPUS = [
        'en' => [
            [true, '@AI how wide is the niche?'],
            [true, 'Ben, we can ask it: @ai, what does oak cost per metre?'],
            [true, "Can you sum this up?\n\nThanks @AI!"],
            [true, '@Ben Maler and @AI: which day suits the plumber?'],
            [true, '**@AI** make a list of what is missing'],
            [true, '@Synaplan please draft the mail to the landlord'],
            [false, 'Did the AI already answer you?'],
            [false, "> @AI how wide is the niche?\n\nI measured it, 62 cm."],
            [false, 'She wrote "@AI what does it cost" and got no answer'],
            [false, 'Use `@ai` in front of the question, then it answers'],
            [false, 'Write to office@ai.com about the invoice'],
            [false, 'The @ai-team meets on Monday at nine'],
        ],
        'de' => [
            [true, '@KI wie breit ist die Nische?'],
            [true, 'Hallo zusammen, @ki: was kostet Eiche pro Meter?'],
            [true, 'Kannst du das bitte zusammenfassen, @AI?'],
            [true, '@Ben und @KI, wann kommt der Klempner?'],
            [true, "Die Maße sind 62 × 200 cm.\n@KI passt da ein Kühlschrank rein?"],
            [true, '(@Synaplan) schreib bitte eine Mail an den Vermieter'],
            [false, 'Hat die KI dir schon geantwortet?'],
            [false, "> @KI wie breit ist die Nische?\nHab ich gemessen, 62 cm."],
            [false, 'Er schrieb „@KI was kostet das“ und wartet noch'],
            [false, 'Schreib an info@ki.de wegen der Rechnung'],
            [false, 'Der @Kiosk an der Ecke hat bis acht offen'],
            [false, '@Ben kannst du am Montag den Klempner anrufen?'],
        ],
        'es' => [
            [true, '@IA ¿qué ancho tiene el hueco?'],
            [true, '¿Nos ayudas, @ia?'],
            [true, 'Ana, pregunto yo: @AI ¿cuánto cuesta el roble por metro?'],
            [true, '¿@IA puede hacer una lista de lo que falta?'],
            [true, "Son 62 cm.\n\n@Synaplan, ¿cabe una nevera?"],
            [true, '@Ben y @IA: ¿qué día viene el fontanero?'],
            [false, '¿Ya te contestó la IA?'],
            [false, "> @IA ¿qué ancho tiene?\n\nLo medí yo, 62 cm."],
            [false, 'Escribió «@IA ¿cuánto cuesta?» y sigue esperando'],
            [false, 'Manda la factura a hola@ia.es, por favor'],
            [false, '@Iago, ¿puedes llamar al fontanero el lunes?'],
            [false, "Este es el texto:\n```\n@IA resume esto\n```\n¿Te parece bien?"],
        ],
        'fr' => [
            [true, '@IA quelle est la largeur de la niche ?'],
            [true, 'Bonjour à tous, @ia : combien coûte le chêne au mètre ?'],
            [true, "Tu peux résumer, s'il te plaît, @AI ?"],
            [true, "Demandons à l'assistant… @IA, qu'est-ce qui manque ?"],
            [true, '@Ben et @IA, quel jour vient le plombier ?'],
            [true, "La niche fait 62 cm.\n@SYNAPLAN un frigo rentre dedans ?"],
            [false, "L'IA t'a déjà répondu ?"],
            [false, "> @IA quelle est la largeur ?\n\nJe l'ai mesurée, 62 cm."],
            [false, 'Il a écrit « @IA combien ça coûte » et il attend'],
            [false, 'Envoie la facture à contact@ia.fr'],
            [false, 'Regarde leur page : https://example.com/@ia'],
            [false, '@Ben, tu peux appeler le plombier lundi ?'],
        ],
        'tr' => [
            [true, '@YZ niş ne kadar geniş?'],
            [true, "Merhaba, @yz'ye soralım: meşenin metresi kaç lira?"],
            [true, 'Bunu özetler misin @AI?'],
            [true, '@Ben ve @YZ, tesisatçı hangi gün geliyor?'],
            [true, "Ölçüler 62 × 200 cm.\n@YZ buraya buzdolabı sığar mı?"],
            [true, '@synaplan ev sahibine bir mail yaz lütfen'],
            [false, 'YZ sana cevap verdi mi?'],
            [false, "> @YZ niş ne kadar geniş?\n\nÖlçtüm, 62 cm."],
            [false, 'Ben “@YZ kaç lira” yazdı, hâlâ bekliyor'],
            [false, 'Faturayı destek@yz.com adresine gönder'],
            [false, '@yzer pazartesi tesisatçıyı arar mısın?'],
            [false, "~~~\n@YZ bunu özetle\n~~~\nBöyle mi yazmıştın?"],
        ],
    ];

    /** @return iterable<string, array{0: bool, 1: string}> */
    public static function corpus(): iterable
    {
        foreach (self::CORPUS as $language => $messages) {
            foreach ($messages as $number => [$forTheAi, $text]) {
                yield $language.' '.($number + 1).' '.($forTheAi ? 'answer' : 'no answer') => [$forTheAi, $text];
            }
        }
    }

    #[DataProvider('corpus')]
    public function testItKnowsWhoIsMeant(bool $forTheAi, string $text): void
    {
        self::assertSame($forTheAi, ProjectChatAddressing::namesAi($text));
    }

    public function testTheCorpusIsWhole(): void
    {
        self::assertSame(['en' => 12, 'de' => 12, 'es' => 12, 'fr' => 12, 'tr' => 12], array_map(\count(...), self::CORPUS));
        $texts = array_column(array_merge(...array_values(self::CORPUS)), 1);
        self::assertCount(60, array_unique($texts));
    }

    /** @return iterable<string, array{0: bool, 1: string}> */
    public static function edges(): iterable
    {
        yield 'nothing' => [false, ''];
        yield 'the handle alone' => [true, '@AI'];
        yield 'any case' => [true, '@sYnApLaN'];
        yield 'possessive' => [true, "What was @AI's last number?"];
        yield 'at the end of a sentence' => [true, 'Ask @AI.'];
        yield 'two at signs' => [false, '@@ai'];
        yield 'a longer name' => [false, '@ai_bot and @airport and @ai.example'];
        yield 'a handle of an address' => [false, '@ai@example.com'];
        yield 'measures in inches are no quote' => [true, 'The board is 5" wide, @AI is 6" better?'];
        yield 'a quote before the question' => [true, 'He said "62 cm". @AI is that enough?'];
        yield 'two quotes with the question between' => [true, '"One" @AI or "two"?'];
        yield 'a quote over two lines is none' => [true, "\"a\n@AI b\""];
        yield 'a fence that was never closed' => [false, "Look:\n```\n@AI do it"];
        yield 'after a closed fence' => [true, "```php\n\$a = '@x';\n```\n@AI what does this do?"];
        yield 'in double backticks' => [false, 'Write ``@AI `now` ``'];
        yield 'an open backtick is none' => [true, 'The ` key is stuck, @AI what now?'];
        yield 'a pasted text' => [false, "Here it is\n<pasted-content>\nmail: @AI please\n</pasted-content>"];
        yield 'a question under a pasted text' => [true, "<pasted-content>\nmail\n</pasted-content>\n@AI sum it up"];
        yield 'a quoted line with Windows line ends' => [false, "> @AI one\r\n\r\ntwo"];
        yield 'bytes that are no text' => [true, "\xC3\x28 @AI go on"];
        yield 'a very long message' => [true, str_repeat('word "quote" `code` ', 5000).'@AI'];
        yield 'German book quotes around the question' => [true, '»Eiche« @KI »Buche«: was hält länger?'];
        yield 'inside German book quotes' => [false, 'Er schrieb »@KI was kostet das« und wartet'];
        yield 'French quotes around the question' => [true, '« chêne » @IA « hêtre » ?'];
        yield 'right to left' => [true, "\u{200F}@AI מה הרוחב?"];
        yield 'code of two kinds' => [true, 'Use ``a ` b`` or `c`, @AI?'];
        yield 'many open quotes' => [true, str_repeat(' "', 9001).' @AI'];
    }

    #[DataProvider('edges')]
    public function testEdges(bool $forTheAi, string $text): void
    {
        self::assertSame($forTheAi, ProjectChatAddressing::namesAi($text));
    }

    /** @return iterable<string, array{0: string}> */
    public static function slowTexts(): iterable
    {
        yield 'runs of backticks, each of another length' => [implode(' ', array_map(static fn (int $length): string => str_repeat('`', $length), range(1, 1000)))];
        yield 'one long run of backticks' => ['a '.str_repeat('`', 200_000).str_repeat(' a', 100_000)];
        yield 'open quotes' => [str_repeat('“', 100_000).str_repeat('„', 100_000).str_repeat('«', 100_000)];
    }

    #[DataProvider('slowTexts')]
    public function testNoTextHoldsTheChatUp(string $text): void
    {
        $start = hrtime(true);

        self::assertTrue(ProjectChatAddressing::namesAi($text."\n@AI"));
        self::assertLessThan(2.0, (hrtime(true) - $start) / 1e9);
    }

    public function testAPersonWhoseNameBeginsLikeTheAiIsAPerson(): void
    {
        $people = [7 => 'Ki Nguyen', 8 => 'Ai Weiwei', 9 => 'AI'];

        self::assertFalse(ProjectChatAddressing::namesAi('@Ki Nguyen and @ai weiwei, who brings the tiles?', $people));
        self::assertTrue(ProjectChatAddressing::namesAi('@Ki Nguyen, let us ask: @KI how wide?', $people));
        self::assertTrue(ProjectChatAddressing::namesAi('@AI how wide?', $people), 'a person who is called exactly that does not take the handle away');
        self::assertTrue(ProjectChatAddressing::namesAi('@Ki Nguyen how wide?'), 'nobody of that name is here');
    }

    public function testItKnowsAMessageToAPerson(): void
    {
        $people = [7 => 'Ben Maler', 8 => 'Zoë'];

        foreach (['@Ben Maler look at this', ' @ben look', "> quoted\n@Zoë, look", '@Ben: ok'] as $text) {
            self::assertTrue(ProjectChatAddressing::beginsWithPerson($text, $people), $text);
        }
        foreach (['Look, @Ben', '@Benjamin look', 'Ben look', '@Maler look', ''] as $text) {
            self::assertFalse(ProjectChatAddressing::beginsWithPerson($text, $people), $text);
        }
        self::assertFalse(ProjectChatAddressing::beginsWithPerson('@Ben look', []));
    }
}
