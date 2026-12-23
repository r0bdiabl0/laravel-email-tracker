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
    public function test_configuration_set_header_respects_missing_null_and_named_settings(): void
    {
        config(['services.ses.region' => 'us-east-1', 'email-tracker.providers.ses' => []]);
        $mailer = app(TrackedMailer::class);
        $email = \Mockery::mock(SentEmailContract::class);
        $email->allows('getMessageId')->andReturn('tracker@example.com');
        $appendHeaders = new ReflectionMethod($mailer, 'appendToHeaders');
        $header = 'X-SES-CONFIGURATION-SET';

        $this->assertSame(App::environment().'-ses-us-east-1', $appendHeaders->invoke($mailer, new Headers, $email)->get($header)?->getBodyAsString());

        config(['email-tracker.providers.ses.configuration_set' => null]);
        $this->assertFalse($appendHeaders->invoke($mailer, new Headers, $email)->has($header));

        config(['email-tracker.providers.ses.configuration_set' => 'transactional']);
        $this->assertSame('transactional', $appendHeaders->invoke($mailer, new Headers, $email)->get($header)?->getBodyAsString());

        config(['email-tracker.providers.ses.configuration_set' => '0']);
        $this->assertSame('0', $appendHeaders->invoke($mailer, new Headers, $email)->get($header)?->getBodyAsString());
    }
}
