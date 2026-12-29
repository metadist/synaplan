<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Service\SavedTask\SavedTaskWording;
use Symfony\Component\Translation\Loader\YamlFileLoader;
use Symfony\Component\Translation\Translator;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The real `approvals` catalog, for unit tests of code that writes approval
 * and refusal text in the account language.
 */
final class ApprovalsTranslator
{
    private const LOCALES = ['en', 'de', 'es', 'fr', 'tr'];

    public static function create(): TranslatorInterface
    {
        $translator = new Translator('en');
        $translator->setFallbackLocales(['en']);
        $translator->addLoader('yaml', new YamlFileLoader());
        foreach (self::LOCALES as $locale) {
            $translator->addResource('yaml', dirname(__DIR__, 2).'/translations/approvals.'.$locale.'.yaml', $locale, 'approvals');
        }

        return $translator;
    }

    /** The sentences of a Saved Task run, read from the real catalog. */
    public static function taskWording(): SavedTaskWording
    {
        return new SavedTaskWording(self::create());
    }
}
