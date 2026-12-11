<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Research\Run;

use App\Service\Research\Run\ResearchRejected;
use PHPUnit\Framework\TestCase;

final class ResearchRejectedTest extends TestCase
{
    public function testTheBodyIsAlsoAnOpenAiErrorEnvelope(): void
    {
        $body = (new ResearchRejected(400, 'invalid', 'question', 'The question needs between 1 and 4000 characters.'))->body();

        self::assertSame([
            'code' => 'invalid',
            'field' => 'question',
            'message' => 'The question needs between 1 and 4000 characters.',
            'type' => 'invalid_request_error',
            'param' => 'question',
        ], $body['error']);
    }

    public function testStatusPicksTheOpenAiType(): void
    {
        self::assertSame('insufficient_quota', ResearchRejected::envelope(429, 'insufficient_quota', null, 'x')['error']['type']);
        self::assertSame('rate_limit_error', ResearchRejected::envelope(429, 'too_many', null, 'x')['error']['type']);
        self::assertSame('server_error', ResearchRejected::envelope(503, 'unavailable', null, 'x')['error']['type']);
    }
}
