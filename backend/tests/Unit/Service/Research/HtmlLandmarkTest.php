<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Research;

use App\Service\Research\HtmlLandmark;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class HtmlLandmarkTest extends TestCase
{
    #[TestWith(['<nav>n</nav><main><div>a</div><div>b</div></main><footer>f</footer>', '<div>a</div><div>b</div>'])]
    #[TestWith(['<div role="main"><div>a</div><div>b</div></div><div>c</div>', '<div>a</div><div>b</div>'])]
    #[TestWith(['<DIV class="wide site-content"><Div>a</dIV>b</DIV>c', '<Div>a</dIV>b'])]
    #[TestWith(['<section id=content><section>a</section>b</section>c', '<section>a</section>b'])]
    #[TestWith(['<div title="a > b" id="main">x</div>y', 'x'])]
    #[TestWith(['<div class="[&>p]:mt-2" id="main">x</div>y', 'x'])]
    #[TestWith(['<main><script>w("</main><main>")</script>x</main>y', '<script>w("</main><main>")</script>x'])]
    #[TestWith(['<main><!-- </main> -->x</main>y', '<!-- </main> -->x'])]
    #[TestWith(['<main><div>a</div> the page ends early', '<div>a</div> the page ends early'])]
    public function testTheLandmarkEndsWhereItsOwnTagCloses(string $html, string $inner): void
    {
        self::assertSame($inner, HtmlLandmark::inner($html));
    }

    #[TestWith(['<article>one</article><article>two</article><div id="content">story</div>', 'story'])]
    #[TestWith(['<article>one<article>a comment</article></article>', 'one<article>a comment</article>'])]
    #[TestWith(['<article>one</article><main>story</main>', 'story'])]
    public function testOnlyALandmarkThatStandsAloneCounts(string $html, string $inner): void
    {
        self::assertSame($inner, HtmlLandmark::inner($html));
    }

    #[TestWith(['<div data-role="main">x</div>'])]
    #[TestWith(['<div data-q="x id=content">x</div>'])]
    #[TestWith(['<div class="h-column__content main-content-wrap">x</div>'])]
    #[TestWith(['<mainframe>x</mainframe>'])]
    #[TestWith(['a < b and no tag at all'])]
    #[TestWith([''])]
    public function testAPageWithoutALandmarkHasNone(string $html): void
    {
        self::assertSame('', HtmlLandmark::inner($html));
    }

    #[TestWith(['<a href="/x>menu</a>'])]
    #[TestWith(['<script src="a.js"/>'])]
    #[TestWith(['<svg class="i"/><svg-icon name="menu"></svg-icon>'])]
    #[TestWith(['<noscript>'])]
    #[TestWith(['<!-->'])]
    #[TestWith(['<!-- a --!>'])]
    #[TestWith(['<script>'])]
    public function testCarelessMarkupBeforeTheContentDoesNotHideIt(string $before): void
    {
        self::assertSame('story', HtmlLandmark::inner($before.'<main>story</main>'));
    }

    #[TestWith(['<script>'])]
    #[TestWith(['<!-- '])]
    #[TestWith(['<div>'])]
    #[TestWith(['<div a="'])]
    #[TestWith(['<main>x</main>'])]
    public function testAPageWrittenToStallTheReaderIsReadInOnePass(string $repeated): void
    {
        $start = hrtime(true);

        HtmlLandmark::inner(str_repeat($repeated, 100000));

        self::assertLessThan(5.0, (hrtime(true) - $start) / 1e9);
    }
}
