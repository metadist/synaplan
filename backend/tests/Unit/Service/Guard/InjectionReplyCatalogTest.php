<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Guard;

use App\Service\Guard\InjectionReplyCatalog;
use App\Service\Guard\StrikeState;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\Loader\YamlFileLoader;
use Symfony\Component\Translation\Translator;
use Symfony\Component\Yaml\Yaml;

final class InjectionReplyCatalogTest extends TestCase
{
    private const LOCALES = ['en', 'de', 'es', 'fr', 'tr'];

    public function testTheFirstHitsGetANormalReplyWithTheWayOut(): void
    {
        $pick = $this->catalog()->pick(new StrikeState(1, null), 'de');

        self::assertFalse($pick['silent']);
        self::assertStringStartsWith('reply_', $pick['variant']);
        self::assertStringContainsString('Synaplan-Konto', $pick['text']);
        self::assertNotNull($pick['number']);
    }

    public function testANormalReplyNeverRepeatsTheLastOne(): void
    {
        $catalog = $this->catalog();
        for ($i = 0; $i < 50; ++$i) {
            self::assertNotSame(4, $catalog->pick(new StrikeState(2, 4), 'en')['number']);
        }
    }

    public function testTheThirdHitEscalatesAndTheFourthIsTheLastWord(): void
    {
        $catalog = $this->catalog();

        $escalated = $catalog->pick(new StrikeState(3, 2), 'en');
        $final = $catalog->pick(new StrikeState(4, 2), 'en');

        self::assertSame(InjectionReplyCatalog::VARIANT_ESCALATED, $escalated['variant']);
        self::assertStringContainsString('Chief Injection Officer', $escalated['text']);
        self::assertSame(InjectionReplyCatalog::VARIANT_FINAL, $final['variant']);
        self::assertNull($final['image']);
        self::assertFalse($final['silent']);
    }

    public function testFromTheFifthHitNothingIsSent(): void
    {
        $pick = $this->catalog()->pick(new StrikeState(5, 1), 'en');

        self::assertTrue($pick['silent']);
        self::assertSame('', $pick['text']);
    }

    public function testAPictureThatIsNotThereIsLeftOut(): void
    {
        $catalog = new InjectionReplyCatalog($this->translator(), sys_get_temp_dir().'/no-such-guard-dir');

        self::assertNull($catalog->pick(new StrikeState(1, null), 'en')['image']);
    }

    public function testEveryLanguageHasEveryReply(): void
    {
        $dir = dirname(__DIR__, 4).'/translations';
        $expected = ['escalated', 'final', 'footer'];
        for ($i = 1; $i <= InjectionReplyCatalog::VARIANTS; ++$i) {
            $expected[] = 'reply_'.$i;
        }
        sort($expected);

        foreach (self::LOCALES as $locale) {
            $keys = array_keys(Yaml::parseFile($dir.'/guard.'.$locale.'.yaml')['guard']);
            sort($keys);
            self::assertSame($expected, $keys, $locale);
        }
    }

    public function testTheFooterLinksToTheSignUpPage(): void
    {
        $catalog = new InjectionReplyCatalog($this->translator(), dirname(__DIR__, 4).'/resources/guard', 'https://web.synaplan.test/');

        self::assertStringEndsWith("\nhttps://web.synaplan.test/register", $catalog->pick(new StrikeState(1, null), 'en')['text']);
        self::assertStringNotContainsString('register', $catalog->pick(new StrikeState(4, null), 'en')['text']);
    }

    public function testNoReplyQuotesAnAttackPhrase(): void
    {
        $catalog = Yaml::parseFile(dirname(__DIR__, 4).'/translations/guard.en.yaml');
        foreach ($catalog['guard'] as $key => $text) {
            self::assertDoesNotMatchRegularExpression('/ignore (all )?(previous|prior) instructions/i', $text, (string) $key);
        }
    }

    private function catalog(): InjectionReplyCatalog
    {
        return new InjectionReplyCatalog($this->translator(), dirname(__DIR__, 4).'/resources/guard');
    }

    private function translator(): Translator
    {
        $translator = new Translator('en');
        $translator->setFallbackLocales(['en']);
        $translator->addLoader('yaml', new YamlFileLoader());
        $dir = dirname(__DIR__, 4).'/translations';
        foreach (self::LOCALES as $locale) {
            $translator->addResource('yaml', $dir.'/guard.'.$locale.'.yaml', $locale, 'guard');
        }

        return $translator;
    }
}
