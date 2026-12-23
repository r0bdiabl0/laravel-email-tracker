<?php

declare(strict_types=1);

namespace R0bdiabl0\EmailTracker\Tests\Feature;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use R0bdiabl0\EmailTracker\Enums\EmailEventType;
use R0bdiabl0\EmailTracker\Models\SentEmail;
use R0bdiabl0\EmailTracker\Providers\PostalProvider;
use R0bdiabl0\EmailTracker\Tests\TestCase;

class PostalWebhookTest extends TestCase
{
    public static function events(): array
    {
        return [
            'bounce' => ['MessageBounced', EmailEventType::Bounced, 'Permanent'],
            'failure' => ['MessageDeliveryFailed', EmailEventType::Bounced, 'Permanent'],
            'held' => ['MessageHeld', EmailEventType::Rejected, null],
        ];
    }

    #[DataProvider('events')]
    public function test_signed_postal_events(string $event, EmailEventType $type, ?string $bounceType): void
    {
        $email = SentEmail::create([
            'provider' => 'postal',
            'message_id' => 'tracker@example.com',
            'email' => 'recipient@example.com',
            'bounce_tracking' => true,
        ]);
        $email->forceFill(['provider_message_id' => '12345'])->save();
        $message = ['id' => 12345, 'message_id' => 'postal@example.com', 'to' => $email->email];
        $payload = ['event' => $event, 'payload' => match ($event) {
            'MessageBounced' => [
                'original_message' => $message,
                'bounce' => ['id' => 12347, 'to' => 'return@example.com', 'timestamp' => 1477945179.12994],
            ],
            'MessageDeliveryFailed' => [
                'message' => $message, 'status' => 'HardFail',
                'details' => 'Delivery failed', 'output' => '550 Mailbox unavailable', 'timestamp' => 1477945179.12994,
            ],
            'MessageHeld' => ['message' => $message, 'status' => 'Held', 'details' => 'Held for review'],
        }];

        $privateKey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $this->assertNotFalse($privateKey);
        $publicKey = openssl_pkey_get_details($privateKey)['key'];
        if ($event === 'MessageHeld') {
            $publicKey = preg_replace('/-----[^-]+-----|\s+/', '', $publicKey);
        }
        config(['email-tracker.providers.postal.public_key' => $publicKey]);

        $body = json_encode($payload, JSON_THROW_ON_ERROR);
        $this->assertTrue(openssl_sign($body, $signature, $privateKey, OPENSSL_ALGO_SHA1));
        $provider = new PostalProvider;
        $this->assertSame(403, $provider->handleWebhook($this->request($body.' ', base64_encode($signature)))->getStatusCode());
        $this->assertDatabaseCount('email_bounces', 0);
        $response = $provider->handleWebhook($this->request($body, base64_encode($signature)));
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame($type, $provider->parsePayload($payload)->eventType);

        if ($bounceType === null) {
            $this->assertSame('rejected', json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR)['status']);
            $this->assertDatabaseCount('email_bounces', 0);
        } else {
            $this->assertDatabaseHas('email_bounces', [
                'sent_email_id' => $email->id,
                'email' => $email->email,
                'type' => $bounceType,
            ]);
        }
    }

    public function test_legacy_key_without_public_key_rejects_webhooks_and_logs_one_error(): void
    {
        config(['email-tracker.providers.postal' => ['webhook_key' => 'legacy-test']]);
        Log::spy();

        $provider = new PostalProvider;
        $this->assertSame(403, $provider->handleWebhook($this->request('{}'))->getStatusCode());
        $this->assertSame(403, $provider->handleWebhook($this->request('{}'))->getStatusCode());
        Log::shouldHaveReceived('error')->once()->with(\Mockery::pattern('/providers\.postal\.public_key/'));
        Log::shouldHaveReceived('error')->once()->withAnyArgs();
    }

    public function test_unsigned_webhook_is_accepted_without_either_key(): void
    {
        config(['email-tracker.providers.postal' => []]);

        $this->assertSame(200, (new PostalProvider)->handleWebhook($this->request('{}'))->getStatusCode());
    }

    public static function trackedEvents(): array
    {
        return [
            'bounce' => ['MessageBounced', 'original_message', 'bounce_tracking'],
            'delivery' => ['MessageSent', 'message', 'delivery_tracking'],
        ];
    }

    #[DataProvider('trackedEvents')]
    public function test_unmatched_events_are_retried_only_while_fresh(string $event, string $messageKey, string $tracking): void
    {
        config(['email-tracker.providers.postal' => []]);
        $this->freezeSecond();
        $provider = new PostalProvider;
        $payload = ['event' => $event, 'payload' => [$messageKey => ['id' => 12345]]];

        $payload['timestamp'] = now()->subMinutes(9)->timestamp;
        $freshRequest = $this->request(json_encode($payload, JSON_THROW_ON_ERROR));
        $this->assertSame(409, $provider->handleWebhook($freshRequest)->getStatusCode());

        $payload['timestamp'] = now()->subMinutes(10)->timestamp;
        $this->assertSame(200, $provider->handleWebhook($this->request(json_encode($payload, JSON_THROW_ON_ERROR)))->getStatusCode());

        unset($payload['timestamp']);
        $this->assertSame(200, $provider->handleWebhook($this->request(json_encode($payload, JSON_THROW_ON_ERROR)))->getStatusCode());

        SentEmail::create([
            'provider' => 'postal',
            'message_id' => 'tracker@example.com',
            'provider_message_id' => '12345',
            'email' => 'recipient@example.com',
            $tracking => false,
        ]);
        $this->assertSame(200, $provider->handleWebhook($freshRequest)->getStatusCode());
    }

    public function test_bounce_falls_back_to_rfc_message_id_when_other_ids_do_not_match(): void
    {
        config(['email-tracker.providers.postal' => []]);
        $email = SentEmail::create([
            'provider' => 'postal',
            'message_id' => 'tracker@example.com',
            'email' => 'recipient@example.com',
            'bounce_tracking' => true,
        ]);
        $payload = [
            'event' => 'MessageBounced',
            'timestamp' => now()->timestamp,
            'payload' => ['original_message' => [
                'id' => 12345,
                'message_id' => '<tracker@example.com>',
                'headers' => ['x-message-id' => '<other@example.com>'],
                'to' => $email->email,
            ]],
        ];

        $response = (new PostalProvider)->handleWebhook($this->request(json_encode($payload, JSON_THROW_ON_ERROR)));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertDatabaseHas('email_bounces', ['sent_email_id' => $email->id]);
    }

    private function request(string $body, string $signature = ''): Request
    {
        return Request::create('/', 'POST', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_POSTAL_SIGNATURE' => $signature,
        ], content: $body);
    }
}
