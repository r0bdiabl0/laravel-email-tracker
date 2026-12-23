<?php

declare(strict_types=1);

namespace R0bdiabl0\EmailTracker\Tests\Unit;

use Illuminate\Support\Facades\App;
use R0bdiabl0\EmailTracker\Contracts\SentEmailContract;
use R0bdiabl0\EmailTracker\Tests\TestCase;
use R0bdiabl0\EmailTracker\TrackedMailer;
use ReflectionMethod;
use Symfony\Component\Mime\Header\Headers;

class SesConfigurationSetTest extends TestCase
{
    public function test_unpublished_config_keeps_the_legacy_header(): void
    {
        config(['services.ses.region' => 'us-east-1']);

        $this->assertSame(App::environment().'-ses-us-east-1', $this->headers()->get('X-SES-CONFIGURATION-SET')?->getBodyAsString());
    }

    public function test_configuration_set_header_respects_missing_legacy_disabled_and_named_settings(): void
    {
        config(['services.ses.region' => 'us-east-1', 'email-tracker.providers.ses' => []]);
        $header = 'X-SES-CONFIGURATION-SET';
        $legacyName = App::environment().'-ses-us-east-1';

        $this->assertSame($legacyName, $this->headers()->get($header)?->getBodyAsString());

        config(['email-tracker.providers.ses.configuration_set' => 'legacy']);
        $this->assertSame($legacyName, $this->headers()->get($header)?->getBodyAsString());

        foreach ([null, '', false, 'none'] as $disabled) {
            config(['email-tracker.providers.ses.configuration_set' => $disabled]);
            $this->assertFalse($this->headers()->has($header));
        }

        config(['email-tracker.providers.ses.configuration_set' => 'transactional']);
        $this->assertSame('transactional', $this->headers()->get($header)?->getBodyAsString());

        config(['email-tracker.providers.ses.configuration_set' => '0']);
        $this->assertSame('0', $this->headers()->get($header)?->getBodyAsString());
    }

    private function headers(): Headers
    {
        $mailer = app(TrackedMailer::class);
        $email = \Mockery::mock(SentEmailContract::class);
        $email->allows('getMessageId')->andReturn('tracker@example.com');
        $appendHeaders = new ReflectionMethod($mailer, 'appendToHeaders');

        return $appendHeaders->invoke($mailer, new Headers, $email);
    }
}
