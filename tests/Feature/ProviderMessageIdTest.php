<?php

declare(strict_types=1);

namespace R0bdiabl0\EmailTracker\Tests\Feature;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Database\PostgresConnection;
use Illuminate\Http\Request;
use Illuminate\Mail\Message;
use Illuminate\Mail\SentMessage as LaravelSentMessage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use R0bdiabl0\EmailTracker\Events\EmailSentEvent;
use R0bdiabl0\EmailTracker\Models\SentEmail;
use R0bdiabl0\EmailTracker\Providers\MailgunProvider;
use R0bdiabl0\EmailTracker\Providers\PostmarkProvider;
use R0bdiabl0\EmailTracker\Providers\SendgridProvider;
use R0bdiabl0\EmailTracker\Tests\TestCase;
use R0bdiabl0\EmailTracker\TrackedMailer;
use R0bdiabl0\EmailTracker\Transports\PostalTransport;
use R0bdiabl0\EmailTracker\Transports\ResendTransport;
use ReflectionProperty;
use Resend\Transporters\HttpTransporter;
use Resend\ValueObjects\ApiKey;
use Resend\ValueObjects\Transporter\BaseUri;
use Resend\ValueObjects\Transporter\Headers;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Email;

class ProviderMessageIdTest extends TestCase
{
    public function test_it_stores_the_ses_header_after_sending(): void
    {
        $this->send('ses', $this->sesTransport());

        $email = SentEmail::sole();
        $this->assertSame('ses-id', $email->provider_message_id);
        $this->assertNotSame('ses-id', $email->message_id);
    }

    public function test_accepted_send_succeeds_when_provider_id_cannot_be_saved(): void
    {
        Event::fake([EmailSentEvent::class]);
        Log::spy();
        DB::unprepared('CREATE TEMP TRIGGER fail_provider_id_update BEFORE UPDATE OF provider_message_id ON sent_emails
            BEGIN SELECT RAISE(ABORT, \'Could not store provider ID\'); END');

        $result = DB::transaction(fn () => $this->send('ses', $this->sesTransport()));

        $this->assertInstanceOf(LaravelSentMessage::class, $result);

        $email = SentEmail::sole();
        $this->assertNull($email->provider_message_id);
        Event::assertDispatched(EmailSentEvent::class, fn (EmailSentEvent $event) => $event->sentEmail->getId() === $email->id);
        Log::shouldHaveReceived('warning')->once();
    }

    public function test_postal_stores_the_tracked_recipients_id(): void
    {
        $transport = new PostalTransport('https://postal.example.test', 'test');
        $client = new \Postal\Client('https://postal.example.test', 'test', $this->fakeHttp([
            'status' => 'success',
            'data' => [
                'message_id' => 'shared@example.test',
                'messages' => [
                    'copy@example.test' => ['id' => 99, 'token' => 'abc'],
                    'recipient@example.test' => ['id' => 42, 'token' => 'def'],
                ],
            ],
        ]));
        (new ReflectionProperty($transport, 'client'))->setValue($transport, $client);

        $this->send('postal', $transport);

        $this->assertSame('42', SentEmail::sole()->provider_message_id);
    }

    public function test_resend_stores_the_api_response_id(): void
    {
        $transport = new ResendTransport('re_test');
        $client = new \Resend\Client(new HttpTransporter(
            $this->fakeHttp(['id' => 'resend-id']),
            BaseUri::from('api.resend.example.test'),
            Headers::withAuthorization(ApiKey::from('re_test')),
        ));
        (new ReflectionProperty($transport, 'client'))->setValue($transport, $client);

        $this->send('resend', $transport);

        $this->assertSame('resend-id', SentEmail::sole()->provider_message_id);
    }

    public function test_webhook_prefers_the_provider_id_over_the_original_id(): void
    {
        $this->createPostmarkEmail('external-id');
        $matching = $this->createPostmarkEmail('tracker-id');
        $matching->forceFill(['provider_message_id' => 'external-id'])->save();

        $this->assertSame(200, $this->postmarkBounce()->getStatusCode());
        $this->assertDatabaseCount('email_bounces', 1);
        $this->assertDatabaseHas('email_bounces', ['sent_email_id' => $matching->id]);
    }

    public function test_mailgun_matches_its_bracketed_api_id_to_the_webhook_id(): void
    {
        app(TrackedMailer::class)->enableBounceTracking();

        $this->send('mailgun', new class extends AbstractTransport
        {
            protected function doSend(SentMessage $message): void
            {
                $message->setMessageId('<provider-id@example.test>');
            }

            public function __toString(): string
            {
                return 'test-mailgun';
            }
        });

        $email = SentEmail::sole();
        $request = Request::create('/', 'POST', [
            'event-data' => [
                'event' => 'failed',
                'severity' => 'permanent',
                'recipient' => $email->email,
                'message' => ['headers' => ['message-id' => 'provider-id@example.test']],
            ],
        ]);

        $this->assertSame(200, (new MailgunProvider)->handleWebhook($request)->getStatusCode());
        $this->assertDatabaseHas('email_bounces', ['sent_email_id' => $email->id]);
    }

    public function test_sendgrid_matches_the_api_id_before_the_original_smtp_id(): void
    {
        $attributes = [
            'provider' => 'sendgrid', 'email' => 'recipient@example.test', 'bounce_tracking' => true,
        ];
        SentEmail::create($attributes + ['message_id' => 'smtp-id@example.test']);
        $matching = SentEmail::create($attributes + [
            'message_id' => 'tracker-id@example.test', 'provider_message_id' => 'sendgrid-api-id',
        ]);
        $request = Request::create('/', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode([[
            'event' => 'bounce',
            'sg_message_id' => 'sendgrid-api-id.recvd-85abf8d92c-3qfgp-2-7890E356-43C.1',
            'smtp-id' => '<smtp-id@example.test>',
            'email' => 'recipient@example.test',
        ]], JSON_THROW_ON_ERROR));

        $this->assertSame(200, (new SendgridProvider)->handleWebhook($request)->getStatusCode());
        $this->assertDatabaseCount('email_bounces', 1);
        $this->assertDatabaseHas('email_bounces', ['sent_email_id' => $matching->id]);
    }

    public function test_sending_and_legacy_lookup_work_before_the_column_exists(): void
    {
        DB::beginTransaction();

        try {
            if (Schema::hasColumn('sent_emails', 'provider_message_id')) {
                Schema::table('sent_emails', function ($table) {
                    $table->dropIndex(['provider_message_id']);
                    $table->dropColumn('provider_message_id');
                });
            }

            $this->send('ses', $this->sesTransport());
            $this->assertSame(1, SentEmail::count());

            $matching = $this->createPostmarkEmail('external-id');
            $this->assertSame(200, $this->postmarkBounce()->getStatusCode());
            $this->assertDatabaseHas('email_bounces', ['sent_email_id' => $matching->id]);
        } finally {
            DB::rollBack();
        }
    }

    public function test_postgres_builds_the_index_concurrently_on_the_prefixed_table(): void
    {
        $connection = new PostgresConnection(DB::connection()->getPdo(), '', 'app_', ['driver' => 'pgsql']);
        $originalSchema = Schema::getFacadeRoot();
        $originalPrefix = config('email-tracker.table_prefix');
        Schema::swap($connection->getSchemaBuilder());
        config(['email-tracker.table_prefix' => 'tracker']);

        try {
            $migration = require __DIR__.'/../../database/migrations/2024_01_01_000003_add_provider_message_id_to_sent_emails.php';
            $statements = array_column($connection->pretend($migration->up(...)), 'query');
        } finally {
            Schema::swap($originalSchema);
            config(['email-tracker.table_prefix' => $originalPrefix]);
        }

        $this->assertFalse($migration->withinTransaction);
        $this->assertContains('create index concurrently "app_tracker_sent_emails_provider_message_id_index" on "app_tracker_sent_emails" ("provider_message_id")', $statements);
    }

    public function test_migration_can_finish_if_the_column_was_added_without_the_index(): void
    {
        DB::beginTransaction();

        try {
            Schema::table('sent_emails', function ($table) {
                $table->dropIndex(['provider_message_id']);
            });

            $migration = require __DIR__.'/../../database/migrations/2024_01_01_000003_add_provider_message_id_to_sent_emails.php';
            $migration->up();

            $this->assertTrue(Schema::hasIndex('sent_emails', ['provider_message_id']));
        } finally {
            DB::rollBack();
        }
    }

    private function postmarkBounce(): \Symfony\Component\HttpFoundation\Response
    {
        return (new PostmarkProvider)->handleWebhook(Request::create('/', 'POST', [
            'RecordType' => 'Bounce', 'MessageID' => 'external-id',
            'Type' => 'HardBounce', 'Email' => 'recipient@example.test',
        ]));
    }

    private function createPostmarkEmail(string $id): SentEmail
    {
        return SentEmail::create([
            'provider' => 'postmark', 'message_id' => $id,
            'email' => 'recipient@example.test', 'bounce_tracking' => true,
        ]);
    }

    private function fakeHttp(array $payload): Client
    {
        return new Client([
            'base_uri' => 'https://mail.example.test/',
            'handler' => HandlerStack::create(new MockHandler([
                new Response(200, ['Content-Type' => 'application/json'], json_encode($payload, JSON_THROW_ON_ERROR)),
            ])),
        ]);
    }

    private function send(string $provider, AbstractTransport $transport): ?LaravelSentMessage
    {
        $mailer = app(TrackedMailer::class)->setProvider($provider);
        $mailer->setSymfonyTransport($transport);

        return $mailer->html('<p>Test email</p>', function (Message $message) {
            $message->from('sender@example.test')->to('recipient@example.test')->cc('copy@example.test');
        });
    }

    private function sesTransport(): AbstractTransport
    {
        return new class extends AbstractTransport
        {
            protected function doSend(SentMessage $message): void
            {
                $original = $message->getOriginalMessage();
                assert($original instanceof Email);
                $original->getHeaders()->addTextHeader('X-SES-Message-ID', 'ses-id');
                $message->setMessageId('transport-id');
            }

            public function __toString(): string
            {
                return 'test-ses';
            }
        };
    }
}
