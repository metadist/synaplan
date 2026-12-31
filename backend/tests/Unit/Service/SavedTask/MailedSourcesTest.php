<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\SavedTask;

use App\Service\SavedTask\MailedSources;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MailedSourcesTest extends TestCase
{
    private const FOUND = ['query' => 'news', 'results' => [
        ['title' => 'LWN', 'url' => 'https://lwn.net/Articles/1/'],
        ['title' => 'Linuxiac', 'url' => 'https://www.linuxiac.com/a_(b)'],
        ['title' => 'Odd', 'url' => 'javascript:alert(1)'],
        ['title' => 'LWN front page', 'url' => 'https://lwn.net/'],
    ]];

    /** @return iterable<string, array{string, string}> */
    public static function texts(): iterable
    {
        yield 'one mark' => ['OpenSSH 10.7 is out [1].', 'OpenSSH 10.7 is out ([lwn.net](https://lwn.net/Articles/1/)).'];
        yield 'two marks in a row' => ['Out now.[1][2]', 'Out now. ([lwn.net](https://lwn.net/Articles/1/), [linuxiac.com](https://www.linuxiac.com/a_%28b%29))'];
        yield 'two marks with a comma, one source twice' => ['Out now [1], [1]', 'Out now ([lwn.net](https://lwn.net/Articles/1/))'];
        yield 'a mark on a line of its own' => ["First\n[1] second", "First\n ([lwn.net](https://lwn.net/Articles/1/)) second"];
        yield 'an address the line shows already' => ["Out now – https://lwn.net/Articles/1/ [1]\nNext [1]", "Out now – https://lwn.net/Articles/1/\nNext ([lwn.net](https://lwn.net/Articles/1/))"];
        yield 'a longer address that begins like the source' => ['See https://lwn.net/Articles/1/ and the front page [4].', 'See https://lwn.net/Articles/1/ and the front page ([lwn.net](https://lwn.net/)).'];
        yield 'an address at the end of a sentence' => ['Read https://lwn.net/. [4]', 'Read https://lwn.net/.'];
        yield 'a number in inline code' => ['Use `items[1]` or ``a`[1]`` here [1].', 'Use `items[1]` or ``a`[1]`` here ([lwn.net](https://lwn.net/Articles/1/)).'];
        yield 'a number in a block of code' => ["```php\n\$a[1] = 2;\n```\nOut now [1]", "```php\n\$a[1] = 2;\n```\nOut now ([lwn.net](https://lwn.net/Articles/1/))"];
        yield 'a block of code that shows another fence' => ["~~~\n```\n\$a[1]\n~~~", "~~~\n```\n\$a[1]\n~~~"];
        yield 'a link the model wrote' => ['See [1](https://example.org/).', 'See [1](https://example.org/).'];
        yield 'a number that names no source' => ['As shown in [7].', 'As shown in [7].'];
        yield 'a source that is not a web address' => ['Read [3].', 'Read [3].'];
        yield 'no marks' => ['Nothing new today.', 'Nothing new today.'];
    }

    #[DataProvider('texts')]
    public function testAMarkBecomesALinkToItsSource(string $text, string $mailed): void
    {
        self::assertSame($mailed, MailedSources::linked($text, self::FOUND));
    }

    public function testWithoutASearchTheTextStaysAsItIs(): void
    {
        self::assertSame('Step [1] of 3', MailedSources::linked('Step [1] of 3', null));
        self::assertSame('Step [1] of 3', MailedSources::linked('Step [1] of 3', ['results' => []]));
    }
}
