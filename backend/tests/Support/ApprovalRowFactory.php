<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Service\Tool\ApprovalActionName;
use App\Service\Tool\ApprovalArgsRedactor;
use App\Service\Tool\ApprovalFields;
use App\Service\Tool\ApprovalRow;
use Symfony\Component\Translation\Loader\YamlFileLoader;
use Symfony\Component\Translation\Translator;

/** How an approval reads, with the real catalogs. */
final class ApprovalRowFactory
{
    public const LOCALES = ['en', 'de', 'es', 'fr', 'tr'];

    public static function create(): ApprovalRow
    {
        return new ApprovalRow(new ApprovalActionName(self::translator()), self::fields());
    }

    public static function fields(): ApprovalFields
    {
        return new ApprovalFields(self::translator(), new ApprovalActionName(self::translator()), new ApprovalArgsRedactor());
    }

    public static function translator(): Translator
    {
        $translator = new Translator('en');
        $translator->setFallbackLocales(['en']);
        $translator->addLoader('yaml', new YamlFileLoader());
        foreach (self::LOCALES as $locale) {
            foreach (['approvals', 'emails'] as $catalog) {
                $translator->addResource('yaml', dirname(__DIR__, 2).'/translations/'.$catalog.'.'.$locale.'.yaml', $locale, $catalog);
            }
        }

        return $translator;
    }
}
