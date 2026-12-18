<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Billing;

use App\Service\Billing\ForeignStripeObject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Stripe\StripeObject;

final class ForeignStripeObjectTest extends TestCase
{
    /** @return iterable<string, array{array<string, mixed>, ?string}> */
    public static function objects(): iterable
    {
        yield 'a SISmass checkout session' => [['id' => 'cs_1', 'metadata' => ['source' => 'sismass', 'sismass_tenant' => '9']], 'sismass'];
        yield 'a SISmass subscription' => [['id' => 'sub_1', 'metadata' => ['source' => 'sismass']], 'sismass'];
        yield 'an invoice of a SISmass subscription' => [['id' => 'in_1', 'metadata' => [], 'subscription_details' => ['metadata' => ['source' => 'sismass']]], 'sismass'];
        yield 'an invoice of a newer API version' => [['id' => 'in_2', 'parent' => ['subscription_details' => ['metadata' => ['source' => 'sismass']]]], 'sismass'];
        yield 'a Synaplan checkout session' => [['id' => 'cs_2', 'metadata' => ['user_id' => '7', 'plan' => 'PRO']], null];
        yield 'a Synaplan invoice' => [['id' => 'in_3', 'subscription_details' => ['metadata' => ['user_id' => '7']]], null];
        yield 'an unknown source' => [['id' => 'cs_3', 'metadata' => ['source' => 'newsletter']], null];
        yield 'no metadata at all' => [['id' => 'pi_1'], null];
    }

    /** @param array<string, mixed> $values */
    #[DataProvider('objects')]
    public function testSourceOf(array $values, ?string $expected): void
    {
        $this->assertSame($expected, ForeignStripeObject::sourceOf(StripeObject::constructFrom($values)));
    }
}
