<?php

declare(strict_types=1);

namespace R0bdiabl0\EmailTracker\Tests\Feature;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Message;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification as NotificationFacade;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\HtmlString;
use R0bdiabl0\EmailTracker\EmailTrackerServiceProvider;
use R0bdiabl0\EmailTracker\Events\EmailUnsubscribeEvent;
use R0bdiabl0\EmailTracker\Facades\EmailTracker;
use R0bdiabl0\EmailTracker\Jobs\SendTrackedMailable;
use R0bdiabl0\EmailTracker\Models\Batch;
use R0bdiabl0\EmailTracker\Models\SentEmail;
use R0bdiabl0\EmailTracker\Notifications\EmailTrackerChannel;
use R0bdiabl0\EmailTracker\Providers\ResendProvider;
use R0bdiabl0\EmailTracker\Tests\TestCase;
use R0bdiabl0\EmailTracker\TrackedMailer;
use R0bdiabl0\EmailTracker\Traits\TracksWithEmail;
use ReflectionProperty;

class EmailTrackerRegressionTest extends TestCase
{
    public function test_published_route_middleware_defaults_to_an_empty_list(): void
    {
        $this->assertSame([], config('email-tracker.routes.middleware'));
    }

    public function test_tracking_settings_reset_between_scopes(): void
    {
        EmailTracker::enableAllTracking()->setProvider('postal');
        $this->assertTrue(EmailTracker::trackingSettings()['openTracking']);

        $this->app->forgetScopedInstances();

        $this->assertFalse(EmailTracker::trackingSettings()['openTracking']);
        $this->assertSame('ses', EmailTracker::getProvider());
    }

    public function test_fresh_returns_a_mailer_with_default_options(): void
    {
        EmailTracker::enableAllTracking()->setProvider('postal');

        $mailer = EmailTracker::fresh();

        $this->assertFalse($mailer->trackingSettings()['openTracking']);
        $this->assertSame('ses', $mailer->getProvider());
    }

    public function test_queue_tracks_an_email_with_the_original_options(): void
    {
        config()->set('queue.default', 'sync');

        EmailTracker::enableAllTracking()
            ->enableUnsubscribeHeaders()
            ->setBatch('welcome')
            ->setProvider('postal')
            ->to('recipient@example.test')
            ->queue(new TrackerTestMail);

        $this->assertDatabaseHas('sent_emails', [
            'email' => 'recipient@example.test',
            'provider' => 'postal',
            'batch_id' => Batch::query()->where('name', 'welcome')->sole()->getKey(),
            'bounce_tracking' => true,
            'complaint_tracking' => true,
            'delivery_tracking' => true,
        ]);
        $this->assertDatabaseCount('email_opens', 1);
        $this->assertDatabaseCount('email_links', 1);
        $sent = app(TrackedMailer::class)->getSymfonyTransport()->messages()->sole()->getOriginalMessage();
        $this->assertTrue($sent->getHeaders()->has('List-Unsubscribe'));
    }

    public function test_sending_a_should_queue_mailable_dispatches_tracked_mail(): void
    {
        config()->set('queue.default', 'sync');

        EmailTracker::enableBounceTracking()
            ->to('recipient@example.test')
            ->send(new AutomaticallyQueuedTrackerTestMail);

        $this->assertDatabaseHas('sent_emails', ['email' => 'recipient@example.test', 'bounce_tracking' => true]);
    }

    public function test_queue_keeps_the_mailable_message_group(): void
    {
        Queue::fake();

        EmailTracker::queue((new TrackerTestMail)->onGroup('orders'));

        Queue::assertPushed(SendTrackedMailable::class, function (SendTrackedMailable $job) {
            $this->assertSame('orders', $job->messageGroup);

            return true;
        });
    }

    public function test_queue_keeps_the_mailable_deduplication_id(): void
    {
        Queue::fake();

        EmailTracker::queue(new DeduplicatedTrackerTestMail);

        Queue::assertPushed(SendTrackedMailable::class, function (SendTrackedMailable $job) {
            $this->assertIsCallable($job->deduplicator);
            $this->assertSame('dedupe-1', call_user_func($job->deduplicator, 'payload', 'mail'));

            return true;
        });
    }

    public function test_later_dispatches_a_delayed_job_with_a_snapshot_of_the_tracking_options(): void
    {
        Queue::fake();

        EmailTracker::enableOpenTracking()
            ->setProvider('postal')
            ->later(60, (new TrackerTestMail)->to('recipient@example.test')->onConnection('sync'), 'mail');

        Queue::assertPushedOn('mail', SendTrackedMailable::class, function (SendTrackedMailable $job) {
            $this->assertSame(60, $job->delay);
            $this->assertSame('sync', $job->connection);

            $job = unserialize(serialize($job));
            $this->app->forgetScopedInstances();
            $job->handle(app(\Illuminate\Contracts\Mail\Factory::class));
            $this->assertSame('postal', SentEmail::sole()->provider);
            $this->assertDatabaseCount('email_opens', 1);
            $this->assertFalse(EmailTracker::trackingSettings()['openTracking']);

            return true;
        });
    }

    public function test_queue_tracked_reports_errors_from_preparing_the_mailable(): void
    {
        $handler = $this->mock(ExceptionHandler::class);
        $handler->shouldReceive('report')->once()->with(\Mockery::type(\TypeError::class));

        InvalidTrackerTestMail::queueTracked('recipient@example.test');
    }

    public function test_mail_message_notifications_are_sent_and_tracked(): void
    {
        NotificationFacade::route('mail', 'recipient@example.test')->notify(new TrackerTestNotification);

        $this->assertDatabaseHas('sent_emails', ['email' => 'recipient@example.test', 'delivery_tracking' => true]);
        $sent = app(TrackedMailer::class)->getSymfonyTransport()->messages()->sole()->getOriginalMessage();
        $this->assertSame('Tracked notice', $sent->getSubject());
        $this->assertSame('sender@example.test', $sent->getFrom()[0]->getAddress());
        $this->assertStringContainsString('Your message is ready.', $sent->getHtmlBody());
        $this->assertStringContainsString('Your message is ready.', $sent->getTextBody());
        $this->assertSame('notice.txt', $sent->getAttachments()[0]->getFilename());
    }

    public function test_mail_message_notifications_can_use_a_custom_view(): void
    {
        NotificationFacade::route('email-tracker', ['recipient@example.test' => 'Recipient'])
            ->notify(new class extends TrackerTestNotification
            {
                public function toMail($notifiable): MailMessage
                {
                    return (new MailMessage)->view(['html' => new HtmlString('<p>Custom content</p>')]);
                }
            });

        $sent = app(TrackedMailer::class)->getSymfonyTransport()->messages()->sole()->getOriginalMessage();
        $this->assertStringContainsString('Custom content', $sent->getHtmlBody());
        $this->assertSame('Recipient', $sent->getTo()[0]->getName());
    }

    public function test_text_only_notifications_keep_their_plain_text_body(): void
    {
        NotificationFacade::route('mail', 'recipient@example.test')
            ->notify(new class extends TrackerTestNotification
            {
                public function toMail($notifiable): MailMessage
                {
                    return (new MailMessage)->view(['text' => new HtmlString('Plain text content')]);
                }
            });

        $sent = app(TrackedMailer::class)->getSymfonyTransport()->messages()->sole()->getOriginalMessage();
        $this->assertSame('Plain text content', $sent->getTextBody());
        $this->assertNull($sent->getHtmlBody());
    }

    public function test_fake_records_sends_without_using_the_transport_or_database(): void
    {
        $fake = EmailTracker::fake();
        $fake->assertNothingSent();

        EmailTracker::enableAllTracking()
            ->to('recipient@example.test')
            ->send(new TrackerTestMail);

        $fake->assertSent(fn (TrackerTestMail $mail) => $mail->hasTo('recipient@example.test'));
        $fake->assertNotSent(fn (TrackerTestMail $mail) => $mail->hasTo('other@example.test'));
        $fake->assertSentCount(1);
        $this->assertDatabaseCount('sent_emails', 0);
        $this->assertCount(0, app('mail.manager')->mailer('array')->getSymfonyTransport()->messages());
    }

    public function test_unsigned_webhooks_keep_their_default_behavior(): void
    {
        EmailTracker::registerProvider('resend', ResendProvider::class);

        $this->postJson('/email-tracker/webhook/resend', ['type' => 'unknown'])->assertOk();
    }

    public function test_unsigned_webhooks_can_be_rejected_when_verification_is_unconfigured(): void
    {
        config()->set('email-tracker.webhooks.allow_unsigned', false);
        EmailTracker::registerProvider('resend', ResendProvider::class);

        $this->postJson('/email-tracker/webhook/resend', ['type' => 'unknown'])->assertForbidden();
    }

    public function test_production_warns_once_and_lists_unconfigured_webhooks_in_about(): void
    {
        $environment = $this->app->environment();
        $this->app->detectEnvironment(fn () => 'production');

        try {
            EmailTracker::registerProvider('resend', ResendProvider::class);
            Log::spy();

            $provider = new EmailTrackerServiceProvider($this->app);
            $provider->boot();
            $provider->boot();

            Log::shouldHaveReceived('warning')
                ->once()
                ->with(\Mockery::on(fn (string $message) => str_contains($message, 'resend')));
            $this->artisan('about', ['--only' => 'Email Tracker', '--json' => true])
                ->expectsOutputToContain('resend')
                ->assertSuccessful();
        } finally {
            $this->app->detectEnvironment(fn () => $environment);
        }
    }

    public function test_postal_mailer_passes_the_configured_timeout_to_the_http_client(): void
    {
        config()->set('mail.mailers.postal', [
            'transport' => 'postal',
            'server_url' => 'https://postal.example.test',
            'key' => 'example',
            'timeout' => 4.5,
        ]);

        $transport = Mail::mailer('postal')->getSymfonyTransport();
        $client = (new ReflectionProperty($transport, 'client'))->getValue($transport);

        $this->assertSame(4.5, $client->getHttpClient()->getConfig('timeout'));
    }

    public function test_resend_mailer_passes_the_configured_and_default_timeouts_to_the_http_client(): void
    {
        foreach (['custom' => ['timeout' => 8.5], 'default' => []] as $name => $options) {
            config()->set("mail.mailers.resend-{$name}", ['transport' => 'resend', 'key' => 're_example'] + $options);
            $transport = Mail::mailer("resend-{$name}")->getSymfonyTransport();
            $client = (new ReflectionProperty($transport, 'client'))->getValue($transport);
            $transporter = (new ReflectionProperty($client, 'transporter'))->getValue($client);
            $http = (new ReflectionProperty($transporter, 'client'))->getValue($transporter);

            $this->assertEquals($options['timeout'] ?? 30, $http->getConfig('timeout'));
        }
    }

    public function test_click_tracking_preserves_opted_out_links_and_signed_urls(): void
    {
        $sent = EmailTracker::enableLinkTracking()->html(
            '<a data-email-tracker="off" href="https://example.test/opt-out">Opt out</a>'
            .'<a href="https://example.test/signed?signature=example">Signed</a>'
            .'<a href="https://example.test/regular">Regular</a>',
            fn (Message $message) => $message->to('recipient@example.test'),
        );

        $html = $sent->getSymfonySentMessage()->getOriginalMessage()->getHtmlBody();
        $this->assertStringContainsString('https://example.test/opt-out', $html);
        $this->assertStringContainsString('https://example.test/signed?signature=example', $html);
        $this->assertStringNotContainsString('https://example.test/regular', $html);
        $this->assertDatabaseCount('email_links', 1);
        $this->assertDatabaseHas('email_links', ['original_url' => 'https://example.test/regular']);
    }

    public function test_an_existing_list_unsubscribe_header_is_preserved(): void
    {
        config()->set('email-tracker.unsubscribe.enabled', true);

        $sent = EmailTracker::raw('Example email', function (Message $message) {
            $message->to('recipient@example.test');
            $message->getSymfonyMessage()->getHeaders()->addTextHeader('List-Unsubscribe', '<mailto:leave@example.test>');
        });

        $headers = $sent->getSymfonySentMessage()->getOriginalMessage()->getHeaders();
        $unsubscribe = iterator_to_array($headers->all('List-Unsubscribe'), false);
        $this->assertCount(1, $unsubscribe);
        $this->assertSame('<mailto:leave@example.test>', $unsubscribe[0]->getBodyAsString());
        $this->assertFalse($headers->has('List-Unsubscribe-Post'));
    }

    public function test_signed_get_still_unsubscribes_by_default(): void
    {
        Event::fake([EmailUnsubscribeEvent::class]);
        $url = URL::signedRoute('email-tracker.unsubscribe', ['email' => 'recipient@example.test']);

        $this->get($url)->assertOk()->assertJson(['success' => true]);

        Event::assertDispatched(EmailUnsubscribeEvent::class);
    }

    public function test_confirmation_only_unsubscribes_on_post_to_the_signed_url(): void
    {
        config()->set('email-tracker.unsubscribe.get_shows_confirmation', true);
        Event::fake([EmailUnsubscribeEvent::class]);
        $url = URL::signedRoute('email-tracker.unsubscribe', ['email' => 'recipient+tag@example.test']);

        $page = $this->get($url)->assertOk()->assertSee('Confirm unsubscribe');
        $this->head($url)->assertOk();
        Event::assertNotDispatched(EmailUnsubscribeEvent::class);

        $document = new \DOMDocument;
        $document->loadHTML($page->getContent());
        $form = $document->getElementsByTagName('form')->item(0);
        $this->assertSame('post', $form->getAttribute('method'));
        $this->post($form->getAttribute('action'))->assertOk()->assertJson(['success' => true]);
        Event::assertDispatchedTimes(EmailUnsubscribeEvent::class, 1);
    }
}

class TrackerTestMail extends Mailable
{
    use Queueable, SerializesModels;

    public function build(): self
    {
        return $this->html('<a href="https://example.test/track">Track</a>');
    }
}

class AutomaticallyQueuedTrackerTestMail extends TrackerTestMail implements ShouldQueue {}

class DeduplicatedTrackerTestMail extends TrackerTestMail
{
    public function deduplicationId($payload, $queue): string
    {
        return 'dedupe-1';
    }
}

class InvalidTrackerTestMail extends TrackerTestMail
{
    use TracksWithEmail;

    public function __construct(string $required) {}
}

class TrackerTestNotification extends Notification
{
    public function via($notifiable): array
    {
        return [EmailTrackerChannel::class];
    }

    public function toMail($notifiable): MailMessage
    {
        return (new MailMessage)
            ->from('sender@example.test', 'Sender')
            ->subject('Tracked notice')
            ->line('Your message is ready.')
            ->attachData('notice', 'notice.txt', ['mime' => 'text/plain']);
    }
}
