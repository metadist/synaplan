<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Message\Classification;

use App\AI\ToolCalling\ToolCallingCapability;
use App\Entity\Message;
use App\Repository\ConfigRepository;
use App\Service\Message\Classification\RoutingDeferral;
use App\Service\Message\Classification\SelfAwareQuestion;
use App\Service\Message\Routing\NativeToolRoutingConfig;
use App\Service\ModelConfigService;
use App\Service\SelfAware\SelfAwareConfig;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class RoutingDeferralTest extends TestCase
{
    public function testAnOrdinaryTurnIsDeferredToTheAnsweringCall(): void
    {
        $route = $this->deferral()->defer($this->message('Explain photosynthesis to me'), 'Explain photosynthesis to me', null, true, false);

        self::assertNotNull($route);
        self::assertSame(
            ['general', 'chat', 'en', 'native_tool_calling', true, true, null],
            [$route['topic'], $route['intent'], $route['language'], $route['source'], $route['skip_sorting'], $route['defer_routing_to_chat'], $route['web_search']],
        );
        self::assertArrayNotHasKey('force_web_search', $route);
    }

    public function testAnUnknownLanguageStillDefersAndAForcedSearchSurvives(): void
    {
        $route = $this->deferral()->defer($this->message('ok', 'NN'), 'ok', null, true, true);

        self::assertSame(['en', true], [$route['language'] ?? null, $route['force_web_search'] ?? null]);
    }

    public function testWhatTheCallerOrTheAccountRulesOutGoesToTheSorter(): void
    {
        $message = $this->message('Explain photosynthesis to me');

        self::assertNull($this->deferral()->defer($message, 'Explain photosynthesis to me', null, false, false), 'not allowed');
        self::assertNull($this->deferral()->defer($message, 'Explain photosynthesis to me', 42, true, false), 'a picked model');
        self::assertNull($this->deferral(enabled: false)->defer($message, 'Explain photosynthesis to me', null, true, false), 'switched off');
        self::assertNull($this->deferral(provider: 'mistral')->defer($message, 'Explain photosynthesis to me', null, true, false), 'no native routing');
        self::assertNull($this->deferral(provider: '')->defer($message, 'Explain photosynthesis to me', null, true, false), 'no chat model');
    }

    public function testACallerCanAskForTheDeferralWhileTheInstallHasItSwitchedOff(): void
    {
        $message = $this->message('Explain photosynthesis to me');

        $route = $this->deferral(enabled: false)->defer($message, 'Explain photosynthesis to me', null, true, false, true);

        self::assertSame(['native_tool_calling', true], [$route['source'] ?? null, $route['defer_routing_to_chat'] ?? null]);
        self::assertNull($this->deferral(enabled: false, provider: 'mistral')->defer($message, 'Explain photosynthesis to me', null, true, false, true), 'no native routing');
        self::assertNull($this->deferral(enabled: false)->defer($message, 'Explain photosynthesis to me', null, false, false, true), 'not allowed');
    }

    public function testAQuestionAboutWhatTheAssistantCanDoKeepsTheSorterUnlessTheCallerAskedForTheDeferral(): void
    {
        $text = 'Kannst du in meinem Änderungsauftrag nachsehen, was drin steht?';
        $deferral = $this->deferral(selfAware: true);

        self::assertNull($deferral->defer($this->message($text, 'de'), $text, null, true, false), 'typed: the sorter decides');

        $route = $deferral->defer($this->message($text, 'de'), $text, null, true, false, true);
        self::assertTrue($route['defer_routing_to_chat'] ?? null, 'spoken: answered at once');
    }

    private function deferral(bool $enabled = true, string $provider = 'anthropic', bool $selfAware = false): RoutingDeferral
    {
        $config = $this->createStub(NativeToolRoutingConfig::class);
        $config->method('isEnabled')->willReturn($enabled);
        $models = $this->createStub(ModelConfigService::class);
        $models->method('getDefaultProvider')->willReturn($provider);

        $settings = $this->createStub(ConfigRepository::class);
        $settings->method('getValue')->willReturn($selfAware ? '1' : '0');

        return new RoutingDeferral($config, $models, new ToolCallingCapability(), new SelfAwareQuestion(new SelfAwareConfig($settings)), new NullLogger());
    }

    private function message(string $text, string $language = 'en'): Message
    {
        $message = $this->createStub(Message::class);
        $message->method('getText')->willReturn($text);
        $message->method('getUserId')->willReturn(10);
        $message->method('getLanguage')->willReturn($language);

        return $message;
    }
}
