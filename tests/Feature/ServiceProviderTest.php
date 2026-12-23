<?php

declare(strict_types=1);

namespace R0bdiabl0\EmailTracker\Tests\Feature;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Mail;
use R0bdiabl0\EmailTracker\Facades\EmailTracker;
use R0bdiabl0\EmailTracker\Tests\TestCase;
use R0bdiabl0\EmailTracker\TrackedMailer;
use ReflectionProperty;

class ServiceProviderTest extends TestCase
{
    public function test_service_provider_is_registered(): void
    {
        $this->assertTrue($this->app->bound('email-tracker'));
    }

    public function test_facade_returns_tracked_mailer(): void
    {
        $mailer = $this->app->make('email-tracker');
        $this->assertInstanceOf(TrackedMailer::class, $mailer);
    }

    public function test_config_is_published(): void
    {
        $this->assertNotNull(config('email-tracker'));
        $this->assertIsArray(config('email-tracker.providers'));
    }

    public function test_default_provider_is_ses(): void
    {
        $this->assertSame('ses', config('email-tracker.default_provider'));
    }

    public function test_ses_provider_is_enabled_by_default(): void
    {
        $this->assertTrue(EmailTracker::isProviderEnabled('ses'));
    }

    public function test_other_providers_are_disabled_by_default(): void
    {
        $this->assertFalse(EmailTracker::isProviderEnabled('resend'));
        $this->assertFalse(EmailTracker::isProviderEnabled('postal'));
        $this->assertFalse(EmailTracker::isProviderEnabled('mailgun'));
    }

    public function test_postal_mailer_applies_the_configured_connect_timeout_and_retry_limit(): void
    {
        config()->set('mail.mailers.postal', [
            'transport' => 'postal',
            'server_url' => 'https://postal.example.test',
            'key' => 'example',
            'connect_timeout' => 1.5,
            'retries' => 1,
        ]);

        $transport = Mail::mailer('postal')->getSymfonyTransport();
        $client = (new ReflectionProperty($transport, 'client'))->getValue($transport)->getHttpClient();
        $request = new Request('POST', 'send/message');
        $failure = new ConnectException('Connection refused', $request, null, ['errno' => 7]);
        $handler = new MockHandler([$failure, $failure, new Response]);
        $client->getConfig('handler')->setHandler($handler);

        $result = $client->sendAsync($request)->otherwise(fn (ConnectException $exception) => $exception)->wait();

        $this->assertSame(1.5, $client->getConfig('connect_timeout'));
        $this->assertSame($failure, $result);
        $this->assertCount(1, $handler);
        $this->assertSame(200, $handler->getLastOptions()['delay']);
    }
}
