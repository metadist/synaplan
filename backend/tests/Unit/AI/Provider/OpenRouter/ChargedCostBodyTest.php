<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\Provider\OpenRouter;

use App\AI\Provider\OpenRouter\ChargedCostBody;
use PHPUnit\Framework\TestCase;

final class ChargedCostBodyTest extends TestCase
{
    public function testAPlainAnswerNamesTheAmountInItsUsage(): void
    {
        $body = new ChargedCostBody();
        $body->add('{"id":"gen-1","choices":[{"message":{"content":"the \"cost\" is high"}}],');
        $body->add('"usage":{"prompt_tokens":20,"completion_tokens":177,"cost":0.0008068}}');

        self::assertSame(0.0008068, $body->end());
    }

    public function testPaddingBeforeASlowPlainAnswerIsSkipped(): void
    {
        $body = new ChargedCostBody();
        $body->add("\n\n         \n: OPENROUTER PROCESSING\n\n");
        $body->add("{\"choices\":[],\n \"usage\":{\"cost\":0.25}}\n");

        self::assertSame(0.25, $body->end());
    }

    public function testAStreamNamesTheAmountInItsLastChunkEvenWhenALineIsSplit(): void
    {
        $body = new ChargedCostBody();
        $body->add(": OPENROUTER PROCESSING\n\ndata: {\"choices\":[{\"delta\":{\"content\":\"\\\"cost\\\": 9\"}}]}\n\nda");
        $body->add('ta: {"choices":[],"usage":{"prompt_tokens":13,"completion_tokens":77,"co');
        $body->add("st\":4.7539e-5}}\n\ndata: [DONE]\n\n");

        self::assertSame(4.7539e-5, $body->end());
    }

    public function testAStreamWhoseLastLineHasNoLineEndIsStillRead(): void
    {
        $body = new ChargedCostBody();
        $body->add("data: {\"choices\":[{\"delta\":{\"content\":\"Hi\"}}]}\n\n");
        $body->add('data: {"choices":[],"usage":{"cost":0.5}}');

        self::assertSame(0.5, $body->end());
    }

    /**
     * With the lab's own key stored at OpenRouter, `cost` is OpenRouter's fee
     * and the lab's charge is beside it.
     */
    public function testWithAKeyOfTheLabBothTheFeeAndTheLabsChargeAreOwed(): void
    {
        $body = new ChargedCostBody();
        $body->add('{"usage":{"cost":0.001,"is_byok":true,"cost_details":{"upstream_inference_cost":0.02}}}');

        self::assertEqualsWithDelta(0.021, $body->end(), 1e-12);
    }

    public function testWithoutSuchAKeyTheLabsChargeIsAlreadyInTheAmount(): void
    {
        $body = new ChargedCostBody();
        $body->add('{"usage":{"cost":0.021,"is_byok":false,"cost_details":{"upstream_inference_cost":0.02}}}');

        self::assertSame(0.021, $body->end());
    }

    public function testNoAmountIsNull(): void
    {
        foreach (['', '{"usage":{"prompt_tokens":3}}', '{"usage":{"cost":"0.5"}}', '{"usage":{"cost":-1}}', '{"error":{"message":"No endpoints found"}}', 'not json', "data: {\"choices\":[]}\n\ndata: [DONE]\n"] as $bytes) {
            $body = new ChargedCostBody();
            $body->add($bytes);

            self::assertNull($body->end(), $bytes);
        }
    }

    public function testAnAmountOfZeroIsAnAmount(): void
    {
        $body = new ChargedCostBody();
        $body->add('{"usage":{"cost":0}}');

        self::assertSame(0.0, $body->end());
    }
}
