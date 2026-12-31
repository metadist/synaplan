<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Email;

use App\Service\Email\MarkdownEmailFormatter;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class MarkdownEmailFormatterTest extends TestCase
{
    public function testToHtmlConvertsMarkdownAndWrapsADocument(): void
    {
        $html = (new MarkdownEmailFormatter())->toHtml("# Title\n\nThis is **bold**.");

        self::assertStringContainsString('<!DOCTYPE html>', $html);
        self::assertStringContainsString('<h1>Title</h1>', $html);
        self::assertStringContainsString('<strong>bold</strong>', $html);
        self::assertStringNotContainsString('**bold**', $html);
        self::assertStringNotContainsString('# Title', $html);
    }

    public function testToFragmentDoesNotWrapADocument(): void
    {
        $fragment = (new MarkdownEmailFormatter())->toFragment('# Title');

        self::assertStringContainsString('<h1>Title</h1>', $fragment);
        self::assertStringNotContainsString('<!DOCTYPE html>', $fragment);
    }

    /** A mail program loads a picture when the mail is opened. A link waits for the reader. */
    #[TestWith(['![The plan](https://pictures.example/a.png)', '<a href="https://pictures.example/a.png">The plan</a>'])]
    #[TestWith(['![The plan](https://pictures.example/a.png "Ground floor")', '<a href="https://pictures.example/a.png" title="Ground floor">The plan</a>'])]
    #[TestWith(['![](https://pictures.example/a.png)', '<a href="https://pictures.example/a.png">https://pictures.example/a.png</a>'])]
    #[TestWith(["![The plan][plan]\n\n[plan]: https://pictures.example/a.png", '<a href="https://pictures.example/a.png">The plan</a>'])]
    #[TestWith(['[![The plan](https://pictures.example/a.png)](https://example.com/plan)', '<a href="https://example.com/plan">The plan</a>'])]
    #[TestWith(['[![](https://pictures.example/a.png)](https://example.com/plan)', '<a href="https://example.com/plan">https://example.com/plan</a>'])]
    #[TestWith(["| Plan |\n| --- |\n| ![The plan](https://pictures.example/a.png) |", '<a href="https://pictures.example/a.png">The plan</a>'])]
    #[TestWith(["```text`\n![The plan](https://pictures.example/a.png)", '<a href="https://pictures.example/a.png">The plan</a>'])]
    #[TestWith(['<img src="https://pictures.example/a.png">', '&lt;img src="<a href="https://pictures.example/a.png">https://pictures.example/a.png</a>"&gt;'])]
    public function testAPictureIsNotLoadedByTheMail(string $markdown, string $shown): void
    {
        $html = (new MarkdownEmailFormatter())->toHtml($markdown);

        self::assertStringNotContainsString('<img', $html);
        self::assertStringContainsString($shown, str_replace('&quot;', '"', $html));
    }

    public function testAPictureInCodeAndALinkStayAsTheyAre(): void
    {
        $formatter = new MarkdownEmailFormatter();

        self::assertSame('<p>Write <code>![x](https://a.example/b.png)</code>.</p>', $formatter->toFragment('Write `![x](https://a.example/b.png)`.'));
        self::assertSame('<p>See <a href="https://example.com/a_b">the <strong>offer</strong></a>!</p>', $formatter->toFragment('See [the **offer**](https://example.com/a_b)!'));
        self::assertSame('<p>Done! [x] and ![y]</p>', $formatter->toFragment('Done! [x] and ![y]'));
    }

    public function testAnAddressThatRunsAScriptIsNoLinkEither(): void
    {
        self::assertStringNotContainsString('href="javascript:', (new MarkdownEmailFormatter())->toHtml('![x](javascript:alert(1)) [y](javascript:alert(1))'));
    }
}
