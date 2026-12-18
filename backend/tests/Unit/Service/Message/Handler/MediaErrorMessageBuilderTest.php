<?php

namespace App\Tests\Unit\Service\Message\Handler;

use App\AI\Exception\ChatFailureReason;
use App\AI\Exception\NoImageException;
use App\AI\Exception\ProviderException;
use App\Service\Message\Handler\MediaErrorMessageBuilder;
use PHPUnit\Framework\TestCase;

class MediaErrorMessageBuilderTest extends TestCase
{
    private MediaErrorMessageBuilder $builder;

    protected function setUp(): void
    {
        $this->builder = new MediaErrorMessageBuilder();
    }

    public function testBuildErrorMessageWithProviderExceptionAndBlockReason(): void
    {
        $exception = ProviderException::contentBlocked('google', 'SAFETY', 'Some text response');

        $message = $this->builder->buildErrorMessage($exception, 'image', 'en');

        $this->assertStringContainsString('Google refused to generate the image (code SAFETY).', $message);
        $this->assertStringContainsString('This means the content violates the provider\'s safety policies.', $message);
        $this->assertStringContainsString('“Some text response”', $message);
        $this->assertStringNotContainsString('**', $message);
        $this->assertStringNotContainsString('GPT Image', $message);
    }

    public function testBuildErrorMessageWithProviderExceptionAndNoBlockReason(): void
    {
        $exception = new ProviderException('Some other error', 'google');

        $message = $this->builder->buildErrorMessage($exception, 'image', 'en');

        $this->assertStringContainsString('Sorry, the image could not be generated right now.', $message);
    }

    public function testATextOnlyReplyIsQuotedWithARecoveryInEnglish(): void
    {
        $exception = ProviderException::noImage('google', 'gemini-3.1-flash-image', '10', 'STOP');

        $message = $this->builder->buildErrorMessage($exception, 'image', 'en');

        $this->assertSame(
            "Google did not create an image and replied with text instead:\n\n“10”\n\n"
            .'Image models reply like this when a request reads like a question, or when they will not make this image. '
            .'Try a different image model.',
            $message,
        );
    }

    public function testATextOnlyReplyIsQuotedWithARecoveryInGerman(): void
    {
        $exception = ProviderException::noImage('google', 'gemini-3.1-flash-image', "Zehn.\nAlle sichtbar.", 'STOP');

        $message = $this->builder->buildErrorMessage($exception, 'image', 'de');

        $this->assertSame(
            "Google hat kein Bild erstellt und stattdessen mit Text geantwortet:\n\n„Zehn. Alle sichtbar.“\n\n"
            .'Bildmodelle antworten so, wenn eine Anfrage wie eine Frage klingt oder wenn sie dieses Bild nicht erstellen. '
            .'Versuche es mit einem anderen Bildmodell.',
            $message,
        );
        $this->assertStringNotContainsString('gemini-3.1-flash-image', $message);
    }

    public function testATextOnlyReplyIsCutTo300Characters(): void
    {
        $exception = ProviderException::noImage('openai', 'gpt-image-1.5', str_repeat('A', 500), null);

        $message = $this->builder->buildErrorMessage($exception, 'image', 'en');

        $this->assertStringStartsWith('OpenAI did not create an image', $message);
        $this->assertStringContainsString('“'.str_repeat('A', 300).'…”', $message);
        $this->assertStringNotContainsString(str_repeat('A', 301), $message);
    }

    public function testACutReplyEndsAtAWordWithAnEllipsis(): void
    {
        $reply = 'Based on the image you shared, I can provide more details about the setting and the atmosphere. '
            .'This is a scene with a person sitting on a wooden boardwalk bench with a beach and the ocean in the '
            .'background under a sunny sky. If there are specific details you would like to know about this image, please let me know.';
        $exception = ProviderException::noImage('google', 'gemini-3.1-flash-image', $reply, 'STOP');

        $message = $this->builder->buildErrorMessage($exception, 'image', 'en');

        $this->assertStringContainsString('about this image…”', $message);
        $this->assertStringNotContainsString(' ple', $message);
        $this->assertStringNotContainsString('> ', $message);
    }

    public function testAnUncutReplyGetsNoEllipsis(): void
    {
        $exception = ProviderException::noImage('google', 'gemini-3.1-flash-image', 'A short answer.', 'STOP');

        $message = $this->builder->buildErrorMessage($exception, 'image', 'en');

        $this->assertStringContainsString('“A short answer.”', $message);
        $this->assertStringNotContainsString('…', $message);
    }

    public function testQuotationMarksFollowTheLanguage(): void
    {
        $exception = ProviderException::noImage('google', 'gemini-3.1-flash-image', '10', 'STOP');

        $this->assertStringContainsString('«10»', $this->builder->buildErrorMessage($exception, 'image', 'es'));
        $this->assertStringContainsString("«\u{00A0}10\u{00A0}»", $this->builder->buildErrorMessage($exception, 'image', 'fr'));
        $this->assertStringContainsString('“10”', $this->builder->buildErrorMessage($exception, 'image', 'tr'));
    }

    public function testAMissingImageIsItsOwnFailureReason(): void
    {
        $withText = ProviderException::noImage('google', 'gemini-3.1-flash-image', '10', 'STOP');
        $withoutText = ProviderException::noImage('google', 'gemini-3.1-flash-image', null, 'STOP');
        $videoText = new ProviderException('No video', 'google', ['text_response' => 'Sure, here is a story.']);

        $this->assertSame(ChatFailureReason::NoMedia, $this->builder->failureReason($withText));
        $this->assertSame(ChatFailureReason::NoMedia, $this->builder->failureReason($withoutText));
        $this->assertSame(ChatFailureReason::NoMedia, $this->builder->failureReason($videoText));
    }

    public function testABlockedRequestStaysContentFiltered(): void
    {
        $filtered = ProviderException::imageFiltered('google', 'imagen-4.0-generate-001', 'The image was filtered.');
        $blocked = ProviderException::requestBlocked('openai', 'gpt-image-2', 'moderation_blocked');

        $this->assertInstanceOf(NoImageException::class, $blocked);
        $this->assertSame(ChatFailureReason::ContentFiltered, $this->builder->failureReason($filtered));
        $this->assertSame(ChatFailureReason::ContentFiltered, $this->builder->failureReason($blocked));
        $this->assertSame(ChatFailureReason::Unknown, $this->builder->failureReason(new ProviderException('HTTP 500', 'openai')));
    }

    public function testAModeratedRequestExplainsTheFilterInPlainText(): void
    {
        $exception = ProviderException::requestBlocked('openai', 'gpt-image-2', 'moderation_blocked');

        $message = $this->builder->buildErrorMessage($exception, 'image', 'de');

        $this->assertStringStartsWith('OpenAI hat die Erstellung des Bildes abgelehnt (Code SAFETY).', $message);
        $this->assertStringNotContainsString('moderation_blocked', $message);
        $this->assertStringNotContainsString('gpt-image-2', $message);
    }

    public function testATextOnlyReplyIsLocalizedForSpanishFrenchAndTurkish(): void
    {
        $exception = ProviderException::noImage('google', 'gemini-3.1-flash-image', '10', 'STOP');

        $this->assertStringStartsWith('Google no creó ninguna imagen', $this->builder->buildErrorMessage($exception, 'image', 'es'));
        $this->assertStringStartsWith("Google n'a créé aucune image", $this->builder->buildErrorMessage($exception, 'image', 'fr'));
        $this->assertStringStartsWith('Google görsel oluşturmadı', $this->builder->buildErrorMessage($exception, 'image', 'tr'));
    }

    public function testATextOnlyVideoReplyNamesAVideoRecovery(): void
    {
        $exception = new ProviderException('No video', 'google', ['text_response' => 'Sure, here is a story.']);

        $message = $this->builder->buildErrorMessage($exception, 'video', 'en');

        $this->assertStringEndsWith('Try a different video model.', $message);
        $this->assertStringNotContainsString('image', $message);
    }

    public function testAWindowsLineBreakInTheReplyStaysInsideTheQuote(): void
    {
        $exception = ProviderException::noImage('google', 'gemini-3.1-flash-image', "One.\r\nTwo.", 'STOP');

        $message = $this->builder->buildErrorMessage($exception, 'image', 'en');

        $this->assertStringContainsString("“One. Two.”\n\n", $message);
    }

    public function testAnImageTheSafetyFilterDiscardedExplainsTheFilter(): void
    {
        $exception = ProviderException::imageFiltered('google', 'imagen-4.0-generate-001', 'The image was filtered.');

        $message = $this->builder->buildErrorMessage($exception, 'image', 'en');

        $this->assertStringContainsString('Google refused to generate the image (code SAFETY).', $message);
        $this->assertStringContainsString('“The image was filtered.”', $message);
        $this->assertStringNotContainsString('answered with text', $message);
    }

    public function testNoImageWithoutAReplyKeepsTheGenericCopy(): void
    {
        $exception = ProviderException::noImage('google', 'gemini-3.1-flash-image', null, 'STOP');

        $message = $this->builder->buildErrorMessage($exception, 'image', 'en');

        $this->assertSame('Sorry, the image could not be generated right now. Please try again or use a different model.', $message);
    }

    public function testBuildErrorMessageWithGenericException(): void
    {
        $exception = new \Exception('Generic error');

        $message = $this->builder->buildErrorMessage($exception, 'video', 'de');

        $this->assertStringContainsString('Das Video konnte leider nicht erstellt werden.', $message);
    }

    public function testBuildContentBlockedMessageGermanGrammar(): void
    {
        $exception = ProviderException::contentBlocked('openai', 'RECITATION');

        // Image
        $message = $this->builder->buildErrorMessage($exception, 'image', 'de');
        $this->assertStringContainsString('OpenAI hat die Erstellung des Bildes abgelehnt (Code RECITATION).', $message);

        // Audio
        $message = $this->builder->buildErrorMessage($exception, 'audio', 'de');
        $this->assertStringContainsString('OpenAI hat die Erstellung des Audios abgelehnt (Code RECITATION).', $message);

        // Video
        $message = $this->builder->buildErrorMessage($exception, 'video', 'de');
        $this->assertStringContainsString('OpenAI hat die Erstellung des Videos abgelehnt (Code RECITATION).', $message);
    }

    public function testBuildContentBlockedMessageUnknownReason(): void
    {
        $exception = ProviderException::contentBlocked('anthropic', 'UNKNOWN_REASON');

        $message = $this->builder->buildErrorMessage($exception, 'image', 'en');

        $this->assertStringContainsString('Anthropic refused to generate the image (code UNKNOWN_REASON).', $message);
        $this->assertStringContainsString('The request was blocked for an unknown reason.', $message);
    }

    public function testImageAccessFailureGivesActionableMessageEnglish(): void
    {
        $exception = new ProviderException('Higgsfield API error (400): invalid_image_url', 'higgsfield', ['status_code' => 400]);

        $message = $this->builder->buildErrorMessage($exception, 'video', 'en');

        $this->assertStringContainsString('We couldn\'t open the image you linked.', $message);
        // Must NOT leak the raw provider text / status code.
        $this->assertStringNotContainsString('invalid_image_url', $message);
        $this->assertStringNotContainsString('400', $message);
        $this->assertStringNotContainsString('Higgsfield', $message);
    }

    public function testImageAccessFailureGivesActionableMessageGerman(): void
    {
        $exception = new ProviderException('could not download image from url', 'higgsfield');

        $message = $this->builder->buildErrorMessage($exception, 'video', 'de');

        $this->assertStringContainsString('verlinkte Bild konnte nicht geöffnet werden', $message);
        $this->assertStringNotContainsString('download image', $message);
    }

    public function testTimeoutFailureGivesActionableMessage(): void
    {
        $exception = new ProviderException('Higgsfield video generation timed out after 720 seconds', 'higgsfield');

        $message = $this->builder->buildErrorMessage($exception, 'video', 'en');

        $this->assertStringContainsString('took too long to create', $message);
        $this->assertStringNotContainsString('720', $message);
    }

    public function testCreditsFailureFromStatusCode(): void
    {
        $exception = new ProviderException('Higgsfield account is out of credits.', 'higgsfield', ['status_code' => 402]);

        $message = $this->builder->buildErrorMessage($exception, 'video', 'en');

        $this->assertStringContainsString('out of credits', $message);
        $this->assertStringContainsString('contact support', $message);
    }

    public function testAuthFailureFromStatusCodeDoesNotLeakDetails(): void
    {
        $exception = new ProviderException('Higgsfield authentication error (401): bad key', 'higgsfield', ['status_code' => 401]);

        $message = $this->builder->buildErrorMessage($exception, 'video', 'en');

        $this->assertStringContainsString('isn\'t set up correctly', $message);
        $this->assertStringNotContainsString('401', $message);
        $this->assertStringNotContainsString('bad key', $message);
    }

    public function testRateLimitFailure(): void
    {
        $exception = new ProviderException('Higgsfield rate limit exceeded. Please try again later.', 'higgsfield', ['status_code' => 429]);

        $message = $this->builder->buildErrorMessage($exception, 'video', 'en');

        $this->assertStringContainsString('very busy right now', $message);
    }

    public function testUnrecognisedFailureFallsBackToGeneric(): void
    {
        $exception = new \Exception('something completely opaque happened');

        $message = $this->builder->buildErrorMessage($exception, 'video', 'en');

        $this->assertStringContainsString('Sorry, the video could not be generated right now.', $message);
        $this->assertStringNotContainsString('opaque', $message);
    }

    public function testAdminDiagnosticsAppendRawCauseForAdminsOnly(): void
    {
        $exception = new ProviderException('Higgsfield API error (400): invalid_image_url', 'higgsfield', ['status_code' => 400]);

        $userMessage = $this->builder->buildErrorMessage($exception, 'video', 'en');
        $this->assertStringNotContainsString('invalid_image_url', $userMessage);
        $this->assertStringNotContainsString('Admin diagnostics', $userMessage);
        $this->assertStringContainsString('We couldn\'t open the image you linked.', $userMessage);

        $debug = $this->builder->diagnostics($exception);
        $this->assertStringContainsString('Provider: higgsfield', $debug);
        $this->assertStringContainsString('invalid_image_url', $debug);
        $this->assertStringContainsString('status_code', $debug);
        $this->assertStringNotContainsString('Admin diagnostics', $debug);
    }

    public function testContentFilteredVideoSurfacesGoogleReasonToUser(): void
    {
        $exception = ProviderException::contentBlocked(
            'google',
            'SAFETY',
            "Sorry, we can't create videos with real people's names or likenesses.",
        );

        $message = $this->builder->buildErrorMessage($exception, 'video', 'en');

        $this->assertStringContainsString('Google refused to generate the video (code SAFETY).', $message);
        // The actual provider reason is shown to the user as a quoted explanation.
        $this->assertStringContainsString("“Sorry, we can't create videos with real people's names or likenesses.”", $message);
    }
}
