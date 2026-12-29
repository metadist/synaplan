<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\AI\Exception\ProviderException;
use App\AI\Exception\StructuredOutputViolationException;
use App\Service\Egress\EgressDestination;
use App\Service\Egress\EgressRefusedException;
use App\Service\Exception\StreamCancelledException;
use App\Service\Infrastructure\CircuitBreaker;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

class CircuitBreakerTest extends TestCase
{
    public function testProviderFailuresOpenTheCircuit(): void
    {
        $breaker = new CircuitBreaker(new ArrayAdapter(), new NullLogger(), failureThreshold: 2);

        for ($attempt = 0; $attempt < 2; ++$attempt) {
            try {
                $breaker->execute(static fn (): never => throw new \RuntimeException('provider down'), 'ai_provider_test');
            } catch (\RuntimeException) {
                // expected — the failures are what opens the circuit
            }
        }

        $this->expectException(ProviderException::class);
        $breaker->execute(static fn (): string => 'never reached', 'ai_provider_test');
    }

    /**
     * A call the outbound filter refused never reached the provider. Counting
     * it would keep the provider shut for a minute after the host is allowed.
     */
    public function testAnOutboundFilterRefusalDoesNotCountAsProviderFailure(): void
    {
        $breaker = new CircuitBreaker(new ArrayAdapter(), new NullLogger(), failureThreshold: 2);
        $refused = new EgressRefusedException(new EgressDestination('http', 'ollama-stub', 11434));

        for ($attempt = 0; $attempt < 5; ++$attempt) {
            try {
                $breaker->execute(
                    static fn (): never => throw new ProviderException('Ollama could not be reached', 'ollama', null, 0, $refused),
                    'ai_provider_ollama',
                );
                $this->fail('The refusal must reach the caller');
            } catch (ProviderException $e) {
                $this->assertSame($refused, $e->getPrevious());
            }
        }

        $this->assertSame('still closed', $breaker->execute(static fn (): string => 'still closed', 'ai_provider_ollama'));
    }

    /**
     * Pressing Stop says nothing about provider health — counting cancels
     * would take the provider offline for everyone after a few clicks.
     */
    public function testUserCancellationDoesNotCountAsProviderFailure(): void
    {
        $breaker = new CircuitBreaker(new ArrayAdapter(), new NullLogger(), failureThreshold: 2);

        for ($attempt = 0; $attempt < 5; ++$attempt) {
            try {
                $breaker->execute(
                    static fn (): never => throw new StreamCancelledException('Stream cancelled by user'),
                    'ai_provider_test',
                );
                $this->fail('The cancellation must reach the caller unchanged');
            } catch (StreamCancelledException $e) {
                $this->assertSame('Stream cancelled by user', $e->getMessage());
            }
        }

        $this->assertSame('still closed', $breaker->execute(static fn (): string => 'still closed', 'ai_provider_test'));
    }

    /**
     * The provider answered and rejected the model's own JSON against our
     * schema — it is up. A burst of those (one sorter prompt misbehaving on
     * one model) must not fail every other Groq call fast for a minute.
     */
    public function testSchemaViolationDoesNotCountAsProviderFailure(): void
    {
        $breaker = new CircuitBreaker(new ArrayAdapter(), new NullLogger(), failureThreshold: 2);

        for ($attempt = 0; $attempt < 5; ++$attempt) {
            try {
                $breaker->execute(
                    static fn (): never => throw new StructuredOutputViolationException('groq', 'additionalProperties not allowed', '{}', 'sort_classification'),
                    'ai_provider_groq',
                );
                $this->fail('The violation must reach the caller unchanged');
            } catch (StructuredOutputViolationException $e) {
                $this->assertSame('sort_classification', $e->getSchemaName());
            }
        }

        $this->assertSame('still closed', $breaker->execute(static fn (): string => 'still closed', 'ai_provider_groq'));
    }

    /**
     * A text-only image reply is a finished request, not an outage. Five of
     * them must leave the next image call free to run.
     */
    public function testTextOnlyImageReplyDoesNotOpenTheCircuit(): void
    {
        $breaker = new CircuitBreaker(new ArrayAdapter(), new NullLogger(), failureThreshold: 2);

        for ($attempt = 0; $attempt < 5; ++$attempt) {
            try {
                $breaker->execute(
                    static fn (): never => throw ProviderException::noImage('google', 'gemini-3.1-flash-image', '10', 'STOP'),
                    'ai_provider_image_google',
                );
                $this->fail('The text-only reply must reach the caller unchanged');
            } catch (\App\AI\Exception\NoImageException $e) {
                $this->assertSame('10', $e->getContext()['text_response'] ?? null);
            }
        }

        $this->assertSame('still closed', $breaker->execute(static fn (): string => 'still closed', 'ai_provider_image_google'));
    }
}
